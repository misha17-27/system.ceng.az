<?php

namespace App\Support\Labour;

use App\Models\Deal;
use App\Models\Invoice;
use App\Support\Money\Wages;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Installation that a supplier has sold together with his goods, and the masters who are paid for the same work. */
class Mounting
{
    /**
     * What an invoice says about installation changes what masters are owed and what is asked about them.
     *
     * @param  iterable<int>  $projectIds
     */
    public static function tell(iterable $projectIds): void
    {
        Labour::recount($projectIds);
    }

    /**
     * Whose work is in this invoice, too. If it is cancelled, what they have earned counts again.
     *
     * @return Collection<int, Deal> with their performers and lines
     */
    public static function linked(Invoice $invoice): Collection
    {
        $projects = DB::table('invoice_lines')->where('invoice_id', $invoice->id)
            ->where(fn ($montage) => $montage->where('is_labour', true)->orWhereExists(fn ($part) => $part->selectRaw('1')->from('invoice_line_labours')->whereColumn('invoice_line_labours.invoice_line_id', 'invoice_lines.id')))->distinct()->pluck('project_id');
        if ($projects->isEmpty()) {
            return collect();
        }
        $wages = new Wages($projects->all());
        $lines = array_filter($wages->montage, fn (object $row) => $row->invoice_id === $invoice->id);
        $answers = DB::table('montage_answers')->whereIntegerInRaw('invoice_line_id', array_keys($lines))->orderBy('id')->get()->keyBy(fn (object $row) => "{$row->deal_id}.{$row->invoice_line_id}");
        // As long as nobody has divided the price, whatever he has earned waits for it, unless it is another work.
        $held = array_filter(array_merge(...array_values(array_column($lines, 'holds'))), fn (int $id) => $wages->deals[$id]->held->isPositive());

        return Deal::with(Deal::NAMED)->whereIntegerInRaw('id', [...$answers->where('answer', 'same')->pluck('deal_id'), ...$held])->orderBy('id')->get()->toBase();
    }
}
