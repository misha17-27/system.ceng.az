<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Sums for a set of lines. Cost and profit cover only the lines whose cost is known. */
class Totals
{
    public int $count = 0;

    public int $incomplete = 0;

    public BigDecimal $sale;

    public BigDecimal $cost;

    public BigDecimal $profit;

    /** @param iterable<EstimateLine> $lines */
    public function __construct(iterable $lines = [])
    {
        $this->sale = $this->cost = $this->profit = BigDecimal::zero();
        foreach ($lines as $line) {
            $this->add($line);
        }
    }

    private function add(EstimateLine $line): void
    {
        [$sale, $cost] = [$line->saleTotal(), $line->costTotal()];
        $this->count++;
        $this->sale = $this->sale->plus($sale);
        if ($cost === null) {
            $this->incomplete++;
        } else {
            $this->cost = $this->cost->plus($cost);
            $this->profit = $this->profit->plus($sale->minus($cost));
        }
    }

    /**
     * Whole projects, one part for every site in every estimate.
     *
     * @param  array<int>  $projectIds
     * @return Collection<int, object{project_id: int, estimate_id: int, site_id: int, total: self}>
     */
    public static function parts(array $projectIds): Collection
    {
        $parts = [];
        // One object takes the rows in turn: thousands of models take several times longer and a lot of memory.
        $line = new EstimateLine;
        $rows = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->whereIn('project_id', $projectIds)
            ->select(['project_id', 'estimate_id', 'site_id', 'kind', 'quantity', 'sale_price', 'purchase_price', 'labor_price']);
        foreach ($rows->cursor() as $row) {
            $part = $parts["{$row->estimate_id}.{$row->site_id}"] ??= (object) ['project_id' => (int) $row->project_id, 'estimate_id' => (int) $row->estimate_id, 'site_id' => (int) $row->site_id, 'total' => new self];
            $part->total->add($line->setRawAttributes((array) $row));
        }

        return collect(array_values($parts));
    }

    /** @param iterable<object{total: self}> $parts */
    public static function sum(iterable $parts): self
    {
        $all = new self;
        foreach ($parts as $part) {
            $all->count += $part->total->count;
            $all->incomplete += $part->total->incomplete;
            $all->sale = $all->sale->plus($part->total->sale);
            $all->cost = $all->cost->plus($part->total->cost);
            $all->profit = $all->profit->plus($part->total->profit);
        }

        return $all;
    }

    public static function of(Project $project): self
    {
        return self::sum(self::parts([$project->id]));
    }
}
