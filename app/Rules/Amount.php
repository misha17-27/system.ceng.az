<?php

namespace App\Rules;

use App\Support\Text;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A number typed by a person: "1 200,5" and "1200.5" are the same. */
class Amount implements ValidationRule
{
    /** Below it a number has at most 14 digits, and SQLite keeps those exactly. */
    private const LIMIT = '10000000000';

    public function __construct(private bool $allowZero = false, private int $scale = 4, private string $below = self::LIMIT) {}

    public static function parse(mixed $value): ?BigDecimal
    {
        $text = is_scalar($value) ? str_replace([' ', ','], ['', '.'], Text::clean($value)) : '';

        return strlen($text) <= 30 && preg_match('/^-?\d+(\.\d+)?$/', $text) ? BigDecimal::of($text) : null;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($problem = $this->problem($value)) {
            $fail($problem);
        }
    }

    public function problem(mixed $value): ?string
    {
        $number = self::parse($value);

        return match (true) {
            $number === null => 'Rəqəm yazın. Məsələn: 12,5',
            $number->isNegative() => 'Rəqəm mənfi ola bilməz.',
            ! $this->allowZero && $number->isZero() => 'Sıfırdan böyük rəqəm yazın.',
            $number->isGreaterThanOrEqualTo($this->below) => 'Rəqəm çox böyükdür.',
            $number->strippedOfTrailingZeros()->getScale() > $this->scale => "Vergüldən sonra ən çox {$this->scale} rəqəm yazın.",
            default => null,
        };
    }
}
