<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\DailyReport;
use App\Models\Difference;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ReportWork;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Report\Progress;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * What is done or bought and stands in no contract, so that nobody has agreed to pay for it. It is written down nowhere: it is counted from the approved reports, the stock and the open requests,
 * and as soon as a request about it is in force, it is not there any more.
 *
 * Every row says: "source" from where a request about it is opened, see Source; "change" the open request that is about it already; "title", "hint" and "about" what it is; "quantity" and "unit";
 * "sale" and "cost" what it is worth, null if that is not known. "cost" is only for those with User::seesCosts().
 */
class Unagreed
{
    /** @var Collection<int, object> first the works in the order of the estimate, then the materials, then the requests */
    public readonly Collection $rows;

    private readonly Opened $opened;

    public function __construct(public readonly Project $project)
    {
        $this->opened = new Opened($project);
        $rows = [...array_values(self::works($project, null, $this->opened)), ...$this->materials()];
        $this->rows = collect([...$rows, ...$this->requests(array_filter(array_column($rows, 'change')))]);
    }

    /**
     * Lines of the estimate of which more is done than it has.
     *
     * @param  ?array<int>  $lineIds  null for the whole project
     * @return array<int, object> by line, and in the order of the estimate. Besides what every row says: "asked", so much of it the open requests ask for. More may have been done since they were written
     */
    public static function works(Project $project, ?array $lineIds = null, ?Opened $opened = null): array
    {
        if (! $over = $lineIds === [] ? [] : Progress::over($project->id, $lineIds)) {
            return [];
        }
        $opened ??= new Opened($project);
        $rows = [];
        foreach (EstimateLine::ofProject($project, array_keys($over)) as $id => $line) {
            // Whoever has asked for a part of it has to ask for all: as long as more is done than the line will have, no request about it comes into force.
            [$asked, $last] = $opened->more($id);
            $rows[$id] = (object) [
                'source' => "line:{$id}", 'line' => $line, 'title' => "{$line->code()} {$line->name}", 'hint' => $line->hint(),
                'about' => ($line->isRemoved() ? '' : 'smetada '.qty($line->plan())." {$line->unit}, ").'görülüb '.qty($line->plan()->plus($over[$id]))." {$line->unit}",
                'quantity' => $over[$id], 'unit' => $line->unit, 'sale' => $line->saleOf($over[$id]), 'cost' => $line->costOf($over[$id]),
                'change' => $opened->from("line:{$id}") ?? $last, 'asked' => $asked,
            ];
        }

        return $rows;
    }

    /**
     * Material outside the estimate that the company has bought. A detail of a material that is in the estimate has its price there, and so has what somebody has decided to be included in it. What the customer provides costs nothing.
     *
     * @return list<object>
     */
    private function materials(): array
    {
        $extras = ExtraMaterial::with('site')->where('project_id', $this->project->id)->whereNull('line_id')->whereNull('parent_line_id')->orderBy('id')->get()->toBase()->keyBy(fn (ExtraMaterial $extra) => $extra->ref());
        $bought = $extras->isEmpty() ? [] : array_filter(Supply::bought($this->project->id, $extras->keys()->all()), fn (BigDecimal $quantity) => $quantity->isPositive());
        $extras = $extras->intersectByKeys($bought);
        $check = self::drawn($this->project, $extras->values());
        $purposes = $check?->wanting($extras->values()) ?? [];
        $stock = $extras->isEmpty() ? [] : Supply::stock($this->project->id, $extras->keys()->all());
        $rows = [];
        foreach ($extras as $ref => $extra) {
            $gap = Arr::first($gaps = $purposes[$ref]['gaps'] ?? [], fn (Gap $gap) => ! self::isAgreed($gap));
            $change = $gap ? $this->opened->ofGap($gap, $check->materials($gap)) : $this->opened->ofMaterial($extra);
            if ($gaps && ! $gap || $change?->status === 'approved') {
                continue;
            }
            $used = $stock[$ref]->used('company');
            $rows[] = (object) [
                // Where the drawings ask for it, somebody decides first who pays for it. Only then there is something to ask the customer.
                'source' => match (true) {
                    $gap === null => "extra:{$extra->id}", $gap->state() === 'extra' => "gap:{$gap->ref}", default => null
                },
                'gap' => $gap, 'extra' => $extra, 'title' => "{$extra->code()} {$extra->name}", 'hint' => $extra->hint(),
                'about' => 'alınıb '.qty($bought[$ref])." {$extra->unit}".($used->isPositive() ? ', işlədilib '.qty($used)." {$extra->unit}" : ''),
                'quantity' => $bought[$ref], 'unit' => $extra->unit, 'sale' => null, 'cost' => self::paid($stock[$ref], $bought[$ref]), 'isPartial' => $stock[$ref]->hasUnpriced(), 'change' => $change,
            ];
        }

        return $rows;
    }

