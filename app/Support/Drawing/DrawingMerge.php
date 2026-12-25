<?php

namespace App\Support\Drawing;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\User;
use App\Support\Text;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What a filled-in table makes of a document, see DrawingSheet. A row that came from a volume is that volume, whatever was corrected in it, and with the volume stays what was decided about it.
 * Only what somebody has written in a row goes over to its volume. What a colleague has written since the table was taken is not overwritten. Nothing is saved here, see Drawings::load().
 */
class DrawingMerge
{
    private const AGAIN = 'Cədvəli yenidən götürün';

    /** @var list<DrawingLine> volumes that the document does not have yet */
    public array $new = [];

    /** @var list<DrawingLine> */
    public array $changed = [];

    /** @var list<array{string, ?int}> what they were before: in words, and which line of the estimate */
    private array $was = [];

    /** @var Collection<int, DrawingLine> what is deleted */
    public Collection $gone;

    /** @var list<array{row: int, name: string, text: string}> if there is anything, the table cannot be saved */
    public array $problems;

    /** @var Collection<int, DrawingLine> by root: what the document has and the table does not */
    private Collection $rest;

    /** When the table was taken. Null if it has lost its hidden column, and then nobody knows what is newer. */
    private readonly ?int $taken;

    /** Whoever has taken it, if that is known. */
    private readonly ?int $by;

    /** @var array<int, true> by root: what this person has made with this table */
    private readonly array $made;

    /** @var list<array{DrawnRow, DrawingLine}> the rows that say something new, and what they are about now */
    private array $written = [];

    /** How many volumes are otherwise now than rows that nobody has touched. */
    private int $passed = 0;

    private bool $drops = false;

