<?php

namespace App\Support\Estimate;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\Site;
use App\Support\Change\ChangeCheck;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection as Lines;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** What a new file changes in an estimate: which of its rows are lines that are here already, what is new and what is gone. */
class EstimateChanges
{
    /** What a line says besides its number, and how it is called on the page. */
    public const FIELDS = [
        'name' => 'Ad', 'section' => 'Bölmə', 'spec' => 'Marka, xüsusiyyət', 'kind' => 'Növ', 'unit' => 'Vahid', 'quantity' => 'Miqdar',
        'sale_price' => 'Satış', 'purchase_price' => 'Alış', 'labor_price' => 'İşçilik', 'note' => 'Qeyd',
    ];

    public const PRICES = ['sale_price', 'purchase_price', 'labor_price'];

    /** How many former lines are offered for a row that the system has not recognised. */
    private const OFFERED = 30;

    /** @var Lines<int, EstimateLine> the present ones, by id */
    public readonly Lines $lines;

    /** @var Lines<int, EstimateLine> taken out by an earlier version, the last ones first */
    private readonly Lines $gone;

    /** @var array<int, array<string, ?string>> what the file says, by the place in it. After the contract without the rows that want 0 m² of something that the estimate does not have */
    public readonly array $rows;

    /** How many rows those are: nobody needs what they speak of, so they are neither a new line nor one that comes back. */
    public readonly int $unwanted;

    /** @var array{number: string, dated_on: string, vat: string} what it says about the whole estimate */
    public readonly array $info;

    /** @var array<string, string> buildings of these rows that the project did not have when the file came, by code */
    private readonly array $sites;

    /** After the contract the sale prices of the lines that are here do not change. */
    public readonly bool $agreed;

    /** The volumes and the lines do not either, see Project::hasAgreedEstimates(). */
    public readonly bool $frozen;

    /**
     * By what a row of the file finds its line, the surest signs first. The building, the name and the unit are the same in any case.
     * An estimate often has one name several times: pipes of different diameters, the work and the material of one thing, the same work in two
     * sections. Then the number alone says little, because a line put in above moves all the numbers below it.
     */
    private const SIGNS = [
        ['seq', 'what', 'quantity'], ['what'], ['what', 'quantity'], ['what'], ['seq', 'what'], ['number', 'what'],
        ['spec'], ['seq', 'spec'], ['number', 'spec'], ['seq'], ['number'],
    ];

    /** @var array<int, object> what the rows say, in the form in which they are compared */
    private array $read;

    /** @var array<int, object> the same for the lines, those that are gone among them, by id */
    private array $said;

    /** @var array<string, int> how often a name is met in the file or in the estimate, alone and with its mark, section and kind */
    private array $times;

    /** @var array<int, int> row of the file => line that it is */
    private array $pairs = [];

    /** @var array<int, true> rows that can be no other line: there is nothing to choose */
    private array $certain = [];

    /** @var array<int, int> what a person has chosen: row => line, or 0 for a new one */
    private array $chosen = [];

    /** @var ?array<int, list<string>> what has been done on the lines, by line */
    private ?array $operations = null;

    /** @var array<int, array<string, ?string>> what will stand in the estimate, see after() */
    private array $after = [];

    /** @var array<int, array<string, array{?string, ?string}>> counted once: every list of the page asks for them */
    private array $differences = [];

    /** @var ?array<string, list<int>> the rows by what happens to their lines, see kind() */
    private ?array $kinds = null;

    /** @var ?array<string, list<int>> lines that no row stands for, by building and unit */
    private ?array $free = null;

    /** @var ?array<string, list<int>> lines of one name that a person can exchange, by building, name and unit */
    private ?array $alike = null;

    /** @var ?array<int, BigDecimal> see held() */
    private ?array $held = null;

    /** @var ?array<int, string> see staying() */
    private ?array $staying = null;

    /** @var array<int, list<string>> the words of a line, for the list of offers */
    private array $words = [];

