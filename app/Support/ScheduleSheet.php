<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTable;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Rules\Amount;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The schedule as a table: the works that are in it already, and every line of the estimate that is not divided between works yet. Only the days are missing. */
class ScheduleSheet
{
    private const SHEET = 'Qrafik';

    private const PEOPLE = 'Əməkdaşlar';

    /** How many rows are read. A row that is not filled in costs nothing but time. */
    private const MAX_ROWS = 20000;

    private const COLUMNS = [
        'number' => ['№', 6], 'code' => ['Kod', 12], 'site' => ['Bina', 22], 'line' => ['Smeta mövqeyi', 44], 'title' => ['İşin adı', 44], 'unit' => ['Vahid', 9], 'planned' => ['Smetada', 12],
        'quantity' => ['Həcm', 12], 'starts_on' => ['Başlama', 13], 'ends_on' => ['Bitmə', 13], 'person' => ['Məsul şəxs', 26], 'executor' => ['İcraçı', 24], 'previous' => ['Əvvəlki işlər (№)', 18],
        'delivery_days' => ['Çatdırılma, gün', 12], 'acceptance_days' => ['Qəbul, gün', 10], 'approval_days' => ['Təsdiq, gün', 10], 'reserve_days' => ['Ehtiyat, gün', 10], 'memory' => ['Sistem', 14],
    ];

    /** A table without these can be read as well. */
    private const OPTIONAL = ['number', 'site', 'line', 'unit', 'planned', 'executor', 'previous', 'delivery_days', 'acceptance_days', 'approval_days', 'reserve_days', 'memory'];

    private const NUMBERS = ['number', 'planned', 'quantity', 'delivery_days', 'acceptance_days', 'approval_days', 'reserve_days'];

    private const DAYS = ['starts_on', 'ends_on'];

    /** What a person fills in. The rest only stands there to be looked at. */
    private const FILLED = ['title', 'quantity', 'starts_on', 'ends_on', 'person', 'executor', 'previous', ...ScheduleMaterial::TERMS];

    /**
     * What the system writes about a row into the hidden column: the project, when the table was taken and a mark of its own, the number of the row, its work and its line of the estimate,
     * the code, what the row said, and how the work stood then. A row that a person has typed in has nothing there.
     */
    private const MEMORY = ['project' => 'int', 'taken' => 'int', 'token' => 'string', 'number' => 'int', 'task' => 'int', 'line' => 'int', 'code' => 'string', 'look' => 'string', 'title' => 'string', 'state' => 'string'];

    /** @var Collection<int, EstimateLine> everything that the estimates of the project have now, by id */
    private readonly Collection $lines;

    /** @var array<string, int> who can answer for a work, by the name in the table */
    private readonly array $people;

    /** @var array<int, ScheduleMaterial> the material that is the line of the work itself, by work */
    private readonly array $own;

    /** @param Collection<int, User> $people */
    public function __construct(private readonly Schedule $schedule, Collection $people)
    {
        $this->lines = EstimateLine::with(['site', 'estimate'])->whereNull('removed_in')->whereIn('estimate_id', $schedule->project->estimates()->reorder()->select('id'))->orderBy('estimate_id')->orderBy('position')->get()->toBase()->keyBy('id');
        $names = $people->countBy(fn (User $user) => $user->full_name);
        $this->people = $people->mapWithKeys(fn (User $user) => [$names[$user->full_name] > 1 ? "{$user->full_name} ({$user->username})" : $user->full_name => $user->id])->all();
        $this->own = ScheduleMaterial::whereNull('quantity')->whereIn('task_id', ScheduleTask::present()->where('project_id', $schedule->project->id)->select('id'))->get()->toBase()->keyBy('task_id')->all();
    }

    public function filename(): string
    {
        return "{$this->schedule->project->code}_is_qrafiki.xlsx";
    }