    /**
     * @param  array{rows: list<DrawnRow>, problems: list<array{row: int, name: string, text: string}>, taken: ?int, by: ?int, tokens: list<string>, made: list<int>}  $table  as DrawingSheet::read() returns it
     * @param  bool  $only  what the table does not have will be deleted, see dropRest()
     */
    public function __construct(Drawing $drawing, array $table, bool $only, private readonly User $user)
    {
        ['rows' => $rows, 'problems' => $this->problems, 'taken' => $this->taken, 'by' => $this->by] = $table;
        $this->gone = new Collection;
        $this->rest = $drawing->lines()->with(['estimateLine', 'user', 'site'])->get()->toBase()->keyBy(fn (DrawingLine $line) => $line->root());
        $this->made = array_fill_keys($table['made'], true);
        // With its code a row says which line of the estimate it is, whatever it is called.
        $wanted = array_map(fn (DrawnRow $row) => self::names($row->line, $row->line->estimate_line_id, $row->work === null), $rows);
        $pairs = $this->pair($rows, $wanted);

        // What stays where it was keeps its place. Whatever is new or has moved has to find a free one: one position stands on one sheet once.
        $held = [];
        foreach ($pairs as $at => $line) {
            if (! $rows[$at]->isMoved()) {
                $held += array_fill_keys($wanted[$at], self::twice($rows[$at])) + $this->held($line);
            }
        }
        foreach ($only ? [] : $this->rest as $line) {
            $held += $this->held($line);
        }
        foreach ($rows as $at => $row) {
            $line = $pairs[$at] ?? null;
            if ($line === null && $row->root !== 0) {
                // It was deleted on the page, and a row that nobody has touched does not bring it back.
                $row->isTouched() ? $this->refuse($row, 'Bu cədvəl götürüləndən sonra bu həcm sənəddən silinib. '.self::AGAIN) : $this->passed++;

                continue;
            }
            if ($line === null || $row->isMoved()) {
                if ($known = Arr::first($wanted[$at], fn (string $name) => isset($held[$name]))) {
                    $this->refuse($row, $held[$known]);

                    continue;
                }
                $held += array_fill_keys($wanted[$at], self::twice($row));
            }
            if ($line) {
                $this->correct($row, $line);
            } else {
                $this->written[] = [$row, $this->new[] = $row->line];
            }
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

    /** @return list<string> the same for a volume of the document */
    private static function called(DrawingLine $line): array
    {
        return self::names($line, $line->is_part ? null : $line->planned()?->id);
    }

    private static function twice(DrawnRow $row): string
    {
        return "Bu mövqe həmin vərəq üçün artıq yazılıb ({$row->number}-ci sətir)";
    }

    /** @return array<string, string> what nothing else can be called, and what is said about that */
    private function held(DrawingLine $line): array
    {
        return array_fill_keys(self::called($line), "Bu mövqe həmin vərəq üçün sənəddə artıq yazılıb: {$line->about()}. ".self::AGAIN);
    }

    /**
     * The volume of each row: the one that it came from, or else one that is called the same.
     *
     * @param  list<DrawnRow>  $rows
     * @param  list<list<string>>  $wanted  by row
     * @return array<int, DrawingLine> by row
     */
    private function pair(array $rows, array $wanted): array
    {
        $pairs = $holders = [];
        foreach ($rows as $at => $row) {
            if ($row->root !== 0 && $line = $this->rest->pull($row->root)) {
                $pairs[$at] = $line;
            }
        }
        foreach ($this->rest as $root => $line) {
            foreach (self::called($line) as $name) {
                $holders[$name][] = $root;
            }
        }
        foreach ($rows as $at => $row) {
            $alike = $row->root === 0 ? array_merge(...array_map(fn (string $name) => $holders[$name] ?? [], $wanted[$at])) : [];
            if (($root = Arr::first($alike, fn (int $root) => $this->rest->has($root))) !== null) {
                $pairs[$at] = $this->rest->pull($root);
            }
        }

        return $pairs;
    }

    private function correct(DrawnRow $row, DrawingLine $line): void
    {
        if (! $row->isTouched()) {
            $this->passed += (int) ! $row->shows($line);

            return;
        }
        [$said, $before, $linked, $isKnown] = [$row->line, $line->about(), $line->estimate_line_id, ! $this->isNewer($line) || $row->knew($line)];
        if ($row->says('drawn')) {
            $line->quantity = $said->quantity;
        }
        // One that was found by its name, its unit and its sheet has them already.
        if ($row->before) {
            $line->fill([...$row->says('unit') ? ['unit' => $said->unit] : [], ...$row->says('place') ? ['place' => $said->place] : [], ...$row->saysName() ? ['name' => $said->name] : []]);
            // A volume of one building may be planned in another one, and then the row shows the building of the estimate.
            if (! $row->work && $row->says('site')) {
                $line->site_id = $said->site_id;
            }
            if ($row->says('estimate', 'code') && ! $this->relink($row, $line)) {
                $this->refuse($row, 'Bu cədvəl götürüləndən sonra bu həcm smetanın başqa mövqeyi ilə tutuşdurulub: '.mb_substr($line->estimateLine->name, 0, 60).'. '.self::AGAIN);

                return;
            }
        }
        if ($row->work && ! $line->is_part && $line->estimate_line_id === $row->work->id && $line->isDirty()) {
            // With its code a row says which line it is, whatever it is called.
            $line->is_found = false;
        }
        if ($line->isDirty() && ! $isKnown && ! $this->isOwn($row, $line)) {
            $this->refuse($row, match (true) {
                $this->taken === null => "Sənəddə bu, başqa cür yazılıb: {$before}. Cədvəldə gizli “Sistem” sütunu yoxdur, ona görə hansının doğru olduğu bilinmir. ".self::AGAIN,
                $line->user_id === $this->user->id => "Bu cədvəl götürüləndən sonra siz bunu yazmısınız: {$before}. ".self::AGAIN,
                default => "Bu cədvəl götürüləndən sonra {$line->user->full_name} bunu yazıb: {$before}. ".self::AGAIN,
            });

            return;
        }
        $this->written[] = [$row, $line];
        if ($line->isDirty()) {
            $this->changed[] = $line;
            $this->was[] = [$before, $linked];
        }
    }

    /**
     * Somebody has written another code in the row, or has taken it away.
     *
     * @return bool false if a colleague has said since that it is a third line
     */
    private function relink(DrawnRow $row, DrawingLine $line): bool
    {
        $before = array_column($row->before, 'line');
        $isKnown = in_array($line->estimate_line_id, $before, true);
        if (! $row->work) {
            // The estimate may have given the line another number since. What a colleague has found out in the meantime stays.
            $isIt = $isKnown || ! $line->is_part && $line->estimateLine && EstimateLine::findMany($before)->contains(fn (EstimateLine $was) => EstimateLine::full($was) === EstimateLine::full($line->estimateLine));
            if ($isIt && ! $line->is_part) {
                $line->detach();
            }

            return true;
        }
        if (! $line->is_part && $line->estimate_line_id === $row->work->id) {
            return true;
        }
        if ($line->planned() && ! $line->is_part && ! $line->is_found && ! $isKnown) {
            return false;
        }
        $line->attach($row->work);

        return true;
    }

    private function refuse(DrawnRow $row, string $text): void
    {
        $this->problems[] = ['row' => $row->number, 'name' => $row->line->name, 'text' => $text];
    }

    private function isNewer(DrawingLine $line): bool
    {
        return $this->taken === null || $line->written_at->getTimestamp() >= $this->taken;
    }

    /** The person has written it on the page since, and the table is their own as well: they know of both. */
    private function isOwn(DrawnRow $row, DrawingLine $line): bool
    {
        return $line->user_id === $this->user->id && ($this->by === $this->user->id || Arr::first($row->before, fn (array $then) => $then['isOwn'] ?? false));
    }

    /** What the table does not have goes away. */
    public function dropRest(): void
    {
        // It was written after the table was taken, so whoever has filled the table in may not know of it.
        $unknown = $this->rest->first(fn (DrawingLine $line, int $root) => $this->isNewer($line) && ($line->user_id !== $this->user->id || $this->by !== $this->user->id && ! isset($this->made[$root])));
        if ($unknown) {
            throw ValidationException::withMessages(['project' => ($this->taken === null ? 'Cədvəldə gizli “Sistem” sütunu yoxdur, ona görə sənəddəki həcmlərin ondan sonra yazılıb-yazılmadığı bilinmir' : 'Bu cədvəl götürüləndən sonra sənəddə yazılmış həcm cədvəldə yoxdur')
                .": {$unknown->about()}. Heç nə silinmədi: cədvəli yenidən götürün və həcmləri oraya yazın."]);
        }
        [$this->gone, $this->rest, $this->drops] = [$this->rest, new Collection, true];
    }

    /** @return list<string> the changed ones in words, as they were and as they are now. Which line of the estimate it is, is only said if that has changed */
    public function corrections(): array
    {
        $moved = array_filter(array_keys($this->was), fn (int $at) => $this->was[$at][1] !== $this->changed[$at]->estimate_line_id);
        $ids = array_filter(array_merge(...array_map(fn (int $at) => [$this->was[$at][1], $this->changed[$at]->estimate_line_id], $moved)));
        $codes = EstimateLine::with('site')->whereNull('removed_in')->whereIntegerInRaw('id', $ids)->get()->mapWithKeys(fn (EstimateLine $line) => [$line->id => $line->code()]);
        $say = fn (int $at, string $about, ?int $line) => $about.(in_array($at, $moved, true) ? ' ('.($codes[$line ?? 0] ?? 'smetada yoxdur').')' : '');

        return array_map(fn (int $at) => $say($at, ...$this->was[$at]).' → '.$say($at, $this->changed[$at]->about(), $this->changed[$at]->estimate_line_id), array_keys($this->was));
    }

    /** @return array<int, array{int, list<string>, int, int}> what the rows have said this time, see DrawingTable::keep(). The new volumes must have their numbers by now */
    public function memories(): array
    {
        $memories = [];
        foreach ($this->written as [$row, $line]) {
            $memories[$line->root()] = $row->kept();
        }

        return $memories;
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

    /** @return list<string> what this person has loaded from this table before, and what it does not have any more. Perhaps somebody has only written it otherwise, and now the document has it twice */
    public function left(): array
    {
        return $this->taken === null ? [] : $this->rest->intersectByKeys($this->made)->map(fn (DrawingLine $line) => $line->about())->values()->all();
    }

    /** What the table would have changed without knowing it. */
    public function kept(): string
    {
        return $this->passed ? " {$this->passed} həcm bu cədvəl götürüləndən sonra dəyişib və ya silinib, ona toxunulmadı." : '';
    }
}
