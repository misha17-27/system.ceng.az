<?php

namespace App\Support\Summary;

use App\Models\Project;
use App\Support\LongTable;
use App\Support\Money\ProjectMoney;
use App\Support\Workbook;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Pagination\Paginator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A report as the page, Excel and the paper have it: all three take its columns, its rows and its totals from here and from nowhere else. */
class Table
{
    public const TEXT = 'text';

    public const QUANTITY = 'quantity';

    public const MONEY = 'money';

    public const DAY = 'day';

    /** More does not go on paper: the person chooses less or takes Excel. */
    public const PAPER = 2000;

    /** What stands where nobody knows a number yet. It is no zero. */
    public const UNKNOWN = 'məlum deyil';

    /**
     * @param  array<string, array{string, string, int}>  $columns  by key: the name, what stands there, and the width in Excel
     * @param  int  $count  how many rows there are
     * @param  Closure(int, ?int): iterable<object>  $rows  from which one on, and how many of them. Null: all that are left. See row()
     * @param  ?object  $total  of everything that was chosen, whatever page is open
     * @param  list<string>  $remarks  what has to be known to read it right
     * @param  ?array<string, BigDecimal>  $top  what the page says first, by name. Null: the sums of the total
     * @param  list<string>  $partial  the names of those that lack something
     * @param  bool  $isNoted  whether a few words may stand below its numbers. In Excel a number stays a number, so there they have a column of their own
     * @param  list<object>  $reasons  why a sum is not all of it, see ProjectMoney::reasons(). On the page every name leads to where it is put right
     */
    public function __construct(
        public readonly array $columns, public readonly int $count, private readonly Closure $rows, public readonly ?object $total = null, public readonly array $remarks = [],
        private readonly ?array $top = null, public readonly array $partial = [], private readonly bool $isNoted = false, public readonly array $reasons = [],
    ) {}

    /** What Excel and the paper say below the rows. @return list<string> */
    public function notes(): array
    {
        return [...array_map(fn (object $reason, int $at) => ($at === 0 ? 'Natamam hesab, çünki: ' : '').ProjectMoney::inWords($reason), $this->reasons, array_keys($this->reasons)), ...$this->remarks];
    }

    /** The page has fifty rows at a time, so the sums of everything stand above them. On paper and in Excel they are the last row. @return array<string, BigDecimal> */
    public function top(): array
    {
        $sums = array_filter($this->total->cells ?? [], fn (mixed $sum, string $key) => $sum instanceof BigDecimal && ($this->columns[$key][1] ?? '') === self::MONEY, ARRAY_FILTER_USE_BOTH);

        return $this->top ?? array_combine(array_map(fn (string $key) => $this->columns[$key][0], array_keys($sums)), $sums);
    }

    /**
     * @param  array<string, BigDecimal|string|null>  $cells  by column; a day as it is in the database. Null: nobody knows it yet. What is left out stays empty
     * @param  array<string, string>  $links  by column, only what this person may open
     * @param  array<string, string>  $hints  by column, a few small words below. On paper they stand there, too, and in Excel those of a number in "Qeyd"
     * @param  bool  $isSum  a sum of other rows
     */
    public static function row(array $cells, array $links = [], array $hints = [], bool $isSum = false): object
    {
        return (object) ['cells' => $cells, 'links' => $links, 'hints' => array_filter($hints, filled(...)), 'isSum' => $isSum];
    }

    /** @return iterable<object> */
    public function rows(int $from = 0, ?int $many = null): iterable
    {
        return ($this->rows)($from, $many);
    }

    public function page(int $size = 50, string $name = 'sehife'): Paginator
    {
        $page = min(Paginator::resolveCurrentPage($name), max(1, (int) ceil($this->count / $size)));
        $rows = $this->rows(($page - 1) * $size, $size + 1);

        return (new Paginator(is_array($rows) ? $rows : iterator_to_array($rows, false), $size, $page, ['path' => Paginator::resolveCurrentPath(), 'pageName' => $name]))->withQueryString();
    }

