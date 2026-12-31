<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What an expense is for. The director may give it another name, so what the system has to know about it stands in "covers". */
class ExpenseCategory extends Model
{
    public const TAKEN = 'Bu kateqoriya artıq var.';

    /** What a category without "covers" is called. */
    public const ORDINARY = 'Adi xərc';

    /** What such an expense may be about. Null: nothing that is written somewhere else as well. */
    public const COVERS = ['labour' => 'Usta, briqada və ya podratçı', ...Deal::INCLUDED];

    /** Those of them that may be the money of somebody who has terms in the project, so it is asked whose it is. */
    public const OF_PERFORMERS = ['labour'];

    protected $fillable = ['name', 'covers'];
}
