<?php

namespace App\Support;

class Text
{
    /** @var array<string, string> what plain() has said already: an estimate has thousands of lines and a dozen units */
    private static array $plain = [];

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

    /** People write the same thing differently: "m²" and "m2", "Dam örtüyü" and "DAM ÖRTÜYÜ.". */
    public static function plain(?string $text): string
    {
        // A large file must not fill the memory.
        if (count(self::$plain) > 20000) {
            self::$plain = [];
        }

        return self::$plain[$text ?? ''] ??= rtrim(strtr(self::fold(self::clean($text)), ['²' => '2', '³' => '3']), ' .');
    }

    /** One mark out of several texts: the same for whatever people would call the same, however it is written. No text has a line break after clean(). */
    public static function key(string|int|null ...$texts): string
    {
        return implode("\n", array_map(fn (string|int|null $text) => self::plain((string) $text), $texts));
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
     * Neither i nor k stand here: the sign of the kelvin looks like a K and is another letter.
     */
    public static function pattern(string $word): string
    {
        return '%'.preg_replace('/[^abdfhjlmnpqrtvwxyz0-9]/u', '_', $word).'%';
    }

    /** @param list<string> $texts the first of them, and how many more there are */
    public static function some(array $texts, int $most): string
    {
        return implode('; ', array_slice($texts, 0, $most)).(count($texts) > $most ? ' və daha '.(count($texts) - $most) : '');
    }

    /** On one line and without letters that a person does not see: they could tell a program what nobody has read. */
    public static function visible(string $text): string
    {
        return self::clean(preg_replace(['/\p{Cc}+/u', '/[\p{C}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]+/u'], [' ', ''], mb_scrub($text)));
    }

    public static function clean(mixed $value): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value));
    }
}
