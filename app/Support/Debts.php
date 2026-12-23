<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Debts to suppliers and for expenses, counted from invoices, returns and payments. Nothing here is stored.
 * Sums are made here and not by the database, because SQLite adds decimals up as floats.
 */
class Debts
{
    /**
     * Every project apart: money given for one of them does not cover the debt of another.
     *
     * @param  ?array<int>  $projectIds  null for all
     * @return array<string, SupplierDebt> by "supplier.project"
     */
    public static function load(?array $projectIds = null, ?int $supplierId = null): array
    {
        $debts = [];
        $of = function (object $row) use (&$debts): SupplierDebt {
            return $debts["{$row->supplier_id}.{$row->project_id}"] ??= new SupplierDebt((int) $row->supplier_id, (int) $row->project_id);
        };
        $only = fn (Builder $query, string $project, string $supplier) => $query
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn($project, $projectIds))
            ->when($supplierId, fn (Builder $query) => $query->where($supplier, $supplierId));

        $lines = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->where('invoices.status', 'posted')
            ->orderBy('invoices.dated_on')->orderBy('invoices.id')->orderBy('invoice_lines.id');
        foreach ($only($lines, 'invoice_lines.project_id', 'invoices.supplier_id')->get(['invoices.supplier_id', 'invoice_lines.*']) as $row) {
            $of($row)->bill(Supply::ref($row), $row);
        }
        $moves = DB::table('stock_movements')->join('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->whereIn('stock_movements.kind', ['receipt', 'supplier_return'])->where('stock_movements.owner', 'company')->whereNotNull('receipts.supplier_id');
        foreach ($only($moves, 'stock_movements.project_id', 'receipts.supplier_id')->get(['receipts.supplier_id', 'stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'receipt_line_id', 'kind', 'to_place', 'stock_movements.quantity']) as $row) {
            $of($row)->moved(Supply::ref($row), $row);
        }
        foreach ($only(self::payments(), 'payment_allocations.project_id', 'money_operations.supplier_id')->whereNotNull('money_operations.supplier_id')->get(['money_operations.supplier_id', 'payment_allocations.*']) as $row) {
            $of($row)->pay($row);
        }

        return array_map(fn (SupplierDebt $debt) => $debt->settle(), $debts);
    }

    /** What has been paid and not turned back. */
    private static function payments(): Builder
    {
        return DB::table('payment_allocations')->join('money_operations', 'money_operations.id', '=', 'payment_allocations.operation_id')
            ->whereNotExists(fn (Builder $query) => $query->from('money_operations as back')->whereColumn('back.reverses_id', 'money_operations.id'));
    }

    /**
     * @param  ?array<int>  $projectIds  null for all
     * @return array<int, BigDecimal> paid by expense
     */
    public static function paidExpenses(?array $projectIds = null, ?int $expenseId = null): array
    {
        $paid = [];
        $rows = self::payments()->whereNotNull('expense_id')
            ->when($projectIds !== null, fn (Builder $query) => $query->whereIn('payment_allocations.project_id', $projectIds))
            ->when($expenseId, fn (Builder $query) => $query->where('expense_id', $expenseId))
            ->get(['expense_id', 'payment_allocations.amount']);
        foreach ($rows as $row) {
            $paid[$row->expense_id] = ($paid[$row->expense_id] ?? BigDecimal::zero()->toScale(2))->plus(decimal($row->amount)->toScale(2));
        }

        return $paid;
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
