<?php

namespace App\Support\Estimate;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Models\User;
use App\Support\Drawing\Drawings;
use App\Support\Files;
use App\Support\ImportProblem;
use App\Support\Tender\Tenders;
use App\Support\Text;
use App\Support\Workbook;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/** Reads our Excel estimate template and reports every problem it finds. */
class EstimateImporter
{
    public const MAX_ROWS = 5000;

    /** How far down the list of buildings is read. */
    private const MAX_SITES = 300;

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
     * for the new estimates of a project and one for every estimate that is being renewed. Those that nobody has come back to go in passing.
     */
    public function receive(UploadedFile $file, Project $project, User $user, ?Estimate $estimate = null): ImportDraft
    {
        $data = $this->parse($file->getRealPath(), $project, priced: ! $project->isTender() && $estimate === null);

        return DB::transaction(function () use ($file, $project, $user, $estimate, $data) {
            ImportDraft::where(['project_id' => $project->id, 'user_id' => $user->id, 'estimate_id' => $estimate?->id])
                ->orWhere('created_at', '<', now()->subDays(ImportDraft::KEPT))->get(['id', 'file'])->each->delete();

            return ImportDraft::create([
                'project_id' => $project->id, 'user_id' => $user->id, 'estimate_id' => $estimate?->id, 'data' => $data,
                'filename' => mb_substr($file->getClientOriginalName(), 0, 200), 'file' => Files::keep($file, 'drafts', 'xlsx'),
            ]);
        });
    }

    /**
     * @param  bool  $priced  every line must have a sale price
     * @return array{info: array, rows: array, errors: array, new_sites: array}
     */
    private function parse(string $path, Project $project, bool $priced): array
    {
        $book = Workbook::read($path, ['Layihə', 'Smeta'], self::MAX_ROWS + 500, 'Fayl açılmadı. Smetanı bizim Excel şablonunda (.xlsx) yükləyin.');
        $sheet = $book['Smeta'] ?? throw new ImportProblem('“Smeta” vərəqi tapılmadı. Bizim şablondan istifadə edin.');
        [$info, $declared] = $this->readInfo($book['Layihə'] ?? []);
        $known = $project->sites()->pluck('code')->all();
        [$rows, $errors] = $this->readRows($sheet, array_merge($known, array_map(strval(...), array_keys($declared))), $priced ? self::REQUIRED : array_diff_key(self::REQUIRED, ['sale_price' => '']));
        if (! $rows) {
            throw new ImportProblem('“Smeta” vərəqində doldurulmuş sətir yoxdur.');
        }
        $used = array_column($rows, 'site');
        $new = array_filter($declared, fn ($code) => in_array((string) $code, $used, true) && ! in_array((string) $code, $known, true), ARRAY_FILTER_USE_KEY);

        return ['info' => $info, 'rows' => $rows, 'errors' => $errors, 'new_sites' => $new];
    }

    /** The project sheet: the estimate's number, date, VAT and the list of buildings. */
    private function readInfo(array $sheet): array
    {
        $info = ['number' => '', 'dated_on' => '', 'vat' => ''];
        $sites = [];
        $listing = false;
        foreach ($sheet as $number => $cells) {
            if ($number > self::MAX_SITES) {
                break;
            }
            [$label, $second] = [Text::clean($cells[1] ?? null), $cells[2] ?? null];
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

    private function readRows(array $sheet, array $known, array $required): array
    {
        $positions = Workbook::columns($sheet[1] ?? [], self::COLUMNS);
        if ($missing = array_diff_key($required, $positions)) {
            throw new ImportProblem('Bu sütunlar tapılmadı: '.implode(', ', $missing).'. Şablonun başlıqlarını dəyişməyin.');
        }

        unset($sheet[1]);
        $rows = $errors = $seen = [];
        foreach ($sheet as $number => $cells) {
            $raw = [];
            foreach (self::COLUMNS as $field) {
                $raw[$field] = $cells[$positions[$field] ?? 0] ?? null;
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
            $value = Workbook::number($raw[$field]);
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

    /**
     * Estimates of the project that have rows of this file already: then it may be one of them, corrected.
     * The building and the number alone do not say so, because every estimate begins at 1.
     *
     * @param  list<array{site: string, seq: string, name: string}>  $rows
     * @return list<array{estimate: Estimate, count: int}>
     */
    public function repeated(Project $project, array $rows): array
    {
        $said = fn (string $site, string $seq, string $name) => Text::key(EstimateLine::codeOf($site, $seq), $name);
        $known = array_fill_keys(array_map(fn (array $row) => $said($row['site'], $row['seq'], $row['name']), $rows), true);
        $sites = $project->sites()->pluck('code', 'id');
        $lines = EstimateLine::whereIn('estimate_id', $project->estimates->modelKeys())->whereNull('removed_in')->toBase()->get(['estimate_id', 'site_id', 'seq', 'name'])
            ->filter(fn (object $line) => isset($known[$said($sites[$line->site_id], $line->seq, $line->name)]))->countBy('estimate_id');

        return $project->estimates->whereIn('id', $lines->keys())->map(fn (Estimate $estimate) => ['estimate' => $estimate, 'count' => $lines[$estimate->id]])->values()->all();
    }

    private static function place(ImportDraft $draft): string
    {
        return "estimates/{$draft->project->code}/".basename($draft->file);
    }

    /** The file goes on lying next to the estimate. Without it nothing is saved. */
    public static function keep(ImportDraft $draft): string
    {
        return Files::copy($draft->file, self::place($draft));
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
            Drawings::follow($project);

            return $estimate;
        };
        $estimate = $project->isTender() ? Tenders::change($project, $save) : $project->exclusively($save);
        $draft->delete();

        return $estimate;
    }
}
