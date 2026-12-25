<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Closure;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx\StringTable;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx\Worksheet as SheetPart;

/**
 * An Excel file with a table of thousands of rows. The library makes all that is around the rows, and one row of every kind as a pattern: how it looks, and its formulas.
 * The rows themselves are written here, as they stand in the file. As cells of the library they take thirty times as long, and most of the memory.
 */
class LongTable extends Xlsx
{
    private readonly Worksheet $sheet;

    /** @var array<int, array<string, array{int, ?string}>> by row and column: the number of the look, and the formula with {row} in place of the number of its row */
    private array $patterns = [];

    /** @var array<int, int> the same looks for a text that starts like a formula, see quoted() */
    private array $quoted = [];

    /** @var array<int|string, int> every text stands in the file once, and the cells have its number */
    private array $texts = [];

    private string $rows = '';

    private int $next;

    /** @param int $first the row where the table begins, in the sheet that is open. The patterns stand there until the rows take their place */
    public function __construct(private readonly Spreadsheet $book, private readonly int $first = 2)
    {
        parent::__construct($book);
        // Now the looks have the numbers that they will have in the file.
        $book->garbageCollect();
        $this->sheet = $book->getActiveSheet();
        // Or whoever opens the file finds chosen whatever was given its look last.
        $this->sheet->setSelectedCells("A{$first}");
        foreach ($this->sheet->getCoordinates() as $place) {
            [$column, $row] = Coordinate::coordinateFromString($place);
            if ($row >= $first) {
                $cell = $this->sheet->getCell($place);
                $formula = $cell->getDataType() === DataType::TYPE_FORMULA ? preg_replace('/(?<![A-Z\d$])(\$?[A-Z]+)'.$row.'(?!\d)/', '$1{row}', substr($cell->getValue(), 1)) : null;
                $this->patterns[$row][$column] = [$cell->getXfIndex(), $formula === null ? null : htmlspecialchars($formula, ENT_XML1)];
            }
        }
        $this->next = $first;
    }

    /**
     * @param  array<string, string|int|float|BigDecimal|null>  $cells  by column. A string is a text, even if it looks like a number or like a formula
     * @param  int  $like  the row that is its pattern
     */
    public function add(array $cells, int $like): void
    {
        $row = $this->next++;
        $this->rows .= "<row r=\"{$row}\">";
        foreach ($this->patterns[$like] as $column => [$look, $formula]) {
            $value = $cells[$column] ?? '';
            $this->rows .= match (true) {
                $formula !== null => "<c r=\"{$column}{$row}\" s=\"{$look}\"><f>".str_replace('{row}', $row, $formula).'</f></c>',
                $value === '' => "<c r=\"{$column}{$row}\" s=\"{$look}\"/>",
                is_string($value) => "<c r=\"{$column}{$row}\" s=\"".($value[0] === '=' ? $this->quoted($look) : $look).'" t="s"><v>'.($this->texts[$value] ??= count($this->texts)).'</v></c>',
                default => "<c r=\"{$column}{$row}\" s=\"{$look}\"><v>{$value}</v></c>",
            };
        }
        $this->rows .= '</row>';
    }

    /** The same look, marked as that of a text. Without the mark Excel makes a formula of what starts like one as soon as somebody opens the cell to correct it. */
    private function quoted(int $look): int
    {
        if (! isset($this->quoted[$look])) {
            $style = (clone $this->book->getCellXfByIndex($look))->setQuotePrefix(true);
            $this->book->addCellXf($style);
            // The library leaves out a look that no cell has. This one stands below the patterns, and goes with them.
            $this->sheet->getCell([$look + 1, array_key_last($this->patterns) + 1])->setXfIndex($style->getIndex());
            $this->quoted[$look] = $style->getIndex();
        }

        return $this->quoted[$look];
    }

    /** The texts of the rows are numbered first, and those of the library after them. */
    public function getWriterPartStringTable(): StringTable
    {
        return new class($this, fn () => array_map(DataType::checkString(...), array_keys($this->texts))) extends StringTable
        {
            public function __construct(Xlsx $writer, private readonly Closure $texts)
            {
                parent::__construct($writer);
            }

            public function createStringTable(Worksheet $worksheet, ?array $existingTable = null): array
            {
                return parent::createStringTable($worksheet, $existingTable ?: ($this->texts)());
            }

            /** Where a PDF divides a word at the end of a line, browsers copy the first of these marks. No Excel file may have them. */
            public function writeStringTable(array $stringTable): string
            {
                return str_replace(["\u{FFFE}", "\u{FFFF}"], '', parent::writeStringTable($stringTable));
            }
        };
    }

    public function getWriterPartWorksheet(): SheetPart
    {
        return new class($this, fn (Worksheet $sheet, string $xml) => $sheet === $this->sheet ? $this->filled($xml) : $xml) extends SheetPart
        {
            public function __construct(Xlsx $writer, private readonly Closure $filled)
            {
                parent::__construct($writer);
            }

            public function writeWorksheet(Worksheet $worksheet, array $stringTable = [], bool $includeCharts = false): string
            {
                return ($this->filled)($worksheet, parent::writeWorksheet($worksheet, $stringTable, $includeCharts));
            }
        };
    }

    /** The sheet with the rows in the place of the patterns. */
    private function filled(string $xml): string
    {
        $start = strpos($xml, "<row r=\"{$this->first}\"");
        $before = preg_replace('/<dimension ref="[A-Z]+\d+:[A-Z]+\K\d+/', (string) ($this->next - 1), substr($xml, 0, $start));

        return $before.$this->rows.substr($xml, strpos($xml, '</sheetData>', $start));
    }
}
