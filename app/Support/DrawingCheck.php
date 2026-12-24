<?php

namespace App\Support;

use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Records;
use Illuminate\Support\Collection;

/**
 * What the last versions of the drawings say against what the estimates say. The result is not kept anywhere:
 * whatever changes on either side shows at once, and a decision that was about other numbers is open again.
 */
class DrawingCheck
{
    /** @var Records<int, Drawing> the last version of every document */
    public readonly Records $drawings;

    /** @var Collection<string, Gap> by ref: first the lines of the estimate in their order, then what it does not have */
    public readonly Collection $gaps;

    /** @var Collection<string, Gap> what the drawings and the estimate agree about */
    public readonly Collection $equal;

    /** @var Collection<string, Collection<int, Gap>> all of them by what they are about, see Gap::material(). What was found on the site is a question of its own, whatever it is called */
    private readonly Collection $named;

    /** @var Collection<int, Gap> by line of the drawings, see Gap::roots() */
    private readonly Collection $holding;

    /** @var ?Collection<string, Collection<int, ExtraMaterial>> see materials() */
    private ?Collection $materials = null;

    public function __construct(public readonly Project $project)
    {
        $this->drawings = Drawing::present($project)->load(['user', 'checker', 'attachments']);
        // What was found on the site is asked about in the same way.
        $papers = $this->drawings->concat(Drawing::with('visit')->where('project_id', $project->id)->where('kind', Drawing::VISIT)->get());
        $lines = DrawingLine::with(['site', 'estimateLine.site', 'estimateLine.estimate'])->whereIntegerInRaw('drawing_id', $papers->modelKeys())->orderBy('drawing_id')->orderBy('position')->orderBy('id')->get()
            ->each(fn (DrawingLine $line) => $line->setRelation('drawing', $papers->find($line->drawing_id)));

        [$known, $outside] = $lines->toBase()->partition(fn (DrawingLine $line) => $line->planned() !== null && ! $line->is_part);
        [$this->equal, $this->gaps] = $known->groupBy('estimate_line_id')->map($this->compare(...))->sortBy(fn (Gap $gap) => [$gap->line->estimate_id, $gap->line->position])->values()
            // The same material stands on several sheets, and that is still one question. What was found on the site comes on top of that.
            ->concat($outside->groupBy(fn (DrawingLine $line) => $line->drawing->isVisit() ? "found\n{$line->id}" : $line->material()."\n".$line->planned()?->id)->map($this->outside(...))->values())
            ->keyBy('ref')->partition(fn (Gap $gap) => $gap->kind === 'none');
        $all = $this->gaps->concat($this->equal);
        $this->named = $all->reject(fn (Gap $gap) => $gap->isFromVisit())->groupBy(fn (Gap $gap) => $gap->material());
        $this->holding = $all->flatMap(fn (Gap $gap) => array_map(fn (int $root) => [$root, $gap], $gap->roots()))->mapWithKeys(fn (array $pair) => [$pair[0] => $pair[1]]);
        $this->remember();
    }

    /** Null when the project has no drawings and nothing was found on the site: then there is nothing to say. */
    public static function of(Project $project): ?self
    {
        return $project->drawings()->where(fn (Builder $query) => $query->where('kind', '!=', Drawing::VISIT)->orWhereHas('lines'))->exists() ? new self($project) : null;
    }

    /**
     * The same as needs(), but only if the drawings can say anything about these positions: mostly nothing has to be compared.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     */
    public static function needed(Project $project, Collection $items): array
    {
        $provided = Difference::where('project_id', $project->id)->whereIn('decision', Difference::PROVIDED);
        // Nothing is ordered because of the drawings before this is decided.
        if ($items->isEmpty() || $provided->doesntExist()) {
            return [];
        }
        [$extras, $lines] = $items->partition(fn (EstimateLine|ExtraMaterial $item) => $item instanceof ExtraMaterial);
        // One that was about a line that is gone may be theirs now, see heirs().
        $about = $provided->where('kind', 'quantity')->where(fn (Builder $query) => $query->whereIntegerInRaw('estimate_line_id', $lines->map(fn (EstimateLine $line) => $line->id)->all())
            ->orWhereNull('estimate_line_id')->orWhereHas('estimateLine', fn (Builder $line) => $line->whereNotNull('removed_in')));
        $isOrdered = ExtraMaterial::where('project_id', $project->id)->whereNotNull('drawing_lines');

        return $extras->isEmpty() && $about->doesntExist() && $isOrdered->doesntExist() ? [] : (new self($project))->needs($items);
    }

