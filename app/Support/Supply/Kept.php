<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\StockMovement;
use App\Support\Exact;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * What of one position lies in the store for somebody, and what is free. General material is put aside for a building by hand. What the buyer takes from the store for a line of a request,
 * and what is bought for it, is kept for that line, whatever material it is. None of this is stored: it is the sum of stock_reserves, and never more than there is in the store.
 */
class Kept
{
    /** @var array<string, array<int, BigDecimal>> put aside by hand, by owner and building */
    private array $aside = [];

    /** @var array<string, array<int, BigDecimal>> kept for requests, by owner and line */
    private array $claims = [];

    /** @var array<int, ?int> the building that a line asks for, null while nobody knows it */
    private array $sites = [];

    public function __construct(public readonly ItemStock $stock) {}

    /**
     * @param  int|array<int>  $projectIds
     * @param  array<string, ItemStock>  $stock  by position, see Supply::amounts()
     * @param  bool  $isWhole  whether that is all that these projects have
     * @return array<string, self> by position
     */
    public static function of(int|array $projectIds, array $stock, bool $isWhole = false): array
    {
        $kept = array_map(fn (ItemStock $item) => new self($item), $stock);
        // Nothing is kept of what is not there.
        $refs = array_map(strval(...), array_keys(array_filter($stock, fn (ItemStock $item) => $item->at('stock')->isPositive())));
        if ($refs === []) {
            return $kept;
        }
        $line = 'case when is_claim then request_line_id end';
        $rows = Supply::only(DB::table('stock_reserves')->whereIn(aside('stock_reserves.project_id', ! $isWhole), (array) $projectIds), 'stock_reserves', $isWhole ? null : $refs)
            ->groupByRaw("estimate_line_id, extra_material_id, owner, for_site_id, {$line}")->havingRaw('abs(sum(quantity)) > 0.00001')
            ->get(['estimate_line_id', 'extra_material_id', 'owner', 'for_site_id', DB::raw("{$line} as line"), Exact::sum('quantity', 'quantity')]);
        foreach ($rows as $row) {
            $kept[Supply::ref($row)]->add($row->owner, $row->for_site_id, $row->line, decimal($row->quantity));
        }

        return $kept;
    }

    public static function ofItem(EstimateLine|ExtraMaterial $item, int $projectId): self
    {
        return self::of($projectId, Supply::amounts($projectId, [$item->ref()]))[$item->ref()] ?? new self(new ItemStock);
    }

    /**
     * What is still kept in the store for these lines of requests, whichever projects they are of.
     *
     * @param  array<int>  $lineIds
     * @return array<int, BigDecimal> by line, only where there is something
     */
    public static function ofLines(array $lineIds): array
    {
        $rows = DB::table('stock_reserves')->whereIntegerInRaw('request_line_id', $lineIds)->where('is_claim', true)->groupBy('request_line_id')->get(['request_line_id', Exact::sum('quantity', 'quantity')]);

        return $rows->mapWithKeys(fn (object $row) => [$row->request_line_id => decimal($row->quantity)])->filter(fn (BigDecimal $quantity) => $quantity->isPositive())->all();
    }

    /** One more row, read or just written. */
    public function add(string $owner, ?int $site, ?int $line, BigDecimal $quantity): void
    {
        if ($line === null) {
            $this->aside[$owner][$site] = $quantity->plus($this->aside[$owner][$site] ?? 0);
        } else {
            $this->claims[$owner][$line] = $quantity->plus($this->claims[$owner][$line] ?? 0);
            $this->sites[$line] = $site;
        }
    }

    /** @return list<string> */
    private static function owners(?string $owner): array
    {
        return $owner === null ? array_keys(StockMovement::OWNERS) : [$owner];
    }

    /** @param array<BigDecimal> $some */
    private static function sum(array $some): BigDecimal
    {
        return array_reduce($some, fn (BigDecimal $sum, BigDecimal $one) => $sum->plus($one), BigDecimal::zero());
    }

    /** What people have put aside for this building. */
    public function aside(int $site, ?string $owner = null): BigDecimal
    {
        return self::sum(array_map(fn (string $one) => $this->aside[$one][$site] ?? BigDecimal::zero(), self::owners($owner)));
    }

    /**
     * @param  int|string|null  $site  whose requests, null for those that do not know their building, "any" for all
     * @return array<int, BigDecimal> by line of a request, the oldest first
     */
    public function claims(int|string|null $site = 'any', ?string $owner = null): array
    {
        $found = [];
        foreach (self::owners($owner) as $one) {
            foreach ($this->claims[$one] ?? [] as $line => $quantity) {
                if ($quantity->isPositive() && ($site === 'any' || $this->sites[$line] === $site)) {
                    $found[$line] = $quantity->plus($found[$line] ?? 0);
                }
            }
        }
        ksort($found);

        return $found;
    }

    /** The building that this line asks for. */
    public function siteOf(int $line): ?int
    {
        return $this->sites[$line] ?? null;
    }

