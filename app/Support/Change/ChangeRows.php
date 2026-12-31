<?php

namespace App\Support\Change;

use App\Models\ChangeLine;
use App\Models\EstimateLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Takes apart what a person says about one line of the estimate: so much more or less of it, and perhaps another price. What is done keeps the price that it was done for,
 * so what is left may have to become a line of its own. Nothing is read or written here.
 */
class ChangeRows
{
    /**
     * @param  BigDecimal  $now  how much of it the estimate has
     * @param  ?BigDecimal  $price  its sale price. Null: nobody knows it
     * @param  BigDecimal  $done  in the reports, approved or sent, with what went over the estimate
     * @param  BigDecimal  $more  so much is added, or taken away if it is below zero
     * @param  ?BigDecimal  $other  what it is to cost from now on. Null: the price stays
     * @return list<array{what: string, quantity: BigDecimal, sale_price: ?BigDecimal, was_price: ?BigDecimal}> "add" is a new line that goes on with this one
     */
    public static function of(BigDecimal $now, ?BigDecimal $price, BigDecimal $done, BigDecimal $more, ?BigDecimal $other): array
    {
        $new = $now->plus($more);
        if (! $new->isPositive()) {
            throw ValidationException::withMessages(['quantity' => ChangeCheck::NOTHING]);
        }
        if ($other === null || $price !== null && $other->isEqualTo($price)) {
            if ($more->isZero()) {
                throw ValidationException::withMessages(['quantity' => 'Nə qədər artır və ya azalır? Rəqəmi yazın. Yalnız qiymət dəyişirsə, yeni qiyməti yazın.']);
            }

            return [self::row('volume', $more, $price)];
        }
        // What the contract has already keeps its price.
        if ($more->isPositive()) {
            return [self::row('add', $more, $other)];
        }
        if (! $done->isPositive()) {
            return [self::row('price', $new, $other, $price), ...$more->isZero() ? [] : [self::row('volume', $more, $price)]];
        }
        if ($done->isGreaterThanOrEqualTo($new)) {
            throw ValidationException::withMessages(['price' => 'Qalan iş yoxdur, qiymət dəyişmir.']);
        }

        return [self::row('volume', $done->minus($now), $price), self::row('add', $new->minus($done), $other)];
    }

    private static function row(string $what, BigDecimal $quantity, ?BigDecimal $price, ?BigDecimal $was = null): array
    {
        return ['what' => $what, 'quantity' => $quantity, 'sale_price' => $price, 'was_price' => $was];
    }

    /**
     * The same as rows that can be saved, about a line that the estimate has or had.
     *
     * @param  array{quantity?: ?string, price?: ?string, isOut?: bool}  $said  see Changes::put()
     * @param  BigDecimal  $done  see of()
     * @return list<ChangeLine> not saved yet
     */
    public static function about(EstimateLine $line, array $said, BigDecimal $done): array
    {
        $number = fn (?string $value) => $value === null ? null : BigDecimal::of($value);
        [$quantity, $price] = [$number($said['quantity'] ?? null) ?? BigDecimal::zero(), $number($said['price'] ?? null)];
        $rows = match (true) {
            $line->isRemoved() => [self::row('add', $quantity, $price)],
            $said['isOut'] ?? false => [self::row('remove', $line->plan()->negated(), $number($line->sale_price))],
            default => self::of($line->plan(), $number($line->sale_price), $done, $quantity, $price),
        };

        return array_map(function (array $row) use ($line) {
            // A part that goes on at another price is a line of its own, and called the same.
            $isPart = $row['what'] === 'add' && ! $line->isRemoved();

            return new ChangeLine([
                'estimate_id' => $line->estimate_id, 'unit' => $line->unit, ...$isPart ? ['from_line_id' => $line->id, ...$line->only(['site_id', 'section', 'name', 'spec', 'kind'])] : ['estimate_line_id' => $line->id],
                ...array_map(fn (string|BigDecimal|null $value) => $value === null ? null : (string) $value, $row),
            ]);
        }, $rows);
    }

    /**
     * What the person has said about the line, put together again out of its rows: for the form where it is put right.
     *
     * @param  Collection<int, ChangeLine>  $rows  all that this request has about one line
     * @return array{quantity: BigDecimal, price: ?string, isOut: bool} so much more or less, and the other price if there is one
     */
    public static function said(Collection $rows): array
    {
        return [
            // The row of a price says for how much it holds, and that is no difference.
            'quantity' => $rows->where('what', '!=', 'price')->reduce(fn (BigDecimal $sum, ChangeLine $row) => $sum->plus($row->quantity), BigDecimal::zero()),
            'price' => $rows->first(fn (ChangeLine $row) => in_array($row->what, ['add', 'price'], true))?->sale_price,
            'isOut' => $rows->contains('what', 'remove'),
        ];
    }

    /**
     * The same in one line of text, for whoever sees sale prices: "+40 m², qiymət 25,00 AZN".
     *
     * @param  Collection<int, ChangeLine>  $rows  see said()
     */
    public static function words(Collection $rows): string
    {
        ['quantity' => $quantity, 'price' => $price, 'isOut' => $isOut] = self::said($rows);
        $said = $quantity->isZero() ? [] : [($quantity->isPositive() ? '+' : '').qty($quantity)." {$rows->first()->unit}"];

        return $isOut ? 'smetadan çıxır' : implode(', ', [...$said, ...$price === null ? [] : ['qiymət '.price($price).' AZN']]);
    }
}
