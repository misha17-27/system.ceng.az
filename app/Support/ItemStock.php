<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Everything the movements say about one position. Nothing here is stored. */
class ItemStock
{
    /** @var array<string, BigDecimal> balance by "owner.place" */
    private array $balance = [];

    private BigDecimal $used;

    private BigDecimal $pricedQuantity;

    private BigDecimal $pricedSum;

    private BigDecimal $unpriced;

    public function __construct()
    {
        $this->used = $this->pricedQuantity = $this->pricedSum = $this->unpriced = BigDecimal::zero();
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
            $this->used = $this->used->plus($row->from_place !== null ? $quantity : $quantity->negated());
        }
        if ($row->owner === 'company' && in_array($row->kind, ['receipt', 'supplier_return'], true)) {
            $bought = $row->to_place !== null ? $quantity : $quantity->negated();
            if ($row->price === null) {
                $this->unpriced = $this->unpriced->plus($bought);
            } else {
                $this->pricedQuantity = $this->pricedQuantity->plus($bought);
                $this->pricedSum = $this->pricedSum->plus($bought->multipliedBy(decimal($row->price)));
            }
        }
    }

    public function at(string $place, ?string $owner = null): BigDecimal
    {
        return $owner === null
            ? $this->at($place, 'company')->plus($this->at($place, 'customer'))
            : $this->balance["{$owner}.{$place}"] ?? BigDecimal::zero();
    }

    public function onHand(?string $owner = null): BigDecimal
    {
        return $this->at('stock', $owner)->plus($this->at('site', $owner));
    }

    public function used(): BigDecimal
    {
        return $this->used;
    }

    /** Average purchase price of the company's own material, or null while no price is known. */
    public function averagePrice(): ?BigDecimal
    {
        return $this->pricedQuantity->isPositive() ? $this->pricedSum->dividedBy($this->pricedQuantity, 4, RoundingMode::HalfUp) : null;
    }

    /** What the company's balance is worth. Null means "not known", which is not zero. */
    public function value(): ?BigDecimal
    {
        $left = $this->onHand('company');
        if ($left->isZero()) {
            return BigDecimal::zero()->toScale(2);
        }

        return $this->pricedQuantity->isPositive()
            ? $this->pricedSum->multipliedBy($left)->dividedBy($this->pricedQuantity, 2, RoundingMode::HalfUp)
            : null;
    }

    public function hasUnpriced(): bool
    {
        return $this->unpriced->isPositive();
    }
}
