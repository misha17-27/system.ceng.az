<?php

namespace App\Support;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;
use ZipArchive;

/** Reads our Excel estimate template and reports every problem it finds. */
class EstimateImporter
{
    public const MAX_ROWS = 5000;

    /** How far down the list of buildings is read. */
    private const MAX_SITES = 300;

    private const MAX_UNPACKED = 150 * 1024 * 1024;

    private const COLUMNS = [
        'sıra №' => 'seq', 'bina kodu' => 'site', 'bölmə' => 'section', 'ad' => 'name',
        'marka, xüsusiyyət' => 'spec', 'növ' => 'kind', 'vahid' => 'unit', 'miqdar' => 'quantity',
        'satış qiyməti, azn' => 'sale_price', 'alış qiyməti, azn' => 'purchase_price',
        'işçilik qiyməti, azn' => 'labor_price', 'qeyd' => 'note',
    ];

    /** In a tender the sale price may be empty: the offer is still to be made. In a new version it means "as it was". */
    private const REQUIRED = [
        'seq' => 'Sıra №', 'site' => 'Bina kodu', 'section' => 'Bölmə', 'name' => 'Ad', 'kind' => 'Növ',
        'unit' => 'Vahid', 'quantity' => 'Miqdar', 'sale_price' => 'Satış qiyməti',
    ];

    private const NUMBERS = [
        'quantity' => 'Miqdar', 'sale_price' => 'Satış qiyməti',
        'purchase_price' => 'Alış qiyməti', 'labor_price' => 'İşçilik qiyməti',
    ];

    private const LIMITS = ['seq' => 20, 'section' => 200, 'name' => 300, 'spec' => 300, 'unit' => 20, 'note' => 300];

    /**
     * Keeps the file and what was read from it until the person has looked at it. A person has one such draft
     * for the new estimates of a project and one for every estimate that is being renewed.
     */
    public function receive(UploadedFile $file, Project $project, User $user, ?Estimate $estimate = null): ImportDraft
    {
        $data = $this->parse($file->getRealPath(), $project, priced: ! $project->isTender() && $estimate === null);
        ImportDraft::where(['project_id' => $project->id, 'user_id' => $user->id, 'estimate_id' => $estimate?->id])->get()->each->delete();

        return ImportDraft::create([
            'project_id' => $project->id, 'user_id' => $user->id, 'estimate_id' => $estimate?->id, 'data' => $data,
            'filename' => mb_substr($file->getClientOriginalName(), 0, 200), 'file' => $file->storeAs('drafts', Str::random(40).'.xlsx'),
        ]);
    }

    /**
     * @param  bool  $priced  every line must have a sale price
     * @return array{info: array, rows: array, errors: array, new_sites: array}
     */
    private function parse(string $path, Project $project, bool $priced): array
    {
        $book = $this->open($path);
        $sheet = $book->getSheetByName('Smeta') ?? throw new ImportProblem('“Smeta” vərəqi tapılmadı. Bizim şablondan istifadə edin.');
        [$info, $declared] = $this->readInfo($book->getSheetByName('Layihə'));
        $known = $project->sites()->pluck('code')->all();
        [$rows, $errors] = $this->readRows($sheet, array_merge($known, array_map(strval(...), array_keys($declared))), $priced ? self::REQUIRED : array_diff_key(self::REQUIRED, ['sale_price' => '']));
        $book->disconnectWorksheets();
        if (! $rows) {
            throw new ImportProblem('“Smeta” vərəqində doldurulmuş sətir yoxdur.');
        }
        $used = array_column($rows, 'site');
        $new = array_filter($declared, fn ($code) => in_array((string) $code, $used, true) && ! in_array((string) $code, $known, true), ARRAY_FILTER_USE_KEY);

        return ['info' => $info, 'rows' => $rows, 'errors' => $errors, 'new_sites' => $new];
    }