    public function __construct(public readonly Estimate $estimate, ImportDraft $draft)
    {
        [$this->lines, $this->gone] = array_map(fn (HasMany $lines) => $lines->get()->keyBy('id'), [$estimate->lines(), $estimate->removedLines()]);
        foreach ([$this->lines, $this->gone] as $lines) {
            relate($lines, 'site', 'site_id', $estimate->project->sites);
            relate($lines, 'estimate', 'estimate_id', [$estimate]);
        }
        // The whole file is unpacked every time that the draft is asked for it.
        $data = $draft->data;
        $rows = array_map(fn (array $row) => ['spec' => self::filled($row['spec']), 'note' => self::filled($row['note'])] + $row, $data['rows']);
        [$this->agreed, $this->frozen] = [$estimate->project->contract !== null, $estimate->project->hasAgreedEstimates()];
        $this->chosen = array_map(intval(...), $data['links'] ?? []);
        $this->recognise($rows);
        $isWanted = fn (array $row, int $index) => ! BigDecimal::of($row['quantity'])->isZero() || $this->lines->has($this->pairs[$index] ?? 0);
        $this->rows = $this->frozen ? array_filter($rows, $isWanted, ARRAY_FILTER_USE_BOTH) : $rows;
        $this->pairs = array_intersect_key($this->pairs, $this->rows);
        $this->unwanted = count($rows) - count($this->rows);
        [$this->info, $this->sites] = [$data['info'], array_intersect_key($data['new_sites'], array_flip(array_column($this->rows, 'site')))];
    }

    private static function filled(?string $text): ?string
    {
        return $text === '' ? null : $text;
    }

    private static function number(string $seq): string
    {
        return ctype_digit($seq) ? ltrim($seq, '0') : Text::plain($seq);
    }

    /** @param array{seq: string, name: string, unit: string, spec: ?string, section: string, kind: string, quantity: ?string} $says */
    private static function say(string $site, array $says): object
    {
        [$spec, $measure] = [Text::plain($says['spec']), $site.'|'.Text::plain($says['unit'])];

        return (object) [
            'seq' => $says['seq'], 'number' => self::number($says['seq']), 'measure' => $measure, 'place' => $measure.'|'.Text::plain($says['name']),
            'spec' => $spec, 'what' => implode('|', [$spec, Text::plain($says['section']), $says['kind']]), 'quantity' => $says['quantity'],
        ];
    }

    /** @param array<int, array<string, ?string>> $rows */
    private function recognise(array $rows): void
    {
        $line = fn (EstimateLine $line) => self::say($line->site->code, $line->only(['seq', 'name', 'unit', 'spec', 'section', 'kind', 'quantity']));
        [$lines, $gone] = [$this->lines->toBase()->map($line)->all(), $this->gone->toBase()->map($line)->all()];
        $rows = $this->read = array_map(fn (array $row) => self::say($row['site'], $row), $rows);
        $this->said = $lines + $gone;
        $this->times = self::often($rows);
        foreach (self::often($lines) as $said => $times) {
            $this->times[$said] = max($times, $this->times[$said] ?? 0);
        }

        $this->pairs = array_filter(self::match($rows, $lines), $this->isSure(...), ARRAY_FILTER_USE_BOTH);
        $this->certain = array_fill_keys(array_keys($this->pairs), true);
        [$rows, $lines] = [array_diff_key($rows, $this->pairs), array_diff_key($lines, array_flip($this->pairs))];

        // What a person has chosen goes before anything the system has found itself. A line that has been taken out meanwhile is still that line.
        foreach ($this->chosen as $index => $id) {
            if (! isset($rows[$index]) || ($id && ! ((isset($lines[$id]) || isset($gone[$id])) && $this->suits($index, $id)))) {
                unset($this->chosen[$index]);
            } elseif ($id) {
                $this->pairs[$index] = $id;
                unset($lines[$id], $gone[$id]);
            }
        }
        $rows = array_diff_key($rows, $this->chosen);
        $this->pairs += $found = self::match($rows, $lines);
        $rows = array_diff_key($rows, $found);

        // What is still new may have been here before: after a wrong file somebody loads the right one, and the lines are themselves again.
        // Of several that said the same and went at different times, the one with the number of the row goes first. Then those that went last.
        $alike = self::often($gone);
        $isItself = fn (object $row, object $former) => $row->number === $former->number && $row->what === $former->what;
        foreach ([$isItself, fn () => true] as $fits) {
            foreach ($this->gone->groupBy('removed_in') as $version) {
                $found = array_filter(
                    self::match($rows, array_intersect_key($gone, array_flip($version->modelKeys()))),
                    fn (int $id, int $index) => $fits($rows[$index], $gone[$id]) && ($rows[$index]->spec === $gone[$id]->spec || $this->isAlone($rows[$index]->place)), ARRAY_FILTER_USE_BOTH,
                );
                $this->pairs += $found;
                $sure = array_filter($found, fn (int $id, int $index) => $alike[$gone[$id]->place] === 1 && $this->isSure($id, $index), ARRAY_FILTER_USE_BOTH);
                $this->certain += array_fill_keys(array_keys($sure), true);
                [$rows, $gone] = [array_diff_key($rows, $found), array_diff_key($gone, array_flip($found))];
            }
        }
    }

