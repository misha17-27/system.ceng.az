<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Looks for a word where the texts lie, so that the database does not have to send all of them here. It finds what str_contains(Text::fold($text), $word) finds:
 * neither database folds Azerbaijani letters, so the pattern says for every letter how it may be written.
 */
class Words
{
    /** The signs of the kelvin, the ohm and the angstrom look like letters and are none: they come with what is copied from data sheets. */
    private const WRITTEN = [
        'c' => 'cCçÇ', 'e' => 'eEəƏ', 'g' => 'gGğĞ', 'i' => 'iIıİ', 'k' => "kK\u{212A}", 'o' => 'oOöÖ', 's' => 'sSşŞ', 'u' => 'uUüÜ', 'å' => "åÅ\u{212B}", 'ω' => "ωΩ\u{2126}",
        // A word may end in a letter that changes before an ending: "torpaq" and "torpağı", "dirək" and "dirəyi". Folded words have small letters only, so a capital one stands for both.
        'Q' => 'qQgGğĞ', 'K' => "kKyY\u{212A}",
    ];

    /**
     * The simple pattern leaves out most of the rows in a third of the time, but in "su" it has nothing to hold on to: the exact one decides.
     *
     * @param  string  $text  SQL
     * @param  bool  $isPart  a part of a number is enough, as in the lists of invoices and phones. Otherwise it is meant as a whole: 15 is not in "115", but 14 is in "B01-014"
     * @return array{string, list<string>} for whereRaw()
     */
    public static function in(string $text, string $word, bool $isPart = false): array
    {
        $lite = DB::getDriverName() === 'sqlite';
        $exact = implode('', array_map(fn (string $letter) => match (true) {
            isset(self::WRITTEN[$letter]) => '['.self::WRITTEN[$letter].']',
            preg_match('/\p{L}/u', $letter) === 1 => '['.$letter.mb_convert_case($letter, MB_CASE_UPPER_SIMPLE).']',
            // Marks that a pattern understands in its own way.
            $lite => strtr($letter, ['*' => '[*]', '?' => '[?]', '[' => '[[]']),
            default => preg_replace('/[[:punct:]]/', '\\\\$0', $letter),
        }, mb_str_split($word)));

        [$begins, $ends] = $isPart ? [false, false] : [preg_match('/^\d/', $word) === 1, preg_match('/\d$/', $word) === 1];
        if (! $lite) {
            return ["({$text} ilike ? and {$text} ~ ?)", [Text::pattern($word), ($begins ? '(^|[^0-9])0*' : '').$exact.($ends ? '([^0-9]|$)' : '')]];
        }
        // This pattern has no word for "nothing" and none for "some zeros", and no code begins with more than two.
        $patterns = array_map(fn (string $zeros) => '*'.($begins ? "[^0-9]{$zeros}" : '').$exact.($ends ? '[^0-9]*' : '*'), $begins ? ['', '0', '00'] : ['']);
        $whole = $begins || $ends ? "(' ' || {$text} || ' ')" : $text;

        return ["({$text} like ? and (".implode(' or ', array_fill(0, count($patterns), "{$whole} glob ?")).'))', [Text::pattern($word), ...$patterns]];
    }

    /** A date as people see and type it: 24.12.2026. */
    public static function day(string $column): string
    {
        $day = "cast({$column} as varchar(10))";

        return "(substr({$day}, 9, 2) || '.' || substr({$day}, 6, 2) || '.' || substr({$day}, 1, 4))";
    }

    /**
     * There are few people, suppliers and projects, so their names are looked through here.
     *
     * @param  array<int, string>  $names
     * @return list<int> the ids of those that have the word
     */
    public static function named(array $names, string $word): array
    {
        return array_keys(array_filter($names, fn (string $name) => self::has(Text::fold($name), $word)));
    }

    /** Whether the word can be a day, a month or a year as day() writes them: "15.06", "25.12." and 2026. A bare 12 would bring everything of December. */
    public static function isOfDay(string $word): bool
    {
        return preg_match('/^(?:\d*\.[\d.]*|20\d\d)$/', $word) === 1;
    }

    /** Whether a folded text has the word: the same as in(), for what is here already. */
    public static function has(string $text, string $word): bool
    {
        if (preg_match('/^\d|\d$/', $word)) {
            return preg_match('/'.(ctype_digit($word[0]) ? '(?<!\d)0*' : '').preg_quote(strtolower($word), '/').(ctype_digit($word[-1]) ? '(?!\d)' : '').'/', $text) === 1;
        }

        return str_contains($text, strtolower($word)) || str_contains($text, strtr($word, ['Q' => 'g', 'K' => 'y']));
    }
}
