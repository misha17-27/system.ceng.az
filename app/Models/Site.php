<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A building or work area inside a project. */
class Site extends Model
{
    public const GENERAL = 'UM';

    protected $fillable = ['code', 'name'];

    /** What is written down here is for the whole project. */
    public function isGeneral(): bool
    {
        return $this->code === self::GENERAL;
    }
}
