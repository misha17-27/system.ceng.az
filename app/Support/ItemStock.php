<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Everything the movements say about one position. Nothing here is stored. */
class ItemStock
{
    /** @var array<string, BigDecimal> balance by "owner.place" */
    private array $balance = [];

    /** @var array<string, BigDecimal> used up by owner */
    private array $used = [];

    private BigDecimal $pricedQuantity;

    private BigDecimal $pricedSum;

    /** The same rounded line by line, as on the documents. */
    private BigDecimal $bought;

    private BigDecimal $unpriced;

    public function __construct()
    {
        $this->pricedQuantity = $this->pricedSum = $this->bought = $this->unpriced = BigDecimal::zero();
    }

    public function add(object $row): void
    {
        $quantity = decimal($row->quantity);
        foreach ([[$row->from_place, $quantity->negated()], [$row->to_place, $quantity]] as [$place, $change]) {
            if ($place !== null) {
                $this->balance["{$row->owner}.{$place}"] = $this->at($place, $row->owner)->plus($change);
            }
        }
        // A reverse movement goes the other way round, so it takes its own quantity back everywhere.
        if ($row->kind === 'use') {
            $this->used[$row->owner] = $this->used($row->owner)->plus($row->from_place !== null ? $quantity : $quantity->negated());
        }
        if ($row->owner === 'company' && in_array($row->kind, ['receipt', 'supplier_return'], true)) {
            $bought = $row->to_place !== null ? $quantity : $quantity->negated();
            if ($row->price === null) {
                $this->unpriced = $this->unpriced->plus($bought);
            } else {
                $this->pricedQuantity = $this->pricedQuantity->plus($bought);
                // The average of several invoices has more decimals than a price in the database.
                $sum = $bought->multipliedBy($row->price instanceof BigDecimal ? $row->price : decimal($row->price));
                $this->pricedSum = $this->pricedSum->plus($sum);
                $this->bought = $this->bought->plus($sum->toScale(2, RoundingMode::HalfUp));
            }
        }
    }

    public function at(string $place, ?string $owner = null): BigDecimal
    {
        return $owner === null
            ? $this->at($place, 'company')->plus($this->at($place, 'customer'))
            : $this->balance["{$owner}.{$place}"] ?? BigDecimal::zero();
    }

    /** Whether there has ever been any material of this owner. */
    public function has(string $owner): bool
    {
        return isset($this->balance["{$owner}.stock"]) || isset($this->balance["{$owner}.site"]);
    }

    public function onHand(?string $owner = null): BigDecimal
    {
        return $this->at('stock', $owner)->plus($this->at('site', $owner));
    }

    public function used(?string $owner = null): BigDecimal
    {
        return $owner === null ? $this->used('company')->plus($this->used('customer')) : $this->used[$owner] ?? BigDecimal::zero();
    }

    /** Average purchase price of the company's own material, or null while no price is known. */
    public function averagePrice(): ?BigDecimal
    {
        return $this->pricedQuantity->isPositive() ? $this->pricedSum->dividedBy($this->pricedQuantity, 4, RoundingMode::HalfUp) : null;
    }

    /** What the company's balance is worth. Null means "not known", which is not zero. */
    public function value(): ?BigDecimal
    {
        return $this->worth($this->onHand('company'));
    }

    /** What the company's used up material cost. The customer's own costs nothing. */
    public function usedValue(): ?BigDecimal
    {
        return $this->worth($this->used('company'));
    }

    /** What was paid or is to be paid to suppliers for it. Null while not one price is known. */
    public function boughtValue(): ?BigDecimal
    {
        return $this->hasUnpriced() && ! $this->pricedQuantity->isPositive() ? null : $this->bought->toScale(2);
    }

    private function worth(BigDecimal $quantity): ?BigDecimal
    {
        if ($quantity->isZero()) {
            return BigDecimal::zero()->toScale(2);
        }

        return $this->pricedQuantity->isPositive()
            ? $this->pricedSum->multipliedBy($quantity)->dividedBy($this->pricedQuantity, 2, RoundingMode::HalfUp)
            : null;
    }

    public function hasUnpriced(): bool
    {
        return $this->unpriced->isPositive();
    }
}
