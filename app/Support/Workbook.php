<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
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
     * @return array<string, array<int, array<int, string|int|float|bool>>> what stands in the cells, by sheet, row and column, see WorkbookReader
     */
    public static function read(string $path, array $sheets, int $rows, string $broken): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImportProblem($broken);
        }
        [$size, $parts] = [0, []];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $part = $zip->statIndex($i);
            $size += $part['size'];
            $parts[strtolower(strtr($part['name'], '\\', '/'))] = $i;
        }
        if ($size > self::MAX_UNPACKED) {
            throw new ImportProblem('Fayl çox böyükdür.');
        }
        try {
            return (new WorkbookReader($zip, $parts))->read($sheets, $rows);
        } catch (Throwable $error) {
            report($error);
            throw new ImportProblem($broken);
        } finally {
            $zip->close();
        }
    }

    /**
     * Finds the columns by their titles.
     *
     * @param  array<int, mixed>  $row  the first one of the sheet
     * @param  array<string, string>  $titles  title in small letters => name of the field
     * @return array<string, int> name of the field => column
     */
    public static function columns(array $row, array $titles): array
    {
        $positions = [];
        foreach ($row as $column => $title) {
            $title = trim(str_replace('*', '', Text::lower(Text::clean($title))));
            if (isset($titles[$title])) {
                $positions[$titles[$title]] = $column;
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
