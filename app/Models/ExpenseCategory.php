<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseCategory extends Model
{
    public const TAKEN = 'Bu kateqoriya artıq var.';

    protected $fillable = ['name'];
}
