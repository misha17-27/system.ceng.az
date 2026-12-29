<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of the price of goods is their installation. The invoice, the debt and the payments stay as they are. Of one line the last row counts. */
class InvoiceLineLabour extends Model
{
    protected $fillable = ['invoice_line_id', 'estimate_line_id', 'quantity', 'amount', 'reason', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'amount' => 'decimal:2'];
    }

    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }

    /** Which work it is. Null: the line of the estimate that the goods belong to. */
    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
