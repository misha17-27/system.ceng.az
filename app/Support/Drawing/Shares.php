<?php

namespace App\Support\Drawing;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Need;
use Brick\Math\BigDecimal;

/**
 * One material may stand under several codes: it was ordered before the estimate had it, or the estimate has lost its line. And one code may be there for several things: two floors, or a line of the
 * estimate and a volume that it does not have. What has been bought or asked for is given out among them, so that nothing counts twice and nothing is bought twice. See DrawingCheck::wanting().
 */
class Shares
{
    /** @var array<string, array<string, array{BigDecimal, BigDecimal}>> by question and position: what has been bought or ordered, and what is only asked for */
    private array $given = [];

    /** @var array<string, ?BigDecimal> by question: how much more than the estimate has is needed. Null if nobody has said that */
    private array $beyond = [];

    /**
     * @param  array<string, array{item: EstimateLine|ExtraMaterial, gaps: list<Gap>, isOther: bool}>  $goods  by position
     * @param  array<string, Need>  $alone  what there is of each of them
     * @param  array<string, ItemStock>  $stock
     * @param  bool  $isAsked  it has been asked for already, see Gap::wasShortage()
     */
    public function __construct(private readonly array $goods, private readonly array $alone, array $stock, private readonly bool $isAsked = false)
    {
        $brought = $gaps = $left = [];
        foreach ($goods as $ref => $good) {
            foreach ($good['gaps'] as $gap) {
                $gaps[$gap->ref] = $gap;
                $brought[$gap->ref] = ($brought[$gap->ref] ?? BigDecimal::zero())->plus($stock[$ref]?->used('customer') ?? 0)->plus($stock[$ref]?->onHand('customer') ?? 0);
            }
        }
        foreach ($gaps as $ref => $gap) {
            $this->beyond[$ref] = match (true) {
                $gap->isShortage(), $isAsked && $gap->wasShortage() => $gap->lacking(),
                // What the customer brings of their own covers their own part, and not what the company has to buy.
                $gap->isCustomers() && $brought[$ref]->isPositive() => BigDecimal::min($brought[$ref], $gap->lacking()),
                default => null,
            };
            $left[$ref] = ($gap->planned() ?? BigDecimal::zero())->plus($this->beyond[$ref] ?? 0);
        }
        // Those that are there for one thing only go first, and the rest covers what is still open.
        $order = array_map(fn (array $good) => [count($good['gaps']), $good['item'] instanceof ExtraMaterial, $good['item']->id], array_filter($goods, fn (array $good) => $good['gaps'] !== []));
        asort($order);
        foreach (['provided', 'requested'] as $index => $what) {
            foreach (array_keys($order) as $ref) {
                $wanting = $goods[$ref]['gaps'];
                $rest = $index === 0 ? $alone[$ref]->provided() : $alone[$ref]->requested;
                foreach ($wanting as $gap) {
                    $share = BigDecimal::max(BigDecimal::min($rest, $left[$gap->ref]), 0);
                    $this->give($gap, $ref, $index, $share);
                    [$rest, $left[$gap->ref]] = [$rest->minus($share), $left[$gap->ref]->minus($share)];
                }
                // Nobody needs so much of it. It is too much of what it was meant for.
                $this->give($wanting[0], $ref, $index, $rest);
                $left[$wanting[0]->ref] = $left[$wanting[0]->ref]->minus($rest);
            }
        }
    }

    private function give(Gap $gap, string $ref, int $index, BigDecimal $share): void
    {
        $this->given[$gap->ref][$ref] ??= [BigDecimal::zero(), BigDecimal::zero()];
        $this->given[$gap->ref][$ref][$index] = $this->given[$gap->ref][$ref][$index]->plus($share);
    }

    /** What is needed of a position for everything that it is there for, or for one question alone. */
    public function need(EstimateLine|ExtraMaterial|Gap $item): Need
    {
        $ref = $item->ref();
        $good = $this->goods[$ref] ?? ['gaps' => [$item], 'isOther' => false];
        $plan = $item instanceof EstimateLine ? $item->plan() : null;
        $lines = array_filter($good['gaps'], fn (Gap $gap) => ! $gap->isOutside());
        // It was ordered because of the drawings. If they do not have it any more, or somebody else provides it, nothing is needed.
        $beyond = $item instanceof ExtraMaterial && $item->drawing_lines && ! $good['isOther'] && ! $lines ? BigDecimal::zero() : null;
        $others = [];
        foreach ($good['gaps'] as $gap) {
            if (! $gap->isOutside() && $gap->line->isNot($item)) {
                $plan = $gap->planned()->plus($plan ?? 0);
            }
            if ($this->beyond[$gap->ref] ?? null) {
                $beyond = $this->beyond[$gap->ref]->plus($beyond ?? 0);
            }
            foreach ($this->given[$gap->ref] ?? [] as $other => [$provided, $requested]) {
                if ((string) $other !== $ref) {
                    $others[$other][0] = $provided->plus($others[$other][0] ?? 0);
                    $others[$other][1] = $requested->plus($others[$other][1] ?? 0);
                }
            }
        }
        $open = array_filter($lines ?: $good['gaps'], fn (Gap $gap) => $gap->wasShortage() || $gap->isUnclear());
        if ($this->isAsked && array_filter($open, fn (Gap $gap) => $gap->isUnclear())) {
            // Then nobody can say either that what was asked for is more than that.
            $plan = $beyond = null;
        }
        $own = $this->alone[$ref] ?? new Need(null, BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero());

        return new Need($plan, $own->used, $own->onHand, $own->onWay, $own->requested, $beyond, array_map(fn (array $share) => new Need(null, $share[0], BigDecimal::zero(), BigDecimal::zero(), $share[1]), $others), $open !== [], $own->orders);
    }
}