    /**
     * What the drawings say about the need for these positions: how much more than the estimate has, where it is decided that the company provides it, and which other
     * positions are the same material. A position that they say nothing about is left out.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @return array<string, array{plan: ?BigDecimal, beyond: ?BigDecimal, others: list<EstimateLine|ExtraMaterial>}> by position
     */
    public function needs(Collection $items): array
    {
        $needs = [];
        foreach ($items as $item) {
            $gap = $item instanceof ExtraMaterial ? $this->questionOf($item) : $this->at("s{$item->id}");
            $isDrawn = $item instanceof ExtraMaterial && $item->drawing_lines;
            // Rolls cannot be set off against square metres.
            if ($gap ? ! $gap->isIn($item->unit) : ! $isDrawn) {
                continue;
            }
            $line = $gap && ! $gap->isOutside() ? $gap->line : null;
            $needs[$item->ref()] = [
                'plan' => $line?->plan(),
                // It was ordered because of the drawings. If they do not have it any more, or somebody else provides it, nothing is needed.
                'beyond' => $gap?->isShortage() ? $gap->lacking() : ($isDrawn && ! $line ? BigDecimal::zero() : null),
                'others' => collect([$line])->filter()->concat($gap ? $this->materials($gap) : [])
                    ->filter(fn (EstimateLine|ExtraMaterial $other) => $other->ref() !== $item->ref() && $gap->isIn($other->unit))->values()->all(),
            ];
        }

        return $needs;
    }

    /**
     * Materials outside the estimate that were ordered because of this question or under its name, the last one first.
     *
     * @return Collection<int, ExtraMaterial>
     */
    public function materials(Gap $gap): Collection
    {
        $this->materials ??= ExtraMaterial::with('site')->where('project_id', $this->project->id)->orderByDesc('id')->get()->toBase()->groupBy(fn (ExtraMaterial $material) => $this->questionOf($material)?->ref ?? '');

        return $this->materials[$gap->ref] ?? collect();
    }

    /** The question that has its name. If there is none, the one that has its volumes: its name was corrected in the drawings, or the estimate has it under another one. */
    private function questionOf(ExtraMaterial $material): ?Gap
    {
        $named = $this->named[$material->material()] ?? collect();
        $called = $named->filter(fn (Gap $gap) => $gap->isOutside() || $material->drawing_lines && $named->count() === 1);
        $holding = collect($material->drawing_lines)->map(fn (int $root) => $this->holding[$root] ?? null)->filter();

        return $called->first(fn (Gap $gap) => $holding->contains('ref', $gap->ref)) ?? $called->first() ?? $holding->first();
    }

    /** @param Collection<int, DrawingLine> $sources all that speak of one line of the estimate */
    private function compare(Collection $sources): Gap
    {
        $line = $sources->first()->planned();
        $drawn = self::sum($sources, $line->unit);
        $kind = match (true) {
            $sources->contains(fn (DrawingLine $source) => $source->factorTo($line->unit) === null) => 'unit',
            $drawn === null => 'unread',
            $drawn->isEqualTo($line->plan()) => 'none',
            default => 'quantity',
        };

        return new Gap("s{$line->id}", $kind, $sources->values(), $line, $drawn);
    }

    /** @param Collection<int, DrawingLine> $sources the same material in the same building */
    private function outside(Collection $sources): Gap
    {
        $work = $sources->first()->planned();
        $drawn = self::sum($sources, $sources->first()->unit);
        $kind = match (true) {
            $work !== null => 'part',
            // The drawing does not have it, and the estimate does not have it either any more.
            $drawn?->isZero() ?? false => 'none',
            default => 'missing',
        };

        return new Gap('c'.$sources->min(fn (DrawingLine $line) => $line->root()), $kind, $sources->values(), $work, $drawn);
    }

    /** @param Collection<int, DrawingLine> $sources */
    private static function sum(Collection $sources, string $unit): ?BigDecimal
    {
        $sum = BigRational::zero();
        foreach ($sources as $line) {
            [$quantity, $factor] = [$line->amount(), $line->factorTo($unit)];
            if ($quantity === null || $factor === null) {
                return null;
            }
            $sum = $sum->plus($factor->multipliedBy($quantity));
        }

        // Six metres are one pipe, and a metre is no round number of pipes: rounded once, at the end.
        return $sum->toScale(4, RoundingMode::HalfUp);
    }

