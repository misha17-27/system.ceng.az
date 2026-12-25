<?php

namespace App\Support\Drawing;

use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Support\Text;
use Illuminate\Support\Arr;

/** One row of an Excel table of volumes, while it is being understood: what it says now, and what it said before. See DrawingSheet and DrawingMerge. */
class DrawnRow
{
    /** The cells that a person may change. The planned quantity only stands there to be looked at. */
    public const SAID = ['estimate', 'code', 'site', 'name', 'spec', 'unit', 'drawn', 'place'];

    /** Those of them that say what it is. */
    private const WHAT = ['estimate', 'code', 'site', 'name', 'spec'];

    /** Somebody has written it below the others: the table did not have it when it was taken. */
    private readonly bool $isTyped;

    /** The volume as the row describes it. */
    public ?DrawingLine $line = null;

    /** The line of the estimate that the row names by its code. */
    public ?EstimateLine $work = null;

    /** The volume that it is about, see DrawingLine::root(). Zero if there is none yet, or if nobody can know that. */
    public int $root = 0;

    /** @var list<array{line: int, said: array<string, string>, isOwn?: bool}> what it said when the table was taken, and what it said when it was loaded */
    public array $before = [];

    /** @var ?array{line: int, said: array<string, string>} what this person has seen in it last: what it said when they loaded it, or else when the table was taken */
    public ?array $last = null;

    /**
     * @param  int  $number  in the sheet
     * @param  array<string, string>  $said  by SAID
     * @param  ?array{taken: int, by: int, token: string, root: int, line: int, said: array<string, string>}  $memory  what the system has written about it in the hidden column
     */
    public function __construct(public readonly int $number, public readonly array $said, public ?array $memory)
    {
        $this->isTyped = $memory === null;
    }

    /** A line of the estimate that the document says nothing about, or a volume that somebody has cleared. */
    public function isBlank(): bool
    {
        return $this->said['drawn'] === '' && ($this->said['code'] !== '' || ! $this->isTyped || implode('', $this->said) === '');
    }

    /** A row that says what it said when the table was taken, or when it was loaded, changes nothing in the document. It may be an older copy of the file. */
    public function isTouched(): bool
    {
        return ! in_array($this->said, array_column($this->before, 'said'), true);
    }

    /** Whether somebody has written something new in any of these cells. */
    public function says(string ...$fields): bool
    {
        return $this->isTouched() && Arr::only($this->last['said'] ?? [], $fields) !== Arr::only($this->said, $fields);
    }

    /** Which line of the estimate this code meant when the row had it before. The estimate may have given it to another one since. Null if the code is new here, and zero if it meant nothing. */
    public function meant(): ?int
    {
        $code = fn (array $said) => Arr::only($said, ['estimate', 'code']);

        return Arr::first([...$this->last ? [$this->last] : [], ...$this->before], fn (array $then) => $code($then['said']) === $code($this->said))['line'] ?? null;
    }

    /** Whether it calls the volume otherwise now. Next to a code stands the mark of that line, and that says nothing about the volume. */
    public function saysName(): bool
    {
        return $this->work ? $this->says('name') : $this->says('name', 'spec');
    }

    /** The volume that it is about has another name now, another sheet or another unit: some other row may say the same. */
    public function isMoved(): bool
    {
        return $this->root !== 0 && ($this->says('unit') || $this->says('place') || $this->says('estimate', 'code') || $this->saysName() || ! $this->work && $this->says('site'));
    }

    /** Whether this is what it says of the volume. */
    public function shows(DrawingLine $line): bool
    {
        return self::isLike($line, $this->said, $this->said['code'] !== '');
    }

    /** Whether it has shown the volume like this before: when the table was taken, or when this person loaded it. */
    public function knew(DrawingLine $line): bool
    {
        return Arr::first($this->before, fn (array $then) => self::isLike($line, $then['said'], $then['line'] !== 0)) !== null;
    }

