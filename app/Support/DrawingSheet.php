<?php

namespace App\Support;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\Site;
use App\Rules\Amount;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The quantities of one document as a table: every line of the estimate stands in it already, and the engineer fills in how much the drawing has. */
class DrawingSheet
{
    private const SHEET = 'Həcmlər';

    /** How many rows are read. A row that is not filled in costs nothing but time. */
    private const MAX_ROWS = 20000;

    /** How many quantities one document can have. */
    public const MAX_LINES = 5000;

    /** What stands in place of a number that cannot be read from the drawing. */
    private const UNREAD = '?';

    private const COLUMNS = [
        'estimate' => ['Smeta №', 14], 'code' => ['Kod', 14], 'site' => ['Bina kodu', 12], 'name' => ['Ad', 60], 'spec' => ['Marka, xüsusiyyət', 26],
        'unit' => ['Vahid', 10], 'planned' => ['Smetada', 14], 'drawn' => ['Cizgidə', 14], 'place' => ['Vərəq və ya kod', 24], 'memory' => ['Sistem', 14],
    ];

    /** A table without these can be read as well. */
    private const OPTIONAL = ['estimate' => '', 'spec' => '', 'planned' => '', 'memory' => ''];

    /** What a row is made of. The rest is there for the person who fills the table in. */
    private const SAID = ['code', 'site', 'name', 'unit', 'drawn', 'place'];

    /**
     * What the system remembers about a row in a hidden column: the document, when the table was taken, the volume, the line of the estimate,
     * a mark of what the row said then, and its code. A row that a person has typed in has nothing there.
     */
    private const MEMORY = '/^(?<document>\d{1,15})\|(?<taken>\d{1,15})\|(?<root>\d{1,15})\|(?<line>\d{1,15})\|(?<mark>[0-9a-f]{12})\|(?<code>.*)$/u';

    /** @var Collection<int, EstimateLine> everything that the estimates of the project have now, by id */
    private readonly Collection $lines;

    public function __construct(private readonly Drawing $drawing)
    {
        $this->lines = EstimateLine::with(['site', 'estimate'])->whereNull('removed_in')->whereIn('estimate_id', $drawing->project->estimates()->reorder()->select('id'))->orderBy('estimate_id')->orderBy('position')->get()->toBase()->keyBy('id');
    }

    public function filename(): string
    {
        return implode('_', array_filter([$this->drawing->project->code, Str::slug($this->drawing->name) ?: 'cizgi', 'hecmler'])).'.xlsx';
    }

