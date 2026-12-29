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

    /** What something is meant for: "Bina 01 üçün". */
    public function purpose(): string
    {
        return ($this->isGeneral() ? 'Ümumi işlər' : $this->name).' üçün';
    }
}
