<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeLine;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** What a request makes of one line of the estimate, out of all the rows about it, see ChangeTable. */
readonly class Entry
{
    /** It names the line, and by it the entry is put right. */
    public ChangeLine $row;

    /** @var ?array{BigDecimal, ?string} how much there is now, of a request in force how much there was before it, and the sale price. Null: the estimate does not have it */
    public ?array $was;

    /** @var ?array{BigDecimal, ?string} the same afterwards. Null: it is taken out */
    public ?array $will;

    /** So much more of it, or less. */
    public BigDecimal $more;

    /** The contract changes by so much because of it. Null while a price is not known. */
    public ?BigDecimal $sum;

    /** The planned cost changes by so much, only for those with User::seesCosts(). Null while a price is not known. */
    public ?BigDecimal $cost;

    /** @param Collection<int, ChangeLine> $rows */
    public function __construct(Collection $rows, Change $change)
    {
        $this->row = $row = $rows->first();
        $this->more = self::sum($rows->where('what', '!=', 'price')->map(fn (ChangeLine $row) => BigDecimal::of($row->quantity)));
        $this->sum = self::sum($rows->map(fn (ChangeLine $row) => $row->saleTotal()));
        $this->cost = self::sum($rows->map(fn (ChangeLine $row) => $row->costTotal()));
        $line = $row->estimateLine;
        // What is in force remembers how it was. What came to nothing has no "afterwards", and the line may have changed since.
        $before = match (true) {
            $row->isNew() || ! self::isKnown($change) => null,
            $row->isInForce() => [BigDecimal::of($row->was_quantity), $row->was_price],
            default => [$line->plan(), $line->sale_price],
        };
        $this->was = $before;
        $this->will = match (true) {
            $row->what === 'remove' || ! self::isKnown($change) => null,
            $row->isNew() => [$this->more, $row->sale_price],
            default => [$before[0]->plus($this->more), ($rows->firstWhere('what', 'price')?->sale_price) ?? $before[1]],
        };
    }

    /** Only of what is open or in force it can be said how much there will be. */
    public static function isKnown(Change $change): bool
    {
        return $change->isOpen() || $change->status === 'approved';
    }

    /** @param Collection<int, ?BigDecimal> $numbers */
    private static function sum(Collection $numbers): ?BigDecimal
    {
        return $numbers->contains(null) ? null : $numbers->reduce(fn (BigDecimal $sum, BigDecimal $one) => $sum->plus($one), BigDecimal::zero());
    }

    /** What is special about it, in the words of the page. Where only the numbers change, they say it all. */
    public function kind(): ?string
    {
        $isDone = $this->row->isInForce();

        return match (true) {
            $this->row->what === 'remove' => $isDone ? 'smetadan çıxıb' : 'smetadan çıxır',
            ! $this->row->isNew() => null,
            $this->row->from_line_id !== null => "{$this->row->fromLine->code()} mövqeyinin davamı, başqa qiymətlə",
            $this->row->extra_material_id !== null => 'smetadan kənar material, smetaya daxil '.($isDone ? 'olub' : 'olur'),
            // A line that was taken out has kept its name, and only a new one had to be given one here.
            $this->row->name === null => $isDone ? 'smetaya qayıdıb' : 'smetaya qayıdır',
            default => 'yeni mövqe',
        };
    }

    /** @return list<int> where it stands in the list: as in the estimate, a part at another price behind the line that it comes from, and what has no place there yet in the order in which it was written */
    public function place(): array
    {
        $line = $this->row->fromLine ?? $this->row->estimateLine;

        return $line === null ? [1, $this->row->estimate_id, 0, 0, 0, $this->row->id] : [0, $line->estimate_id, $line->position, $line->id, $this->row->from_line_id === null ? 0 : 1, $this->row->id];
    }
}
