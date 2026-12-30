<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\StockMovement;
use App\Support\Exact;
use App\Support\Money\Billing;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which building general material was handed out for and used up in. It follows from the movements by the day on which they happened: a storekeeper may write a handout after the report about it was
 * approved, and what was turned back has never been. There are thousands of them, so they are counted in ten-thousandths, which is as exact, see Exact::whole().
 */
class Handed
{
    /**
     * @var ?array<string, array<int, int>> by owner and building: what was handed out for it and has not left the site since. Less than nothing: it has used up so much more than that, out of what lay there for the others.
     *                                      Under 0 stands what nobody has named a building for
     */
    private ?array $parts = null;

    /** @var array<string, array<int, int>> what lies there for whom, see lying() */
    private array $lying = [];

    /** @var array<string, array<int, int>> used up, by owner and building */
    private array $used = [];

    /** @var array<string, int> by owner: the last movement that has taken something from the site */
    private array $last = [];

    /** @var array<int, string> the codes of the buildings */
    private array $codes = [];

    private function __construct(private readonly ItemStock $stock) {}

    /**
     * @param  array<string, ItemStock>  $stock  by position, see Supply::amounts()
     * @return array<string, self> by position
     */
    public static function of(int $projectId, array $stock): array
    {
        $found = array_map(fn (ItemStock $item) => new self($item), $stock);
        if ($stock === []) {
            return [];
        }
        $rows = self::movements($projectId, $stock)->leftJoin('sites', 'sites.id', '=', 'for_site_id')->where(fn (Builder $query) => $query->where('kind', 'use')->orWhere('from_place', 'site')->orWhere('to_place', 'site'))
            ->orderBy('happened_on')->orderBy('stock_movements.id')
            ->get(['stock_movements.id', 'estimate_line_id', 'extra_material_id', 'owner', 'kind', 'from_place', 'to_place', 'for_site_id', 'reverses_id', 'sites.code', DB::raw(Exact::whole('quantity').' as units')]);
        foreach ($found as $item) {
            $item->parts = [];
        }
        $turnedBack = $rows->pluck('reverses_id')->filter()->flip();
        foreach ($rows as $row) {
            if ($row->reverses_id === null && ! isset($turnedBack[$row->id])) {
                ($found[Supply::ref($row)] ?? null)?->follow($row);
            }
        }

        return $found;
    }

    /**
     * Only what was used up, and that is all that the costs of a whole project need. The database adds it up itself.
     *
     * @param  array<string, ItemStock>  $stock  all the general material of the project
     * @return array<string, self> by position
     */
    public static function usedIn(int $projectId, array $stock): array
    {
        $found = array_map(fn (ItemStock $item) => new self($item), $stock);
        // A reverse movement goes the other way round, so it takes its own quantity back.
        $sum = 'sum('.Exact::whole('case when from_place is null then -quantity else quantity end').') as units';
        foreach ($stock ? self::movements($projectId, null)->where('kind', 'use')->whereNotNull('for_site_id')->groupBy('estimate_line_id', 'extra_material_id', 'owner', 'for_site_id')->get(['estimate_line_id', 'extra_material_id', 'owner', 'for_site_id', DB::raw($sum)]) : [] as $row) {
            if ($item = $found[Supply::ref($row)] ?? null) {
                $item->used[$row->owner][$row->for_site_id] = (int) $row->units;
            }
        }

        return $found;
    }

    /** @param ?array<string, ItemStock> $stock null for the whole project */
    private static function movements(int $projectId, ?array $stock): Builder
    {
        return Supply::only(DB::table('stock_movements')->where(aside('stock_movements.project_id', $stock !== null), $projectId), 'stock_movements', $stock === null ? null : array_map(strval(...), array_keys($stock)));
    }

    public static function ofItem(EstimateLine|ExtraMaterial $item, int $projectId): self
    {
        return self::of($projectId, Supply::amounts($projectId, [$item->ref()]) + [$item->ref() => new ItemStock])[$item->ref()];
    }

