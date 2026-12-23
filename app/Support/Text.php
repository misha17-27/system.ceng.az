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

    public static function clean(mixed $value): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value));
    }
}
