<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Invoices as the lists show them: with the part that belongs to the person's own projects. */
class InvoiceRows
{
    /** @return Collection<int, array{invoice: Invoice, projects: string, amount: BigDecimal, left: BigDecimal, state: string}> the newest first, own drafts on top */
    public static function of(User $user, ?int $supplierId = null): Collection
    {
        $titles = $user->visibleProjects()->get(['projects.id', 'code', 'name'])->keyBy('id')->map->title();
        $projects = DB::table('invoice_lines')->whereIn('project_id', $titles->keys())->distinct()->get(['invoice_id', 'project_id'])->groupBy('invoice_id');
        $amounts = $left = [];
        foreach (Debts::load($titles->keys()->all(), $supplierId) as $debt) {
            foreach ($debt->amounts as $invoice => $amount) {
                $amounts[$invoice][] = $amount;
                $left[$invoice][] = $debt->left[$invoice];
            }
        }

        return Invoice::visibleTo($user)->with('supplier')->when($supplierId, fn ($query) => $query->where('supplier_id', $supplierId))
            ->orderByRaw("case when status = 'draft' then 0 else 1 end")->orderByDesc('dated_on')->orderByDesc('id')->get()->toBase()
            ->map(function (Invoice $invoice) use ($titles, $projects, $amounts, $left) {
                [$amount, $rest] = [Debts::sum($amounts[$invoice->id] ?? []), Debts::sum($left[$invoice->id] ?? [])];

                return [
                    'invoice' => $invoice, 'amount' => $amount, 'left' => $rest, 'state' => $invoice->state($amount, $rest),
                    'projects' => $projects->get($invoice->id, collect())->map(fn (object $row) => $titles[$row->project_id])->sort()->implode(', '),
                ];
            });
    }
}