    /**
     * Rows and lines of which there are as many on both sides. Several that say the same are told by the order of their numbers.
     *
     * @param  array<int, object>  $rows
     * @param  array<int, object>  $lines
     * @return array<int, int> row => line
     */
    private static function match(array $rows, array $lines): array
    {
        $both = array_intersect_key(self::told($rows, []), self::told($lines, []));
        foreach ([&$rows, &$lines] as &$items) {
            $items = array_filter($items, fn (object $item) => isset($both[$item->place]));
            uasort($items, fn (object $one, object $other) => strnatcmp($one->seq, $other->seq));
        }
        unset($items);
        $found = [];
        foreach (self::SIGNS as $signs) {
            $former = self::told($lines, $signs);
            foreach (self::told($rows, $signs) as $said => $same) {
                if (count($same) === count($former[$said] ?? []) && (count($same) === 1 || in_array('what', $signs, true))) {
                    $found += array_combine($same, $former[$said]);
                }
            }
            [$rows, $lines] = [array_diff_key($rows, $found), array_diff_key($lines, array_flip($found))];
        }

        return $found;
    }

    /**
     * @param  array<int, object>  $items
     * @param  list<string>  $signs
     * @return array<string, list<int>>
     */
    private static function told(array $items, array $signs): array
    {
        $told = [];
        foreach ($items as $key => $item) {
            $said = $item->place;
            foreach ($signs as $sign) {
                $said .= '|'.$item->$sign;
            }
            $told[$said][] = $key;
        }

        return $told;
    }

    /** @return array<string, int> */
    private static function often(array $items): array
    {
        return array_map(count(...), self::told($items, []) + self::told($items, ['what']));
    }

    private function isAlone(string $said): bool
    {
        return ($this->times[$said] ?? 0) <= 1;
    }

    /** The number is the same, and no other line could be meant. */
    private function isSure(int $id, int $index): bool
    {
        [$row, $line] = [$this->read[$index], $this->said[$id]];

        return $row->number === $line->number && ($this->isAlone($row->place) || $row->what === $line->what && ($row->quantity === $line->quantity || $this->isAlone("{$row->place}|{$row->what}")));
    }

    /** What was received and used is counted in the unit of the line and kept in its building, so another unit or building is another line. */
    private function suits(int $index, int $id): bool
    {
        return isset($this->said[$id]) && $this->said[$id]->measure === $this->read[$index]->measure;
    }

    public function line(int $index): ?EstimateLine
    {
        $id = $this->pairs[$index] ?? null;

        return $id === null ? null : $this->lines[$id] ?? $this->gone[$id];
    }

    public function isCertain(int $index): bool
    {
        return isset($this->certain[$index]);
    }

    /** There are several lines of this name, and nothing but the number and the quantity says which one it is. */
    public function isGuess(int $index): bool
    {
        [$row, $id] = [$this->read[$index], $this->pairs[$index] ?? null];

        return $id !== null && ! isset($this->certain[$index]) && ! isset($this->chosen[$index]) && ! $this->isAlone($row->place)
            && ! ($row->what === $this->said[$id]->what && $this->isAlone("{$row->place}|{$row->what}"));
    }

    public function code(int $index): string
    {
        return EstimateLine::codeOf($this->rows[$index]['site'], $this->rows[$index]['seq']);
    }

