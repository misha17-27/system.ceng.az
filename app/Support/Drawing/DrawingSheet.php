<?php

namespace App\Support\Drawing;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\DrawingTable;
use App\Models\EstimateLine;
use App\Models\Site;
use App\Models\User;
use App\Rules\Amount;
use App\Support\ImportProblem;
use App\Support\LongTable;
use App\Support\Text;
use App\Support\Workbook;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** The quantities of one document as a table: every line of the estimate stands in it already, and the engineer fills in how much the drawing has. */
class DrawingSheet
{
    private const SHEET = 'Həcmlər';

    /** How many rows are read. A row that is not filled in costs nothing but time. */
    private const MAX_ROWS = 20000;

    /** How many quantities one document can have. */
    public const MAX_LINES = 5000;

    /** What stands in place of a number that cannot be read from the drawing. */
    public const UNREAD = '?';

    private const COLUMNS = [
        'estimate' => ['Smeta №', 14], 'code' => ['Kod', 14], 'site' => ['Bina kodu', 12], 'name' => ['Ad', 60], 'spec' => ['Marka, xüsusiyyət', 26],
        'unit' => ['Vahid', 10], 'planned' => ['Smetada', 14], 'drawn' => ['Cizgidə', 14], 'place' => ['Vərəq və ya kod', 24], 'memory' => ['Sistem', 14],
    ];

    /** A table without these can be read as well. */
    private const OPTIONAL = ['estimate' => '', 'spec' => '', 'planned' => '', 'memory' => ''];

    /** @var Collection<int, EstimateLine> everything that the estimates of the project have now, by id */
    private readonly Collection $lines;

    /** @var array<string, true> how these lines are called in their buildings, see calls() */
    private array $names = [];

    /** A volume of which nothing is known yet. A table has thousands of them, and a copy is there at once: a new one looks for its casts again. */
    private readonly DrawingLine $empty;

    public function __construct(private readonly Drawing $drawing)
    {
        $this->lines = EstimateLine::whereNull('removed_in')->whereIn('estimate_id', $drawing->project->estimates()->reorder()->select('id'))->orderBy('estimate_id')->orderBy('position')->get()->toBase()->keyBy('id');
        relate($this->lines, 'site', 'site_id', $drawing->project->sites);
        relate($this->lines, 'estimate', 'estimate_id', $drawing->project->estimates);
        $this->empty = new DrawingLine;
    }

    public function filename(): string
    {
        return implode('_', array_filter([$this->drawing->project->code, Str::slug($this->drawing->name) ?: 'cizgi', 'hecmler'])).'.xlsx';
    }

