<?php

namespace App\Support\Drawing;

use App\Models\ChangeLine;
use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Support\Exact;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Records;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /** @var Collection<string, Gap> what the drawings and the estimate agree about, without what was left out */
    public readonly Collection $equal;

    /** @var list<int> lines of the estimate that were left out, see agreed() */
    private readonly array $agreed;

    /** @var array<int, array<string, list<Gap>>> by what they may be called, the lines of the estimate and what it does not have apart, see called() */
    private array $named = [];

    /** @var ?array<int, Gap> by line of the drawings, see holding() */
    private ?array $holding = null;

    /** @var ?Collection<string, Gap> see open() */
    private ?Collection $open = null;

    /** @var ?array<string, list<Gap>> what each position is there for: materials outside the estimate, and lines that have left it. See sortGoods() */
    private ?array $purposes = null;

    /** @var array<string, array<string, EstimateLine|ExtraMaterial>> the same the other way round, the last material first */
    private array $goods = [];

    /** @var array<int, array<int, BigDecimal>> see kin() */
    private readonly array $kin;

    /** @var array<int, int> */
    private readonly array $mains;

    /** @param  bool  $isWhole  false for questions() */
    public function __construct(public readonly Project $project, bool $isWhole = true)
    {
        [$this->kin, $this->mains] = self::kin($project);
        $this->drawings = Drawing::present($project);
        // What was found on the site is asked about in the same way.
        $papers = $this->drawings->concat(Drawing::with('visit')->where('project_id', $project->id)->where('kind', Drawing::VISIT)->get());
        $decisions = Difference::where('project_id', $project->id)->orderByDesc('id')->get();
        $lines = DrawingLine::whereIntegerInRaw('drawing_id', $papers->modelKeys());
        $this->agreed = $isWhole ? [] : $this->agreed($lines->clone()->toBase(), $decisions);
        $lines = $lines->where(fn (Builder $query) => $query->whereNull('estimate_line_id')->orWhere('is_part', true)->orWhereIntegerNotInRaw('estimate_line_id', $this->agreed))
            ->orderBy('drawing_id')->orderBy('position')->orderBy('id')->get()->toBase();
        $named = $lines->map(fn (DrawingLine $line) => $line->getAttributes()['estimate_line_id'])->filter();
        $plans = EstimateLine::ofProject($project, $named->concat($named->map(fn (int $id) => $this->mains[$id] ?? null)));
        relate($lines, 'drawing', 'drawing_id', $papers);
        relate($lines, 'site', 'site_id', $project->sites()->get());
        relate($lines, 'estimateLine', 'estimate_line_id', $plans);

        $known = $outside = [];
        foreach ($lines as $line) {
            $plan = $line->planned();
            if ($plan !== null && ! $line->is_part) {
                $known[$this->mains[$plan->id] ?? $plan->id][] = $line;
            } else {
                // The same material stands on several sheets, and that is still one question. What was found on the site comes on top of that.
                $outside[$line->drawing->isVisit() ? "found\n{$line->id}" : $line->material()."\n".$plan?->id][] = $line;
            }
        }
        $gaps = [];
        // In the order of the estimates, see EstimateLine::ofProject().
        foreach (array_intersect_key($plans, $known) as $id => $plan) {
            $gaps[] = $this->compare($plan, $known[$id]);
        }
        foreach ($outside as $sources) {
            $gaps[] = $this->outside($sources);
        }
        [$this->equal, $this->gaps] = collect($gaps)->keyBy(fn (Gap $gap) => $gap->ref)->partition(fn (Gap $gap) => $gap->kind === 'none');
        $this->remember($decisions);
        $this->lookForNamesakes();
    }

    /** The same without the lines of the estimate that the drawings simply agree with. Mostly those are nearly all of them, and there is nothing to ask about. */
    public static function questions(Project $project): self
    {
        return new self($project, isWhole: false);
    }

    /**
     * What questions() leaves out. Whatever somebody has decided about stays, and so does what has the volumes of it now.
     *
     * @param  QueryBuilder  $lines  of the drawings
     * @param  Records<int, Difference>  $decisions
     * @return list<int> lines of the estimate
     */
    private function agreed(QueryBuilder $lines, Records $decisions): array
    {
        $decided = $decisions->map(fn (Difference $row) => $row->estimate_line_id)->filter();
        $gone = EstimateLine::whereIntegerInRaw('id', $decided)->whereNotNull('removed_in')->pluck('id')->flip();
        // Another line may have them, and also those that a material was ordered for.
        $volumes = $decisions->filter(fn (Difference $row) => $row->estimate_line_id === null || $gone->has($row->estimate_line_id))->map(fn (Difference $row) => $row->lines)
            ->concat(ExtraMaterial::where('project_id', $this->project->id)->whereNotNull('drawing_lines')->pluck('drawing_lines'))->flatten();
        $heirs = $lines->clone()->whereIntegerInRaw(DB::raw('coalesce(first_id, id)'), $volumes)->whereNotNull('estimate_line_id')->pluck('estimate_line_id');

        return $lines->join('estimate_lines', 'estimate_lines.id', '=', 'estimate_line_id')->where('is_part', false)->whereNull('removed_in')->whereIntegerNotInRaw('estimate_line_id', [...$decided, ...$heirs, ...array_keys($this->kin), ...array_keys($this->mains)])
            ->groupBy('estimate_lines.id', 'estimate_lines.quantity')->havingRaw('count(*) = count(case when drawing_lines.unit = estimate_lines.unit then drawing_lines.quantity end)')
            ->get(['estimate_lines.id', 'estimate_lines.quantity', Exact::sum('drawing_lines.quantity', 'drawn')])
            ->filter(fn (object $line) => decimal($line->drawn)->isEqualTo(decimal($line->quantity)))->pluck('id')->all();
    }

    /**
     * A line and those that go on with it at another price are one thing for the drawings, the stock and the orders, see App\Support\Change\ChangeRows. One of them stands for all: the first that the estimate still has.
     *
     * @return array{array<int, array<int, BigDecimal>>, array<int, int>} by that one all the others, each with its volume, and by each of the others that one
     */
    public static function kin(Project $project): array
    {
        $first = $families = $kin = $mains = [];
        foreach (array_map(intval(...), array_filter(ChangeLine::origins([$project->id]), is_numeric(...))) as $id => $from) {
            $first[$id] = $first[$from] ?? $from;
            $families[$first[$id]][] = $id;
        }
        $lines = $families ? DB::table('estimate_lines')->whereIntegerInRaw('id', [...array_keys($families), ...array_keys($first)])->get(['id', 'quantity', 'removed_in'])->keyBy('id') : [];
        foreach ($families as $root => $others) {
            $all = [$root, ...$others];
            $main = Arr::first($all, fn (int $id) => $lines[$id]->removed_in === null, $root);
            foreach (array_diff($all, [$main]) as $id) {
                $kin[$main][$id] = $lines[$id]->removed_in === null ? decimal($lines[$id]->quantity) : BigDecimal::zero();
                $mains[$id] = $main;
            }
        }

        return [$kin, $mains];
    }

    /** @return list<Gap> all that may be called so, see Gap::names(). What was found on the site is a question of its own, whatever it is called */
    private function called(string $name, bool $isOutside): array
    {
        if (! isset($this->named[$isOutside])) {
            $this->named[$isOutside] = [];
            foreach ($this->gaps->concat($this->equal) as $gap) {
                foreach ($gap->isOutside() !== $isOutside || $gap->isFromVisit() ? [] : $gap->names() as $one) {
                    $this->named[$isOutside][$one][] = $gap;
                }
            }
        }

        return $this->named[$isOutside][$name] ?? [];
    }

    /**
     * What these lines of the drawings have come to.
     *
     * @param  array<int>  $roots  by the version where each of them was written first, see Gap::roots()
     * @return Collection<int, Gap>
     */
    private function holding(array $roots): Collection
    {
        if ($this->holding === null) {
            $this->holding = [];
            foreach ($this->gaps->concat($this->equal) as $gap) {
                foreach ($gap->sources as $line) {
                    $this->holding[$line->root()] = $gap;
                }
            }
        }

        return collect($roots)->map(fn (int $root) => $this->holding[$root] ?? null)->filter()->unique('ref');
    }

    /** Null when the project has no drawings and nothing was found on the site: then there is nothing to say. */
    public static function of(Project $project): ?self
    {
        return $project->drawings()->where(fn (Builder $query) => $query->where('kind', '!=', Drawing::VISIT)->orWhereHas('lines'))->exists() ? self::questions($project) : null;
    }

    /** One more sentence for whoever has saved a new version: how many decisions were about other numbers. Until somebody looks at them again, nothing is bought because of them. */
    public static function again(Project $project): string
    {
        $count = self::of($project)?->open()->filter(fn (Gap $gap) => $gap->isChanged())->count();

        return $count ? " Cizgi ilə yoxlamada {$count} qərar yenidən yoxlanmalıdır." : '';
    }

    /**
     * Null if the drawings cannot say anything about the need for these positions: mostly nothing has to be compared.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     */
    public static function needed(Project $project, Collection $items): ?self
    {
        if ($items->isNotEmpty() && self::hasOther($project)) {
            return self::questions($project);
        }
        [$lines, $others] = $items->partition(fn (EstimateLine|ExtraMaterial $item) => $item instanceof EstimateLine && ! $item->isRemoved());
        // The numbers of the drawings count once somebody has decided who provides it. A decision about a line that is gone may be theirs now, see heirs().
        $decided = Difference::where('project_id', $project->id)->whereIn('decision', [...Difference::PROVIDED, Difference::CUSTOMER])
            ->when($others->isEmpty(), fn (Builder $query) => $query->where('kind', 'quantity')->where(fn (Builder $query) => $query->whereIntegerInRaw('estimate_line_id', $lines->map(fn (EstimateLine $line) => $line->id)->all())
                ->orWhereNull('estimate_line_id')->orWhereHas('estimateLine', fn (Builder $line) => $line->whereNotNull('removed_in'))));

        return $items->isNotEmpty() && $decided->exists() ? self::questions($project) : null;
    }

    /**
     * The same where nobody asks how much is needed, but only under which codes a material lies. A line of the estimate has no other one until something was ordered because of the drawings.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     */
    public static function shared(Project $project, Collection $items): ?self
    {
        $isOther = fn (EstimateLine|ExtraMaterial $item) => $item instanceof ExtraMaterial || $item->isRemoved();

        return $items->contains($isOther) || self::hasOther($project) ? self::needed($project, $items) : null;
    }

    /**
     * Where a material may lie under several codes at all, asked for many projects at once: in all the others shared() finds nothing.
     *
     * @param  list<int>  $projectIds
     * @return list<int> some of these projects
     */
    public static function sharing(array $projectIds): array
    {
        return ExtraMaterial::whereIntegerInRaw('project_id', $projectIds)->where(fn (Builder $query) => $query->whereNotNull('drawing_lines')->orWhereNotNull('line_id'))->toBase()->select('project_id')
            ->union(DB::table('changes')->whereIntegerInRaw('project_id', $projectIds)->whereIn('id', DB::table('change_lines')->whereNotNull('from_line_id')->whereNotNull('estimate_line_id')->select('change_id'))->select('project_id'))
            ->union(DB::table('differences')->whereIntegerInRaw('project_id', $projectIds)->whereIn('decision', [...Difference::PROVIDED, Difference::CUSTOMER])->select('project_id'))
            ->pluck('project_id')->all();
    }

    /** Something stands under a code of its own that belongs to a line of the estimate: it was ordered because of the drawings, or a change of the contract has made it so. */
    private static function hasOther(Project $project): bool
    {
        return ExtraMaterial::where('project_id', $project->id)->where(fn (Builder $query) => $query->whereNotNull('drawing_lines')->orWhereNotNull('line_id'))->toBase()->select(DB::raw('1 as found'))
            ->unionAll(DB::table('change_lines')->whereNotNull('from_line_id')->whereNotNull('estimate_line_id')->whereIn('change_id', DB::table('changes')->where('project_id', $project->id)->select('id'))->select(DB::raw('1 as found')))->exists();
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
     * Under which codes each of these positions stands: all that are there for the same questions, its own first.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @return array<string, list<string>>
     */
    public function codes(Collection $items): array
    {
        [$goods, $codes, $found] = [$this->wanting($items), [], []];
        foreach ($goods as $ref => $good) {
            foreach ($good['gaps'] as $gap) {
                $codes[$gap->ref][] = (string) $ref;
            }
        }
        foreach ($items as $item) {
            $found[$ref = $item->ref()] = array_values(array_unique([$ref, ...array_merge(...array_map(fn (Gap $gap) => $codes[$gap->ref], $goods[$ref]['gaps']))]));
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
        // A change of the contract has made a line of the estimate out of it, or out of a part of another line.
        $own = EstimateLine::with(['site', 'estimate'])->findMany([...$materials->pluck('line_id')->filter(), ...array_keys($this->kin), ...array_keys($this->mains)]);
        foreach ($this->kin as $main => $its) {
            $family = $own->only([$main, ...array_keys($its)])->where('kind', '!=', 'work');
            foreach ($family as $line) {
                $this->join($line, [$this->plan($line), ...$family->except($line->id)->map($this->plan(...))->values()->all()]);
            }
        }
        foreach ($materials as $material) {
            $main = $this->mains[$material->line_id ?? 0] ?? $material->line_id;
            // Its line first, and then what goes on with that line at another price, also when the line itself is gone.
            $its = $main === null ? new Records : $own->only([$main, ...array_keys($this->kin[$main] ?? [])])->reject(fn (EstimateLine $line) => $line->isRemoved())->sortBy(fn (EstimateLine $line) => $line->id === $material->line_id ? 0 : $line->id);
            $this->join($material, [...$its->map($this->plan(...))->values()->all(), ...$this->purposesOf($material, $lines[$material->material()] ?? [])]);
        }
        // The estimate had it once, and the volume still holds on to that line: what was bought for it lies under its code.
        foreach ($this->gaps->concat($this->equal)->filter(fn (Gap $gap) => $gap->isOutside()) as $gap) {
            foreach ($gap->sources as $line) {
                if (! $line->is_part && $line->estimateLine?->isRemoved()) {
                    $this->join($line->estimateLine, [$gap]);
                }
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
        $holding = $this->holding($material->drawing_lines ?? []);
        $isFor = fn (DrawingLine $line) => in_array($line->root(), $material->drawing_lines, true);
        $sources = $holding->flatMap(fn (Gap $gap) => $gap->sources->filter($isFor));
        $found = collect([
            ...$holding->filter(fn (Gap $gap) => in_array($name, $gap->names(), true)),
            ...$this->called($name, isOutside: true),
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

    /** @param list<DrawingLine> $sources all that speak of this line of the estimate */
    private function compare(EstimateLine $line, array $sources): Gap
    {
        $drawn = self::sum($sources, $unit = $line->unit);
        // The drawings know nothing of prices: a line and what goes on with it are one volume there.
        $besides = array_reduce($this->kin[$line->id] ?? [], fn (BigDecimal $sum, BigDecimal $volume) => $sum->plus($volume), BigDecimal::zero());
        $kind = match (true) {
            $drawn === null => collect($sources)->contains(fn (DrawingLine $source) => $source->factorTo($unit) === null) ? 'unit' : 'unread',
            $drawn->isEqualTo($line->plan()->plus($besides)) => 'none',
            default => 'quantity',
        };

        return new Gap("s{$line->ref()}", $kind, collect($sources), $line, $drawn, besides: $besides);
    }

    /** @param list<DrawingLine> $sources the same material in the same building */
    private function outside(array $sources): Gap
    {
        $work = $sources[0]->planned();
        $drawn = self::sum($sources, $sources[0]->unit);
        $kind = match (true) {
            $work !== null => 'part',
            // The drawing does not have it, and the estimate does not have it either any more.
            $drawn?->isZero() ?? false => 'none',
            default => 'missing',
        };

        return new Gap('c'.min(array_map(fn (DrawingLine $line) => $line->root(), $sources)), $kind, collect($sources), $work, $drawn);
    }

    /** @param list<DrawingLine> $sources */
    private static function sum(array $sources, string $unit): ?BigDecimal
    {
        // Most of it is in this unit already. Fractions are for the rest.
        [$sum, $others] = [BigDecimal::zero(), null];
        foreach ($sources as $line) {
            [$quantity, $isIn] = [$line->amount(), $line->isIn($unit)];
            $factor = $isIn ? null : $line->factorTo($unit);
            if ($quantity === null || ! $isIn && $factor === null) {
                return null;
            }
            if ($isIn) {
                $sum = $sum->plus($quantity);
            } else {
                $others = $factor->multipliedBy($quantity)->plus($others ?? 0);
            }
        }

        // Six metres are one pipe, and a metre is no round number of pipes: rounded once, at the end.
        return $others === null ? $sum->toScale(4) : $others->plus($sum)->toScale(4, RoundingMode::HalfUp);
    }

    /**
     * Gives every decision to the question that it belongs to now, the last one first. That may be another one than before: the engineer has found the material in the estimate,
     * the estimate has lost the line, or a drawing the volume. Whatever somebody has decided is not lost with it.
     *
     * @param  Records<int, Difference>  $rows
     */
    private function remember(Records $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }
        $ids = [...$rows->map(fn (Difference $row) => $row->responsible_id), ...$rows->map(fn (Difference $row) => $row->decided_by)];
        $people = User::whereIntegerInRaw('id', array_unique(array_filter($ids)))->get();
        relate($rows, 'responsible', 'responsible_id', $people);
        relate($rows, 'decider', 'decided_by', $people);
        // Only those that belong to another line now are looked at more closely.
        $rows->filter(fn (Difference $row) => $this->at("s{$row->estimate_line_id}") === null)->load('estimateLine');
        $strays = [];
        foreach ($rows as $row) {
            if ($gap = $this->at("s{$row->estimate_line_id}")) {
                $gap->history->push($row);

                continue;
            }
            [$own, $near] = $this->heirs($row);
            $own->each(fn (Gap $gap) => $gap->history->push($row));
            if ($own->isEmpty()) {
                $strays[] = [$row, $near];
            }
        }
        $come = [];
        foreach ($strays as [$row, $near]) {
            $named = [...$this->called($row->material(), isOutside: false), ...$this->called($row->material(), isOutside: true)];
            $isOnly = $row->isOutside() && $near->isEmpty() && count($named) === 1 && ! $this->isAgreed($row->material());
            // Its volumes were deleted and written down anew, perhaps as a line of the estimate this time. A question that had an answer of its own before this one is another question.
            $called = array_filter($named, fn (Gap $gap) => ($gap->isOutside() || $isOnly) && ($gap->last() === null || $gap->last()->id > $row->id));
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

    /** Whether a line that was left out is called so. */
    private function isAgreed(string $material): bool
    {
        return $this->agreed && EstimateLine::toBase()->whereIntegerInRaw('id', $this->agreed)->get(['site_id', 'name', 'spec', 'unit'])
            ->contains(fn (object $line) => in_array($material, array_map(fn (string $name) => "{$name}\n".Text::plain($line->unit), EstimateLine::calls($line)), true));
    }

    /** @return array{Collection<int, Gap>, Collection<int, Gap>} the questions that a decision was about, and all those that have its volumes now */
    private function heirs(Difference $row): array
    {
        // The estimate still has the line that it was about. Of two pipes with one name the other one is not it.
        $near = $this->holding($row->lines)->filter(fn (Gap $gap) => $gap->isOutside() || ($row->estimateLine?->isRemoved() ?? true));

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

    /** @return Collection<string, Gap> what somebody still has to look at; first what is late */
    public function open(): Collection
    {
        return $this->open ??= $this->gaps->filter(fn (Gap $gap) => $gap->isOpen())->sortBy(fn (Gap $gap) => ! $gap->isLate());
    }

    /** @return Collection<string, Gap> */
    public function decided(): Collection
    {
        return $this->gaps->diffKeys($this->open());
    }

    /** How many positions the drawings and the estimate agree about. */
    public function settled(): int
    {
        return $this->equal->count() + count($this->agreed);
    }

    /**
     * What the open questions may cost. What becomes cheaper is not set off against it.
     *
     * @return array{BigDecimal, int} the sum, and how many questions nobody can put a price on yet
     */
    public function risk(): array
    {
        return self::costs($this->open());
    }

    /**
     * The same for what the company gives without a price of its own. Nobody asks about it any more, and the estimate does not have it.
     *
     * @return array{BigDecimal, int}
     */
    public function included(): array
    {
        return self::costs($this->decided()->filter(fn (Gap $gap) => $gap->last()->decision === 'included'));
    }

    /** @param  Collection<string, Gap>  $gaps */
    private static function costs(Collection $gaps): array
    {
        // Less than the estimate has costs nothing more, even if its price is not known.
        $costs = $gaps->map(fn (Gap $gap) => $gap->cost() ?? ($gap->more()?->isNegative() ? BigDecimal::zero() : null));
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
            ->whereIntegerNotInRaw('id', [...$spoken->values(), ...$spoken->flatMap(fn (int $id) => array_keys($this->kin[$id] ?? [])), ...$this->agreed])->orderBy('estimate_id')->orderBy('position');
    }
}