    /** @param bool $isCoded next to a code stands the building of that line, and whoever leaves the name or the unit empty there means those of the line */
    private static function isLike(DrawingLine $line, array $said, bool $isCoded): bool
    {
        [$name, $unit] = [Text::clean($line->name), Text::clean($line->unit)];

        return ($line->quantity ?? DrawingSheet::UNREAD) === $said['drawn'] && Text::clean($line->place) === $said['place']
            && ($unit === $said['unit'] || $isCoded && $said['unit'] === '')
            && ($isCoded || mb_strtoupper($line->site->code) === $said['site'])
            // A volume that has lost its line takes the mark of that line along.
            && (in_array($name, [$said['name'], EstimateLine::marked($said['name'], $said['spec'])], true) || $isCoded && $said['name'] === '');
    }

    /** @return array{int, list<string>, int, int} what is kept for the next time that this table is loaded: the line of the estimate that it names, what it says, and where the row is from, see recall() */
    public function kept(): array
    {
        return [$this->work->id ?? 0, array_values($this->said), $this->memory && ! $this->memory['root'] ? $this->memory['line'] : 0, $this->memory ? 0 : $this->number];
    }

    /**
     * A row was loaded, and now it says something else. If only one thing in it is another one, somebody has corrected it.
     * With another sheet, or with more that is new, it may as well be the next volume in the place of the former one, and that one must not get lost.
     */
    private static function isCorrected(array $now, array $then): bool
    {
        $things = array_unique(array_map(fn (string $field) => $field === 'estimate' ? 'code' : $field, array_keys(array_diff_assoc($now, $then))));

        return ! array_diff($things, ['drawn', 'unit']) || count($things) === 1 && (! in_array('place', $things, true) || $now['place'] === '' || $then['place'] === '');
    }

    /** @param array{root: int, memory: ?array, isMade: bool, states: list<array{line: int, said: array<string, string>, isOwn?: bool}>} $thing */
    private function become(array $thing): void
    {
        [$this->root, $this->memory] = [$thing['root'], $thing['memory']];
        // What a colleague has loaded from a copy of this table is only known to this one if it says the same.
        $this->before = array_values(array_filter($thing['states'], fn (array $then) => ($then['isOwn'] ?? true) || $then['said'] === $this->said));
        $this->last = Arr::first($this->before, fn (array $then) => $then['isOwn'] ?? false) ?? $this->before[0] ?? null;
    }