    /** One movement after the other. */
    private function follow(object $row): void
    {
        [$owner, $site, $units] = [$row->owner, (int) $row->for_site_id, (int) $row->units];
        $this->codes[$site] = (string) $row->code;
        if ($row->kind === 'use' && $site !== 0) {
            $this->used[$owner][$site] = $units + ($this->used[$owner][$site] ?? 0);
        }
        if ($row->to_place === 'site') {
            // If nobody has said whom it was for, it was for whoever had used it up already: the paper was written later than the report.
            foreach ($site === 0 ? array_filter($this->parts[$owner] ?? [], fn (int $has) => $has < 0) : [] as $other => $owed) {
                $some = min($units, -$owed);
                $units -= $some;
                $this->add($owner, $other, $some);
            }
            $this->add($owner, $site, $units);
        } elseif ($row->from_place === 'site') {
            // A building that has nothing of its own left uses what nobody has named one for, and that is no debt.
            $nobodys = $row->kind === 'use' && $site !== 0 ? max(min($units - max($this->parts[$owner][$site] ?? 0, 0), $this->parts[$owner][0] ?? 0), 0) : 0;
            $this->add($owner, 0, -$nobodys);
            $this->add($owner, $site, $nobodys - $units);
            $this->last[$owner] = max($this->last[$owner] ?? 0, $row->id);
        }
    }

    private function add(string $owner, int $site, int $units): void
    {
        $this->parts[$owner][$site] = $units + ($this->parts[$owner][$site] ?? 0);
    }

    /** What lies on the site for this building. Null: what nobody has named a building for. */
    public function held(?int $site, ?string $owner = null): BigDecimal
    {
        return BigDecimal::ofUnscaledValue(array_sum(array_map(fn (string $one) => $this->lying($one)[$site ?? 0] ?? 0, $owner === null ? array_keys(StockMovement::OWNERS) : [$owner])), 4);
    }

    /**
     * Whoever has used up more than was handed out for him has taken it from the others. It comes off what belongs to nobody first, and then off the last building.
     *
     * @return array<int, int> by building. All of it together is what lies there
     */
    private function lying(string $owner): array
    {
        if (! isset($this->lying[$owner])) {
            $parts = $this->parts[$owner] ?? ($this->parts === null ? throw new LogicException('Only what was used up has been read, see usedIn().') : []);
            [$lies, $owed] = [array_map(fn (int $units) => max($units, 0), $parts), -array_sum(array_filter($parts, fn (int $units) => $units < 0))];
            $sites = array_diff(array_keys($lies), [0]);
            usort($sites, fn (int $a, int $b) => $this->codes[$b] <=> $this->codes[$a]);
            foreach ([0, ...$sites] as $site) {
                $some = min($owed, $lies[$site] ?? 0);
                [$owed, $lies[$site]] = [$owed - $some, ($lies[$site] ?? 0) - $some];
            }
            $this->lying[$owner] = $lies;
        }

        return $this->lying[$owner];
    }

    /**
     * How much there is on the site to take a handout back from. As long as nothing has left the site since, all of it, whatever was written before.
     * Later it is what its building has, and what nobody has named a building for: these may be the very same goods.
     */
    public function left(StockMovement $handout): BigDecimal
    {
        if ($handout->id > ($this->last[$handout->owner] ?? 0)) {
            return $this->stock->at('site', $handout->owner);
        }

        return $this->held(null, $handout->owner)->plus($handout->for_site_id ? $this->held($handout->for_site_id, $handout->owner) : 0);
    }

    /** @return array<int, BigDecimal> what every building has used up, the general works too */
    public function used(?string $owner = null): array
    {
        $sums = [];
        foreach ($owner === null ? $this->used : [$this->used[$owner] ?? []] as $sites) {
            foreach ($sites as $site => $units) {
                $sums[$site] = $units + ($sums[$site] ?? 0);
            }
        }
        ksort($sums);

        return array_map(fn (int $units) => BigDecimal::ofUnscaledValue($units, 4), array_filter($sums, fn (int $units) => $units > 0));
    }

    /** What was used up although nobody has said in which building. */
    public function unnamed(?string $owner = null): BigDecimal
    {
        return BigDecimal::max($this->stock->used($owner)->minus(BigDecimal::sum(0, ...array_values($this->used($owner)))), 0);
    }

    /**
     * What the company's material has cost the buildings that used it up. All together it is ItemStock::usedValue(), to the last qəpik.
     *
     * @return array<int, ?BigDecimal> by building, 0 for unnamed(). Null: not one price is known, and that is not zero
     */
    public function costs(): array
    {
        $used = array_filter($this->used('company') + [$this->unnamed('company')], fn (BigDecimal $quantity) => $quantity->isPositive());
        $value = $this->stock->usedValue();

        return $value === null || $used === [] ? array_map(fn () => null, $used) : Billing::split($value, $used);
    }
}
