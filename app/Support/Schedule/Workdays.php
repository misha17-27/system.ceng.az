<?php

namespace App\Support\Schedule;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Work is done from Monday to Saturday, see the open questions in docs/TZ.md. Every working day has a number, and all that is counted with days
 * is counted with these numbers: going through the days one by one would take too long in a schedule of several years.
 */
class Workdays
{
    /** @var array<string, int> what since() has said already: a schedule has thousands of works and the days are the same */
    private static array $since = [];

    public const MONTHS = [1 => 'Yanvar', 'Fevral', 'Mart', 'Aprel', 'May', 'İyun', 'İyul', 'Avqust', 'Sentyabr', 'Oktyabr', 'Noyabr', 'Dekabr'];

    public const DAYS = [1 => 'bazar ertəsi', 'çərşənbə axşamı', 'çərşənbə', 'cümə axşamı', 'cümə', 'şənbə', 'bazar'];

    public static function isWorkday(CarbonInterface|string $day): bool
    {
        return self::since($day) % 7 < 6;
    }

    /** A Sunday has the number of the Saturday before it. */
    public static function number(CarbonInterface|string $day): int
    {
        $days = self::since($day);

        return intdiv($days, 7) * 6 + min($days % 7 + 1, 6);
    }

    public static function day(int $number): Carbon
    {
        return Carbon::parse(gmdate('Y-m-d', (intdiv($number - 1, 6) * 7 + ($number - 1) % 6 + 4) * 86400));
    }

    /** The number of the day itself if work is done on it, or of the next one. */
    public static function from(CarbonInterface|string $day): int
    {
        $days = self::since($day);

        return intdiv($days, 7) * 6 + $days % 7 + 1;
    }

    /** How many days later the second one is, Sundays as well. */
    public static function daysBetween(CarbonInterface|string $from, CarbonInterface|string $to): int
    {
        return self::since($to) - self::since($from);
    }

    /** How many working days there are from one day to the other. Both of them count. */
    public static function between(CarbonInterface|string $from, CarbonInterface|string $to): int
    {
        return self::number($to) - self::from($from) + 1;
    }

    /** Days since the first Monday of 1970. */
    private static function since(CarbonInterface|string $day): int
    {
        $day = $day instanceof CarbonInterface ? $day->format('Y-m-d') : substr($day, 0, 10);

        return self::$since[$day] ??= intdiv(strtotime("{$day} UTC"), 86400) - 4;
    }
}
