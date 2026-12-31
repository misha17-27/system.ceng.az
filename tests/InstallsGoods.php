<?php

namespace Tests;

use App\Models\Deal;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineLabour;
use App\Models\MontageAnswer;
use App\Models\Project;
use App\Support\Labour\Labour;

/** Installation that a supplier has sold together with his goods. There are no pages for it yet, so what a person types there is written down here, and the project counts what it has to remind of, as after everything else that is done. */
trait InstallsGoods
{
    /** "Qiymətə montaj da daxildir": how much of the price of goods is their installation. Null: nobody knows. */
    protected function divide(InvoiceLine $row, ?string $amount, ?string $quantity = null): void
    {
        Labour::change(Project::find($row->project_id), fn () => InvoiceLineLabour::create(['invoice_line_id' => $row->id, 'quantity' => $quantity, 'amount' => $amount, 'user_id' => $this->people['finance']->id]));
    }

    /** "Eyni işdir?": same, shared or other. */
    protected function sameWork(Deal $deal, InvoiceLine $row, string $answer): void
    {
        Labour::change($deal->project, fn () => MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $row->id, 'answer' => $answer, 'user_id' => $this->people['manager']->id]));
    }
}