    /**
     * What will stand in the estimate. An empty price in the file means "as it is now": a price is taken away on its own page.
     * A line that was taken out before the contract was never agreed on, so its sale price can only come from the file. The volume of a line that stays is that of the line.
     *
     * @return array<string, ?string>
     */
    public function after(int $index): array
    {
        if (isset($this->after[$index])) {
            return $this->after[$index];
        }
        $row = [];
        foreach (self::FIELDS as $field => $name) {
            $row[$field] = $this->rows[$index][$field];
        }
        if ($line = $this->line($index)) {
            $row['purchase_price'] ??= $line->purchase_price;
            $row['labor_price'] ??= $line->labor_price;
            if ($this->isAgreed($line)) {
                $row['sale_price'] = $line->sale_price;
            } elseif (! $this->agreed) {
                $row['sale_price'] ??= $line->sale_price;
            }
            if (isset($this->staying()[$line->id])) {
                $row['quantity'] = $line->quantity;
            }
        }

        return $this->after[$index] = $row;
    }

    /** The sale price of a line that has been in the estimate since the contract does not change. */
    private function isAgreed(EstimateLine $line): bool
    {
        return $this->agreed && (! $line->isRemoved() || $line->removed_in > (int) $this->estimate->agreed_version);
    }

    /**
     * Lines that the file leaves out, or of which it wants 0 m² and the estimate has more, which means the same: how much of each is done, or of its material used, whichever is more. That has to be paid for, so it stays in what was signed.
     * Before the contract nobody asks.
     *
     * @return array<int, BigDecimal> by line
     */
    public function held(): array
    {
        if ($this->held === null) {
            $wanted = array_filter($this->pairs, fn (int $id, int $index) => ! BigDecimal::of($this->rows[$index]['quantity'])->isZero() || $this->line($index)->plan()->isZero(), ARRAY_FILTER_USE_BOTH);
            [$project, $ids] = [$this->estimate->project, $this->frozen ? $this->lines->except(array_values($wanted))->modelKeys() : []];
            [$done, $used, $none] = [ChangeCheck::done($project, $ids), ChangeCheck::used($project, $ids), BigDecimal::zero()];
            $this->held = array_combine($ids, array_map(fn (int $id) => BigDecimal::max($done[$id] ?? $none, $used[$id] ?? $none), $ids));
        }

        return $this->held;
    }

    /**
     * Those of them of which nothing can go any more. The file has nothing to say about such a line: it stays as it is, with this number. Where the file gives its number to another line, it gets the next one that nobody has had.
     *
     * @return array<int, string> by line
     */
    public function staying(): array
    {
        if ($this->staying === null) {
            $this->staying = [];
            $lines = $this->lines->only(array_keys(array_filter($this->held(), fn (BigDecimal $held, int $id) => $held->isPositive() && $held->isGreaterThanOrEqualTo($this->lines[$id]->plan()), ARRAY_FILTER_USE_BOTH)));
            [$given, $taken, $last] = [array_flip($this->pairs), [], []];
            foreach ($lines->isEmpty() ? [] : [...array_map(fn (array $row) => [$row['site'], $row['seq']], $this->rows), ...$this->lines->concat($this->gone)->map(fn (EstimateLine $line) => [$line->site->code, $line->seq])] as [$site, $seq]) {
                $last[$site] = max($last[$site] ?? 0, (int) $seq);
            }
            foreach ($lines->isEmpty() ? [] : array_keys($this->rows) as $index) {
                $taken[$this->code($index)] = true;
            }
            foreach ($lines as $line) {
                $this->staying[$line->id] = match (true) {
                    isset($given[$line->id]) => $this->rows[$given[$line->id]]['seq'],
                    isset($taken[$line->code()]) => (string) ++$last[$line->site->code],
                    default => $line->seq,
                };
            }
        }

        return $this->staying;
    }

    /** @return array<int, string> those of them that the file does not have at all, with their numbers */
    public function left(): array
    {
        return array_diff_key($this->staying(), array_flip($this->pairs));
    }

