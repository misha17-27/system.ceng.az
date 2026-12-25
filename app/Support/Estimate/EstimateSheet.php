<?php

namespace App\Support\Estimate;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Site;
use App\Support\LongTable;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The present version in our own template: to be corrected in Excel and loaded back as the next one. */
class EstimateSheet
{
    /** The template is ready for this many lines and buildings. What does not fit gets the same formulas, lists and colours. */
    private const LAST_LINE = 1001;

    private const FIRST_SITE = 13;

    private const LAST_SITE = 33;

    /** Empty rows to type new lines and buildings in. */
    private const SPARE = 200;

    private const SPARE_SITES = 10;

    public function __construct(private readonly Estimate $estimate) {}

    public function filename(): string
    {
        return implode('_', array_filter([$this->estimate->project->code, 'smeta', Str::slug($this->estimate->number), "v{$this->estimate->version}"])).'.xlsx';
    }

    public function table(): LongTable
    {
        // Of the prepared lines two are enough: the second row is the pattern of a line, and the third one of an empty row below.
        $book = (new Xlsx)->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $worksheetName !== 'Smeta' || $row <= 3;
            }
        })->load(resource_path('templates/Smeta_sablonu.xlsx'));
        [$info, $sheet] = [$book->getSheetByName('Layihə'), $book->getSheetByName('Smeta')];
        $lines = $this->estimate->lines()->with('site')->get();
        $sites = $this->estimate->project->sites->sortBy(fn (Site $site) => [$site->code !== Site::GENERAL, $site->code])->values();
        $last = max(self::LAST_LINE, $lines->count() + 1 + self::SPARE);
        $this->makeRoom($info, $sheet, $last, $sites->count());
        $this->describe($info, $sites);
        // The cells of the template show two decimals: 1,505 would look like 1,51.
        $sheet->getStyle('H2:K2')->getNumberFormat()->setFormatCode('#,##0.00##');
        $book->setActiveSheetIndexByName('Smeta');
        $table = new LongTable($book);
        foreach ($lines as $line) {
            $table->add($this->cells($line), 2);
        }
        for ($row = $lines->count() + 2; $row <= $last; $row++) {
            $table->add([], 3);
        }

        return $table;
    }

    private function describe(Worksheet $info, Collection $sites): void
    {
        $project = $this->estimate->project;
        foreach (['B3' => $project->name, 'B4' => $project->customer->name, 'B5' => $project->address, 'B6' => $this->estimate->number, 'B8' => $this->estimate->vat] as $cell => $value) {
            $this->text($info, $cell, $value);
        }
        if ($day = $this->estimate->dated_on) {
            $info->setCellValue('B7', Date::PHPToExcel($day->format('Y-m-d')));
        }
        foreach ($sites as $index => $site) {
            $this->text($info, 'A'.(self::FIRST_SITE + $index), $site->code);
            $this->text($info, 'B'.(self::FIRST_SITE + $index), $site->name);
        }
    }

    /** @return array<string, string|int|BigDecimal|null> by column. An empty cell means that the price is not known, and that is not zero */
    private function cells(EstimateLine $line): array
    {
        $number = fn (?string $value) => $value === null ? null : BigDecimal::of($value);

        return [
            // "014" and "1.10" are not numbers: Excel would make 14 and 1.1 of them.
            'A' => $line->seq === (string) (int) $line->seq ? (int) $line->seq : $line->seq,
            'B' => $line->site->code, 'C' => $line->section, 'D' => $line->name, 'E' => $line->spec, 'F' => EstimateLine::KINDS[$line->kind], 'G' => $line->unit,
            'H' => $number($line->quantity), 'I' => $number($line->sale_price), 'J' => $number($line->purchase_price), 'K' => $number($line->labor_price), 'M' => $line->note,
        ];
    }

    /** Whatever a person has typed stays a text, even if it starts like a formula. */
    private function text(Worksheet $sheet, string $cell, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
        }
    }

    private function makeRoom(Worksheet $info, Worksheet $sheet, int $last, int $sites): void
    {
        $lastSite = max(self::LAST_SITE, self::FIRST_SITE + $sites - 1 + self::SPARE_SITES);
        if ($lastSite > self::LAST_SITE) {
            $info->insertNewRowBefore(self::LAST_SITE, $lastSite - self::LAST_SITE);
        }
        $wide = fn (string $formula) => str_replace(['$'.self::LAST_LINE, '$A$'.self::LAST_SITE], ['$'.$last, '$A$'.$lastSite], $formula);
        foreach (['C', 'D', 'E'] as $column) {
            $formula = $wide($info->getCell($column.self::FIRST_SITE)->getValue());
            for ($row = self::FIRST_SITE; $row <= $lastSite; $row++) {
                $info->setCellValue($column.$row, str_replace('$A'.self::FIRST_SITE, '$A'.$row, $formula));
            }
            $info->setCellValue($column.($lastSite + 1), $wide($info->getCell($column.($lastSite + 1))->getValue()));
        }
        foreach (['N2', 'N3'] as $check) {
            $sheet->setCellValue($check, $wide($sheet->getCell($check)->getValue()));
        }
        $lists = $sheet->getDataValidationCollection();
        foreach ($lists as $range => $list) {
            $sheet->setDataValidation($range, null);
            $sheet->setDataValidation(str_replace((string) self::LAST_LINE, (string) $last, $range), $list->setFormula1($wide($list->getFormula1())));
        }
        foreach ($sheet->getConditionalStylesCollection() as $range => $styles) {
            $sheet->removeConditionalStyles($range);
            $sheet->setConditionalStyles(str_replace((string) self::LAST_LINE, (string) $last, $range), $styles);
        }
    }
}