    public function claimed(int|string|null $site = 'any', ?string $owner = null): BigDecimal
    {
        return self::sum($this->claims($site, $owner));
    }

    /** All that is kept for this building, or for the requests without one. */
    public function forSite(?int $site, ?string $owner = null): BigDecimal
    {
        return $this->claimed($site, $owner)->plus($site === null ? 0 : $this->aside($site, $owner));
    }

    public function total(?string $owner = null): BigDecimal
    {
        return $this->claimed('any', $owner)->plus(self::sum(array_merge(...array_map(fn (string $one) => array_values($this->aside[$one] ?? []), self::owners($owner)))));
    }

    public function free(?string $owner = null): BigDecimal
    {
        return self::sum(array_map(fn (string $one) => BigDecimal::max($this->stock->at('stock', $one)->minus($this->total($one)), 0), self::owners($owner)));
    }

    /**
     * How much lies in the store, with the same names wherever people read it: one figure, or three if something of it is kept for somebody.
     *
     * @param  bool  $isShared  whether several buildings need it, see Project::shares()
     * @return array<string, BigDecimal>
     */
    public function figures(bool $isShared, ?string $owner = null): array
    {
        $all = ['Anbarda' => $this->stock->at('stock', $owner)];

        return ($kept = $this->total($owner))->isPositive() ? $all + [$isShared ? 'Binalara ayrılıb' : 'Sifarişlər üçün ayrılıb' => $kept, 'Sərbəst' => $this->free($owner)] : $all;
    }

    /**
     * "anbarda 100 kisə, binalara ayrılıb 80 kisə, sərbəst 20 kisə"
     *
     * @param  ?Project  $project  if it is to be told as well how much each of its buildings has: "binalara ayrılıb 80 kisə (Bina 01 üçün 80)"
     */
    public function inWords(bool $isShared, string $unit = '', ?Project $project = null): string
    {
        $figures = array_map(fn (BigDecimal $quantity) => rtrim(qty($quantity)." {$unit}"), $this->figures($isShared));
        if ($project && $isShared && count($figures) > 1) {
            $figures['Binalara ayrılıb'] .= ' ('.implode(', ', $this->parts($project)).')';
        }

        return implode(', ', array_map(fn (string $name, string $quantity) => Text::lower($name)." {$quantity}", array_keys($figures), $figures));
    }

    /** @return list<string> "Bina 01 üçün 80" */
    public function parts(Project $project, ?string $owner = null): array
    {
        $parts = [];
        foreach ([...$project->loadMissing('sites')->sites, null] as $site) {
            if (($some = $this->forSite($site?->id, $owner))->isPositive()) {
                $parts[] = ($site?->purpose() ?? 'binası bilinməyən sifarişlər üçün').' '.qty($some);
            }
        }

        return $parts;
    }

    /** "Sərbəst: 20. Ayrılıb: Bina 01 üçün 80." What only one building needs is kept for its requests: "Sərbəst: 20. Sifarişlər üçün ayrılıb: 80." */
    public function told(Project $project, ?string $owner = null, bool $isShared = true): string
    {
        $kept = match (true) {
            ! $this->total($owner)->isPositive() => '',
            $isShared => ' Ayrılıb: '.implode(', ', $this->parts($project, $owner)).'.',
            default => ' Sifarişlər üçün ayrılıb: '.qty($this->total($owner)).'.',
        };

        return 'Sərbəst: '.qty($this->free($owner)).".{$kept}";
    }

    /** What the buyer may take from the store for a request of this building. */
    public function forRequest(?int $site): BigDecimal
    {
        return $this->free()->plus($site === null ? 0 : $this->aside($site));
    }

    /**
     * One of the places that goods in the store are taken from, see Reserves.
     *
     * @param  mixed  $of  the building, or for what has arrived with a receipt how much of it was meant for which line
     * @return array<int, BigDecimal> what there is, for requests by their lines
     */
    public function in(string $place, mixed $of, string $owner): array
    {
        return match ($place) {
            'free' => [$this->free($owner)],
            'aside' => [$this->aside($of, $owner)],
            'claims' => $this->claims($of, $owner),
            // The newest gives way first.
            'cut' => array_reverse($this->claims($of, $owner), true),
            'arrived' => $this->arrived($of, $owner),
            // The same goods have come later as well, and of these there may be enough.
            'instead' => $this->arrived($of, $owner, isInstead: true),
        };
    }

    /** @param array<int, array{BigDecimal, BigDecimal}> $meant see Reserves::arrived() */
    private function arrived(array $meant, string $owner, bool $isInstead = false): array
    {
        $claims = array_intersect_key($this->claims('any', $owner), $meant);
        foreach ($claims as $line => $quantity) {
            [$most, $later] = $meant[$line];
            $still = BigDecimal::min($most, BigDecimal::max($quantity->minus($later), 0));
            $claims[$line] = $isInstead ? BigDecimal::min($quantity, $most)->minus($still) : $still;
        }

        return $claims;
    }
}