    /** @return array<string, array{?string, ?string}> what the line says now and what it will say, by field */
    public function differences(int $index): array
    {
        if (! isset($this->differences[$index])) {
            [$line, $found] = [$this->line($index), []];
            foreach ($this->after($index) as $field => $value) {
                if ((string) $line->$field !== (string) $value && Text::clean($line->$field) !== Text::clean($value)) {
                    $found[$field] = [$line->$field, $value];
                }
            }
            $this->differences[$index] = $found;
        }

        return $this->differences[$index];
    }

    /** The sale price that the file has and the contract does not. */
    public function refusedPrice(int $index): ?string
    {
        [$price, $line] = [$this->rows[$index]['sale_price'], $this->line($index)];

        return $price !== null && $line && $this->isAgreed($line) && $price !== $line->sale_price ? $price : null;
    }

    private function kind(int $index): string
    {
        $line = $this->line($index);

        return match (true) {
            $line === null => 'added',
            $line->isRemoved() => 'returned',
            $line->code() !== $this->code($index) => 'renumbered',
            $this->differences($index) !== [] => 'changed',
            $this->refusedPrice($index) !== null => 'refused',
            default => 'same',
        };
    }

    /** @return list<int> in the order of the file. They are sorted once: a page asks for these lists several times */
    private function ofKind(string $kind): array
    {
        if ($this->kinds === null) {
            $this->kinds = [];
            foreach (array_keys($this->rows) as $index) {
                $this->kinds[$this->kind($index)][] = $index;
            }
        }

        return $this->kinds[$kind] ?? [];
    }

    /** @return array<int> rows whose line keeps its number and says something else now */
    public function changed(): array
    {
        return $this->ofKind('changed');
    }

    /** @return array<int> rows that have nothing new but a sale price, and that one the contract does not let in */
    public function refused(): array
    {
        return $this->ofKind('refused');
    }

    /** @return array<int> rows whose line gets another number */
    public function renumbered(): array
    {
        return $this->ofKind('renumbered');
    }

    /** @return array<int> rows whose line says the same as before */
    public function same(): array
    {
        return $this->ofKind('same');
    }

    /** @return array<int> rows whose line was taken out earlier and is in the estimate again */
    public function returned(): array
    {
        return $this->ofKind('returned');
    }

    /** @return array<int> rows that no line stands for */
    public function added(): array
    {
        return $this->ofKind('added');
    }

    /** @return Lines<int, EstimateLine> lines that the file does not have, without those that stay in any case */
    public function removed(): Lines
    {
        return $this->lines->except([...array_values($this->pairs), ...array_keys($this->left())]);
    }

    /** @return list<int> rows whose line gets another volume, in the order of the file */
    public function volumes(): array
    {
        $found = array_filter([...$this->changed(), ...$this->renumbered()], fn (int $index) => isset($this->differences($index)['quantity']));
        sort($found);

        return $found;
    }

    /** It says something else than what was signed. So it is not saved: these differences become a request, see App\Support\Change\ChangeFile. */
    public function needsRequest(): bool
    {
        return $this->frozen && ($this->added() !== [] || $this->returned() !== [] || $this->removed()->isNotEmpty() || $this->volumes() !== []);
    }

    /** It says something about the lines besides that: names, numbers, what the purchase and the labour cost. Nobody has to agree to it, and it waits for the next version. */
    public function hasMore(): bool
    {
        $isMore = fn (int $index) => array_diff_key($this->differences($index), ['quantity' => true, 'sale_price' => true]) !== [];

        return $this->renumbered() !== [] || array_filter([...$this->changed(), ...$this->returned()], $isMore) !== [];
    }

    /** @return list<int> lines of which the estimate has less from now on, or nothing any more */
    public function smaller(): array
    {
        $less = array_filter($this->pairs, fn (int $id, int $index) => $this->line($index)->plan()->isGreaterThan($this->after($index)['quantity']), ARRAY_FILTER_USE_BOTH);

        return [...$this->removed()->modelKeys(), ...$less];
    }

    /** The file says just what is here already. Another order or a price that the contract does not let in changes nothing. */
    public function isEmpty(): bool
    {
        return $this->added() === [] && $this->returned() === [] && $this->removed()->isEmpty() && $this->renumbered() === [] && $this->changed() === [];
    }

    public function before(): Totals
    {
        return Totals::sum(Totals::parts([$this->estimate->project_id])->where('estimate_id', $this->estimate->id));
    }