    /**
     * Finds out what every row is about, and what it said before. The hidden column says from which volume or from which empty line of the estimate it was taken.
     * When somebody sorts only what is seen, Excel leaves the hidden column where it was, and a row that is copied takes its memory along. A row that somebody has typed in has none.
     *
     * @param  list<self>  $rows  all of them, the empty ones as well
     * @param  list<array{root: int, line: int, said: array<string, string>, from: int, number: int, isOwn: bool}>  $loaded  what was loaded from this table before, see DrawingTable::loaded()
     */
    public static function recall(array $rows, array $loaded): void
    {
        $things = $own = $made = $done = [];
        foreach ($rows as $at => $row) {
            if ($memory = $row->memory) {
                $own[$at] = $id = $memory['root'] ? "volume {$memory['root']}" : "line {$memory['line']}";
                $things[$id] ??= ['root' => $memory['root'], 'memory' => $memory, 'isMade' => false, 'states' => [Arr::only($memory, ['line', 'said'])]];
                $row->memory = null;
            }
        }
        foreach ($loaded as $then) {
            // It was made of an empty line of the estimate, or of a row that somebody has typed in or copied. That one is known by its place in the sheet.
            [$id, $from] = ["volume {$then['root']}", $then['from'] ? "line {$then['from']}" : "row {$then['number']}"];
            $things[$id] ??= ['root' => $then['root'], 'memory' => $things[$from]['memory'] ?? null, 'isMade' => true, 'states' => []];
            $things[$id]['states'][] = $then;
            $made += $then['isOwn'] ? [$from => $id] : [];
        }

        $free = $things;
        $take = function (int $at, string $id) use ($rows, &$free, &$done): void {
            $thing = $free[$id];
            $line = $thing['isMade'] && $thing['memory'] ? "line {$thing['memory']['line']}" : $id;
            $rows[$at]->become(isset($free[$line]) ? $thing : [...$thing, 'memory' => null]);
            $done[$at] = true;
            unset($free[$id], $free[$line]);
        };
        // What is only alike is not compared with what a colleague has loaded.
        $states = fn (string $id, bool $isExact = false) => array_filter($things[$id]['states'], fn (array $then) => $isExact || ($then['isOwn'] ?? true));
        // The one that stands next to it.
        $keep = function (callable $isLike) use ($rows, $own, &$free, &$done, $states, $take): void {
            foreach ($own as $at => $id) {
                if (! isset($done[$at]) && isset($free[$id]) && Arr::first($states($id), fn (array $then) => $isLike($rows[$at]->said, $then['said']))) {
                    $take($at, $id);
                }
            }
        };
        $by = fn (array $fields) => fn (array $said) => Text::key(...array_values(Arr::only($said, $fields)));
        $alike = fn (array $fields) => fn (array $now, array $then) => $by($fields)($now) === $by($fields)($then);
        // Something else stood next to this memory.
        $isStrange = fn (int $at) => isset($own[$at]) && ! Arr::first($states($own[$at]), fn (array $then) => $alike(self::WHAT)($rows[$at]->said, $then['said']));
        // One that stands anywhere.
        $isSorted = false;
        $find = function (callable $key, ?callable $who = null, bool $isExact = false, bool $isMade = false) use ($rows, &$free, &$done, $states, $take, $isStrange, &$isSorted): void {
            $shelf = [];
            foreach (array_reverse($free) as $id => $thing) {
                foreach ($thing['isMade'] && ! $isMade ? [] : $states($id, $isExact) as $then) {
                    $shelf[$key($then['said'])][] = $id;
                }
            }
            foreach ($shelf ? $rows : [] as $at => $row) {
                if (isset($done[$at]) || $who && ! $who($at) || empty($shelf[$name = $key($row->said)])) {
                    continue;
                }
                while (($id = array_pop($shelf[$name])) !== null) {
                    if (isset($free[$id])) {
                        $take($at, $id);
                        $isSorted = $isSorted || $isStrange($at);

                        break;
                    }
                }
            }
        };

        $keep(fn (array $now, array $then) => $now === $then);
        $find(fn (array $said) => implode("\n", $said), isExact: true, isMade: true);
        foreach ($made ? $rows : [] as $at => $row) {
            foreach (["row {$row->number}", $own[$at] ?? ''] as $from) {
                $id = $made[$from] ?? '';
                if (! isset($done[$at]) && isset($free[$id]) && self::isCorrected($row->said, Arr::first($states($id))['said'])) {
                    $take($at, $id);
                }
            }
        }
        // Of a row and its copy, the one where only one thing is another one is the row itself, or else the one on the same sheet.
        $keep(fn (array $now, array $then) => $now['drawn'] !== '' && self::isCorrected($now, $then));
        $nearest = [[...self::WHAT, 'unit', 'place'], [...self::WHAT, 'unit'], self::WHAT];
        array_walk($nearest, fn (array $fields) => $keep($alike($fields)));
        array_walk($nearest, fn (array $fields) => $find($by($fields), $isStrange));
        if ($isSorted) {
            $find($by($nearest[0]), isMade: true);
            array_walk($nearest, fn (array $fields) => $find($by($fields)));
            $keep(fn (array $now, array $then) => $now['code'] !== '' && $alike(['estimate', 'code'])($now, $then) || ($now['code'] === '' || $then['code'] === '') && $alike(['site', 'name'])($now, $then));
            $find($by(array_diff(self::SAID, ['name', 'spec'])));
            $find($by(array_diff(self::SAID, ['estimate', 'code'])));
            // If only one is left over, it is that one, whatever it says now.
            $last = array_filter(array_keys($own), fn (int $at) => ! isset($done[$at]) && $isStrange($at));
            $left = array_filter($free, fn (array $thing) => ! $thing['isMade']);
            if (count($last) === 1 && count($left) === 1 && implode('', $rows[reset($last)]->said) !== '') {
                $take(reset($last), array_key_first($left));
            }
        } else {
            // Whatever it says now, it is the same row. One that is empty may have been moved to another place without the hidden column.
            $keep(fn (array $now) => implode('', $now) !== '');
            $find($by($nearest[0]), isMade: true);
            $keep(fn () => true);
            // Its own volume went to a row that says exactly the same: all the sheets have moved up by one.
            $find($by($nearest[1]), fn (int $at) => isset($own[$at]));
            $find($by($nearest[2]), fn (int $at) => isset($own[$at]));
        }
    }
}
