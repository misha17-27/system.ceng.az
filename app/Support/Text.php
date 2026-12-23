<?php

namespace App\Support;

class Text
{
    /** Lower case by Azerbaijani rules: İ becomes i, and I becomes ı. */
    public static function lower(string $text): string
    {
        return mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']));
    }

    /** For search: "dam ortuyu" and "DAM ÖRTÜYÜ" both match "Dam örtüyü". */
    public static function fold(string $text): string
    {
        return strtr(self::lower($text), ['ə' => 'e', 'ı' => 'i', 'ö' => 'o', 'ü' => 'u', 'ğ' => 'g', 'ş' => 's', 'ç' => 'c']);
    }

    /** @return list<string> the words to look for, without the marks that people and speech recognition put around them */
    public static function words(string $text): array
    {
        $words = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', explode(' ', self::fold(self::clean(mb_scrub($text)))));

        return array_values(array_filter($words, fn (string $word) => $word !== ''));
    }

    /**
     * A pattern for the database that lets through whatever fold() would take for this word, and a little more:
     * neither database folds Azerbaijani letters itself. What it lets through has to be checked again.
     */
    public static function pattern(string $word): string
    {
        return '%'.preg_replace('/[^abdfhjklmnpqrtvwxyz0-9]/u', '_', $word).'%';
    }

    public static function clean(mixed $value): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value));
    }
}
