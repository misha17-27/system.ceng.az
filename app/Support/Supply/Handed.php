<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\StockMovement;
use App\Support\Exact;
use App\Support\Money\Billing;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Which building general material was handed out for and used up in. */
class Handed
{
    /** @var array<string, array<int, BigDecimal>> handed out and neither returned nor used, by owner and building */
    private array $held = [];

    /** @var array<string, array<int, BigDecimal>> used up, by owner and building */
    private array $used = [];

    private function __construct(private readonly ItemStock $stock) {}

    /**
     * @param  array<string, ItemStock>  $stock  by position, see Supply::amounts()
     * @param  bool  $isWhole  read all the general material of the project at once, whatever of it is asked for
     * @return array<string, self> by position
     */
    public static function of(int $projectId, array $stock, bool $isWhole = false): array
    {
        $found = array_map(fn (ItemStock $item) => new self($item), $stock);
        if ($stock === []) {
            return [];
        }
        $held = "case when to_place = 'site' then quantity when from_place = 'site' then -quantity else 0 end";
        // A reverse movement goes the other way round, so it takes its own quantity back.
        $used = "case when kind <> 'use' then 0 when from_place is null then -quantity else quantity end";
        $rows = Supply::only(DB::table('stock_movements')->join('sites', 'sites.id', '=', 'for_site_id')->where(aside('stock_movements.project_id', ! $isWhole), $projectId), 'stock_movements', $isWhole ? null : array_map(strval(...), array_keys($stock)))
            ->groupBy('estimate_line_id', 'extra_material_id', 'owner', 'for_site_id', 'sites.code')->orderBy('sites.code')
            ->get(['estimate_line_id', 'extra_material_id', 'owner', 'for_site_id', Exact::sum($held, 'held'), Exact::sum($used, 'used')]);
        foreach ($rows as $row) {
            ($found[Supply::ref($row)] ?? null)?->count($row);
        }

        return $found;
    }

    public static function ofItem(EstimateLine|ExtraMaterial $item, int $projectId): self
    {
        $stock = Supply::amounts($projectId, [$item->ref()]);

        return self::of($projectId, $stock)[$item->ref()] ?? new self(new ItemStock);
    }

    private function count(object $row): void
    {
        $this->used[$row->owner][$row->for_site_id] = decimal($row->used);
        // What was handed out for one building may have been used up in another. So nobody holds less than nothing, and all together not more than there is.
        $left = $this->stock->at('site', $row->owner)->minus(self::sum($this->held[$row->owner] ?? []));
        $this->held[$row->owner][$row->for_site_id] = BigDecimal::max(BigDecimal::min(decimal($row->held), $left), 0);
    }

    /** @param array<BigDecimal> $some */
    private static function sum(array $some): BigDecimal
    {
        return array_reduce($some, fn (BigDecimal $sum, BigDecimal $one) => $sum->plus($one), BigDecimal::zero());
    }

    /** What lies on the site for this building. Null: what nobody has named a building for. */
    public function held(?int $site, ?string $owner = null): BigDecimal
    {
        $owners = $owner === null ? array_keys(StockMovement::OWNERS) : [$owner];

        return self::sum(array_map(fn (string $one) => $site === null ? $this->stock->at('site', $one)->minus(self::sum($this->held[$one] ?? [])) : $this->held[$one][$site] ?? BigDecimal::zero(), $owners));
    }

    /** @return array<int, BigDecimal> what every building has used up, the general works too */
    public function used(?string $owner = null): array
    {
        $sums = [];
        foreach ($owner === null ? $this->used : [$this->used[$owner] ?? []] as $sites) {
            foreach ($sites as $site => $quantity) {
                $sums[$site] = $quantity->plus($sums[$site] ?? 0);
            }
        }

        return array_filter($sums, fn (BigDecimal $quantity) => $quantity->isPositive());
    }

    /** What was used up although nobody has said in which building. */
    public function unnamed(?string $owner = null): BigDecimal
    {
        return BigDecimal::max($this->stock->used($owner)->minus(self::sum($this->used($owner))), 0);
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
