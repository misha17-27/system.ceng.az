<?php

namespace App\Support;

use Brick\Math\BigDecimal;

/** The figures shown when a position is chosen for a request. */
readonly class Need
{
    /** @param ?BigDecimal $plan null for a material outside the estimate */
    public function __construct(
        public ?BigDecimal $plan,
        public BigDecimal $used,
        public BigDecimal $onHand,
        public BigDecimal $onWay,
        public BigDecimal $requested,
    ) {}

    /** Below zero there is a surplus. */
    public function toBuy(): ?BigDecimal
    {
        return $this->plan?->minus($this->used)->minus($this->onHand)->minus($this->onWay);
    }
}
