<?php

namespace App\Support;

use Brick\Math\BigDecimal;

/** Sums for a set of lines. Cost and profit cover only the lines whose cost is known. */
class Totals
{
    public int $count = 0;

    public int $incomplete = 0;

    public BigDecimal $sale;

    public BigDecimal $cost;

    public BigDecimal $profit;

    public function __construct(iterable $lines)
    {
        $this->sale = $this->cost = $this->profit = BigDecimal::zero();
        foreach ($lines as $line) {
            $this->count++;
            $this->sale = $this->sale->plus($line->saleTotal());
            $cost = $line->costTotal();
            if ($cost === null) {
                $this->incomplete++;
            } else {
                $this->cost = $this->cost->plus($cost);
                $this->profit = $this->profit->plus($line->saleTotal()->minus($cost));
            }
        }
    }
}
