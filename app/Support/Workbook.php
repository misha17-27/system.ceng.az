<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;
use ZipArchive;

/** Reads an Excel file that somebody has sent: only the sheets and rows that are asked for, and nothing that unpacks into something enormous. Our own files get their paper here. */
class Workbook
{
    private const MAX_UNPACKED = 150 * 1024 * 1024;

    /**
     * @param  list<string>  $sheets
     * @param  int  $rows  how far down the sheets are read
     * @param  string  $broken  what is said when it is no Excel file at all
     */
    public static function open(string $path, array $sheets, int $rows, string $broken): Spreadsheet
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImportProblem($broken);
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
            // The reader stumbles over a file that has none of the sheets. Here it is an empty one, and each page says itself which sheet it misses.
            if (! array_intersect($sheets, $reader->listWorksheetNames($path))) {
                return new Spreadsheet;
            }
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly($sheets);
            $reader->setReadFilter(new class($rows) implements IReadFilter
            {
                public function __construct(private readonly int $rows) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return strlen($columnAddress) === 1 && $row <= $this->rows;
                }
            });

            return $reader->load($path);
        } catch (Throwable $error) {
            report($error);
            throw new ImportProblem($broken);
        }
    }

    /**
     * Finds the columns by their titles in the first row.
     *
     * @param  array<string, string>  $titles  title in small letters => name of the field
     * @return array<string, int> name of the field => column
     */
    public static function columns(Worksheet $sheet, array $titles): array
    {
        $positions = [];
        foreach ($sheet->rangeToArray('A1:Z1', null, false, false)[0] as $index => $title) {
            $title = trim(str_replace('*', '', Text::lower(Text::clean($title))));
            if (isset($titles[$title])) {
                $positions[$titles[$title]] = $index + 1;
            }
        }

        return $positions;
    }

    /** On paper all columns stand side by side, and every page begins with the row of the titles. */
    public static function forPaper(Worksheet $sheet, int $titles = 1): void
    {
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd($titles, $titles);
        $sheet->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);
    }

    /** What stands in a cell. A formula counts with the value Excel last saved for it. */
    public static function value(Worksheet $sheet, ?int $column, int $row): mixed
    {
        $cell = $column !== null && $sheet->cellExists([$column, $row]) ? $sheet->getCell([$column, $row]) : null;

        return $cell?->isFormula() ? $cell->getOldCalculatedValue() : $cell?->getValue();
    }

    /** A number from a cell, with four decimals. Null if it is something else. */
    public static function number(mixed $value): ?BigDecimal
    {
        $text = is_bool($value) ? '' : str_replace([' ', ','], ['', '.'], Text::clean($value));
        if (strlen($text) > 40 || ! preg_match('/^-?\d+(\.\d+)?(E[+-]?\d{1,2})?$/i', $text)) {
            return null;
        }
        try {
            return BigDecimal::of($text)->toScale(4, RoundingMode::HalfUp);
        } catch (MathException) {
            return null;
        }
    }
}
