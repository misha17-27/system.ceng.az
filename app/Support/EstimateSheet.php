<?php

namespace App\Support;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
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

    public function book(): Spreadsheet
    {
        $book = IOFactory::load(resource_path('templates/Smeta_sablonu.xlsx'));
        $lines = $this->estimate->lines()->with('site')->get();
        [$info, $sheet] = [$book->getSheetByName('Layihə'), $book->getSheetByName('Smeta')];
        $sites = $this->estimate->project->sites->sortBy(fn (Site $site) => [$site->code !== Site::GENERAL, $site->code])->values();
        $this->makeRoom($info, $sheet, $lines->count(), $sites->count());
        $this->describe($info, $sites);
        foreach ($lines as $index => $line) {
            $this->write($sheet, $index + 2, $line);
        }
        // The cells of the template show two decimals: 1,505 would look like 1,51.
        $sheet->getStyle('H2:K'.($lines->count() + 1))->getNumberFormat()->setFormatCode('#,##0.00##');
        $book->setActiveSheetIndexByName('Smeta');

        return $book;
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

    private function write(Worksheet $sheet, int $row, EstimateLine $line): void
    {
        foreach (['B' => $line->site->code, 'C' => $line->section, 'D' => $line->name, 'E' => $line->spec, 'F' => EstimateLine::KINDS[$line->kind], 'G' => $line->unit, 'M' => $line->note] as $column => $value) {
            $this->text($sheet, $column.$row, $value);
        }
        // "014" and "1.10" are not numbers: Excel would make 14 and 1.1 of them.
        $line->seq === (string) (int) $line->seq ? $sheet->setCellValue("A{$row}", (int) $line->seq) : $this->text($sheet, "A{$row}", $line->seq);
        foreach (['H' => $line->quantity, 'I' => $line->sale_price, 'J' => $line->purchase_price, 'K' => $line->labor_price] as $column => $value) {
            // An empty cell means that the price is not known, and that is not zero.
            if ($value !== null) {
                $sheet->setCellValueExplicit($column.$row, $value, DataType::TYPE_NUMERIC);
            }
        }
    }

    /** Whatever a person has typed stays a text, even if it starts like a formula. */
    private function text(Worksheet $sheet, string $cell, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
        }
    }

    private function makeRoom(Worksheet $info, Worksheet $sheet, int $lines, int $sites): void
    {
        $last = max(self::LAST_LINE, $lines + 1 + self::SPARE);
        $lastSite = max(self::LAST_SITE, self::FIRST_SITE + $sites - 1 + self::SPARE_SITES);
        if ($last === self::LAST_LINE && $lastSite === self::LAST_SITE) {
            return;
        }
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
        if ($last > self::LAST_LINE) {
            $sheet->duplicateStyle($sheet->getStyle('A'.self::LAST_LINE), 'A'.(self::LAST_LINE + 1).":N{$last}");
            foreach (['H', 'L', 'N'] as $column) {
                $sheet->duplicateStyle($sheet->getStyle($column.self::LAST_LINE), $column.(self::LAST_LINE + 1).":{$column}{$last}");
            }
            $sheet->duplicateStyle($sheet->getStyle('H'.self::LAST_LINE), 'I'.(self::LAST_LINE + 1).":K{$last}");
        }
        [$sum, $check] = [$sheet->getCell('L2')->getValue(), $wide($sheet->getCell('N2')->getValue())];
        for ($row = 2; $row <= $last; $row++) {
            foreach (['L' => $sum, 'N' => $check] as $column => $formula) {
                $sheet->setCellValueExplicit($column.$row, preg_replace('/(?<![A-Z$\d])([A-N])2(?!\d)/', '${1}'.$row, $formula), DataType::TYPE_FORMULA);
            }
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
