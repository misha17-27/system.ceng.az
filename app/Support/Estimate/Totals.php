<?php

namespace App\Support\Estimate;

use App\Models\EstimateLine;
use App\Models\Project;
use App\Support\Exact;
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

    /** What all of it may cost before anybody is told: where a price is missing, what the line is sold for. */
    public function planned(): BigDecimal
    {
        return $this->cost->plus($this->sale)->minus($this->compared);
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
        // The same as EstimateLine::unitCost().
        $cost = "coalesce(purchase_price, case when kind = 'work' then 0 end) + labor_price";

        // By the estimate alone, without a join: an index has the lines in this order already, and nobody has to sort all of them.
        return DB::table('estimate_lines')->whereIn('estimate_id', DB::table('estimates')->whereIn('project_id', $projectIds)->select('id'))->whereNull('removed_in')
            ->groupBy('estimate_id', 'site_id')->orderBy('estimate_id')->orderBy('site_id')
            ->get([
                DB::raw('(select project_id from estimates where estimates.id = estimate_lines.estimate_id) as project_id'), 'estimate_id', 'site_id',
                DB::raw("count(*) as lines, count(sale_price) as priced, count({$cost}) as known"),
                Exact::money('quantity', 'sale_price', 'sale'), Exact::money('quantity', $cost, 'cost'),
                // Of the lines that have only one of the two. Most have both, and those need not be added up twice.
                Exact::money('quantity', "case when {$cost} is null then sale_price end", 'uncosted'), Exact::money('quantity', "case when sale_price is null then {$cost} end", 'unsold'),
            ])
            ->map(fn (object $row) => (object) ['project_id' => (int) $row->project_id, 'estimate_id' => (int) $row->estimate_id, 'site_id' => (int) $row->site_id, 'total' => self::counted($row)]);
    }

    /** What the database has added up. */
    private static function counted(object $row): self
    {
        $total = new self;
        [$total->sale, $total->cost, $uncosted, $unsold] = array_map(fn (string $sum) => decimal($row->{$sum})->toScale(2), ['sale', 'cost', 'uncosted', 'unsold']);
        $total->compared = $total->sale->minus($uncosted);
        $total->profit = $total->compared->minus($total->cost->minus($unsold));
        [$total->count, $total->unpriced, $total->incomplete] = [(int) $row->lines, $row->lines - $row->priced, $row->lines - $row->known];

        return $total;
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
