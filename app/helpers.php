<?php

use App\Models\LogEntry;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

function decimal_text(BigDecimal $value): string
{
    [$whole, $rest] = array_pad(explode('.', (string) $value->abs()), 2, '');
    $whole = str_replace(' ', "\u{00A0}", strrev(implode(' ', str_split(strrev($whole), 3))));

    return ($value->isNegative() ? '-' : '').$whole.($rest === '' ? '' : ','.$rest);
}

/** 1700 becomes "1 700,00". */
function azn(BigDecimal|string|int|null $value): string
{
    return $value === null ? '' : decimal_text(BigDecimal::of($value)->toScale(2, RoundingMode::HalfUp));
}

/** 8.5000 becomes "8,5". */
function qty(BigDecimal|string|int|null $value): string
{
    if ($value === null) {
        return '';
    }
    $value = BigDecimal::of($value)->strippedOfTrailingZeros();

    return decimal_text($value->toScale(max(0, $value->getScale())));
}

/** 22 becomes "22,00" and 22.1250 "22,125": whoever multiplies it by the quantity must get the sum that stands next to it. */
function price(BigDecimal|string|int|null $value): string
{
    $scale = $value === null ? 0 : BigDecimal::of($value)->strippedOfTrailingZeros()->getScale();

    return $scale > 2 ? qty($value) : azn($value);
}

/** The same number for a box that a person types in: "1200,5". */
function box(BigDecimal|string|int|null $value): string
{
    return str_replace("\u{00A0}", '', qty($value));
}

/** A number from the database. SQLite returns floats, and a plain (string) cast would cut long ones. */
function decimal(mixed $value): BigDecimal
{
    return BigDecimal::of(is_float($value) ? var_export($value, true) : (string) $value)->toScale(4, RoundingMode::HalfUp);
}

/** A mark of what a person saw on the page. The key of the system is in it: otherwise hidden prices could be found out by trying them one after another. */
function seen(mixed $what): string
{
    return hash_hmac('sha256', json_encode($what), config('app.key'));
}

function journal(string $text, ?Project $project = null): void
{
    LogEntry::create(['user_id' => auth()->id(), 'project_id' => $project?->id, 'text' => $text]);
}
