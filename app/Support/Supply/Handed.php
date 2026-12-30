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
 * Which building general material was handed out for and used up in. It follows from the movements, and from their order as well: what a building used up before anything was handed out for it
 * was not taken from what it gets later. There are thousands of them, so they are counted in ten-thousandths, which is as exact, see Exact::whole().
 */
class Handed
{
    /** @var ?array<string, array<int, int>> what lies on the site, by owner and building. Under 0 stands what nobody has named one for */
    private ?array $lies = null;

    /** @var array<string, array<int, int>> used up, by owner and building */
    private array $used = [];

    /** @var array<int, array<int, int>> by movement: of which buildings it was that it has taken from the site */
    private array $taken = [];

    /** @var array<string, array<int, array<int, int>>> the same of a report that was taken back, by owner and building, until this building reports again */
    private array $again = [];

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
        $rows = self::movements($projectId, $stock)->leftJoin('sites', 'sites.id', '=', 'for_site_id')->where(fn (Builder $query) => $query->where('kind', 'use')->orWhere('from_place', 'site')->orWhere('to_place', 'site'))->orderBy('stock_movements.id')
            ->get(['stock_movements.id', 'estimate_line_id', 'extra_material_id', 'owner', 'kind', 'from_place', 'to_place', 'for_site_id', 'reverses_id', 'sites.code', DB::raw(Exact::whole('quantity').' as units')]);
        foreach ($found as $item) {
            $item->lies = [];
        }
        foreach ($rows as $row) {
            ($found[Supply::ref($row)] ?? null)?->follow($row);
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
            $this->used[$owner][$site] = ($this->used[$owner][$site] ?? 0) + ($row->from_place === null ? -$units : $units);
        }
        if ($row->from_place === 'site') {
            $this->taken[$row->id] = $this->take($owner, $site, $units, $row->kind === 'use' ? $this->again[$owner][$site] ?? [] : []);
        } elseif ($row->to_place === 'site') {
            // What is turned back lies where it was taken from.
            $parts = $this->taken[$row->reverses_id ?? 0] ?? null;
            foreach ($parts ?? [$site => $units] as $of => $some) {
                $this->lies[$owner][$of] = ($this->lies[$owner][$of] ?? 0) + $some;
            }
        }
        if ($row->kind === 'use') {
            $this->again[$owner][$site] = $parts ?? [];
        }
    }

    /**
     * A building uses up its own first, then what nobody has named one for, and then what lies there for the others.
     *
     * @param  array<int, int>  $first  what its report had taken before it was corrected. The new one means the same goods, and not what has been handed out since
     * @return array<int, int> how much of it was whose
     */
    private function take(string $owner, int $site, int $units, array $first): array
    {
        $others = array_diff(array_keys($this->lies[$owner] ?? []), [$site, 0]);
        usort($others, fn (int $a, int $b) => $this->codes[$b] <=> $this->codes[$a]);
        $parts = [];
        foreach ([...array_map(null, array_keys($first), $first), ...array_map(fn (int $of) => [$of, $units], [$site, 0, ...$others])] as [$of, $most]) {
            $some = min($units, $most, $this->lies[$owner][$of] ?? 0);
            if ($some > 0) {
                [$units, $this->lies[$owner][$of], $parts[$of]] = [$units - $some, $this->lies[$owner][$of] - $some, ($parts[$of] ?? 0) + $some];
            }
        }

        return $parts;
    }

    /** What lies on the site for this building. Null: what nobody has named a building for. */
    public function held(?int $site, ?string $owner = null): BigDecimal
    {
        $lies = $this->lies ?? throw new LogicException('Only what was used up has been read, see usedIn().');

        return BigDecimal::ofUnscaledValue(array_sum(array_map(fn (string $one) => $lies[$one][$site ?? 0] ?? 0, $owner === null ? array_keys(StockMovement::OWNERS) : [$owner])), 4);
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
