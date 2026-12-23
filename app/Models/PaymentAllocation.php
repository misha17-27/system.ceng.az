<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The part of a payment that went to one invoice, one expense, or neither: then it is an advance. */
class PaymentAllocation extends Model
{
    public $timestamps = false;

    protected $fillable = ['invoice_id', 'expense_id', 'project_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(MoneyOperation::class, 'operation_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
