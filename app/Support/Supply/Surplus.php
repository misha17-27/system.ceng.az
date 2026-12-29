<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\Notice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use Brick\Math\BigDecimal;

/** What suppliers still have to bring although the estimate does not need it any more. An order is never cancelled by itself, so people are told: see Notices::surplus(). */
class Surplus
{
    /**
     * @param  array<int>  $lineIds  of the estimate
     * @return array<int, array<int, string>> in words, by order and line
     */
    public static function of(Project $project, array $lineIds): array
    {
        $coming = $lineIds ? Supply::arriving($project->id, array_map(strval(...), $lineIds))->filter(fn (object $row) => $row->left->isPositive())->groupBy('estimate_line_id') : collect();
        if ($coming->isEmpty()) {
            return [];
        }
        $lines = EstimateLine::ofProject($project, $coming->keys());
        $needs = Supply::needs($project, $lines);
        $found = [];
        foreach ($lines as $id => $line) {
            $rest = $needs[$id]->toBuy()->negated();
            // What was ordered last is the easiest to call off.
            foreach ($coming[$id]->groupBy('order_id')->sortKeysDesc() as $order => $rows) {
                // One order may be for two requests of the same material.
                $part = BigDecimal::min($rest, $rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->left), BigDecimal::zero()));
                if ($part->isPositive()) {
                    $found[$order][$id] = self::said($line, $part, $needs[$id]->total());
                    $rest = $rest->minus($part);
                }
            }
        }

        return $found;
    }

    private static function said(EstimateLine $line, BigDecimal $more, BigDecimal $needed): string
    {
        return "{$line->name} ({$line->code()}): ".qty($more)." {$line->unit} artıqdır, ".($needed->isZero() ? 'bu material daha lazım deyil' : 'indi cəmi '.qty($needed)." {$line->unit} lazımdır");
    }

    /** @return array<int, string> what people have been told about this order, with the numbers of today */
    public static function in(PurchaseOrder $order): array
    {
        $told = Notice::where('type', 'surplus')->where('subject', "order:{$order->id}")->value('data');

        return self::of($order->project, $told['lines'] ?? [])[$order->id] ?? [];
    }
}
