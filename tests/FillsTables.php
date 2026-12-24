<?php

namespace Tests;

use App\Models\Drawing;
use App\Models\DrawingLine;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** The volumes of a drawing in Excel: the table is taken from the page, filled in and loaded back. */
trait FillsTables
{
    /** The table as it is taken from the page. */
    private function book(Drawing $drawing, string $who = 'manager'): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'tbl');
        file_put_contents($path, $this->switchTo($who)->get(route('drawings.table.excel', $drawing->id))->assertOk()->streamedContent());

        return IOFactory::load($path);
    }

    /** @param array<string, mixed> $cells what the engineer has typed into the table */
    private function filled(Spreadsheet $book, array $cells): UploadedFile
    {
        foreach ($cells as $cell => $value) {
            $book->getActiveSheet()->setCellValue($cell, $value);
        }
        $path = tempnam(sys_get_temp_dir(), 'tbl');
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'cedvel.xlsx', null, null, true);
    }

    private function sendTable(Drawing $drawing, array $cells, array $more = [], ?Spreadsheet $book = null, string $who = 'manager'): TestResponse
    {
        $file = $this->filled($book ?? $this->book($drawing, $who), $cells);
        $this->switchTo($who);

        return $this->post(route('drawings.table', $drawing->id), ['file' => $file, 'version' => $this->versionOf(route('drawings.table', $drawing->id)), ...$more]);
    }

    /** Only the columns that are seen are sorted, and the hidden one stays where it is. @param list<int> $order which row comes to this place */
    private function sorted(Spreadsheet $book, array $order): Spreadsheet
    {
        $sheet = $book->getActiveSheet();
        $rows = $sheet->rangeToArray('A2:I'.(1 + count($order)), null, false, false);
        foreach ($order as $to => $from) {
            foreach ($rows[$from] as $column => $value) {
                $sheet->setCellValue([$column + 1, $to + 2], $value);
            }
        }

        return $book;
    }

    /** @return list<string> what the document has now: name, quantity, sheet and code in the estimate */
    private function volumes(Drawing $drawing): array
    {
        return $drawing->lines()->with('estimateLine.site')->get()
            ->map(fn (DrawingLine $line) => implode(' | ', [$line->name, ($line->quantity === null ? '?' : box($line->quantity))." {$line->unit}", $line->place ?? '-', $line->planned()?->code() ?? '-']))->sort()->values()->all();
    }

    /** What is wrong with the table, as its page says it. */
    private function mistakes(Drawing $drawing): string
    {
        return $this->said($this->get(route('drawings.table', $drawing->id))->assertOk());
    }
}
