<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** What the open requests of a project are about. Wherever a request can be opened, it is looked up here first: nobody has to ask for the same thing twice. */
class Opened
{
    /** @var Collection<int, Change> the last one first */
    public readonly Collection $changes;

    /** @var ?Collection<int, object{change_id: int, estimate_line_id: ?int, from_line_id: ?int, extra_material_id: ?int, quantity: mixed}> see rows() */
    private ?Collection $rows = null;

    /** @var ?Collection<int, Change> see answered() */
    private ?Collection $answered = null;

    public function __construct(private readonly Project $project)
    {
        $this->changes = Change::open()->where('project_id', $project->id)->orderByDesc('number')->get()->toBase();
    }

    /** The one that was opened from one of these places. */
    public function from(string ...$sources): ?Change
    {
        return $this->changes->first(fn (Change $change) => in_array($change->source, $sources, true));
    }

    /**
     * How much more of these lines they ask for, with what is to go on with them at another price. One that asks for less takes nothing off here: it cannot come into force as long as more is done.
     *
     * @return array{BigDecimal, ?Change} and the last of them
     */
    public function more(int ...$lineIds): array
    {
        $sums = $this->rows()->filter(fn (object $row) => in_array($row->estimate_line_id, $lineIds) || in_array($row->from_line_id, $lineIds))->groupBy('change_id')
            ->map(fn (Collection $rows) => $rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus(decimal($row->quantity)), BigDecimal::zero()))->filter(fn (BigDecimal $sum) => $sum->isPositive());

        return [$sums->reduce(fn (BigDecimal $all, BigDecimal $sum) => $all->plus($sum), BigDecimal::zero()), $this->changes->first(fn (Change $change) => $sums->has($change->id))];
    }

    /** The one about a material that the estimate does not have, or that makes a line of it. */
    public function ofMaterial(ExtraMaterial ...$extras): ?Change
    {
        $ids = array_map(fn (ExtraMaterial $extra) => $extra->id, $extras);
        $making = $this->rows()->whereIn('extra_material_id', $ids)->pluck('change_id');

        return $this->changes->first(fn (Change $change) => $making->contains($change->id) || in_array($change->source, array_map(fn (int $id) => "extra:{$id}", $ids), true));
    }

    /**
     * The one about a difference with the drawings. It may have had another name when it was asked about: a sheet more, or somebody has found the line of the estimate that it is.
     * One that is in force has answered it as well, until somebody decides about the difference anew: what was found on the site is still not called like the line that was made of it.
     *
     * @param  iterable<ExtraMaterial>  $materials  what was ordered because of it, see DrawingCheck::materials()
     */
    public function ofGap(Gap $gap, iterable $materials): ?Change
    {
        $names = ["gap:{$gap->ref}", ...array_map(fn (int $root) => "gap:c{$root}", $gap->roots())];

        return $this->from(...$names) ?? $this->ofMaterial(...$materials) ?? $this->growing($gap)
            ?? $this->answered()->first(fn (Change $change) => in_array($change->source, $names, true) && ! $gap->last()?->decided_at->isAfter($change->decided_at));
    }

    /** Opened from somewhere else, and gives the line all that the drawings have more. For them a line and what goes on with it at another price are one. */
    private function growing(Gap $gap): ?Change
    {
        if ($gap->kind !== 'quantity' || ! $gap->more()->isPositive() || $this->changes->isEmpty()) {
            return null;
        }
        [$kin, $mains] = DrawingCheck::kin($this->project);
        $main = $mains[$gap->line->id] ?? $gap->line->id;
        [$more, $last] = $this->more($main, ...array_keys($kin[$main] ?? []));

        return $more->isGreaterThanOrEqualTo($gap->more()) ? $last : null;
    }

    /** @return Collection<int, Change> in force and opened because of the drawings or a visit, the last one first */
    private function answered(): Collection
    {
        return $this->answered ??= Change::where('project_id', $this->project->id)->where('status', 'approved')->where('source', 'like', 'gap:%')->orderByDesc('number')->get()->toBase();
    }

    /** A new price says for how much it holds, and that is no difference of the volume. */
    private function rows(): Collection
    {
        return $this->rows ??= $this->changes->isEmpty() ? collect()
            : ChangeLine::toBase()->whereIntegerInRaw('change_id', $this->changes->pluck('id')->all())->where('what', '!=', 'price')->get(['change_id', 'estimate_line_id', 'from_line_id', 'extra_material_id', 'quantity']);
    }
}
