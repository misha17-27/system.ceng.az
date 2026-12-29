<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A cash box or a bank account. Its balance is counted from the operations, see App\Support\Money\Cash. */
class Account extends Model
{
    public const KINDS = ['cash' => 'Kassa', 'bank' => 'Bank'];

    public const TAKEN = 'Belə adlı hesab artıq var.';

    protected $fillable = ['name', 'kind', 'opening_balance', 'opened_on', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2', 'opened_on' => 'date'];
    }

    /** Cash cannot go below zero, and the bank only warns. */
    public function isCash(): bool
    {
        return $this->kind === 'cash';
    }
}