    /**
     * What the drawings say about materials outside the estimate, null if nothing. How much is needed they say only once somebody has decided, see DrawingCheck::needed(). Here a question that is still open counts too: it comes first.
     *
     * @param  Collection<int, ExtraMaterial>  $extras
     */
    public static function drawn(Project $project, Collection $extras): ?DrawingCheck
    {
        return $extras->isEmpty() ? null : DrawingCheck::of($project) ?? DrawingCheck::needed($project, $extras);
    }

    /** The estimate has it now, or somebody has decided that the customer pays nothing for it. If the numbers have changed since, that is asked on the page of the difference. */
    public static function isAgreed(Gap $gap): bool
    {
        return match ($gap->kind) {
            'part' => true,
            'none' => $gap->line !== null,
            default => $gap->kind === 'quantity' && ! $gap->more()->isPositive() || in_array($gap->last()?->decision, ['included', Difference::CUSTOMER], true),
        };
    }

    /** As it stands on the documents. Of what has come from another building, or was given to one, only the average is known. */
    private static function paid(ItemStock $stock, BigDecimal $quantity): ?BigDecimal
    {
        [$priced, , $unpriced] = $stock->own();

        return $priced->plus($unpriced)->isEqualTo($quantity) ? $stock->boughtValue() : $stock->worth($quantity);
    }

    /**
     * Open requests that say themselves that the work is done, and are about nothing that stands above.
     *
     * @param  array<Change>  $shown
     * @return list<object>
     */
    private function requests(array $shown): array
    {
        $ids = array_map(fn (Change $change) => $change->id, $shown);

        return $this->opened->changes->filter(fn (Change $change) => $change->done_quantity !== null && ! in_array($change->id, $ids, true))->map(fn (Change $change) => (object) [
            'source' => null, 'title' => $change->what, 'hint' => '', 'about' => '', 'quantity' => BigDecimal::of($change->done_quantity), 'unit' => $change->done_unit, 'sale' => null, 'cost' => null, 'change' => $change,
        ])->values()->all();
    }

