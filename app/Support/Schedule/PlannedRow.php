<?php

namespace App\Support\Schedule;

use App\Models\EstimateLine;
use App\Models\ScheduleTask;
use App\Support\Text;
use App\Support\Workbook;

/** One row of the schedule in Excel, while it is being understood: what it says now, and what the system knows about it from before. See ScheduleSheet. */
class PlannedRow
{
    /** What is kept about a row when it is loaded, besides its work. */
    public const KEPT = ['number', 'line', 'code', 'shown', 'row', 'look', 'title', 'state'];

    /** By what a row is known again, the surest first. The code has to be the same as well: with another one the row is about another line of the estimate. */
    private const SIGNS = [
        ['own', 'look'], ['look'], ['own', 'shown', 'title'], ['own', 'shown'], ['own', 'title'], ['shown', 'title'], ['title'], ['shown'], ['own'], ['row'],
    ];

    /** The number that a person sees in the first column. */
    public readonly string $shown;

    public readonly string $code;

    private readonly string $title;

    public ?EstimateLine $line = null;

    /** The work that it is about, or null for a new one. */
    public ?ScheduleTask $task = null;

    /** @var array<string, mixed> title, quantity, days, person, executor, previous and terms */
    public array $said = [];

    /** @var list<self> the rows that have to end before it */
    public array $previous = [];

    /**
     * What it was when the table was taken and when the same person loaded it last. Null if it has been typed in or copied since then.
     *
     * @var ?array{task: int, line: int, code: string, own: string, faces: list<array{shown: string, row: int, look: string, title: string, state: string}>}
     */
    public ?array $known = null;

    /** Whoever has filled in the table has seen its work as it is now. */
    public bool $isSeen = false;

    /** @var list<string> */
    public array $problems = [];

    public bool $isChanged = false;

    /**
     * @param  array<string, mixed>  $raw  what stands in the cells
     * @param  array<string, string>  $text  the same as text
     * @param  string  $look  a mark of all that a person can change in it
     * @param  ?array{project: int, taken: int, token: string, number: int, task: int, line: int, code: string, look: string, title: string, state: string}  $memory  what the system has written into the hidden column of the row when the table was taken
     */
    public function __construct(public readonly int $row, public readonly array $raw, public readonly array $text, public readonly string $look, public readonly ?array $memory)
    {
        [$this->shown, $this->code, $this->title] = [$text['number'], mb_strtoupper($text['code']), $text['title']];
    }

    /** Its work by the number that the table remembers, or its own row, less than zero, if there is no work yet. */
    public function key(): int
    {
        return $this->task->id ?? (($this->known['task'] ?? 0) ?: -$this->row);
    }

    /** Whoever leaves the name empty means the line of the estimate. */
    public function title(): string
    {
        return $this->title !== '' ? $this->title : (string) $this->line?->name;
    }

    /** A line of the estimate that nobody has planned yet. */
    public function isBlank(): bool
    {
        return $this->text['starts_on'] === '' && $this->text['ends_on'] === '' && ! ($this->known['task'] ?? 0);
    }

    /** It says what it said when the table was taken or loaded. Whatever has become of its work since then stays as it is. */
    public function isUntouched(): bool
    {
        return ($this->known['task'] ?? 0) !== 0 && in_array($this->look, array_column($this->known['faces'], 'look'), true);
    }

    /** Its work has left the schedule since then. */
    public function isGone(): bool
    {
        return ($this->known['task'] ?? 0) !== 0 && $this->task === null;
    }

    /** Nobody has touched the row, but its work is another one by now, or gone. The row may look like that because somebody has typed the old days in again. @param ?string $now of the work */
    public function isOutdated(?string $now): bool
    {
        $face = collect($this->known['faces'])->firstWhere('look', $this->look);

        return $this->text['starts_on'].$this->text['ends_on'] !== '' && $face['state'] !== $now;
    }

    /** Whether the table has shown the work like this before. */
    public function knew(string $state): bool
    {
        return in_array($state, array_column($this->known['faces'] ?? [], 'state'), true);
    }

