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

    /** @var array<string, list<Gap>> all of them by what they may be called, see Gap::names(). What was found on the site is a question of its own, whatever it is called */
    private array $named = [];

    /** @var Collection<int, Gap> by line of the drawings, see Gap::roots() */
    private readonly Collection $holding;

    /** @var ?array<string, list<Gap>> what each position is there for: materials outside the estimate, and lines that have left it. See sortGoods() */
    private ?array $purposes = null;

    /** @var array<string, array<string, EstimateLine|ExtraMaterial>> the same the other way round, the last material first */
    private array $goods = [];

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
        foreach ($all->reject(fn (Gap $gap) => $gap->isFromVisit()) as $gap) {
            foreach ($gap->names() as $name) {
                $this->named[$name][] = $gap;
            }
        }
        $this->holding = $all->flatMap(fn (Gap $gap) => array_map(fn (int $root) => [$root, $gap], $gap->roots()))->mapWithKeys(fn (array $pair) => [$pair[0] => $pair[1]]);
        $this->remember();
        $this->lookForNamesakes();
    }

    /** Null when the project has no drawings and nothing was found on the site: then there is nothing to say. */
    public static function of(Project $project): ?self
    {
        return $project->drawings()->where(fn (Builder $query) => $query->where('kind', '!=', Drawing::VISIT)->orWhereHas('lines'))->exists() ? new self($project) : null;
    }

    /**
     * Null if the drawings cannot say anything about the need for these positions: mostly nothing has to be compared.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     */
    public static function needed(Project $project, Collection $items): ?self
    {
        if ($items->isNotEmpty() && ExtraMaterial::where('project_id', $project->id)->whereNotNull('drawing_lines')->exists()) {
            return new self($project);
        }
        [$lines, $others] = $items->partition(fn (EstimateLine|ExtraMaterial $item) => $item instanceof EstimateLine && ! $item->isRemoved());
        // The numbers of the drawings count once somebody has decided who provides it. A decision about a line that is gone may be theirs now, see heirs().
        $decided = Difference::where('project_id', $project->id)->whereIn('decision', [...Difference::PROVIDED, Difference::CUSTOMER])
            ->when($others->isEmpty(), fn (Builder $query) => $query->where('kind', 'quantity')->where(fn (Builder $query) => $query->whereIntegerInRaw('estimate_line_id', $lines->map(fn (EstimateLine $line) => $line->id)->all())
                ->orWhereNull('estimate_line_id')->orWhereHas('estimateLine', fn (Builder $line) => $line->whereNotNull('removed_in'))));

        return $items->isNotEmpty() && $decided->exists() ? new self($project) : null;
    }

    /**
     * These positions and all that are counted together with them, each with everything that it is there for, the closest first. See Shares.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial|Gap>  $items
     * @return array<string, array{item: EstimateLine|ExtraMaterial, gaps: list<Gap>, isOther: bool}> by position. The last one: it is there for something that has another unit now
     */
    public function wanting(Collection $items): array
    {
        $this->sortGoods();
        [$found, $asked, $left] = [[], [], $items->all()];
        while ($left) {
            $item = array_pop($left);
            if ($item instanceof Gap) {
                if (! isset($asked[$item->ref])) {
                    $asked[$item->ref] = true;
                    $goods = [...$item->isOutside() ? [] : [$item->line], ...array_values($this->goods[$item->ref] ?? [])];
                    array_push($left, ...array_filter($goods, fn (EstimateLine|ExtraMaterial $good) => $item->isIn($good->unit)));
                }
            } elseif (! isset($found[$item->ref()])) {
                $all = $this->purposes[$item->ref()] ?? ($item instanceof EstimateLine && ! $item->isRemoved() ? [$this->plan($item)] : []);
                // Rolls cannot be set off against square metres.
                $gaps = array_values(array_filter($all, fn (Gap $gap) => $gap->isIn($item->unit)));
                $found[$item->ref()] = ['item' => $item, 'gaps' => $gaps, 'isOther' => $all && ! $gaps];
                array_push($left, ...$gaps);
            }
        }

        return $found;
    }

    /**
     * Materials outside the estimate that are there because of this question or under its name, the last one first. Some of them may be in another unit.
     *
     * @return Collection<int, ExtraMaterial>
     */
    public function materials(Gap $gap): Collection
    {
        $this->sortGoods();

        return collect($this->goods[$gap->ref] ?? [])->filter(fn (EstimateLine|ExtraMaterial $good) => $good instanceof ExtraMaterial)->values();
    }

    /** A line of the estimate. If no drawing speaks of it, there is nothing to ask about it. */
    private function plan(EstimateLine $line): Gap
    {
        return $this->at("s{$line->id}") ?? new Gap("s{$line->id}", 'none', new Collection, $line, null);
    }

    /** Finds out what everything that stands under a code of its own is there for. */
    private function sortGoods(): void
    {
        if ($this->purposes !== null) {
            return;
        }
        $this->purposes = [];
        $materials = ExtraMaterial::with('site')->where('project_id', $this->project->id)->orderByDesc('id')->get();
        $lines = $this->linesOf($materials->filter(fn (ExtraMaterial $material) => $material->drawing_lines !== null));
        foreach ($materials as $material) {
            $this->join($material, $this->purposesOf($material, $lines[$material->material()] ?? []));
        }
        // The estimate had it once, and the volume still holds on to that line: what was bought for it lies under its code.
        foreach ($this->gaps->concat($this->equal)->filter(fn (Gap $gap) => $gap->isOutside()) as $gap) {
            foreach ($gap->sources->filter(fn (DrawingLine $line) => ! $line->is_part && $line->estimateLine?->isRemoved()) as $line) {
                $this->join($line->estimateLine, [$gap]);
            }
        }
    }

    /** @param list<Gap> $gaps */
    private function join(EstimateLine|ExtraMaterial $item, array $gaps): void
    {
        foreach ($gaps as $gap) {
            if (! isset($this->goods[$gap->ref][$item->ref()])) {
                $this->goods[$gap->ref][$item->ref()] = $item;
                $this->purposes[$item->ref()][] = $gap;
            }
        }
    }

    /**
     * The estimate may have got it since, whether a drawing speaks of that line or not.
     *
     * @param  Records<int, ExtraMaterial>  $materials  that were ordered because of the drawings. One that somebody has added by hand under the same name is one of its own
     * @return array<string, list<Gap>> by the name of the material
     */
    private function linesOf(Records $materials): array
    {
        $wanted = $materials->keyBy(fn (ExtraMaterial $material) => $material->material());
        $called = [];
        $rows = $wanted->isEmpty() ? [] : EstimateLine::toBase()->whereNull('removed_in')->whereIn('estimate_id', $this->project->estimates()->reorder()->select('id'))->where('kind', '!=', 'work')
            ->whereIn('site_id', $materials->pluck('site_id')->unique())->orderBy('estimate_id')->orderBy('position')->get(['id', 'site_id', 'name', 'spec', 'unit']);
        foreach ($rows as $row) {
            foreach (EstimateLine::calls($row) as $name) {
                if ($wanted->has($name = "{$name}\n".Text::plain($row->unit))) {
                    $called[$name][] = $row;
                }
            }
        }
        foreach ($called as $name => $lines) {
            // Of two pipes with one name nobody can tell which it is, unless it has the mark.
            $isOne = count(array_unique(array_map(EstimateLine::full(...), $lines))) === 1;
            $full = Text::key($wanted[$name]->site_id, $wanted[$name]->name);
            $called[$name] = array_column($isOne ? $lines : array_filter($lines, fn (object $line) => EstimateLine::full($line) === $full), 'id');
        }
        $lines = EstimateLine::with(['site', 'estimate'])->findMany(array_unique(array_merge(...array_values($called))));

        return array_map(fn (array $ids) => array_map(fn (int $id) => $this->plan($lines->find($id)), $ids), $called);
    }

    /**
     * What a material outside the estimate is there for: first what is called so and still has its volumes, then whatever is called so.
     *
     * @param  list<Gap>  $lines  see linesOf()
     * @return list<Gap>
     */
    private function purposesOf(ExtraMaterial $material, array $lines): array
    {
        $name = $material->material();
        $holding = collect($material->drawing_lines)->map(fn (int $root) => $this->holding[$root] ?? null)->filter()->unique('ref');
        $isFor = fn (DrawingLine $line) => in_array($line->root(), $material->drawing_lines, true);
        $sources = $holding->flatMap(fn (Gap $gap) => $gap->sources->filter($isFor));
        $found = collect([
            ...$holding->filter(fn (Gap $gap) => in_array($name, $gap->names(), true)),
            ...array_filter($this->named[$name] ?? [], fn (Gap $gap) => $gap->isOutside()),
            // Unless somebody has said that what it was ordered for is not that line.
            ...array_filter($lines, fn (Gap $gap) => $sources->isEmpty() || $sources->contains(fn (DrawingLine $line) => ! $line->isRefused($gap->line))),
            // The drawings call it so, and the estimate has it under another name.
            ...$holding->filter(fn (Gap $gap) => $gap->sources->contains(fn (DrawingLine $line) => $isFor($line) && $line->material() === $name)),
        ])->unique('ref');
        // If nothing is called so any more, its name was corrected in the drawings.
        $found = $found->isEmpty() ? $holding : $found;
        // Work is not bought. The estimate may have the material for it in a line of its own.
        $bought = $found->filter(fn (Gap $gap) => $gap->isOutside() || $gap->line->kind !== 'work');

        return ($bought->isEmpty() ? $found : $bought)->values()->all();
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
            $named = $this->named[$row->material()] ?? [];
            // Its volumes were deleted and written down anew, perhaps as a line of the estimate this time. A question that had an answer of its own before this one is another question.
            $called = array_filter($named, fn (Gap $gap) => ($gap->isOutside() || $row->isOutside() && $near->isEmpty() && count($named) === 1) && ($gap->last() === null || $gap->last()->id > $row->id));
            foreach ($called ?: $near as $gap) {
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

        // Of two volumes that it was about, one may have turned out to be something else. All of them together are the same question, whatever they were called.
        return [$near->filter(fn (Gap $gap) => $gap->isFromVisit() || $row->isAbout($gap->roots()) || in_array($row->material(), $gap->names(), true) || $gap->sources->contains($row->isStill(...))), $near];
    }

    /** It was decided that the estimate does not have it. A line that has come since and is called the same is found by itself, but not one of two: work and its material, or two floors. */
    private function lookForNamesakes(): void
    {
        $missing = $this->gaps->filter(fn (Gap $gap) => $gap->kind === 'missing' && ! $gap->isFromVisit() && $gap->last()?->newest_line !== null);
        if ($missing->isEmpty()) {
            return;
        }
        $called = $missing->groupBy(fn (Gap $gap) => Text::key($gap->site()->id, $gap->name()));
        $lines = EstimateLine::toBase()->whereNull('removed_in')->whereIn('estimate_id', $this->project->estimates()->reorder()->select('id'))
            ->where('id', '>', $missing->min(fn (Gap $gap) => $gap->last()->newest_line))->get(['id', 'site_id', 'name', 'spec', 'unit']);
        foreach ($lines as $line) {
            foreach (EstimateLine::calls($line) as $name) {
                foreach ($called[$name] ?? [] as $gap) {
                    // Somebody may have said already that it is not that one.
                    $gap->hasCome = $gap->hasCome || $line->id > $gap->last()->newest_line && $gap->sources->contains(fn (DrawingLine $source) => ! $source->isRefused($line));
                }
            }
        }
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
