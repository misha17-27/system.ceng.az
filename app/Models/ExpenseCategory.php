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
    public const COVERS = ['labour' => 'Usta, briqada və ya podratçı', 'machine' => 'Texnika və ya icarə', ...Deal::INCLUDED];

    /** Those of them that may be the money of somebody who has terms in the project, so it is asked whose it is. */
    public const OF_PERFORMERS = ['labour', 'machine'];

    /** Money for work itself: for people, and for machines with all that they need. Whatever else is spent on a line of the estimate stands beside its work. */
    public const WORK = ['labour', ...self::MACHINES];

    public const MACHINES = ['machine', 'fuel', 'operator'];

    protected $fillable = ['name', 'covers'];
}