    /**
     * Gives every decision to the question that it belongs to now, the last one first. That may be another one than before: the engineer has found the material in the estimate,
     * the estimate has lost the line, or a drawing the volume. Whatever somebody has decided is not lost with it.
     */
    private function remember(): void
    {
        $strays = [];
        foreach (Difference::with(['responsible', 'decider', 'estimateLine'])->where('project_id', $this->project->id)->orderByDesc('id')->get() as $row) {
            [$own, $near] = $this->heirs($row);
            $own->each(fn (Gap $gap) => $gap->history->push($row));
            if ($own->isEmpty()) {
                $strays[] = [$row, $near];
            }
        }
        $come = [];
        foreach ($strays as [$row, $near]) {
            $named = $this->named[$row->material()] ?? collect();
            // Its volumes were deleted and written down anew, perhaps as a line of the estimate this time. A question that had an answer of its own before this one is another question.
            $called = $named->filter(fn (Gap $gap) => ($gap->isOutside() || $row->isOutside() && $near->isEmpty() && $named->count() === 1) && ($gap->last() === null || $gap->last()->id > $row->id));
            foreach ($called->isEmpty() ? $near : $called as $gap) {
                $come[$gap->ref][] = $row;
            }
        }
        // What was decided about a question itself goes first. The rest only stands in its history.
        foreach ($come as $ref => $rows) {
            $history = $this->at($ref)->history;
            $history->push(...$history->splice(1)->concat($rows)->sortByDesc('id'));
        }
    }

    /** @return array{Collection<int, Gap>, Collection<int, Gap>} the questions that a decision was about, and all those that have its volumes now */
    private function heirs(Difference $row): array
    {
        if ($gap = $this->at("s{$row->estimate_line_id}")) {
            return [collect([$gap]), collect()];
        }
        // The estimate still has the line that it was about. Of two pipes with one name the other one is not it.
        $near = $this->holding->only($row->lines)->unique('ref')->filter(fn (Gap $gap) => $gap->isOutside() || ($row->estimateLine?->isRemoved() ?? true));

        // Of two volumes that it was about, one may have turned out to be something else.
        return [$near->filter(fn (Gap $gap) => $gap->isFromVisit() || $gap->material() === $row->material() || $gap->sources->contains($row->isStill(...))), $near];
    }

    private function at(string $ref): ?Gap
    {
        return $this->gaps[$ref] ?? $this->equal[$ref] ?? null;
    }

    /** A question that has got another name in the meantime is found by a line that it is about, or by a decision about it. */
    public function find(string $ref): ?Gap
    {
        $id = (int) substr($ref, 1);

        return $this->at($ref) ?? $this->gaps->concat($this->equal)->first(fn (Gap $gap) => match ($ref[0]) {
            'c' => in_array($id, $gap->roots(), true),
            's' => $gap->sources->contains(fn (DrawingLine $line) => ! $line->is_part && $line->estimate_line_id === $id),
            'd' => $gap->history->contains('id', $id),
        });
    }

    /** @return array<int, Gap> what each line of the drawings has come to */
    public function byLine(): array
    {
        $found = [];
        foreach ($this->gaps->concat($this->equal) as $gap) {
            foreach ($gap->sources as $line) {
                $found[$line->id] = $gap;
            }
        }

        return $found;
    }

    /** @return Collection<int, Gap> what somebody still has to look at; first what is late */
    public function open(): Collection
    {
        return $this->gaps->filter(fn (Gap $gap) => $gap->isOpen())->sortBy(fn (Gap $gap) => ! $gap->isLate())->values();
    }

    /** @return Collection<int, Gap> */
    public function decided(): Collection
    {
        return $this->gaps->reject(fn (Gap $gap) => $gap->isOpen())->values();
    }

    /**
     * What the open questions may cost. What becomes cheaper is not set off against it.
     *
     * @return array{BigDecimal, int} the sum, and how many questions nobody can put a price on yet
     */
    public function risk(): array
    {
        $costs = $this->open()->map(fn (Gap $gap) => $gap->cost());
        $known = $costs->filter(fn (?BigDecimal $cost) => $cost?->isPositive() ?? false);

        return [$known->reduce(fn (BigDecimal $sum, BigDecimal $cost) => $sum->plus($cost), BigDecimal::zero()), $costs->filter(fn (?BigDecimal $cost) => $cost === null)->count()];
    }

    /** @return Records<int, Drawing> documents that nobody has finished reading */
    public function unread(): Records
    {
        return $this->drawings->reject(fn (Drawing $drawing) => $drawing->isChecked())->values();
    }

    /** Lines of the estimate that no drawing says anything about. */
    public function silent(): Builder
    {
        $spoken = $this->gaps->concat($this->equal)->reject(fn (Gap $gap) => $gap->isOutside())->map(fn (Gap $gap) => $gap->line->id);

        return EstimateLine::with(['site', 'estimate'])->whereNull('removed_in')->whereIn('estimate_id', $this->project->estimates()->reorder()->select('id'))
            ->whereIntegerNotInRaw('id', $spoken->values()->all())->orderBy('estimate_id')->orderBy('position');
    }
}