    /** What is done beyond the estimate, by sale prices. It is Progress::$beyond, to the last qəpik. */
    public function sale(): BigDecimal
    {
        return $this->rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->sale ?? 0), BigDecimal::zero()->toScale(2));
    }

    /** So many works have no sale price: they are not in that sum. Of what an open request alone says to be done nobody knows it. Material has none, it stands in no estimate. */
    public function unpriced(): int
    {
        return $this->rows->filter(fn (object $row) => ! isset($row->extra) && $row->sale === null)->count();
    }

    /** @return ?string "2 mövqe, 125,00 AZN", as far as this person may read it, where the page has counted the progress anyway. Null if nothing is done beyond the estimate */
    public static function inWords(Progress $progress, User $user): ?string
    {
        return $progress->exceeded === 0 ? null : implode(', ', array_filter([
            "{$progress->exceeded} mövqe",
            $user->seesSale() && $progress->exceeded > $progress->unpriced ? azn($progress->beyond).' AZN' : null,
            $user->seesSale() && $progress->unpriced ? "{$progress->unpriced} mövqenin qiyməti məlum deyil" : null,
        ]));
    }

    /**
     * These rows with what takes longer to find out: "since" which day it is so, the "report" that went over the volume, and "next" the line where the rest of the work belongs, see following().
     *
     * @param  ?iterable<object>  $rows  only those that a page shows, null: all of them
     * @return Collection<int, object>
     */
    public function explained(?iterable $rows = null): Collection
    {
        $rows = collect($rows ?? $this->rows);
        $lines = $rows->pluck('line.id')->filter()->values()->all();
        [$reports, $next] = $lines ? [Progress::reports($this->project->id, $lines), self::following($this->project, $lines)] : [[], []];
        $extras = $rows->pluck('extra.id')->filter()->values()->all();
        // What was received by mistake and taken back is no purchase.
        $came = $extras ? StockMovement::whereIntegerInRaw('extra_material_id', $extras)->where('owner', 'company')->whereIn('kind', ['receipt', 'transfer'])->whereNotNull('to_place')->whereNull('reverses_id')->whereDoesntHave('reversal')
            ->toBase()->groupBy('extra_material_id')->selectRaw('extra_material_id, min(happened_on) as day')->pluck('day', 'extra_material_id')->all() : [];
        foreach ($rows as $row) {
            [$row->since, $row->report, $row->next] = match (true) {
                isset($row->line) => [...self::since($row->line, $reports[$row->line->id] ?? []), $next[$row->line->id] ?? null],
                isset($row->extra) => [substr($came[$row->extra->id] ?? '', 0, 10) ?: null, null, null],
                default => [$row->change->created_at->format('Y-m-d'), null, null],
            };
        }

        return $rows;
    }

    /**
     * @param  list<object{id: int, day: string, volume: BigDecimal}>  $reports  see Progress::reports()
     * @return array{?string, ?int} the first day when more was done than the estimate has now, and the report of it
     */
    private static function since(EstimateLine $line, array $reports): array
    {
        $done = BigDecimal::zero();
        foreach ($reports as $report) {
            $done = $done->plus($report->volume);
            if ($done->isGreaterThan($line->plan())) {
                return [$report->day, $report->id];
            }
        }

        return [null, null];
    }

    /**
     * What is left of a line may go on at another price, and then it is a line of its own. As long as that one has something left, more work belongs there and not into a new request.
     *
     * @param  array<int>  $lineIds
     * @param  ?DailyReport  $report  one that is not approved yet: what it has counts as done, and what it corrects does not
     * @return array<int, EstimateLine> by line, only of those that have such a one
     */
    public static function following(Project $project, array $lineIds, ?DailyReport $report = null): array
    {
        [$kin, $mains] = $lineIds ? DrawingCheck::kin($project) : [[], []];
        $families = [];
        foreach ($lineIds as $id) {
            $main = $mains[$id] ?? $id;
            if (isset($kin[$main])) {
                // In the order in which they have come from each other.
                $families[$id] = collect([$main, ...array_keys($kin[$main])])->sort()->values();
            }
        }
        if (! $families) {
            return [];
        }
        $lines = EstimateLine::ofProject($project, collect($families)->flatten());
        $done = [Progress::volumes($project->id, array_keys($lines), except: $report?->corrects_id), Progress::waiting($project->id, array_keys($lines), except: $report?->id), $report?->works->mapWithKeys(fn (ReportWork $work) => [$work->estimate_line_id => $work->whole()]) ?? []];
        $hasMore = fn (int $id) => $lines[$id]->plan()->isGreaterThan(array_reduce($done, fn (BigDecimal $sum, $volumes) => $sum->plus($volumes[$id] ?? 0), BigDecimal::zero()));
        $next = array_map(fn (Collection $family, int $id) => $family->first(fn (int $one) => $one > $id && $hasMore($one)) ?? $family->first(fn (int $one) => $one !== $id && $hasMore($one)), $families, array_keys($families));

        return array_map(fn (int $id) => $lines[$id], array_filter(array_combine(array_keys($families), $next)));
    }
}
