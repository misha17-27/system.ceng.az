<?php

namespace App\Support\Money;

use App\Support\Exact;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Debts to suppliers and for expenses, counted from invoices, returns and payments. Nothing here is stored. */
class Debts
{
    /**
     * Every project apart: money given for one of them does not cover the debt of another.
     *
     * @param  ?array<int>  $projectIds  null for all
     * @param  int|array<int>|null  $supplierId  one, several, or null for all
     * @return array<string, SupplierDebt> by "supplier.project"
     */
    public static function load(?array $projectIds = null, int|array|null $supplierId = null): array
    {
        return self::count($projectIds, $supplierId, byInvoice: true);
    }

    /**
     * The same where nobody asks about single invoices: the database adds all of them up, and here they are one.
     *
     * @return array<string, SupplierDebt> by "supplier.project", in no order
     */
    public static function totals(?array $projectIds = null, int|array|null $supplierId = null): array
    {
        return self::count($projectIds, $supplierId, byInvoice: false);
    }

    /**
     * Those who are owed something, invoice by invoice. After some years nearly all invoices are paid, and the others need not be gone through.
     *
     * @param  array<string, SupplierDebt>  $totals  see totals()
     * @return array<string, SupplierDebt>
     */
    public static function open(array $totals): array
    {
        $owed = array_filter($totals, fn (SupplierDebt $debt) => $debt->debt()->isPositive());
        $all = fn (string $what) => array_values(array_unique(array_column($owed, $what)));

        return $owed ? array_intersect_key(self::load($all('projectId'), $all('supplierId')), $owed) : [];
    }

    /** @return array<string, SupplierDebt> */
    private static function count(?array $projectIds, int|array|null $supplierId, bool $byInvoice): array
    {
        $debts = [];
        $of = function (object $row) use (&$debts): SupplierDebt {
            return $debts["{$row->supplier_id}.{$row->project_id}"] ??= new SupplierDebt((int) $row->supplier_id, (int) $row->project_id);
        };
        $only = fn (Builder $query, string $project, string $supplier) => $query
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn(aside($project, Coverage::isFew($supplierId, $projectIds)), $projectIds))
            ->when($supplierId !== null, fn (Builder $query) => $query->whereIn($supplier, (array) $supplierId));

        $lines = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id');
        $invoice = $byInvoice ? ['invoice_id'] : [];
        $invoices = $only($lines->clone()->where('invoices.status', 'posted'), 'invoice_lines.project_id', 'invoices.supplier_id')->groupBy('supplier_id', 'project_id', ...$invoice)
            ->when($byInvoice, fn (Builder $query) => $query->groupBy('invoices.dated_on')->orderBy('invoices.dated_on')->orderBy('invoice_id')->orderByRaw('min(invoice_lines.id)'))
            ->get(['supplier_id', 'project_id', ...$invoice, Exact::money('quantity', 'price', 'goods'), Exact::sum('invoice_lines.discount', 'discount'), Exact::sum('invoice_lines.delivery', 'delivery')]);
        foreach ($invoices as $row) {
            $of($row)->bill($row);
        }
        $back = Coverage::givenBack($projectIds, $supplierId);
        foreach ($back ? $lines->whereIntegerInRaw('invoice_lines.id', array_keys($back))->get(['supplier_id', 'project_id', ...$invoice, 'invoice_lines.id', 'quantity', 'price', 'invoice_lines.discount']) : [] as $row) {
            $of($row)->credit($row, $back[$row->id]);
        }
        $paid = $only(self::payments(), 'payment_allocations.project_id', 'money_operations.supplier_id')->whereNotNull('money_operations.supplier_id')
            ->groupBy('money_operations.supplier_id', 'payment_allocations.project_id', ...$invoice);
        $amount = "case when money_operations.kind = 'supplier_refund' then -payment_allocations.amount else payment_allocations.amount end";
        foreach ($paid->get(['money_operations.supplier_id', 'payment_allocations.project_id', ...$invoice, Exact::sum($amount, 'amount')]) as $row) {
            $of($row)->pay($row);
        }

        return array_map(fn (SupplierDebt $debt) => $debt->settle(), $debts);
    }

    /** What has been paid or given back and not turned back. */
    private static function payments(): Builder
    {
        return DB::table('payment_allocations')->join('money_operations', 'money_operations.id', '=', 'payment_allocations.operation_id')
            ->whereNotExists(fn (Builder $query) => $query->from('money_operations as back')->whereColumn('back.reverses_id', 'money_operations.id'));
    }

    /**
     * @param  ?array<int>  $projectIds  null for all
     * @param  int|array<int>|null  $expenseId  one, several, or null for all
     * @return array<int, BigDecimal> paid by expense
     */
    public static function paidExpenses(?array $projectIds = null, int|array|null $expenseId = null): array
    {
        return self::payments()->whereNotNull('expense_id')
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn('payment_allocations.project_id', $projectIds))
            ->when($expenseId !== null, fn (Builder $query) => $query->whereIn('expense_id', (array) $expenseId))
            ->groupBy('expense_id')->get(['expense_id', Exact::sum('payment_allocations.amount', 'amount')])
            ->mapWithKeys(fn (object $row) => [$row->expense_id => decimal($row->amount)->toScale(2)])->all();
    }

    /** @return array<int, BigDecimal> paid for expenses, by project */
    public static function expensesPaid(array $projectIds): array
    {
        return self::payments()->whereNotNull('expense_id')->whereIntegerInRaw('payment_allocations.project_id', $projectIds)
            ->groupBy('payment_allocations.project_id')->get(['payment_allocations.project_id', Exact::sum('payment_allocations.amount', 'amount')])
            ->mapWithKeys(fn (object $row) => [$row->project_id => decimal($row->amount)->toScale(2)])->all();
    }

    /** @return array<string, BigDecimal> paid to masters, crews and contractors, by "performer.project" */
    public static function performersPaid(array $projectIds): array
    {
        return self::payments()->whereNotNull('money_operations.performer_id')->whereIntegerInRaw('payment_allocations.project_id', $projectIds)
            ->groupBy('money_operations.performer_id', 'payment_allocations.project_id')->get(['money_operations.performer_id', 'payment_allocations.project_id', Exact::sum('payment_allocations.amount', 'amount')])
            ->mapWithKeys(fn (object $row) => ["{$row->performer_id}.{$row->project_id}" => decimal($row->amount)->toScale(2)])->all();
    }

    /** @param iterable<BigDecimal> $parts */
    public static function sum(iterable $parts): BigDecimal
    {
        $sum = BigDecimal::zero()->toScale(2);
        foreach ($parts as $part) {
            $sum = $sum->plus($part);
        }

        return $sum;
    }
}