    /** @param User $user whoever takes it */
    public function table(User $user): LongTable
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(self::SHEET);
        foreach (array_values(self::COLUMNS) as $index => [$title, $width]) {
            $sheet->setCellValue([$index + 1, 1], $title);
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $sheet->getStyle('A1:J1')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '011640']]]);
        // The second row is the pattern of all that follow.
        $sheet->getStyle('H2')->applyFromArray(['fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'FFF7F1']]]);
        $sheet->getStyle('G2:H2')->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle('D2:E2')->getAlignment()->setWrapText(true);
        $sheet->getStyle('A2:J2')->getAlignment()->setVertical('top');
        $sheet->getColumnDimension('J')->setVisible(false);
        $sheet->freezePane('A2');
        Workbook::forPaper($sheet);
        $table = new LongTable($book);
        // Whatever is written from this moment on is newer than the table.
        $origin = [$this->drawing->document(), now()->getTimestamp(), $user->id, Str::random(20)];
        $here = $this->drawing->lines()->get()->toBase();
        relate($here, 'site', 'site_id', $this->drawing->project->sites);
        [$known, $outside] = $here->partition(fn (DrawingLine $line) => $this->lines->has($line->estimate_line_id) && ! $line->is_part);
        $known = $known->groupBy('estimate_line_id');
        foreach ($this->lines as $line) {
            foreach ($known[$line->id] ?? [null] as $drawn) {
                $table->add($this->cells($origin, $drawn, $line), 2);
            }
        }
        foreach ($outside as $drawn) {
            $table->add($this->cells($origin, $drawn, null), 2);
        }

        return $table;
    }

    /**
     * @param  array{int, int, int, string}  $origin  the document, when the table was taken, by whom, and a mark of its own
     * @return array<string, string|BigDecimal|null> by column
     */
    private function cells(array $origin, ?DrawingLine $drawn, ?EstimateLine $line): array
    {
        $cells = [
            'estimate' => $line?->estimate->number, 'code' => $line?->code(), 'site' => ($line ?? $drawn)->site->code, 'name' => ($drawn ?? $line)->name, 'spec' => $line?->spec, 'unit' => ($drawn ?? $line)->unit,
            'planned' => $line?->plan(), 'drawn' => $drawn ? $drawn->amount() ?? self::UNREAD : null, 'place' => $drawn?->place,
        ];
        $cells['memory'] = json_encode([...$origin, $drawn?->root() ?? 0, $line->id ?? 0, array_values(self::said($cells))], JSON_UNESCAPED_UNICODE);

        return array_combine(range('A', 'J'), $cells);
    }

    /**
     * What stands in a row, in whatever way Excel keeps it.
     *
     * @return array<string, string> by DrawnRow::SAID
     */
    private static function said(array $cells): array
    {
        $said = [];
        foreach (DrawnRow::SAID as $field) {
            $said[$field] = Text::clean($cells[$field] ?? null);
        }

        return [...$said, 'code' => mb_strtoupper($said['code']), 'site' => mb_strtoupper($said['site']), 'drawn' => Workbook::number($cells['drawn'] ?? null)?->__toString() ?? $said['drawn']];
    }

    /**
     * What has been filled in, and everything that is wrong with other rows. When the table was taken and by whom is said by its hidden column.
     *
     * @param  User  $user  whoever loads it now
     * @return array{rows: list<DrawnRow>, problems: list<array{row: int, name: string, text: string}>, taken: ?int, by: ?int, tokens: list<string>, made: list<int>}
     */
    public function read(string $path, User $user): array
    {
        $sheet = Workbook::read($path, [self::SHEET], self::MAX_ROWS, 'Fayl açılmadı. Bu səhifədən götürdüyünüz Excel cədvəlini (.xlsx) yükləyin.')[self::SHEET] ?? throw new ImportProblem('“'.self::SHEET.'” vərəqi tapılmadı. Bu səhifədən götürdüyünüz cədvəldən istifadə edin.');
        $titles = array_map(fn (array $column) => $column[0], self::COLUMNS);
        $positions = Workbook::columns($sheet[1] ?? [], array_flip(array_map(Text::lower(...), $titles)));
        if ($missing = array_diff_key($titles, $positions, self::OPTIONAL)) {
            throw new ImportProblem('Bu sütunlar tapılmadı: '.implode(', ', $missing).'. Cədvəlin başlıqlarını dəyişməyin.');
        }
        unset($sheet[1]);
        $all = [];
        foreach ($sheet as $number => $cells) {
            $raw = array_map(fn (int $column) => $cells[$column] ?? null, $positions);
            $row = new DrawnRow($number, self::said($raw), $this->remembered($raw['memory'] ?? null));
            if ($row->memory || implode('', $row->said) !== '') {
                $all[] = $row;
            }
        }
        $memories = collect($all)->pluck('memory')->filter();
        $tokens = $memories->pluck('token')->unique()->values()->all();
        DrawnRow::recall($all, $loaded = DrawingTable::loaded($this->drawing, $tokens, $user));
        $rows = array_values(array_filter($all, fn (DrawnRow $row) => ! $row->isBlank()));
        if (count($rows) > self::MAX_LINES) {
            throw new ImportProblem('Bir sənəddə '.self::MAX_LINES.' həcmdən çox ola bilməz.');
        }
        if (! $rows) {
            throw new ImportProblem('Cədvəldə həcm yoxdur. “'.self::COLUMNS['drawn'][0].'” sütununu doldurun.');
        }

        $problems = $this->understand($rows, $memories);
        $wrong = array_flip(array_column($problems, 'row'));

        return [
            'rows' => array_values(array_filter($rows, fn (DrawnRow $row) => ! isset($wrong[$row->number]))), 'problems' => $problems, 'taken' => $memories->min('taken'),
            'by' => $memories->pluck('by')->unique()->containsOneItem() ? $memories->value('by') : null, 'tokens' => $tokens,
            // The volumes that this person has written with this table before.
            'made' => array_column(array_filter($loaded, fn (array $then) => $then['isOwn']), 'root'),
        ];
    }

    /**
     * What the system has written about a row into the hidden column. A row that somebody has typed in has nothing there.
     *
     * @return ?array{taken: int, by: int, token: string, root: int, line: int, said: array<string, string>}
     */
    private function remembered(mixed $text): ?array
    {
        $memory = is_string($text) ? json_decode($text, true) : null;
        if (! is_array($memory) || array_map(get_debug_type(...), $memory) !== ['int', 'int', 'int', 'string', 'int', 'int', 'array'] || array_map(get_debug_type(...), $memory[6]) !== array_fill(0, count(DrawnRow::SAID), 'string')) {
            return null;
        }
        [$document, $taken, $by, $token, $root, $line, $said] = $memory;
        if ($document !== $this->drawing->document()) {
            $other = Drawing::where('project_id', $this->drawing->project_id)->find($document)?->name;
            throw new ImportProblem('Bu cədvəl başqa sənəddən götürülüb'.($other === null ? '' : ": “{$other}”").'. Bu sənədin öz cədvəlini götürün və həcmləri oraya yazın.');
        }

        return ['taken' => $taken, 'by' => $by, 'token' => mb_substr($token, 0, 20), 'root' => $root, 'line' => $line, 'said' => array_combine(DrawnRow::SAID, $said)];
    }

    /**
     * Makes a volume of every row.
     *
     * @param  list<DrawnRow>  $rows
     * @param  Collection<int, array>  $memories  of the whole table
     * @return list<array{row: int, name: string, text: string}> everything that is wrong with them
     */
    private function understand(array $rows, Collection $memories): array
    {
        $codes = $this->lines->groupBy(fn (EstimateLine $line) => mb_strtoupper($line->code()));
        $sites = $this->drawing->project->sites->keyBy(fn (Site $site) => mb_strtoupper($site->code));
        // Which lines had these codes when the table was taken. Whoever has the same thing on many sheets copies its row, and all of them say the same about that.
        $then = $memories->where('line', '!=', 0)->keyBy(fn (array $memory) => implode("\n", [$memory['line'], $memory['said']['estimate'], $memory['said']['code']]))->groupBy(fn (array $memory) => $memory['said']['code']);
        $problems = [];
        foreach ($rows as $row) {
            [$row->work, $wrong] = $this->workOf($row, $then[$row->said['code']] ?? collect(), $codes[$row->said['code']] ?? collect());
            foreach (array_filter([$wrong, ...$this->describe($row, $sites[$row->said['site']] ?? null, $wrong !== null)]) as $text) {
                $problems[] = ['row' => $row->number, 'name' => $row->line->name, 'text' => $text];
            }
        }

        return $problems;
    }

    /**
     * The line of the estimate that a row names by its code. The table has the codes of the time when it was taken, and a newer version of the estimate may have given them to other lines.
     *
     * @param  Collection<int, array>  $then  what had this code in the table
     * @param  Collection<int, EstimateLine>  $now  what has it in the estimate
     * @return array{?EstimateLine, ?string} and what is wrong with the code. Neither of them if the estimate does not have that line any more: only the name is left then
     */
    private function workOf(DrawnRow $row, Collection $then, Collection $now): array
    {
        $said = $row->said;
        if ($said['code'] === '') {
            return [null, null];
        }
        if (($meant = $row->meant()) !== null) {
            return [$this->lines[$meant] ?? null, null];
        }
        $isFrom = fn (string $number) => $said['estimate'] === '' || Text::plain($number) === Text::plain($said['estimate']);
        $then = $then->filter(fn (array $memory) => $isFrom($memory['said']['estimate']))->pluck('line')->unique();
        $now = $now->filter(fn (EstimateLine $line) => $isFrom($line->estimate->number));
        $line = match (true) {
            $then->containsOneItem() => $this->lines[$then->first()] ?? null,
            $then->isEmpty() && $now->containsOneItem() => $now->first(),
            default => null,
        };

        return [$line, match (true) {
            // Whoever types a code in takes it from somewhere, perhaps from an older estimate.
            $line && ! $row->memory && $said['name'] !== '' && $this->isAnother($line, $said['name']) => 'Bu kod başqa mövqeyindir: “'.mb_substr($line->name, 0, 60).'”. Kodu və ya adı düzəldin',
            $line !== null || $then->containsOneItem() => null,
            $then->isEmpty() && $now->isEmpty() => 'Bu kod smetada yoxdur: “'.mb_substr($said['code'], 0, 30).'”. Smetada olmayan materialda “Kod” sütununu boş saxlayın',
            default => 'Bu kod bir neçə smetada var. “Smeta №” sütununu doldurun',
        }];
    }

    /** Whether the estimate has something else that is called exactly so in the same building. */
    private function isAnother(EstimateLine $line, string $name): bool
    {
        $this->names = $this->names ?: array_fill_keys($this->lines->flatMap(EstimateLine::calls(...))->all(), true);
        $key = Text::key($line->site_id, $name);

        return isset($this->names[$key]) && ! in_array($key, EstimateLine::calls($line), true);
    }

    /**
     * The volume that a row speaks of.
     *
     * @param  bool  $isWrong  its code is not known, and that has been said already
     * @return list<?string> everything else that is wrong with it
     */
    private function describe(DrawnRow $row, ?Site $site, bool $isWrong): array
    {
        [$said, $line, $problems] = [$row->said, $row->work, []];
        if ($line && $said['site'] !== '' && $site?->id !== $line->site_id && ! str_starts_with($said['code'], "{$said['site']}-")) {
            $problems[] = 'Bina kodu mövqenin koduna uyğun deyil';
        }
        if (! $line && ! $isWrong) {
            $empty = array_filter(['Bina kodu' => $said['site'], 'Ad' => $said['name'], 'Vahid' => $said['unit']], fn (string $value) => $value === '');
            $problems[] = $empty ? 'Boşdur: '.implode(', ', array_keys($empty)) : null;
            $problems[] = $said['site'] !== '' && $site === null ? 'Belə bina yoxdur: “'.mb_substr($said['site'], 0, 20).'”' : null;
        }
        $quantity = Workbook::number($said['drawn']);
        $problems[] = match (true) {
            $said['drawn'] === self::UNREAD => null,
            $said['drawn'] === '' => 'Cizgidəki həcm yazılmayıb. Oxunmursa, “'.self::UNREAD.'” yazın',
            $quantity === null => 'Həcm rəqəm deyil: “'.mb_substr($said['drawn'], 0, 30).'”',
            $quantity->isNegative() => 'Həcm mənfi ola bilməz',
            // A volume that is there already may be zero: the estimate had that line, and the drawing does not.
            $quantity->isZero() && ! $line && ! $isWrong && $row->root === 0 => 'Smetada olmayan materialın həcmi sıfırdan böyük olmalıdır',
            $quantity->isGreaterThanOrEqualTo(Amount::LIMIT) => 'Həcm çox böyükdür',
            default => null,
        };
        $text = ['name' => $said['name'] !== '' ? $said['name'] : (string) $line?->name, 'unit' => $said['unit'] !== '' ? $said['unit'] : (string) $line?->unit, 'place' => $said['place']];
        foreach (['name' => 300, 'unit' => 20, 'place' => 60] as $field => $limit) {
            if (mb_strlen($text[$field]) > $limit) {
                $problems[] = "Mətn çox uzundur ({$limit} simvoldan artıq): “".mb_substr($text[$field], 0, 30).'…”';
                $text[$field] = mb_substr($text[$field], 0, $limit);
            }
        }
        $row->line = (clone $this->empty)->setRawAttributes([
            ...$this->empty->getAttributes(),
            // Without its line a pipe is known by its name alone, and there may be others with that name.
            'name' => $line ? $text['name'] : EstimateLine::marked($text['name'], $said['spec']), 'unit' => $text['unit'], 'place' => $text['place'] === '' ? null : $text['place'],
            'site_id' => $line->site_id ?? $site?->id, 'quantity' => $quantity?->__toString(), 'estimate_line_id' => $line?->id,
        ]);
        // Whoever has taken the code away does not want it to be found again by the name.
        if ($said['code'] === '' && $was = $this->lines[$row->last['line'] ?? 0] ?? null) {
            $row->line->refuse(EstimateLine::thing($was));
            $row->line->is_apart = $row->line->isCalledLike($was);
        }

        return $problems;
    }
}
