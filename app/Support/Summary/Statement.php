<?php

namespace App\Support\Summary;

use App\Support\Money\Coverage;
use App\Support\Money\Debts;
use App\Support\Money\Wages;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * What the company owes one supplier, master or owner of a machine, day by day and every project apart.
 * Nothing here asks how things stand today: every document counts on its own day, and what was cancelled gets one more row on the day of the cancellation. So a month that somebody has signed stays as it was,
 * and all rows together are the debt that stands on his card.
 */
class Statement
{
    /** @param array<int, list<object>> $rows by project, the oldest first, see row() */
    private function __construct(private readonly array $rows) {}

    /** @param list<int> $projectIds */
    public static function ofSupplier(int $supplierId, array $projectIds): self
    {
        $rows = [];
        $lines = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->where('invoices.supplier_id', $supplierId)->whereIntegerInRaw('invoice_lines.project_id', $projectIds)->whereNotNull('invoices.posted_at')
            ->orderBy('invoices.id')->orderBy('invoice_lines.id')->get(['invoices.id', 'number', 'dated_on', 'cancelled_at', 'project_id', 'quantity', 'price', 'invoice_lines.discount', 'invoice_lines.delivery']);
        foreach ($lines->groupBy(fn (object $row) => "{$row->id}.{$row->project_id}") as $some) {
            // Line by line to the qəpik, as SupplierDebt::bill() has it from the database.
            $sum = Debts::sum($some->map(fn (object $row) => decimal($row->quantity)->multipliedBy(decimal($row->price ?? 0))->toScale(2, RoundingMode::HalfUp)->minus(decimal($row->discount))->plus(decimal($row->delivery))))->toScale(2);
            [$one, $day] = [$some->first(), substr($some->first()->dated_on, 0, 10)];
            $rows[] = self::row($one->project_id, $day, 'invoice', $one->id, "İnvoys № {$one->number}", $sum);
            if ($one->cancelled_at !== null) {
                $rows[] = self::row($one->project_id, max($day, substr($one->cancelled_at, 0, 10)), 'invoice', $one->id, "İnvoys № {$one->number} ləğv edilib", $sum->negated());
            }
        }
        foreach (Coverage::credits($projectIds, $supplierId) as $one) {
            $rows[] = self::row($one->project_id, $one->day, 'return', $one->ref, $one->amount->isNegative() ? 'Material qaytarılıb' : 'Qaytarma dəyişib', $one->amount);
        }

        return self::of([...$rows, ...self::payments('supplier_id', $supplierId, $projectIds)]);
    }

    /** @param list<int> $projectIds */
    public static function ofPerformer(int $performerId, array $projectIds): self
    {
        $rows = [];
        $accruals = DB::table('accruals')->join('deals', 'deals.id', '=', 'accruals.deal_id')->where('deals.performer_id', $performerId)->whereIntegerInRaw('accruals.project_id', $projectIds)
            // What was cancelled before anybody had confirmed it was never owed.
            ->whereIn('accruals.status', ['confirmed', 'cancelled'])->whereNotNull('accruals.decided_at')->orderBy('accruals.id')
            ->get(['accruals.id', 'accruals.deal_id', 'accruals.project_id', 'accruals.amount', 'accruals.posted_on', 'accruals.cancelled_at', 'accruals.from_on', 'accruals.to_on', 'accruals.quantity', 'deals.unit', 'deals.title']);
        foreach ($accruals as $one) {
            [$day, $amount] = [substr($one->posted_on, 0, 10), $one->amount === null ? null : decimal($one->amount)->toScale(2)];
            $what = "Hesablama № {$one->id}";
            $rows[] = self::row($one->project_id, $day, 'accrual', $one->deal_id, $what, $amount, unknown: $amount === null ? 1 : 0);
            if ($one->cancelled_at !== null) {
                $rows[] = self::row($one->project_id, max($day, substr($one->cancelled_at, 0, 10)), 'accrual', $one->deal_id, "{$what} ləğv edilib", $amount?->negated(), unknown: $amount === null ? -1 : 0);
            }
        }
        foreach (Wages::deductions($projectIds, $performerId) as $one) {
            $rows[] = self::row($one->project_id, $one->day, 'invoice', null, 'Təchizatçının invoysundadır: '.implode(', ', $one->invoices), $one->amount);
        }

        return self::of([...$rows, ...self::payments('performer_id', $performerId, $projectIds)]);
    }

