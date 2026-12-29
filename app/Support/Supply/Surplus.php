<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Notice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use Brick\Math\BigDecimal;

/** What suppliers still have to bring although the estimate does not need it any more. An order is never cancelled by itself, so people are told: see Notices::surplus(). */
class Surplus
{
    /**
     * @param  array<int>  $lineIds  of the estimate
     * @return array<int, array<int, array{more: string, isOpen: bool, said: string}>> by order and line. "isOpen": it may be needed after all, see Need
     */
    public static function of(Project $project, array $lineIds): array
    {
        // The estimate may have got a material that was ordered because of the drawings before that: it lies under a code of its own.
        $extras = $lineIds ? ExtraMaterial::where('project_id', $project->id)->whereNotNull('drawing_lines')->get(['id'])->map(fn (ExtraMaterial $extra) => $extra->ref())->all() : [];
        $coming = $lineIds ? Supply::arriving($project->id, [...array_map(strval(...), $lineIds), ...$extras])->filter(fn (object $row) => $row->left->isPositive())->groupBy(Supply::ref(...)) : collect();
        if ($coming->isEmpty()) {
            return [];
        }
        $lines = EstimateLine::ofProject($project, $coming->hasAny($extras) ? $lineIds : $coming->keys());
        $needs = Supply::needs($project, $lines);
        $found = [];
        foreach ($lines as $id => $line) {
            $rest = $needs[$id]->toBuy()->negated();
            $rows = collect([$id, ...array_keys($needs[$id]->others)])->flatMap(fn (int|string $ref) => $coming[$ref] ?? []);
            // What was ordered last is the easiest to call off.
            foreach ($rows->groupBy('order_id')->sortKeysDesc() as $order => $rows) {
                // One order may be for two requests of the same material.
                $part = BigDecimal::min($rest, $rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->left), BigDecimal::zero()));
                if ($part->isPositive()) {
                    $found[$order][$id] = ['more' => (string) $part, 'isOpen' => $needs[$id]->isOpen, 'said' => self::said($line, $part, $needs[$id])];
                    $rest = $rest->minus($part);
                }
            }
        }

        return $found;
    }

    private static function said(EstimateLine $line, BigDecimal $more, Need $need): string
    {
        return "{$line->name} ({$line->code()}): ".qty($more)." {$line->unit} ".match (true) {
            $need->isOpen => 'artıq ola bilər, cizgi ilə fərq yenidən yoxlanmalıdır',
            $need->total()->isZero() => 'artıqdır, bu material daha lazım deyil',
            default => 'artıqdır, indi cəmi '.qty($need->total())." {$line->unit} lazımdır",
        };
    }

    /** What people have been told about this order, with the numbers of today, and what they can do. Nothing if it does not bring too much. */
    public static function in(PurchaseOrder $order): ?string
    {
        $told = Notice::where('type', 'surplus')->where('subject', "order:{$order->id}")->value('data');
        $found = $told ? self::of($order->project, array_keys($told['lines']))[$order->id] ?? [] : [];
        $isOpen = ! in_array(false, array_column($found, 'isOpen'), true);

        return $found ? implode('; ', array_column($found, 'said')).'. '.($isOpen ? 'Qərar verilənə qədər sifarişi ləğv etməyin.' : 'Bu sifarişi ləğv edib lazım olan qədər yenidən sifariş vermək olar.') : null;
    }
}