    public function total(): Totals
    {
        return Totals::ofRows([...array_map(fn (int $index) => (object) $this->after($index), array_keys($this->rows)), ...array_map(fn (int $id) => (object) $this->lines[$id]->getAttributes(), array_keys($this->left()))]);
    }

    /** @return list<string> what has been done on this line, in words */
    public function operations(EstimateLine $line): array
    {
        $this->operations ??= Estimates::operations([...$this->lines->modelKeys(), ...$this->gone->modelKeys()]);

        return array_values($this->operations[$line->id] ?? []);
    }

    /**
     * Former lines that this row could be, of the same building and unit: those that no row stands for, and those of the same name even if
     * another row has them now, so that two can be exchanged. The likeliest come first.
     *
     * @return Collection<int, EstimateLine>
     */
    public function offers(int $index): Collection
    {
        [$row, $own] = [$this->read[$index], $this->pairs[$index] ?? null];
        $words = Text::words("{$this->rows[$index]['name']} {$this->rows[$index]['spec']}");
        $likeness = fn (int $id) => ($this->said[$id]->number === $row->number ? 100 : 0) + count(array_intersect($words, $this->wordsOf($id)));

        return collect([...$this->free()[$row->measure] ?? [], ...$this->alike()[$row->place] ?? []])->unique()->reject($own)
            ->sortByDesc($likeness)->take(self::OFFERED)->when($own, fn (Collection $ids) => $ids->prepend($own))->map(fn (int $id) => $this->lines[$id] ?? $this->gone[$id])->values();
    }

    /** What a person has to know about a former line before choosing it for this row. */
    public function remark(int $index, EstimateLine $former): string
    {
        $row = array_search($former->id, $this->pairs, true);

        return match (true) {
            $row === $index => '',
            $row !== false => " (indi {$this->code($row)} ilə bağlıdır)",
            $former->isRemoved() => " (versiya {$former->removed_in} ilə çıxarılıb)",
            default => '',
        };
    }

    /** Rows that may be a former line although the system does not see it. What was taken out long ago is offered too, but nobody is called to look at it every time. */
    public function doubtful(): int
    {
        return count(array_filter($this->added(), function (int $index) {
            $first = $this->free()[$this->read[$index]->measure][0] ?? null;

            return $first !== null && ! isset($this->chosen[$index]) && (isset($this->lines[$first]) || $this->gone[$first]->removed_in === $this->estimate->version);
        }));
    }

    /** @return int rows for which the system has only guessed the line */
    public function guesses(): int
    {
        return count(array_filter([...$this->changed(), ...$this->refused(), ...$this->renumbered(), ...$this->returned()], $this->isGuess(...)));
    }

    /** @return array<string, list<int>> the present lines first, then those that were taken out earlier and have papers, the last ones first */
    private function free(): array
    {
        if ($this->free === null) {
            $this->free = [];
            $gone = $this->gone->except(array_values($this->pairs))->filter(fn (EstimateLine $line) => $this->operations($line) !== []);
            foreach ([...$this->removed()->modelKeys(), ...$gone->modelKeys()] as $id) {
                $this->free[$this->said[$id]->measure][] = $id;
            }
        }

        return $this->free;
    }

    private function alike(): array
    {
        return $this->alike ??= self::told(array_diff_key($this->said, array_flip(array_intersect_key($this->pairs, $this->certain))), []);
    }

    /** @return list<string> */
    private function wordsOf(int $id): array
    {
        $line = $this->lines[$id] ?? $this->gone[$id];

        return $this->words[$id] ??= Text::words("{$line->name} {$line->spec}");
    }

