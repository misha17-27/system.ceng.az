<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What an expense is for. The director may give it another name, so what the system has to know about it stands in "covers". */
class ExpenseCategory extends Model
{
    public const TAKEN = 'Bu kateqoriya artıq var.';

    /** What such an expense may be about. Null: nothing that is written somewhere else as well. */
    public const COVERS = ['labour' => 'Usta, briqada və ya podratçı'];

    protected $fillable = ['name', 'covers'];
}
