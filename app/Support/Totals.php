<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Sums for a set of lines. A price that is not known is not a zero: cost and profit cover only the lines that have what they need. */
class Totals
{
    public int $count = 0;

    /** Lines whose cost is not known. */
    public int $incomplete = 0;

    /** Lines without a sale price, only in a tender. */
    public int $unpriced = 0;

    public BigDecimal $sale;

    public BigDecimal $cost;

    public BigDecimal $profit;

    /** The sale of the lines that the profit is counted from. */
    private BigDecimal $compared;

    /** @param iterable<EstimateLine> $lines */
    public function __construct(iterable $lines = [])
    {
        $this->sale = $this->cost = $this->profit = $this->compared = BigDecimal::zero();
        foreach ($lines as $line) {
            $this->add($line);
        }
    }

    private function add(EstimateLine $line): void
    {
        [$sale, $cost] = [$line->saleTotal(), $line->costTotal()];
        $this->count++;
        if ($sale === null) {
            $this->unpriced++;
        } else {
            $this->sale = $this->sale->plus($sale);
        }
        if ($cost === null) {
            $this->incomplete++;
        } else {
            $this->cost = $this->cost->plus($cost);
        }
        if ($sale !== null && $cost !== null) {
            $this->profit = $this->profit->plus($sale->minus($cost));
            $this->compared = $this->compared->plus($sale);
        }
    }

    /** Profit in percent of the sale. Null when there is nothing to divide by. */
    public function margin(): ?BigDecimal
    {
        return $this->compared->isPositive() ? $this->profit->multipliedBy(100)->dividedBy($this->compared, 2, RoundingMode::HalfUp) : null;
    }

    /**
     * Rows as the database gives them. One object takes them in turn: thousands of models take several times longer and a lot of memory.
     *
     * @param  iterable<object{kind: string, quantity: mixed, sale_price: mixed, purchase_price: mixed, labor_price: mixed}>  $rows
     */
    public static function ofRows(iterable $rows): self
    {
        [$total, $line] = [new self, new EstimateLine];
        foreach ($rows as $row) {
            $total->add($line->setRawAttributes((array) $row));
        }

        return $total;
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
        $line = new EstimateLine;
        $rows = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->whereIn('project_id', $projectIds)->whereNull('removed_in')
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
            $all->unpriced += $part->total->unpriced;
            $all->sale = $all->sale->plus($part->total->sale);
            $all->cost = $all->cost->plus($part->total->cost);
            $all->profit = $all->profit->plus($part->total->profit);
            $all->compared = $all->compared->plus($part->total->compared);
        }

        return $all;
    }

    public static function of(Project $project): self
    {
        return self::sum(self::parts([$project->id]));
    }
}