    public function book(): Spreadsheet
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(self::SHEET);
        foreach (array_values(self::COLUMNS) as $index => [$title, $width]) {
            $sheet->setCellValue([$index + 1, 1], $title);
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $names = $book->createSheet()->setTitle(self::PEOPLE);
        $names->getColumnDimension('A')->setWidth(40);
        foreach (array_keys($this->people) as $index => $name) {
            $names->setCellValueExplicit([1, $index + 1], (string) $name, DataType::TYPE_STRING);
        }
        $tasks = $this->schedule->tasks->reject(fn (ScheduleTask $task) => $task->is_leaving)->groupBy('estimate_line_id');
        $given = $this->schedule->distributed();
        $rows = [];
        foreach ($this->lines as $line) {
            $rows = [...$rows, ...($tasks[$line->id] ?? collect())->map(fn (ScheduleTask $task) => [$task, $line, null])->all()];
            $left = $line->plan()->minus($given[$line->id] ?? 0);
            if ($left->isPositive()) {
                $rows[] = [null, $line, $left];
            }
        }
        $numbers = [];
        foreach ($rows as $index => [$task]) {
            if ($task) {
                $numbers[$task->id] = $index + 1;
            }
        }
        $origin = [$this->schedule->project->id, now()->getTimestamp(), Str::random(20)];
        foreach ($rows as $index => [$task, $line, $left]) {
            $this->write($sheet, $index + 1, $origin, $numbers, $task, $line, $left);
        }
        $this->style($sheet, count($rows) + 1, count($this->people));
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function style(Worksheet $sheet, int $last, int $people): void
    {
        $sheet->getStyle('A1:R1')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '011640']], 'alignment' => ['wrapText' => true, 'vertical' => 'center']]);
        // The columns to fill in. A few empty rows below are for works that somebody adds.
        $last += 50;
        $sheet->getStyle("H2:Q{$last}")->applyFromArray(['fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'FFF7F1']]]);
        $sheet->getStyle("G2:H{$last}")->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle("I2:J{$last}")->getNumberFormat()->setFormatCode('dd.mm.yyyy');
        // Otherwise Excel makes the number three and a half out of "3,5".
        $sheet->getStyle("M2:M{$last}")->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle("C2:E{$last}")->getAlignment()->setWrapText(true);
        $sheet->getStyle("A2:R{$last}")->getAlignment()->setVertical('top');
        if ($people > 0) {
            $list = (new DataValidation)->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setFormula1("'".self::PEOPLE."'!\$A\$1:\$A\${$people}");
            $sheet->setDataValidation("K2:K{$last}", $list);
        }
        $sheet->getColumnDimension('R')->setVisible(false);
        $sheet->freezePane('F2');
        Workbook::forPaper($sheet);
    }

    /**
     * @param  array{int, int, string}  $origin  the project, when the table was taken, and its mark
     * @param  array<int, int>  $numbers  of the rows, by work
     */
    private function write(Worksheet $sheet, int $number, array $origin, array $numbers, ?ScheduleTask $task, EstimateLine $line, ?BigDecimal $left): void
    {
        $day = fn (string $field) => $task ? Date::PHPToExcel($task->wanted($field)->format('Y-m-d')) : null;
        $cells = [
            'number' => $number, 'code' => $line->code(), 'site' => "{$line->site->code} {$line->site->name}", 'line' => $line->name, 'title' => $task->title ?? $line->name, 'unit' => $line->unit, 'planned' => $line->plan(),
            'quantity' => $task ? $task->wanted('quantity') : $left, 'starts_on' => $day('starts_on'), 'ends_on' => $day('ends_on'), 'person' => $task ? array_search($task->responsible_id, $this->people, true) ?: null : null,
            'executor' => $task?->executor, 'previous' => $task ? $task->previous->map(fn (ScheduleTask $before) => $numbers[$before->id] ?? null)->filter()->sort()->implode('; ') : '', ...$this->terms($task),
        ];
        $cells['memory'] = json_encode([...$origin, $number, $task->id ?? 0, $line->id, mb_strtoupper($line->code()), self::look($cells), Text::clean($cells['title']), $task ? $this->state($task) : ''], JSON_UNESCAPED_UNICODE);
        foreach (array_keys(self::COLUMNS) as $index => $field) {
            if (($cells[$field] ?? '') !== '') {
                // Whatever a person has typed stays a text, even if it starts like a formula.
                $isNumber = in_array($field, [...self::NUMBERS, ...self::DAYS], true);
                $sheet->setCellValueExplicit([$index + 1, $number + 1], (string) $cells[$field], $isNumber ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
    }

    /** A mark of what a row says, in whatever way Excel keeps it. @param array<string, mixed> $cells */
    private static function look(array $cells): string
    {
        $said = [];
        foreach (self::FILLED as $field) {
            $text = Text::clean($cells[$field] ?? null);
            $said[] = match (true) {
                in_array($field, self::DAYS, true) => self::dayOf($cells[$field] ?? null) ?? $text,
                in_array($field, self::NUMBERS, true) => Workbook::number($text)?->__toString() ?? $text,
                $field === 'previous' => implode(';', self::numbersOf($text) ?? []) ?: $text,
                default => $text,
            };
        }

        return substr(seen($said), 0, 12);
    }

    /** @return array<string, ?int> of the material that is the line itself. What nobody has said is not written as a zero. */
    private function terms(?ScheduleTask $task): array
    {
        $own = $task ? $this->own[$task->id] ?? null : null;

        return ['delivery_days' => $own?->delivery_days, ...collect(['acceptance_days', 'approval_days', 'reserve_days'])->mapWithKeys(fn (string $term) => [$term => $own?->$term ?: null])->all()];
    }

    /** A mark of what a row can change about a work, as it is now. */
    public function state(ScheduleTask $task): string
    {
        return self::mark($this->standing($task));
    }

    private function standing(ScheduleTask $task): array
    {
        return [
            'title' => $task->title, 'quantity' => box($task->wanted('quantity')), 'starts_on' => $task->wanted('starts_on')->format('Y-m-d'), 'ends_on' => $task->wanted('ends_on')->format('Y-m-d'),
            'responsible_id' => in_array($task->responsible_id, $this->people, true) ? $task->responsible_id : null,
            'executor' => $task->executor, 'previous' => array_values(array_diff($task->previous->modelKeys(), $this->beside($task))), ...$this->terms($task),
        ];
    }

    /** @return list<int> what has to end before this work and does not stand in the table: it is leaving the schedule, or its line has left the estimate */
    public function beside(ScheduleTask $task): array
    {
        return $task->previous->toBase()->pluck('id')->filter(fn (int $id) => ($before = $this->schedule->tasks->get($id)) === null || $before->is_leaving || ! $this->lines->has($before->estimate_line_id))->values()->all();
    }

    private static function mark(array $said): string
    {
        sort($said['previous']);

        return substr(seen(array_map(fn (mixed $value) => is_array($value) ? $value : Text::clean($value), $said)), 0, 12);
    }

    /**
     * The rows as they stand in the file. What they mean depends on the schedule, see understand().
     *
     * @return list<array{row: int, raw: array<string, mixed>, text: array<string, string>}>
     */
    public static function read(string $path): array
    {
        $book = Workbook::open($path, [self::SHEET], self::MAX_ROWS, 'Fayl açılmadı. Bu səhifədən götürdüyünüz Excel cədvəlini (.xlsx) yükləyin.');
        $sheet = $book->getSheetByName(self::SHEET) ?? throw new ImportProblem('“'.self::SHEET.'” vərəqi tapılmadı. Bu səhifədən götürdüyünüz cədvəldən istifadə edin.');
        $titles = array_map(fn (array $column) => $column[0], self::COLUMNS);
        $positions = Workbook::columns($sheet, array_flip(array_map(Text::lower(...), $titles)));
        if ($missing = array_diff_key($titles, $positions, array_flip(self::OPTIONAL))) {
            throw new ImportProblem('Bu sütunlar tapılmadı: '.implode(', ', $missing).'. Cədvəlin başlıqlarını dəyişməyin.');
        }
        $rows = [];
        $last = $sheet->getHighestDataRow();
        for ($number = 2; $number <= $last; $number++) {
            $raw = array_map(fn (int $column) => Workbook::value($sheet, $column, $number), $positions) + array_fill_keys(array_keys(self::COLUMNS), null);
            $text = array_map(Text::clean(...), $raw);
            if (implode('', array_diff_key($text, ['number' => 0])) !== '') {
                $rows[] = ['row' => $number, 'raw' => $raw, 'text' => $text];
            }
        }
        $book->disconnectWorksheets();

        return $rows;
    }

    /**
     * What the rows change in the schedule as it is now. A row without days is a line that nobody has planned yet, and says nothing.
     *
     * @param  User  $user  whoever loads the table: what they have loaded from it before is known
     * @return array{rows: list<PlannedRow>, works: list<PlannedRow>, left: int, problems: list<array{row: int, name: string, text: string}>} all of them, what changes, how many rows say something old about their work, and what is wrong
     */
    public function understand(array $rows, User $user): array
    {
        $all = array_map(fn (array $row) => new PlannedRow($row['row'], $row['raw'], $row['text'], self::look($row['raw']), $this->remembered($row['raw']['memory'])), $rows);
        $memories = collect($all)->pluck('memory')->filter();
        PlannedRow::recall($all, ScheduleTable::loaded($this->schedule->project, $memories->pluck('token')->unique()->values()->all() ?: [''], $user));
        // Which lines had these codes when the table was taken. A newer version of the estimate may have given them to other ones.
        $then = $memories->groupBy('code')->map(fn (Collection $rows) => $rows->pluck('line')->unique()->map(fn (int $id) => $this->lines[$id] ?? null)->filter()->values());
        $codes = $this->lines->groupBy(fn (EstimateLine $line) => mb_strtoupper($line->code()));
        $free = $this->schedule->tasks->reject(fn (ScheduleTask $task) => $task->is_leaving)->all();
        $works = array_values(array_filter($all, fn (PlannedRow $one) => ! $one->isBlank()));
        foreach ($works as $one) {
            $this->findLine($one, $then, $codes);
            $one->task = $free[$one->known['task'] ?? 0] ?? null;
            unset($free[$one->task?->id]);
        }
        // A work is not written twice: neither one that somebody else has written since the table was taken, nor one whose row has lost what the system knew about it.
        $taken = $memories->min('taken') ?? 0;
        foreach ($works as $one) {
            if ($one->line && ! ($one->known['task'] ?? 0)) {
                $one->task = collect($free)->first(fn (ScheduleTask $task) => $task->estimate_line_id === $one->line->id && Text::plain($task->title) === Text::plain($one->title()) && ($task->created_at->getTimestamp() >= $taken || $one->isFor($task)));
                $one->isSeen = $one->task && $one->task->updated_at->getTimestamp() < $taken;
                unset($free[$one->task?->id]);
            }
        }
        $this->fill($works);
        $left = $this->compare($works, $memories->isNotEmpty());
        $problems = [];
        foreach ($works as $one) {
            foreach ($one->problems as $problem) {
                $problems[] = ['row' => $one->row, 'name' => $one->title(), 'text' => $problem];
            }
        }

        return ['rows' => $all, 'left' => $left, 'works' => array_values(array_filter($works, fn (PlannedRow $one) => $one->isChanged)), 'problems' => $problems];
    }

    /** What the system has written about a row into the hidden column. A row that somebody has typed in has nothing there. */
    private function remembered(mixed $text): ?array
    {
        $memory = is_string($text) ? json_decode($text, true) : null;
        if (! is_array($memory) || array_map(get_debug_type(...), $memory) !== array_values(self::MEMORY)) {
            return null;
        }
        $memory = array_combine(array_keys(self::MEMORY), $memory);
        if ($memory['project'] !== $this->schedule->project->id) {
            throw new ImportProblem('Bu cədvəl başqa layihədən götürülüb. Bu layihənin öz cədvəlini götürün və tarixləri oraya yazın.');
        }

        return [...$memory, 'token' => mb_substr($memory['token'], 0, 20)];
    }

    /**
     * What is kept for the next time that the same person loads the same table: a table is often filled in further or corrected.
     *
     * @param  list<PlannedRow>  $rows  all that was in it, and whatever is planned has a work by now
     * @return array<string, array<int, list<mixed>>> by the mark of the table and by work, see ScheduleTable::keep()
     */
    public function memories(array $rows): array
    {
        // A row that was typed in belongs to the table that the others were taken from, even if nothing is planned in them.
        $first = collect($rows)->pluck('memory')->filter()->value('token') ?? '';
        $kept = [];
        foreach ($rows as $one) {
            if ($one->line && $task = $this->schedule->tasks->get($one->task?->id)) {
                // What a colleague has changed in the meantime this person has not seen yet.
                $kept[$one->known['faces'][0]['token'] ?? $one->memory['token'] ?? $first][$task->id] = $one->kept($one->isSeen ? $this->state($task) : $one->known['faces'][0]['state'] ?? '');
            }
        }

        return $kept;
    }

    /**
     * @param  Collection<string, Collection<int, EstimateLine>>  $then  by the codes that the table has
     * @param  Collection<string, Collection<int, EstimateLine>>  $codes  by those of today
     */
    private function findLine(PlannedRow $one, Collection $then, Collection $codes): void
    {
        [$code, $text] = [$one->code, mb_substr($one->text['code'], 0, 30)];
        if ($code === '') {
            $one->problems[] = 'Kod yazılmayıb. İş smetanın bir mövqeyinə bağlanmalıdır';
        } elseif ($one->known) {
            $one->line = $this->lines[$one->known['line']] ?? null;
            $one->line ?? $one->problems[] = "Bu mövqe artıq smetada yoxdur: {$text}";
        } else {
            $found = $then[$code] ?? $codes[$code] ?? null;
            $one->line = $found?->count() === 1 ? $found->first() : null;
            $one->line ?? $one->problems[] = match (true) {
                $found === null => "Bu kod smetada yoxdur: “{$text}”",
                $found->isEmpty() => "Bu mövqe artıq smetada yoxdur: {$text}",
                default => 'Bu kod bir neçə smetada var. Cədvəldəki hazır sətirlərdən birini köçürün',
            };
        }
    }

    /** @param array<int, PlannedRow> $works */
    private function fill(array $works): void
    {
        $numbers = collect($works)->filter(fn (PlannedRow $one) => $one->text['number'] !== '')->groupBy(fn (PlannedRow $one) => $one->text['number']);
        foreach ($works as $one) {
            $one->said = [
                'title' => $one->title(), 'quantity' => $this->quantity($one), 'starts_on' => $this->day($one, 'starts_on', 'Başlama'), 'ends_on' => $this->day($one, 'ends_on', 'Bitmə'),
                'responsible_id' => $this->person($one), 'executor' => $one->text['executor'] === '' ? null : $one->text['executor'], 'previous' => [], ...$this->readTerms($one),
            ];
            foreach (['title' => 300, 'executor' => 150] as $field => $limit) {
                if (mb_strlen((string) $one->said[$field]) > $limit) {
                    $one->problems[] = "Mətn çox uzundur ({$limit} simvoldan artıq): “".mb_substr($one->said[$field], 0, 30).'…”';
                }
            }
            if ($one->said['starts_on'] && $one->said['ends_on'] && $one->said['ends_on'] < $one->said['starts_on']) {
                $one->problems[] = 'İş başlamazdan əvvəl bitə bilməz';
            }
            foreach ($this->previousNumbers($one) as $number) {
                $found = $numbers[$number] ?? collect();
                if ($found->count() === 1 && $found->first() !== $one) {
                    $one->previous[] = $found->first();
                } else {
                    $one->problems[] = match (true) {
                        $found->contains($one) && $found->count() === 1 => 'İş özündən asılı ola bilməz',
                        $found->isEmpty() => "Əvvəlki iş tapılmadı: № {$number}. Həmin sətirdə tarixlər yazılmalıdır",
                        default => "№ {$number} bir neçə sətirdə var. Nömrələri fərqli yazın",
                    };
                }
            }
        }
    }

    private function quantity(PlannedRow $one): ?string
    {
        $quantity = Workbook::number($one->raw['quantity']);
        $problem = match (true) {
            $one->text['quantity'] === '' => 'Həcm yazılmayıb',
            $quantity === null => 'Həcm rəqəm deyil: “'.mb_substr($one->text['quantity'], 0, 30).'”',
            ! $quantity->isPositive() => 'Həcm sıfırdan böyük olmalıdır',
            $quantity->isGreaterThanOrEqualTo(Amount::LIMIT) => 'Həcm çox böyükdür',
            default => null,
        };
        if ($problem) {
            $one->problems[] = $problem;
        }

        return $problem ? null : (string) $quantity;
    }

    /** Excel keeps a day as a number. Whoever types it as a text writes 05.03.2027. Null if it is no day at all. */
    public static function dayOf(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            return $raw >= 1 && $raw < 100000 ? Date::excelToDateTimeObject(floor($raw))->format('Y-m-d') : null;
        }
        $text = Text::clean($raw);
        if (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', $text, $part) && checkdate((int) $part[2], (int) $part[1], (int) $part[3])) {
            return sprintf('%04d-%02d-%02d', $part[3], $part[2], $part[1]);
        }

        return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $text, $part) && checkdate((int) $part[2], (int) $part[3], (int) $part[1]) ? $text : null;
    }

    private function day(PlannedRow $one, string $field, string $name): ?string
    {
        [$day, $text] = [self::dayOf($one->raw[$field]), $one->text[$field]];
        $problem = match (true) {
            $text === '' => "“{$name}” tarixi yazılmayıb",
            $day === null => "“{$name}” tarixi düzgün deyil: “".mb_substr($text, 0, 20).'”. Belə yazın: 05.03.2027',
            $day <= '2000-01-01' || $day >= '2100-01-01' => "“{$name}”: ili düzgün yazın",
            ! Workdays::isWorkday($day) => "“{$name}”: ".Carbon::parse($day)->format('d.m.Y').' bazar günüdür, iş günü seçin',
            default => null,
        };
        if ($problem) {
            $one->problems[] = $problem;
        }

        return $problem ? null : $day;
    }

    private function person(PlannedRow $one): ?int
    {
        $name = $one->text['person'];
        $found = collect($this->people)->filter(fn (int $id, string $known) => Text::plain($known) === Text::plain($name));
        if ($name === '' || $found->count() !== 1) {
            $one->problems[] = $name === '' ? 'Məsul şəxs yazılmayıb' : 'Bu əməkdaş layihədə yoxdur: “'.mb_substr($name, 0, 40).'”. Adı siyahıdan seçin';

            return null;
        }

        return $found->first();
    }

    /** @return array<string, ?int> */
    private function readTerms(PlannedRow $one): array
    {
        $terms = [];
        foreach (ScheduleMaterial::TERMS as $term) {
            $text = $one->text[$term];
            $days = $text === '' ? null : Workbook::number($one->raw[$term]);
            $isRight = $text === '' || $days && ! $days->isNegative() && $days->isLessThanOrEqualTo(300) && $days->isEqualTo($days->toScale(0, RoundingMode::Down));
            if (! $isRight) {
                $one->problems[] = '“'.self::COLUMNS[$term][0].'”: 0 ilə 300 arasında tam rəqəm yazın';
            } elseif ($text !== '' && $one->line?->kind === 'work') {
                $one->problems[] = '“'.self::COLUMNS[$term][0].'”: bu mövqedə material yoxdur. Lazım olan materialı işin səhifəsində əlavə edin';
            }
            $terms[$term] = $isRight && $days ? $days->toInt() : null;
        }

        return ['delivery_days' => $terms['delivery_days'], ...array_map(fn (?int $days) => $days ?: null, array_diff_key($terms, ['delivery_days' => 0]))];
    }

    /** @return list<string> */
    private function previousNumbers(PlannedRow $one): array
    {
        $numbers = is_float($one->raw['previous']) && fmod($one->raw['previous'], 1) !== 0.0 ? null : self::numbersOf($one->text['previous']);
        if ($numbers === null) {
            $one->problems[] = 'Əvvəlki işlərin nömrələrini nöqtəli vergüllə ayırın. Məsələn: 3; 5';
        }

        return $numbers ?? [];
    }

    /** @return ?list<string> null if something else stands there */
    private static function numbersOf(string $text): ?array
    {
        return preg_match('/[^\d\s;,.№]/u', $text) ? null : array_values(array_unique(preg_split('/\D+/', $text, flags: PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * Which rows a person has changed, and what cannot be: a work that has changed on the page in the meantime, more than the estimate has, or an order that cannot be kept.
     *
     * @param  array<int, PlannedRow>  $works
     * @param  bool  $isOurs  the table was taken from the page. One that somebody has made themself knows nothing about the works that are there already
     * @return int how many rows say something old about a work, and are left alone because nobody has touched them
     */
    private function compare(array $works, bool $isOurs): int
    {
        [$changed, $left] = [[], 0];
        foreach ($works as $one) {
            $now = $one->task ? $this->state($one->task) : null;
            $one->isSeen = $one->isSeen || $now === null || $one->knew($now) || ! $isOurs && ! $one->known;
            if ($one->isUntouched()) {
                $one->problems = [];
                $left += $one->isOutdated($now) ? 1 : 0;

                continue;
            }
            if ($one->isGone()) {
                $one->problems = ['Cədvəl götürüləndən sonra bu iş qrafikdən çıxarılıb. Bu sətri silin və ya cədvəli yenidən götürün'];
            }
            if ($one->problems) {
                continue;
            }
            // What has left the schedule in the meantime is not waited for any more.
            $one->previous = array_values(array_filter($one->previous, fn (PlannedRow $before) => ! $before->isGone()));
            $one->said['previous'] = array_map(fn (PlannedRow $before) => $before->key(), $one->previous);
            // It may say what is written already.
            $one->isChanged = self::mark([...$one->said, 'quantity' => box($one->said['quantity'])]) !== $now;
            if ($one->isChanged && ! $one->isSeen) {
                $one->problems[] = 'Cədvəl götürüləndən sonra bu iş '.(($one->known['task'] ?? 0) ? 'qrafikdə dəyişib' : 'qrafikə yazılıb').'. Cədvəli yenidən götürün və dəyişikliyi orada edin';
            }
            $one->isSeen = true;
            if ($one->isChanged) {
                $changed[] = $one;
            }
        }
        $this->checkVolumes($changed);
        $this->checkOrder($works, $changed);

        return $left;
    }

    /** @param list<PlannedRow> $changed */
    private function checkVolumes(array $changed): void
    {
        $theirs = collect($changed)->pluck('task.id')->filter()->flip();
        $sums = Schedule::distribute($this->schedule->tasks->reject(fn (ScheduleTask $task) => $theirs->has($task->id)));
        foreach (collect($changed)->groupBy(fn (PlannedRow $one) => $one->line->id) as $id => $rows) {
            $line = $this->lines[$id];
            $sum = $rows->reduce(fn (BigDecimal $sum, PlannedRow $one) => $sum->plus($one->said['quantity']), $sums[$id] ?? BigDecimal::zero());
            if ($sum->isGreaterThan($line->plan())) {
                $rows->last()->problems[] = "{$line->code()}: smetada ".qty($line->plan())." {$line->unit} var, işlərə isə ".qty($sum)." {$line->unit} yazılır";
            }
        }
    }

    /**
     * A work begins after what has to end before it, unless it has begun already.
     *
     * @param  array<int, PlannedRow>  $works
     * @param  list<PlannedRow>  $changed
     */
    private function checkOrder(array $works, array $changed): void
    {
        $byTask = collect($works)->filter(fn (PlannedRow $one) => $one->task !== null)->keyBy(fn (PlannedRow $one) => $one->task->id);
        foreach ($changed as $one) {
            $work = $one->task ? $this->schedule->works->get($one->task->id) : null;
            foreach ($work && ($work->hasBegun() || ! $work->isOpen()) ? [] : $one->previous as $before) {
                $isDone = $before->task && $this->schedule->works->get($before->task->id)?->isOpen() === false;
                if (! $isDone && $before->said['ends_on'] && $one->said['starts_on'] && $one->said['starts_on'] <= $before->said['ends_on']) {
                    $one->problems[] = "Əvvəlki iş (№ {$before->text['number']}) ".Carbon::parse($before->said['ends_on'])->format('d.m.Y').' tarixində bitir. Bu iş ondan sonra başlamalıdır';
                }
            }
        }
        // Rows and works that are not in the table make one net together.
        $previous = [];
        foreach ($this->schedule->tasks as $task) {
            $previous[$task->id] = $byTask->has($task->id) && $byTask[$task->id]->isChanged ? [...$byTask[$task->id]->said['previous'], ...$this->beside($task)] : $task->previous->modelKeys();
        }
        foreach ($changed as $one) {
            $previous[$one->key()] ??= $one->said['previous'];
        }
        foreach ($changed as $one) {
            [$seen, $next] = [[], $one->said['previous']];
            while ($next) {
                $key = array_pop($next);
                if ($key === $one->key()) {
                    $one->problems[] = 'Əvvəlki işlər dairə təşkil edir: iş özünün bitməsini gözləyir';
                    break;
                }
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    array_push($next, ...$previous[$key] ?? []);
                }
            }
        }
    }
}