    public function book(): Spreadsheet
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(self::SHEET);
        foreach (array_values(self::COLUMNS) as $index => [$title, $width]) {
            $sheet->setCellValue([$index + 1, 1], $title);
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        // Whatever is written from this moment on is newer than the table.
        $now = now()->getTimestamp();
        $here = $this->drawing->lines()->with(['site', 'estimateLine.site', 'estimateLine.estimate'])->get()->toBase();
        [$known, $outside] = $here->partition(fn (DrawingLine $line) => $line->planned() !== null && ! $line->is_part);
        $known = $known->groupBy('estimate_line_id');
        $row = 1;
        foreach ($this->lines as $line) {
            foreach ($known[$line->id] ?? [null] as $drawn) {
                $this->write($sheet, ++$row, $now, $drawn, $line);
            }
        }
        foreach ($outside as $drawn) {
            $this->write($sheet, ++$row, $now, $drawn, null);
        }
        $sheet->getStyle('A1:J1')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '011640']]]);
        $sheet->getStyle("H2:H{$row}")->applyFromArray(['fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'FFF7F1']]]);
        $sheet->getStyle("G2:H{$row}")->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle("D2:E{$row}")->getAlignment()->setWrapText(true);
        $sheet->getColumnDimension('J')->setVisible(false);
        $sheet->freezePane('A2');

        return $book;
    }

    private function write(Worksheet $sheet, int $row, int $now, ?DrawingLine $drawn, ?EstimateLine $line): void
    {
        $cells = [
            'estimate' => $line?->estimate->number, 'code' => $line?->code(), 'site' => ($line ?? $drawn)->site->code, 'name' => ($drawn ?? $line)->name, 'spec' => $line?->spec, 'unit' => ($drawn ?? $line)->unit,
            'planned' => $line?->quantity, 'drawn' => $drawn ? $drawn->quantity ?? self::UNREAD : null, 'place' => $drawn?->place,
        ];
        $cells['memory'] = implode('|', [$this->drawing->document(), $now, $drawn?->root() ?? 0, $line->id ?? 0, self::mark($cells), $cells['code']]);
        foreach (array_keys(self::COLUMNS) as $index => $field) {
            if (($cells[$field] ?? '') !== '') {
                // Whatever a person has typed stays a text, even if it starts like a formula.
                $isNumber = in_array($field, ['planned', 'drawn'], true) && $cells[$field] !== self::UNREAD;
                $sheet->setCellValueExplicit([$index + 1, $row], $cells[$field], $isNumber ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
    }

    /** From it the system knows later whether somebody has changed the row. */
    private static function mark(array $cells): string
    {
        $said = [...$cells, 'drawn' => Workbook::number($cells['drawn'])?->__toString() ?? $cells['drawn']];

        return substr(seen(array_map(fn (string $field) => Text::clean($said[$field]), self::SAID)), 0, 12);
    }

    /**
     * What has been filled in, and everything that is wrong with it.
     *
     * @return array{rows: list<array{row: int, line: DrawingLine, coded: bool, root: int, isTouched: bool, leaves: int, bare: ?string, isElsewhere: bool}>, problems: list<array{row: int, name: string, text: string}>, taken: ?int}
     */
    public function read(string $path): array
    {
        $book = Workbook::open($path, [self::SHEET], self::MAX_ROWS, 'Fayl açılmadı. Bu səhifədən götürdüyünüz Excel cədvəlini (.xlsx) yükləyin.');
        $sheet = $book->getSheetByName(self::SHEET) ?? throw new ImportProblem('“'.self::SHEET.'” vərəqi tapılmadı. Bu səhifədən götürdüyünüz cədvəldən istifadə edin.');
        $titles = array_map(fn (array $column) => $column[0], self::COLUMNS);
        $positions = Workbook::columns($sheet, array_flip(array_map(Text::lower(...), $titles)));
        if ($missing = array_diff_key($titles, $positions, self::OPTIONAL)) {
            throw new ImportProblem('Bu sütunlar tapılmadı: '.implode(', ', $missing).'. Cədvəlin başlıqlarını dəyişməyin.');
        }
        $codes = $this->lines->groupBy(fn (EstimateLine $line) => mb_strtoupper($line->code()));
        $sites = $this->drawing->project->sites->keyBy('code');
        $rows = $problems = [];
        $taken = null;
        $filled = 0;
        $last = $sheet->getHighestDataRow();
        for ($number = 2; $number <= $last; $number++) {
            $raw = array_map(fn (int $column) => Workbook::value($sheet, $column, $number), $positions);
            $text = array_map(Text::clean(...), $raw) + self::OPTIONAL;
            $memory = $this->remembered($text['memory']);
            $taken = $memory ? min($taken ?? $memory['taken'], $memory['taken']) : $taken;
            // A line of the estimate that this document says nothing about, or a volume that somebody has cleared.
            if ($text['drawn'] === '' && ($text['code'] !== '' || $memory || implode('', array_intersect_key($text, array_flip(self::SAID))) === '')) {
                continue;
            }
            if (++$filled > self::MAX_LINES) {
                throw new ImportProblem('Bir sənəddə '.self::MAX_LINES.' həcmdən çox ola bilməz.');
            }
            [$line, $wrong] = $this->readRow($raw['drawn'], $text, $memory, $codes, $sites);
            foreach ($wrong as $problem) {
                $problems[] = ['row' => $number, 'name' => $line->name, 'text' => $problem];
            }
            if (! $wrong) {
                $rows[] = [
                    'row' => $number, 'line' => $line, 'coded' => $line->estimate_line_id !== null, 'root' => $memory['root'] ?? 0,
                    // A mark next to something that the estimate does not have was typed in by a person.
                    'isTouched' => $memory === null || $memory['mark'] !== self::mark([...$text, 'drawn' => $raw['drawn']]) || $memory['line'] === 0 && $text['spec'] !== '',
                    // Somebody has taken the code away: it is not that line of the estimate.
                    'leaves' => $text['code'] === '' && $memory ? $memory['line'] : 0,
                    // The mark and the building in the row may be those of its line in the estimate: nobody has said them about the volume.
                    'bare' => $memory && $memory['line'] ? $text['name'] : null,
                    'isElsewhere' => $memory && $memory['line'] && str_starts_with(mb_strtoupper($memory['code']), mb_strtoupper($text['site']).'-'),
                ];
            }
        }
        $book->disconnectWorksheets();
        if ($filled === 0) {
            throw new ImportProblem('Cədvəldə həcm yoxdur. “'.self::COLUMNS['drawn'][0].'” sütununu doldurun.');
        }

        return compact('rows', 'problems', 'taken');
    }

    /** @return ?array{taken: int, root: int, line: int, mark: string, code: string} */
    private function remembered(string $text): ?array
    {
        if (! preg_match(self::MEMORY, $text, $found)) {
            return null;
        }
        if ((int) $found['document'] !== $this->drawing->document()) {
            $other = Drawing::where('project_id', $this->drawing->project_id)->find((int) $found['document'])?->name;
            throw new ImportProblem('Bu cədvəl başqa sənəddən götürülüb'.($other === null ? '' : ": “{$other}”").'. Bu sənədin öz cədvəlini götürün və həcmləri oraya yazın.');
        }

        return ['taken' => (int) $found['taken'], 'root' => (int) $found['root'], 'line' => (int) $found['line'], 'mark' => $found['mark'], 'code' => $found['code']];
    }

    /**
     * @param  array<string, string>  $text
     * @param  Collection<string, Collection<int, EstimateLine>>  $codes
     * @param  Collection<string, Site>  $sites
     * @return array{DrawingLine, list<string>} the volume, and everything that is wrong with it
     */
    private function readRow(mixed $drawn, array $text, ?array $memory, Collection $codes, Collection $sites): array
    {
        $problems = [];
        $line = null;
        $code = $text['code'];
        $site = $sites[mb_strtoupper($text['site'])] ?? null;
        $isFrom = fn (EstimateLine $line) => $text['estimate'] === '' || $line->estimate->number === $text['estimate'] || Text::plain($line->estimate->number) === Text::plain($text['estimate']);
        $found = ($codes[mb_strtoupper($code)] ?? collect())->filter($isFrom);
        if ($code !== '' && $code === ($memory['code'] ?? null)) {
            // A newer version of the estimate may have given this code to another line. If it does not have this one any more, only the name is left.
            $line = $this->lines[$memory['line']] ?? null;
            // Two estimates may have the same codes, and the hidden column does not always move with a row when the table is sorted.
            $line = $line && ! $isFrom($line) && $found->count() === 1 ? $found->first() : $line;
            $code = $line ? $code : '';
        } elseif ($code !== '') {
            $line = $found->count() === 1 ? $found->first() : null;
            $problems[] = match ($found->count()) {
                0 => 'Bu kod smetada yoxdur: “'.mb_substr($code, 0, 30).'”. Smetada olmayan materialda “Kod” sütununu boş saxlayın',
                1 => null,
                default => 'Bu kod bir neçə smetada var. “Smeta №” sütununu doldurun',
            };
        }
        if ($line && $text['site'] !== '' && $site?->id !== $line->site_id && ! str_starts_with(mb_strtoupper($code), mb_strtoupper($text['site']).'-')) {
            $problems[] = 'Bina kodu mövqenin koduna uyğun deyil';
        }
        if ($code === '') {
            $empty = array_filter(['Bina kodu' => $text['site'], 'Ad' => $text['name'], 'Vahid' => $text['unit']], fn (string $value) => $value === '');
            $problems[] = $empty ? 'Boşdur: '.implode(', ', array_keys($empty)) : null;
            $problems[] = $text['site'] !== '' && $site === null ? 'Belə bina yoxdur: “'.mb_substr($text['site'], 0, 20).'”' : null;
        }
        $quantity = $text['drawn'] === self::UNREAD ? null : Workbook::number($drawn);
        $problems[] = match (true) {
            $text['drawn'] === self::UNREAD => null,
            $text['drawn'] === '' => 'Cizgidəki həcm yazılmayıb. Oxunmursa, “'.self::UNREAD.'” yazın',
            $quantity === null => 'Həcm rəqəm deyil: “'.mb_substr($text['drawn'], 0, 30).'”',
            $quantity->isNegative() => 'Həcm mənfi ola bilməz',
            // A volume that is there already may be zero: the estimate had that line, and the drawing does not.
            $quantity->isZero() && $code === '' && empty($memory['root']) => 'Smetada olmayan materialın həcmi sıfırdan böyük olmalıdır',
            $quantity->isGreaterThanOrEqualTo(Amount::LIMIT) => 'Həcm çox böyükdür',
            default => null,
        };
        $row = ['name' => $text['name'] !== '' ? $text['name'] : (string) $line?->name, 'unit' => $text['unit'] !== '' ? $text['unit'] : (string) $line?->unit, 'place' => $text['place']];
        foreach (['name' => 300, 'unit' => 20, 'place' => 60] as $field => $limit) {
            if (mb_strlen($row[$field]) > $limit) {
                $problems[] = "Mətn çox uzundur ({$limit} simvoldan artıq): “".mb_substr($row[$field], 0, 30).'…”';
                $row[$field] = mb_substr($row[$field], 0, $limit);
            }
        }
        // Without its line a pipe is known by its name alone, and there may be others with that name.
        $row = [...$row, 'name' => $line ? $row['name'] : EstimateLine::marked($row['name'], $text['spec']), 'place' => $row['place'] === '' ? null : $row['place']];
        $volume = new DrawingLine([...$row, 'site_id' => $line->site_id ?? $site?->id, 'quantity' => $quantity?->__toString(), 'estimate_line_id' => $line?->id]);
        // Whoever has taken the code away does not want it to be found again by the name.
        $volume->is_apart = $text['code'] === '' && isset($this->lines[$memory['line'] ?? 0]) && $volume->isCalledLike($this->lines[$memory['line']]);

        return [$volume, array_values(array_filter($problems))];
    }
}