    /** Whether it says the same volume and days as this work. */
    public function isFor(ScheduleTask $task): bool
    {
        return Workbook::number($this->raw['quantity'])?->isEqualTo($task->wanted('quantity')) && ScheduleSheet::dayOf($this->raw['starts_on']) === $task->wanted('starts_on')->format('Y-m-d') && ScheduleSheet::dayOf($this->raw['ends_on']) === $task->wanted('ends_on')->format('Y-m-d');
    }

    /** @return list<mixed> what is kept for the next time, by KEPT. One that has no number of its own is known by its place in the sheet. @param string $state of its work, as the person knows it */
    public function kept(string $state): array
    {
        $number = (int) (explode(':', $this->known['own'] ?? ':0')[1] ?? 0);

        return [$number, $this->line->id, $this->code, $this->shown, $number ? 0 : $this->row, $this->look, $this->text['title'], $state];
    }

    /** @param list<string> $signs */
    private static function sign(array $signs, string $code, array $face): ?string
    {
        $said = [$code];
        foreach ($signs as $sign) {
            if (! ($face[$sign] ?? '')) {
                return null;
            }
            $said[] = $sign === 'title' ? Text::plain($face[$sign]) : $face[$sign];
        }

        return implode("\n", $said);
    }

    /**
     * Finds out what every row is about. The hidden column says where a row was taken from. A row that is copied takes it along, and one that is typed in has nothing there.
     * When somebody sorts only what is seen, Excel leaves that column where it was: then the numbers in the first column know better.
     *
     * @param  list<self>  $rows  all of them, the empty ones as well
     * @param  list<array<string, mixed>>  $loaded  what the same person has loaded from the same table before, see kept()
     */
    public static function recall(array $rows, array $loaded): void
    {
        $things = [];
        foreach ($rows as $row) {
            if ($then = $row->memory) {
                $things[$own = "{$then['token']}:{$then['number']}"] ??= ['task' => $then['task'], 'line' => $then['line'], 'code' => $then['code'], 'own' => $own, 'faces' => [[...$then, 'shown' => (string) $then['number'], 'row' => 0]]];
            }
        }
        foreach ($loaded as $index => $then) {
            $own = "{$then['token']}:{$then['number']}";
            $id = isset($things[$own]) ? $own : "+{$index}";
            $things[$id] = ['task' => $then['task'], 'line' => $then['line'], 'code' => $then['code'], 'own' => $things[$id]['own'] ?? '', 'faces' => [$then, ...$things[$id]['faces'] ?? []]];
        }

        $says = fn (self $row, array $thing) => $thing['code'] === $row->code && in_array($row->look, array_column($thing['faces'], 'look'), true);
        $isSorted = false;
        foreach ($rows as $row) {
            [$own, $other] = $row->memory ? [$things["{$row->memory['token']}:{$row->memory['number']}"], $things["{$row->memory['token']}:{$row->shown}"] ?? null] : [null, null];
            $isSorted = $isSorted || $other && $own !== $other && ($own['code'] !== $row->code && $other['code'] === $row->code || ! $says($row, $own) && $says($row, $other));
        }

        foreach (self::SIGNS as $signs) {
            if ($isSorted && in_array('own', $signs, true)) {
                continue;
            }
            $shelf = [];
            foreach ($things as $id => $thing) {
                foreach ($thing['faces'] as $face) {
                    $shelf[self::sign($signs, $thing['code'], ['own' => $thing['own'], ...$face]) ?? ''][] = $id;
                }
            }
            foreach ($rows as $row) {
                $sign = $row->known ? null : self::sign($signs, $row->code, ['own' => $row->memory ? "{$row->memory['token']}:{$row->memory['number']}" : '', 'shown' => $row->shown, 'row' => $row->row, 'look' => $row->look, 'title' => $row->text['title']]);
                foreach ($sign === null ? [] : $shelf[$sign] ?? [] as $id) {
                    if (isset($things[$id])) {
                        $row->known = $things[$id];
                        unset($things[$id]);

                        break;
                    }
                }
            }
        }
    }
}
