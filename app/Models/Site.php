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

    /**
     * From this building and to it: "Bina 01-dən", "Bina 06-ya". The ending follows the number as it is spoken (1 bir, 6 altı, 10 on), and a name without a number is left as it is.
     *
     * @return array{string, string}
     */
    public function directions(): array
    {
        if ($this->isGeneral()) {
            return ['ümumi hissədən', 'ümumi hissəyə'];
        }
        if (! preg_match('/(\d?)(\d)$/', $this->name, $found)) {
            return ["“{$this->name}” binasından", "“{$this->name}” binasına"];
        }
        $endings = match ($found[2] === '0' && $found[1] !== '' ? "{$found[1]}0" : $found[2]) {
            '2', '7', '20', '50' => ['dən', 'yə'],
            '6' => ['dan', 'ya'],
            '0', '9', '10', '30', '40', '60', '90' => ['dan', 'a'],
            default => ['dən', 'ə'],
        };

        return ["{$this->name}-{$endings[0]}", "{$this->name}-{$endings[1]}"];
    }

    /** What something is meant for: "Bina 01 üçün". */
    public function purpose(): string
    {
        return ($this->isGeneral() ? 'Ümumi işlər' : $this->name).' üçün';
    }
}
