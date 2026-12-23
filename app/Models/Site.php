<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A building or work area inside a project. */
class Site extends Model
{
    public const GENERAL = 'UM';

    protected $fillable = ['code', 'name'];
}
