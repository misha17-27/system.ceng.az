<?php

namespace App\Support\Supply;

use App\Models\StockMovement;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Everything the movements say about one position. Nothing here is stored. */
class ItemStock
{
    /** @var array<string, BigDecimal> balance by "owner.place" */
    private array $balance = [];

    /** @var array<string, BigDecimal> used up by owner */
    private array $used = [];

    /** @var array<string, BigDecimal> written off by owner */
    private array $lost = [];

    /** @var list<object> see buy() */
    private array $bought = [];

    /** @var ?array{BigDecimal, BigDecimal, BigDecimal} see sums() */
    private ?array $sums = null;

    private ?array $own = null;

    private bool $hasCome = false;

    /** What one owner has of it, and has used up. */
    public function count(object $row): void
    {
        $this->hasCome = $this->hasCome || $row->owner === 'company' && decimal($row->came)->isPositive();
        [$this->balance["{$row->owner}.stock"], $this->balance["{$row->owner}.site"], $this->used[$row->owner], $this->lost[$row->owner]] = [decimal($row->stock), decimal($row->site), decimal($row->used), decimal($row->lost)];
    }

    /** One more movement, written after the others were counted. */
    public function move(StockMovement $movement): void
    {
        foreach ([[$movement->from_place, -1], [$movement->to_place, 1]] as [$place, $sign]) {
            if ($place !== null) {
                $this->balance["{$movement->owner}.{$place}"] = $this->at($place, $movement->owner)->plus(BigDecimal::of($movement->quantity)->multipliedBy($sign));
            }
        }
    }

    /** What came from suppliers for one price or went back to them, with what it cost line by line. Goods whose price an invoice says come one by one. */
    public function buy(object $row): void
    {
        $this->bought[] = $row;
    }

    /** Whether something has come from another building. */
    public function hasCome(): bool
    {
        return $this->hasCome;
    }

    /** @return array{BigDecimal, BigDecimal, BigDecimal} what was bought for it, see sums() */
    public function own(): array
    {
        return $this->own ??= $this->add();
    }

    /** @param array{BigDecimal, BigDecimal, BigDecimal} $sums together with what has come from other buildings */
    public function costs(array $sums): void
    {
        $this->sums = $sums;
    }

    /**
     * Added up when somebody asks what it is worth. After some years nothing is left of most material, and nobody does.
     *
     * @return array{BigDecimal, BigDecimal, BigDecimal} how much of it has a known price, what that has cost, and how much has none
     */
    private function sums(): array
    {
        return $this->sums ??= $this->own();
    }

    private function add(): array
    {
        $priced = $cost = $unpriced = BigDecimal::zero();
        foreach ($this->bought as $row) {
            $quantity = $row->to_place === null ? decimal($row->quantity)->negated() : decimal($row->quantity);
            if ($row->price === null) {
                $unpriced = $unpriced->plus($quantity);
            } else {
                $priced = $priced->plus($quantity);
                $cost = $cost->plus($quantity->multipliedBy(self::isAverage($row) ? $row->price : decimal($row->price)));
            }
        }

        return [$priced, $cost, $unpriced];
    }

    /** The average of several invoices has more decimals than a price in the database. */
    private static function isAverage(object $row): bool
    {
        return $row->price instanceof BigDecimal;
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

    /** Written off: broken, stolen, spoiled. */
    public function lost(?string $owner = null): BigDecimal
    {
        return $owner === null ? $this->lost('company')->plus($this->lost('customer')) : $this->lost[$owner] ?? BigDecimal::zero();
    }

    /** Average purchase price of the company's own material, or null while no price is known. */
    public function averagePrice(): ?BigDecimal
    {
        [$priced, $cost] = $this->sums();

        return $priced->isPositive() ? $cost->dividedBy($priced, 4, RoundingMode::HalfUp) : null;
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

    /** What the company's written off material cost. */
    public function lostValue(): ?BigDecimal
    {
        return $this->worth($this->lost('company'));
    }

    /** What was paid or is to be paid to suppliers for it, rounded line by line as on the documents. Null while not one price is known. */
    public function boughtValue(): ?BigDecimal
    {
        if ($this->own()[2]->isPositive() && ! $this->own()[0]->isPositive()) {
            return null;
        }
        $sum = BigDecimal::zero()->toScale(2);
        foreach ($this->bought as $row) {
            if ($row->price !== null) {
                $money = (self::isAverage($row) ? decimal($row->quantity)->multipliedBy($row->price) : decimal($row->money))->toScale(2, RoundingMode::HalfUp);
                $sum = $row->to_place === null ? $sum->minus($money) : $sum->plus($money);
            }
        }

        return $sum;
    }

    /**
     * What the company has paid for all that it has had, as it stands on the documents. Of what has come from another building, or was given to one, only the average is known.
     *
     * @param  BigDecimal  $bought  see Supply::bought()
     */
    public function paid(BigDecimal $bought): ?BigDecimal
    {
        [$priced, , $unpriced] = $this->own();

        return $priced->plus($unpriced)->isEqualTo($bought) ? $this->boughtValue() : $this->worth($bought);
    }

    /** What so much of the company's own has cost on average. Null while not one price is known. */
    public function worth(BigDecimal $quantity): ?BigDecimal
    {
        if ($quantity->isZero()) {
            return BigDecimal::zero()->toScale(2);
        }
        [$priced, $cost] = $this->sums();

        return $priced->isPositive() ? $cost->multipliedBy($quantity)->dividedBy($priced, 2, RoundingMode::HalfUp) : null;
    }

    public function hasUnpriced(): bool
    {
        return $this->sums()[2]->isPositive();
    }
}
