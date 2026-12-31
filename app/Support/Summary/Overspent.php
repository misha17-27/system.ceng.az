<?php

namespace App\Support\Summary;

use App\Models\Project;
use App\Support\Estimate\Totals;
use App\Support\Exact;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Which projects have cost more than their estimates have planned. A rough sum that can only be too large says first which of them have to be looked at more closely. */
class Overspent
{
    /**
     * @param  iterable<Project>  $projects
     * @return array<int, BigDecimal> the plan that was passed, by project
     */
    public static function among(iterable $projects): array
    {
        $projects = collect($projects)->keyBy('id');
        $plans = Totals::parts($projects->keys()->all())->groupBy('project_id')->map(fn ($parts) => Totals::sum($parts)->planned())
            // Without an estimate there is no plan. What somebody was told of already is not told again until the plan is another one.
            ->filter(fn (BigDecimal $plan, int $id) => $plan->isPositive() && ! ($projects[$id]->cost_told !== null && BigDecimal::of($projects[$id]->cost_told)->isEqualTo($plan)));
        $most = $plans->isEmpty() ? [] : self::atMost($plans->keys()->all());
        $near = $plans->filter(fn (BigDecimal $plan, int $id) => ($most[$id] ?? Debts::sum([]))->isGreaterThan($plan));
        $sums = new Sums($near->keys()->all());

        return $near->filter(fn (BigDecimal $plan, int $id) => (new ProjectMoney($projects[$id], $sums))->cost()?->isGreaterThan($plan))->all();
    }

    /** All that has ever come and been invoiced, accrued and spent: whatever of the goods is still there, and whatever stands in two of these papers. @return array<int, BigDecimal> by project */
    public static function atMost(array $ids): array
    {
        $sums = [];
        $lines = fn () => DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->whereIntegerInRaw('invoice_lines.project_id', $ids)->where('invoices.status', 'posted');
        // Of what an invoice says only that counts beside the price of the receipt which is above it. Where they cannot be compared, all of it.
        $above = 'case when receipt_lines.price is null or invoice_lines.quantity > receipt_lines.quantity then invoice_lines.price when invoice_lines.price > receipt_lines.price then invoice_lines.price - receipt_lines.price else 0 end';
        foreach ([
            DB::table('receipts')->join('receipt_lines', 'receipt_lines.receipt_id', '=', 'receipts.id')->whereIntegerInRaw('project_id', $ids)->whereNotNull('posted_at')->groupBy('project_id')->get(['project_id', Exact::money('quantity', 'price', 'sum')]),
            $lines()->leftJoin('receipt_lines', 'receipt_lines.id', '=', 'invoice_lines.receipt_line_id')->groupBy('invoice_lines.project_id')->get(['invoice_lines.project_id', Exact::money('invoice_lines.quantity', $above, 'sum')]),
            $lines()->groupBy('invoice_lines.project_id')->get(['invoice_lines.project_id', Exact::sum('invoice_lines.delivery', 'sum')]),
            DB::table('accruals')->whereIntegerInRaw('project_id', $ids)->where('status', 'confirmed')->groupBy('project_id')->get(['project_id', Exact::sum('amount', 'sum')]),
            DB::table('expenses')->whereIntegerInRaw('project_id', $ids)->whereNull('cancelled_at')->groupBy('project_id')->get(['project_id', Exact::sum('amount', 'sum')]),
        ] as $rows) {
            foreach ($rows as $row) {
                $sums[$row->project_id] = decimal($row->sum)->plus($sums[$row->project_id] ?? 0);
            }
        }

        return $sums;
    }
}