    public static function isNumber(string $what): bool
    {
        return $what === self::QUANTITY || $what === self::MONEY;
    }

    /**
     * The same as an Excel book.
     *
     * @param  list<string>  $words  what was chosen, see Choice::words()
     */
    public function book(string $title, array $words): LongTable
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(mb_substr(strtr($title, '\\/?*[]:', '       '), 0, 31));
        $columns = [...$this->columns, ...$this->isNoted ? ['note' => ['Qeyd', self::TEXT, 30]] : []];
        $last = Coordinate::stringFromColumnIndex(count($columns));
        foreach ([$title, ...$words] as $index => $text) {
            $sheet->setCellValueExplicit('A'.($index + 1), $text, DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $head = count($words) + 3;
        // The two rows below the names are the patterns: an ordinary row, and a sum.
        [$plain, $sum, $letters] = [$head + 1, $head + 2, []];
        foreach (array_keys($columns) as $index => $key) {
            [$name, $what, $width] = $columns[$key];
            $letters[$key] = $letter = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit("{$letter}{$head}", $name, DataType::TYPE_STRING);
            $sheet->getColumnDimension($letter)->setWidth($width);
            $style = $sheet->getStyle("{$letter}{$plain}:{$letter}{$sum}");
            $style->getAlignment()->setVertical('top')->setWrapText($what === self::TEXT)->setHorizontal(self::isNumber($what) ? 'right' : 'left');
            $style->getNumberFormat()->setFormatCode([self::TEXT => '@', self::QUANTITY => '#,##0.00##', self::MONEY => '#,##0.00', self::DAY => 'dd.mm.yyyy'][$what]);
        }
        $sheet->getStyle("A{$head}:{$last}{$head}")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '011640']], 'alignment' => ['wrapText' => true, 'vertical' => 'center']]);
        $sheet->getStyle("A{$sum}:{$last}{$sum}")->getFont()->setBold(true);
        $sheet->freezePane("A{$plain}");
        Workbook::forPaper($sheet, $head);
        $table = new LongTable($book, $plain);
        $numbers = array_filter($columns, fn (array $column) => self::isNumber($column[1]));
        $add = function (object $row) use ($table, $columns, $numbers, $letters, $plain, $sum): void {
            $cells = $this->isNoted ? [$letters['note'] => implode(', ', array_unique(explode(', ', implode(', ', array_intersect_key($row->hints, $numbers)))))] : [];
            if (isset($row->cells['code']) && ! isset($letters['code'])) {
                $row->cells['name'] = "{$row->cells['code']} {$row->cells['name']}";
            }
            foreach ($row->cells as $key => $value) {
                if (isset($letters[$key])) {
                    $cells[$letters[$key]] = $this->cell($value, $columns[$key][1], isset($numbers[$key]) ? null : $row->hints[$key] ?? null);
                }
            }
            $table->add($cells, $row->isSum ? $sum : $plain);
        };
        foreach ($this->rows() as $row) {
            $add($row);
        }
        $this->total && $add($this->total);
        foreach ($this->notes() as $text) {
            $table->add(['A' => $text], $plain);
        }

        return $table;
    }

    /** @param string $file what the file is called, before the project and the day */
    public function download(string $title, array $words, string $file, ?Project $project): StreamedResponse
    {
        $book = $this->book($title, $words);

        return response()->streamDownload(fn () => $book->save('php://output'), "{$file}_".($project->code ?? 'butun').'_'.today()->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    private function cell(BigDecimal|string|null $value, string $what, ?string $hint): BigDecimal|string|float
    {
        return match (true) {
            $value === null => self::UNKNOWN,
            $what === self::DAY && $value !== '' => intdiv(strtotime(substr($value, 0, 10).' UTC'), 86400) + 25569.0,
            is_string($value) && $hint !== null => "{$value}\n{$hint}",
            default => $value,
        };
    }
}
