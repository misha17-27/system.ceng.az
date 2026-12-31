<?php

namespace App\Support\Supply;

use Brick\Math\BigDecimal;

/** The figures shown when a position is chosen for a request. */
readonly class Need
{
    /**
     * @param  ?BigDecimal  $plan  null for a material outside the estimate
     * @param  ?BigDecimal  $beyond  what the drawings need more than the estimate has, once it is decided that the company provides it
     * @param  array<string, self>  $others  the same material under other codes, as much of it as is there for this one, see Shares
     * @param  bool  $isOpen  the drawings needed more, the numbers have changed since that was decided, and nobody has looked at it again
     * @param  list<object{order_id: int, supplier: string, expected_on: ?string, left: BigDecimal}>  $orders  what brings the part that is on its way, the nearest day first
     */
    public function __construct(
        public ?BigDecimal $plan,
        public BigDecimal $used,
        public BigDecimal $onHand,
        public BigDecimal $onWay,
        public BigDecimal $requested,
        public ?BigDecimal $beyond = null,
        public array $others = [],
        public bool $isOpen = false,
        public array $orders = [],
    ) {}

    /** Everything that is needed. Null when nobody has said how much that is. */
    public function total(): ?BigDecimal
    {
        return $this->plan === null && $this->beyond === null ? null : ($this->plan ?? BigDecimal::zero())->plus($this->beyond ?? 0);
    }

    /** What the rest of the work needs, whether it is here, on its way or not ordered yet. When more than that has been used, it is nothing. */
    public function left(): ?BigDecimal
    {
        return $this->total() === null ? null : BigDecimal::max($this->total()->minus($this->used), 0);
    }

    /** Below zero there is a surplus. */
    public function toBuy(): ?BigDecimal
    {
        return $this->total()?->minus($this->provided())->minus($this->elsewhere());
    }

    /** What has been bought or ordered. */
    public function provided(): BigDecimal
    {
        return $this->used->plus($this->onHand)->plus($this->onWay);
    }

    /** The same under other codes. */
    public function elsewhere(): BigDecimal
    {
        return array_reduce($this->others, fn (BigDecimal $sum, self $other) => $sum->plus($other->provided()), BigDecimal::zero());
    }

    /** What has been asked for and is not ordered yet, under whatever code. */
    public function asked(): BigDecimal
    {
        return array_reduce($this->others, fn (BigDecimal $sum, self $other) => $sum->plus($other->requested), $this->requested);
    }

    /** What somebody has asked for already, whatever has become of it. */
    public function covered(): BigDecimal
    {
        return $this->provided()->plus($this->elsewhere())->plus($this->asked());
    }
}