    private function open(string $path): Spreadsheet
    {
        $broken = new ImportProblem('Fayl açılmadı. Smetanı bizim Excel şablonunda (.xlsx) yükləyin.');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw $broken;
        }
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $size += $zip->statIndex($i)['size'];
        }
        $zip->close();
        if ($size > self::MAX_UNPACKED) {
            throw new ImportProblem('Fayl çox böyükdür.');
        }
        try {
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly(['Layihə', 'Smeta']);
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return strlen($columnAddress) === 1 && $row <= EstimateImporter::MAX_ROWS + 500;
                }
            });

            return $reader->load($path);
        } catch (Throwable $error) {
            report($error);
            throw $broken;
        }
    }

    /** The project sheet: the estimate's number, date, VAT and the list of buildings. */
    private function readInfo(?Worksheet $sheet): array
    {
        $info = ['number' => '', 'dated_on' => '', 'vat' => ''];
        $sites = [];
        $listing = false;
        foreach ($sheet?->rangeToArray('A1:B'.self::MAX_SITES, null, false, false) ?? [] as [$first, $second]) {
            $label = Text::clean($first);
            if ($label === 'Bina kodu') {
                $listing = true;
            } elseif ($label === 'Cəmi') {
                break;
            } elseif ($listing && $label !== '') {
                $code = mb_substr(mb_strtoupper($label), 0, 12);
                $sites[$code] = mb_substr(Text::clean($second), 0, 150) ?: $code;
            } elseif ($label === 'Smetanın nömrəsi') {
                $info['number'] = mb_substr(Text::clean($second), 0, 60);
            } elseif ($label === 'Smetanın tarixi' && is_numeric($second) && $second > 1 && $second < 100000) {
                $info['dated_on'] = Date::excelToDateTimeObject((float) $second)->format('Y-m-d');
            } elseif ($label === 'Qiymətlər') {
                $info['vat'] = Text::clean($second);
            }
        }

        return [$info, $sites];
    }

    private function readRows(Worksheet $sheet, array $known, array $required): array
    {
        $positions = [];
        foreach ($sheet->rangeToArray('A1:Z1', null, false, false)[0] as $index => $title) {
            $title = trim(str_replace('*', '', Text::lower(Text::clean($title))));
            if (isset(self::COLUMNS[$title])) {
                $positions[self::COLUMNS[$title]] = $index + 1;
            }
        }
        if ($missing = array_diff_key($required, $positions)) {
            throw new ImportProblem('Bu sütunlar tapılmadı: '.implode(', ', $missing).'. Şablonun başlıqlarını dəyişməyin.');
        }

        $rows = $errors = $seen = [];
        $last = $sheet->getHighestDataRow();
        for ($number = 2; $number <= $last; $number++) {
            $raw = [];
            foreach (self::COLUMNS as $field) {
                $cell = isset($positions[$field]) && $sheet->cellExists([$positions[$field], $number]) ? $sheet->getCell([$positions[$field], $number]) : null;
                // A formula counts with the value Excel last saved for it.
                $raw[$field] = $cell?->isFormula() ? $cell->getOldCalculatedValue() : $cell?->getValue();
            }
            if (implode('', array_map(Text::clean(...), $raw)) === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new ImportProblem('Bir smetada '.self::MAX_ROWS.' sətirdən çox ola bilməz.');
            }
            [$row, $problems] = $this->readRow($raw, $known, $required);
            if ($row['site'] !== '' && $row['seq'] !== '') {
                $key = $row['site'].'|'.$row['seq'];
                if (isset($seen[$key])) {
                    $problems[] = "Sıra № {$row['seq']} bu binada təkrarlanır ({$seen[$key]}-ci sətir)";
                } else {
                    $seen[$key] = $number;
                }
            }
            $rows[] = $row;
            foreach ($problems as $text) {
                $errors[] = ['row' => $number, 'name' => $row['name'], 'text' => $text];
            }
        }

        return [$rows, $errors];
    }

    private function readRow(array $raw, array $known, array $required): array
    {
        $row = array_map(Text::clean(...), $raw);
        $row['site'] = mb_strtoupper($row['site']);
        $problems = [];
        if ($empty = array_filter($required, fn ($title, $field) => $row[$field] === '', ARRAY_FILTER_USE_BOTH)) {
            $problems[] = 'Boşdur: '.implode(', ', $empty);
        }
        foreach (self::NUMBERS as $field => $title) {
            if ($row[$field] === '') {
                $row[$field] = null;

                continue;
            }
            $value = is_bool($raw[$field]) ? null : $this->number($row[$field]);
            if ($value === null) {
                $problems[] = "{$title} rəqəm deyil: “".mb_substr($row[$field], 0, 30).'”';
            } elseif ($value->isNegative()) {
                $problems[] = "{$title} mənfi ola bilməz";
            } elseif ($value->isGreaterThanOrEqualTo('100000000000')) {
                $problems[] = "{$title} çox böyükdür";
            }
            $row[$field] = $value === null ? null : (string) $value;
        }
        if ($row['kind'] !== '') {
            $kinds = array_flip(array_map(Text::lower(...), EstimateLine::KINDS));
            $kind = $kinds[Text::lower($row['kind'])] ?? '';
            if ($kind === '') {
                $problems[] = 'Növ yanlışdır: “'.mb_substr($row['kind'], 0, 30).'”';
            }
            $row['kind'] = $kind;
        }
        if ($row['site'] !== '' && ! in_array($row['site'], $known, true)) {
            $problems[] = 'Bina kodu siyahıda yoxdur: “'.mb_substr($row['site'], 0, 20).'”';
        }
        foreach (self::LIMITS as $field => $limit) {
            if (mb_strlen($row[$field]) > $limit) {
                $problems[] = "Mətn çox uzundur ({$limit} simvoldan artıq)";
                $row[$field] = mb_substr($row[$field], 0, $limit);
            }
        }

        return [$row, $problems];
    }

    private function number(string $text): ?BigDecimal
    {
        $text = str_replace([' ', ','], ['', '.'], $text);
        if (strlen($text) > 40 || ! preg_match('/^-?\d+(\.\d+)?(E[+-]?\d{1,2})?$/i', $text)) {
            return null;
        }
        try {
            return BigDecimal::of($text)->toScale(4, RoundingMode::HalfUp);
        } catch (MathException) {
            return null;
        }
    }

    private static function place(ImportDraft $draft): string
    {
        return "estimates/{$draft->project_id}/".basename($draft->file);
    }

    /** The file goes on lying next to the estimate. Without it nothing is saved. */
    public static function keep(ImportDraft $draft): string
    {
        if (! Storage::copy($draft->file, self::place($draft))) {
            throw new RuntimeException("The file of the estimate could not be copied: {$draft->file}");
        }

        return self::place($draft);
    }

    /** @param array{number: string, dated_on: ?string, vat: string} $info */
    public function save(ImportDraft $draft, array $info, User $user): Estimate
    {
        $project = $draft->project;
        $save = function () use ($project, $draft, $info, $user) {
            // Two presses at once: the first one has just saved it.
            if ($known = $project->estimates()->firstWhere('file', self::place($draft))) {
                return $known;
            }
            if ($project->estimates()->where('number', $info['number'])->exists()) {
                throw ValidationException::withMessages(['number' => Estimate::TAKEN]);
            }
            // While the file was being looked at, the tender may have become a project.
            if (! $project->refresh()->isTender() && in_array(null, array_column($draft->data['rows'], 'sale_price'), true)) {
                throw ValidationException::withMessages(['project' => 'Müqavilədən sonra hər mövqenin satış qiyməti olmalıdır. Faylı yenidən yükləyin.']);
            }
            foreach ($draft->data['new_sites'] as $code => $name) {
                $project->sites()->firstOrCreate(['code' => (string) $code], ['name' => $name]);
            }
            $sites = $project->sites()->pluck('id', 'code');
            $estimate = Estimate::create([...$info, 'project_id' => $project->id, 'user_id' => $user->id, 'file' => self::keep($draft)]);
            $rows = [];
            foreach ($draft->data['rows'] as $index => $row) {
                $rows[] = [
                    'estimate_id' => $estimate->id, 'site_id' => $sites[$row['site']], 'position' => $index + 1,
                    ...array_intersect_key($row, array_flip(['seq', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'sale_price', 'purchase_price', 'labor_price', 'note'])),
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                EstimateLine::insert($chunk);
            }
            journal("Smeta yükləndi: {$estimate->number}, ".count($rows).' sətir', $project);

            return $estimate;
        };
        $estimate = $project->isTender() ? Tenders::change($project, $save) : $project->exclusively($save);
        $draft->delete();

        return $estimate;
    }
}
