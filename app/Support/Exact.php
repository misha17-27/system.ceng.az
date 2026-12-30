<?php

namespace App\Support;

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
        [$many, $each] = [self::whole($quantity), self::whole($price)];

        // In two parts: ten-thousandths times ten-thousandths of a large order would not fit into an integer. Of a price above 900 million they still do not, and there a qəpik may be lost.
        return self::text("case when ({$price}) is not null then {$many} / 1000000 * {$each} + ({$many} % 1000000 * {$each} + 500000) / 1000000 end", 2, $as);
    }

    private static function isLite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** A number with up to four decimals as a whole number of ten-thousandths, for whoever has to count thousands of rows one after the other, see Handed. */
    public static function whole(string $number): string
    {
        // To SQLite it is an integer like any other.
        return "cast(round(({$number}) * 10000) as bigint)";
    }

    /** "total" and not "sum": it does not fail when somebody has typed a quantity and a price that are both absurd. It is exact up to 90 trillion manats. */
    private static function text(string $units, int $scale, string $as): Expression
    {
        [$sum, $one] = ["cast(total({$units}) as integer)", 10 ** $scale];

        return DB::raw("printf('%s%d.%0{$scale}d', case when {$sum} < 0 then '-' else '' end, abs({$sum}) / {$one}, abs({$sum}) % {$one}) as {$as}");
    }
}
