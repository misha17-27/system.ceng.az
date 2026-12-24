<?php

namespace App\Support;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What a filled-in table makes of a document, see DrawingSheet: which of its rows is which volume. A volume that is there already stays the same one, and with it
 * stays whatever was decided about it. What a colleague has written since the table was taken is not overwritten. Nothing is saved here, see Drawings::load().
 */
class DrawingMerge
{
    /** @var list<DrawingLine> volumes that the document does not have yet */
    public array $new = [];

    /** @var list<DrawingLine> */
    public array $changed = [];

    /** @var list<string> the changed ones in words: as they were and as they are */
    public array $corrections = [];

    /** @var Collection<int, DrawingLine> what is deleted */
    public Collection $gone;

    /** @var Collection<int, DrawingLine> by root: what the document has and the table does not */
    private Collection $rest;

    /** How many volumes are newer than the table. */
    private int $passed = 0;

    private bool $drops = false;

    /**
     * @param  list<array{row: int, line: DrawingLine, coded: bool, root: int, isTouched: bool, leaves: int, bare: ?string, isElsewhere: bool}>  $rows  as DrawingSheet::read() returns them
     * @param  list<array{row: int, name: string, text: string}>  $problems  what is wrong with other rows of the table; if there is anything, it cannot be saved
     * @param  ?int  $taken  when the table was taken, if that is known
     */
    public function __construct(Drawing $drawing, array $rows, public array $problems, private readonly ?int $taken, private readonly User $user)
    {
        $this->gone = new Collection;
        $this->rest = $drawing->lines()->with(['estimateLine', 'user'])->get()->toBase()->keyBy(fn (DrawingLine $line) => $line->root());
        $names = $this->rest->map(fn (DrawingLine $line) => self::names($line, $line->is_part ? null : $line->planned()?->id))->all();
        // With its code a row says which line of the estimate it is, whatever it is called.
        $wanted = array_map(fn (array $row) => $row['coded'] ? self::names($row['line'], $row['line']->estimate_line_id, false) : self::names($row['line'], $row['line']->estimate_line_id), $rows);
        [$pairs, $called] = self::pair($rows, $wanted, $names);

        $seen = [];
        foreach ($called as $at => $root) {
            foreach ([...$wanted[$at], ...array_slice($names[$root], 1)] as $name) {
                $seen[$name] ??= $rows[$at]['row'];
            }
        }
        foreach ($rows as $at => $row) {
            $root = $pairs[$at] ?? null;
            $isGone = $root === null && $row['root'] !== 0 && ! isset($names[$row['root']]);
            if ($isGone && ! $row['isTouched']) {
                $this->passed++;

                continue;
            }
            if (! isset($called[$at])) {
                // Moved to another sheet, copied or typed in: now it may say what another row says already.
                if ($known = Arr::first($wanted[$at], fn (string $name) => isset($seen[$name]))) {
                    $this->refuse($row, "Bu mövqe həmin vərəq üçün artıq yazılıb ({$seen[$known]}-ci sətir)");

                    continue;
                }
                $seen += array_fill_keys($wanted[$at], $row['row']);
            }
            match (true) {
                $root !== null => $this->correct($row, $this->rest->pull($root)),
                $isGone => $this->refuse($row, 'Siz cədvəli götürəndən sonra bu həcm sənəddən silinib. Cədvəli yenidən götürün'),
                default => $this->new[] = $row['line'],
            };
        }
        usort($this->problems, fn (array $one, array $two) => $one['row'] <=> $two['row']);
    }

    /**
     * What a volume is called by: its name in its building, and the line of the estimate that it speaks of. Both with the unit and the sheet.
     *
     * @return list<string>
     */
    private static function names(DrawingLine $line, ?int $work, bool $isNamed = true): array
    {
        return [
            ...$isNamed ? [Text::key($line->site_id, $line->name, $line->unit, $line->place)] : [],
            ...$work === null ? [] : [Text::key($work, $line->unit, $line->place)],
        ];
    }