    /**
     * What a person has chosen on the page, together with what was chosen before.
     *
     * @param  array<int|string, mixed>  $typed  row => line, or 0 for a new one
     * @return array<int, int>
     */
    public function choose(array $typed): array
    {
        [$chosen, $problems] = [$this->chosen, []];
        foreach ($typed as $index => $id) {
            if (! isset($this->rows[$index]) || $this->isCertain($index)) {
                continue;
            }
            $id = ctype_digit((string) $id) ? (int) $id : 0;
            if ($id === ($this->pairs[$index] ?? 0)) {
                continue;
            }
            if ($id && ! $this->suits($index, $id)) {
                $problems["links.{$index}"] = 'Bu mövqe artıq dəyişib. Yenidən seçin.';
            } else {
                $chosen[$index] = $id;
            }
        }
        foreach (array_keys(array_filter($chosen)) as $index) {
            if (count(array_keys($chosen, $chosen[$index], true)) > 1 && isset($typed[$index])) {
                $line = $this->lines[$chosen[$index]] ?? $this->gone[$chosen[$index]];
                $problems["links.{$index}"] = "{$line->code()} iki sətirdə seçilib. Hər əvvəlki mövqeni yalnız bir dəfə seçmək olar.";
            }
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }

        return $chosen;
    }

    /** @return list<string> what has to be corrected in the file before it can take the place of the present version */
    public function problems(): array
    {
        $problems = [];
        $vat = $this->info['vat'];
        if (in_array($vat, Estimate::VAT, true) && $vat !== $this->estimate->vat) {
            $problems[] = "Bu smetanın qiymətləri “{$this->estimate->vat}”, faylda isə “{$vat}” yazılıb. Qiymətləri eyni qaydada yazın.";
        }
        if ($this->needsRequest()) {
            // A price that is missing yet is asked for in the request, and the kind of a line stays as it is.
            return $problems;
        }
        foreach ($this->estimate->project->isTender() ? [] : array_keys($this->rows) as $index) {
            if ($this->after($index)['sale_price'] === null) {
                $problems[] = "{$this->code($index)} {$this->rows[$index]['name']}: ".(isset($this->pairs[$index]) ? 'bu mövqe müqavilədə yoxdur. Onun satış qiymətini faylda yazın.' : 'yeni mövqenin satış qiyməti yazılmayıb. Bu, əvvəlki mövqedirsə, onu aşağıda seçin.');
            }
        }
        foreach (array_keys($this->pairs) as $index) {
            $line = $this->line($index);
            if ($this->rows[$index]['kind'] === 'work' && $line->kind !== 'work' && $done = array_intersect($this->operations($line), Estimates::WITH_MATERIAL)) {
                $problems[] = "{$this->code($index)} {$line->name}: bu mövqe üzrə material əməliyyatları var (".implode(', ', $done).'). Onun növü “İş” ola bilməz.';
            }
        }

        return $problems;
    }

    /** @return array<string, string> buildings that the project does not have yet, by code */
    public function newSites(): array
    {
        return array_diff_key($this->sites, $this->estimate->project->sites->mapWithKeys(fn (Site $site) => [$site->code => true])->all());
    }

    /** A mark of what the person has looked at: the lines as they were, the file, what stands for what and how much of a line can go. */
    public function mark(): string
    {
        return seen([$this->estimate->version, $this->agreed, $this->frozen, $this->lines->map(fn (EstimateLine $line) => $line->getAttributes())->values(), $this->rows, $this->pairs, array_map(fn (BigDecimal $held) => qty($held), $this->held())]);
    }

    /** For the journal and the message after saving: who reads it may not know the prices, so there are none here. */
    public function summary(): string
    {
        $counts = ['Dəyişən' => count($this->changed()), 'nömrəsi dəyişən' => count($this->renumbered()), 'yeni' => count($this->added()), 'çıxarılan' => $this->removed()->count()];
        if ($returned = count($this->returned())) {
            $counts['qayıdan'] = $returned;
        }

        return collect($counts)->map(fn (int $count, string $name) => "{$name}: {$count}")->implode(', ');
    }

    /** @return array<int, int> row => line */
    public function pairs(): array
    {
        return $this->pairs;
    }

    public static function said(string $field, ?string $value): string
    {
        return match (true) {
            $field === 'kind' => EstimateLine::KINDS[$value] ?? '',
            $field === 'quantity' => qty($value),
            in_array($field, self::PRICES, true) => $value === null ? ($field === 'sale_price' ? 'yazılmayıb' : 'məlum deyil') : price($value),
            default => $value ?? 'boş',
        };
    }

    public static function more(?string $old, ?string $new): ?string
    {
        $more = $old === null || $new === null ? null : BigDecimal::of($new)->minus($old);

        return $more === null ? null : ($more->isPositive() ? '+' : '').qty($more);
    }
}
