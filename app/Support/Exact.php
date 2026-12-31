<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Sums that the database counts itself, so that it does not have to send thousands of rows here. They are exact: PostgreSQL counts decimals as we do,
 * and SQLite, which keeps them as floats, has to count in whole ten-thousandths. Read them with decimal().
 */
class Exact
{
    /** The sum of a number with up to four decimals. */
    public static function sum(string $number, string $as): Expression
    {
        return self::isLite() ? self::text(self::whole($number), 4, $as) : DB::raw("coalesce(sum({$number}), 0) as {$as}");
    }

    /** The sum of quantity × price, every row rounded to a qəpik on its own, as on the documents. A row without a price adds nothing. Neither of the two may be negative. */
    public static function money(string $quantity, string $price, string $as): Expression
    {
        if (! self::isLite()) {
            return DB::raw("coalesce(sum(round({$quantity} * ({$price}), 2)), 0) as {$as}");
        }

        return self::text("case when ({$price}) is not null then ".self::times(self::whole($quantity), self::whole($price)).' end', 2, $as);
    }

    /** A number with up to four decimals as a whole number of ten-thousandths, for whoever has to count thousands of rows one after the other, see Handed. */
    public static function whole(string $number): string
    {
        // To SQLite it is an integer like any other.
        return "cast(round(({$number}) * 10000) as bigint)";
    }

    /** A number of one row, to count on with inside a statement: SQLite has to keep it in whole ten-thousandths until total(). */
    public static function units(string $number): string
    {
        return self::isLite() ? self::whole($number) : "({$number})";
    }

    /** An amount of money of one row, in whole qəpiks there. */
    public static function coins(string $amount): string
    {
        return self::isLite() ? "cast(round(({$amount}) * 100) as integer)" : "({$amount})";
    }

    /** Quantity × price of one row, rounded to a qəpik. Both are as units() has made them, and neither may be negative. */
    public static function times(string $many, string $each): string
    {
        // In two parts: ten-thousandths times ten-thousandths of a large order would not fit into an integer. Of a price above 900 million they still do not, and there a qəpik may be lost.
        return self::isLite() ? "({$many} / 1000000 * {$each} + ({$many} % 1000000 * {$each} + 500000) / 1000000)" : "round({$many} * ({$each}), 2)";
    }

    /** A number that is known here, written into a statement as units() or, with two decimals, coins() would make it. */
    public static function literal(BigDecimal $number, int $scale = 4): string
    {
        return self::isLite() ? (string) $number->toScale($scale)->getUnscaledValue() : (string) $number;
    }

    /** The larger of two numbers of one row. Without the second one: not below zero. */
    public static function most(string $one, string $other = '0'): string
    {
        return (self::isLite() ? 'max' : 'greatest')."({$one}, {$other})";
    }

    public static function least(string $one, string $other): string
    {
        return (self::isLite() ? 'min' : 'least')."({$one}, {$other})";
    }

    /** The sum of what units() or times() and coins() have made. */
    public static function total(string $units, int $scale, string $as): Expression
    {
        return self::isLite() ? self::text($units, $scale, $as) : DB::raw("coalesce(sum({$units}), 0) as {$as}");
    }

    /** The same units added up inside a statement, to count on with. */
    public static function added(string $units): string
    {
        return self::isLite() ? "cast(total({$units}) as integer)" : "coalesce(sum({$units}), 0)";
    }

    /** One of them as a decimal number, for a row that is shown. */
    public static function shown(string $units, int $scale, string $as): Expression
    {
        $one = 10 ** $scale;

        return DB::raw(self::isLite() ? "printf('%s%d.%0{$scale}d', case when {$units} < 0 then '-' else '' end, abs({$units}) / {$one}, abs({$units}) % {$one}) as {$as}" : "{$units} as {$as}");
    }

    private static function isLite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** "total" and not "sum": it does not fail when somebody has typed a quantity and a price that are both absurd. It is exact up to 90 trillion manats. */
    private static function text(string $units, int $scale, string $as): Expression
    {
        [$sum, $one] = ["cast(total({$units}) as integer)", 10 ** $scale];

        return DB::raw("printf('%s%d.%0{$scale}d', case when {$sum} < 0 then '-' else '' end, abs({$sum}) / {$one}, abs({$sum}) % {$one}) as {$as}");
    }
}