    /**
     * First whoever is still called the same. Then those that are called like a volume, for the hidden column does not always move with a row when the table is sorted.
     * What is left is known by its origin: its sheet, its unit or its name has been corrected.
     *
     * @param  list<list<string>>  $wanted  by row
     * @param  array<int, list<string>>  $names  by volume
     * @return array{array<int, int>, array<int, int>} the volume of each row that has one, and those of them that are called the same
     */
    private static function pair(array $rows, array $wanted, array $names): array
    {
        $holders = [];
        foreach ($names as $root => $known) {
            foreach ($known as $name) {
                $holders[$name][] = $root;
            }
        }
        $pairs = $taken = [];
        $find = function (callable $choose) use ($rows, &$pairs, &$taken): void {
            foreach ($rows as $at => $row) {
                $root = isset($pairs[$at]) ? null : $choose($row, $at);
                if ($root !== null) {
                    $pairs[$at] = $root;
                    $taken[$root] = true;
                }
            }
        };
        $isFree = function (int $root) use ($names, &$taken): bool {
            return isset($names[$root]) && ! isset($taken[$root]);
        };
        $find(fn (array $row, int $at) => $isFree($row['root']) && array_intersect($wanted[$at], $names[$row['root']]) ? $row['root'] : null);
        $find(fn (array $row, int $at) => Arr::first(array_merge(...array_map(fn (string $name) => $holders[$name] ?? [], $wanted[$at])), $isFree));
        $called = $pairs;
        $find(fn (array $row) => $isFree($row['root']) ? $row['root'] : null);

        return [$pairs, $called];
    }

    private function correct(array $row, DrawingLine $line): void
    {
        $before = $line->about();
        [$said, $isIts] = [$row['line'], $row['root'] === $line->root()];
        $line->fill($said->only(['unit', 'quantity', 'place']));
        if ($line->name !== $row['bare']) {
            $line->name = $said->name;
        }
        // A volume of one building may be planned in another one, and then the row shows the building of the estimate.
        if (! $row['coded'] && ! ($row['isElsewhere'] && $isIts)) {
            $line->site_id = $said->site_id;
        }
        if ($row['leaves'] && ! $line->is_part && ($isIts || $line->estimate_line_id === $row['leaves'])) {
            $line->detach();
        } elseif ($row['coded'] && ($line->is_part || $line->estimate_line_id !== $said->estimate_line_id)) {
            $line->fill([...DrawingLine::FREE, 'estimate_line_id' => $said->estimate_line_id]);
        } elseif ($row['coded'] && $line->isDirty()) {
            // With its code a row says which line it is, whatever it is called.
            $line->is_found = false;
        }
        if ($line->isClean()) {
            return;
        }
        if (! $row['isTouched']) {
            $this->passed += (int) $this->isNewer($line);
        } elseif ($this->isForeign($line)) {
            $this->refuse($row, "Siz cədvəli götürəndən sonra {$line->user->full_name} bunu yazıb: {$before}. Cədvəli yenidən götürün");
        } else {
            $this->changed[] = $line;
            $this->corrections[] = "{$before} → {$line->about()}";
        }
    }

    private function refuse(array $row, string $text): void
    {
        $this->problems[] = ['row' => $row['row'], 'name' => $row['line']->name, 'text' => $text];
    }

    private function isNewer(DrawingLine $line): bool
    {
        return $this->taken !== null && $line->written_at->getTimestamp() >= $this->taken;
    }

    /** A colleague has written it after the table was taken, so the person who has filled it in does not know of it. */
    private function isForeign(DrawingLine $line): bool
    {
        return $this->isNewer($line) && $line->user_id !== $this->user->id;
    }

    /** What the table does not have goes away. */
    public function dropRest(): void
    {
        if ($this->rest->contains($this->isForeign(...))) {
            throw ValidationException::withMessages(['project' => 'Siz cədvəli götürəndən sonra başqa əməkdaş bu sənəddə həcm yazıb. Heç nə silinmədi: cədvəli yenidən götürün və həcmləri oraya yazın.']);
        }
        [$this->gone, $this->rest, $this->drops] = [$this->rest, new Collection, true];
    }

    public function isEmpty(): bool
    {
        return ! $this->new && ! $this->changed && $this->gone->isEmpty();
    }

    public function said(): string
    {
        return 'Yeni: '.count($this->new).', dəyişən: '.count($this->changed).($this->drops ? ", silinən: {$this->gone->count()}" : '')
            .($this->rest->isEmpty() ? '' : ". Cədvəldə olmayan {$this->rest->count()} həcm olduğu kimi qaldı").'.'.$this->kept();
    }

    /** What the table would have changed without knowing it. */
    public function kept(): string
    {
        return $this->passed ? " {$this->passed} həcm siz cədvəli götürəndən sonra dəyişib və ya silinib, ona toxunulmadı." : '';
    }
}