    /** What was paid or came back, and what was turned back later: an allocation belongs to the first of the two operations. */
    private static function payments(string $whose, int $id, array $projectIds): array
    {
        $paid = DB::table('money_operations')->join('payment_allocations', 'payment_allocations.operation_id', '=', DB::raw('coalesce(money_operations.reverses_id, money_operations.id)'))
            ->where("money_operations.{$whose}", $id)->whereIntegerInRaw('payment_allocations.project_id', $projectIds)->orderBy('money_operations.id')
            ->get(['money_operations.id', 'reverses_id', 'kind', 'happened_on', 'document', 'payment_allocations.project_id', 'payment_allocations.amount']);
        $rows = [];
        foreach ($paid->groupBy(fn (object $row) => "{$row->id}.{$row->project_id}") as $some) {
            [$one, $sum] = [$some->first(), Debts::sum($some->map(fn (object $row) => decimal($row->amount)))->toScale(2)];
            $isPaid = $one->kind !== 'supplier_refund';
            $what = ($isPaid ? 'Ödəniş' : 'Qaytarılan pul').($one->document === null ? '' : " № {$one->document}").($one->reverses_id === null ? '' : ' ləğv edilib');
            $rows[] = self::row($one->project_id, substr($one->happened_on, 0, 10), 'operation', $one->reverses_id ?? $one->id, $what, $isPaid === ($one->reverses_id === null) ? $sum->negated() : $sum);
        }

        return $rows;
    }

    /** @param ?BigDecimal $amount how much more is owed, below zero: less. Null: nobody has written the price yet @param int $unknown 1 if the sum lacks something from this day on, -1 if it does so no more */
    private static function row(int $project, string $day, string $type, int|string|null $id, string $what, ?BigDecimal $amount, int $unknown = 0): object
    {
        return (object) ['project_id' => $project, 'day' => $day, 'type' => $type, 'id' => $id, 'what' => $what, 'amount' => $amount, 'unknown' => $unknown];
    }

    /** @param list<object> $rows */
    private static function of(array $rows): self
    {
        // On one day: first what is owed, then what is paid.
        $days = array_column($rows, 'day');
        array_multisort($days, SORT_ASC, SORT_STRING, array_map(fn (object $row) => $row->type === 'operation' ? 1 : 0, $rows), SORT_ASC, array_keys($rows), SORT_ASC, $rows);
        $byProject = [];
        foreach ($rows as $row) {
            $byProject[$row->project_id][] = $row;
        }

        return new self($byProject);
    }

    /**
     * Every project apart: a debt in one of them is not covered by an advance in another.
     *
     * @param  ?string  $from  the first day, null for the beginning
     * @return array<int, object{opening: BigDecimal, rows: list<object>, closing: BigDecimal, unknown: int}> by project, only where there is something. Below zero: an advance. A row has "rest", what is owed after it. unknown: how many accruals have no price on the last day, so the debt is not all of it
     */
    public function within(?string $from, string $until): array
    {
        $found = [];
        foreach ($this->rows as $project => $rows) {
            $opening = Debts::sum(array_map(fn (object $row) => $row->amount ?? BigDecimal::zero(), array_filter($rows, fn (object $row) => $from !== null && $row->day < $from)));
            $rest = $opening;
            $here = array_values(array_filter($rows, fn (object $row) => ($from === null || $row->day >= $from) && $row->day <= $until));
            foreach ($here as $row) {
                $row->rest = $rest = $rest->plus($row->amount ?? 0);
            }
            $unknown = array_sum(array_column(array_filter($rows, fn (object $row) => $row->day <= $until), 'unknown'));
            if ($here !== [] || ! $opening->isZero() || $unknown > 0) {
                $found[$project] = (object) ['opening' => $opening, 'rows' => $here, 'closing' => $rest, 'unknown' => $unknown];
            }
        }

        return $found;
    }
}
