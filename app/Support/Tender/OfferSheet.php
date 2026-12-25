<?php

namespace App\Support\Tender;

use App\Models\EstimateLine;
use App\Models\Offer;
use App\Models\Site;
use App\Support\LongTable;
use App\Support\Workbook;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** An approved version as the customer gets it: what will be built and for how much. The company's own prices are not even read here. */
class OfferSheet
{
    private const COLUMNS = ['Kod' => 16, 'Ad' => 50, 'Marka, xüsusiyyət' => 30, 'Vahid' => 10, 'Miqdar' => 14, 'Qiymət, AZN' => 16, 'Məbləğ, AZN' => 18];

    public function __construct(public readonly Offer $offer) {}

    /** @return array<string, string> what stands above the table */
    public function facts(): array
    {
        return array_filter([
            ...array_combine(['Sifarişçi', 'Obyekt', 'Ünvan', 'Tender nömrəsi'], Offers::heading($this->offer)),
            'Təklif' => "{$this->offer->project->code}, versiya {$this->offer->version}", 'Tarix' => $this->offer->approved_at->format('d.m.Y'),
        ]);
    }

    /** @return Collection<int, object{number: string, vat: string, total: BigDecimal, sites: Collection}> estimates, their buildings, the sections of each and the lines, every part with its own sum */
    public function estimates(): Collection
    {
        $rows = DB::table('offer_lines')->where('offer_id', $this->offer->id)->orderBy('estimate_id')->orderBy('position')
            ->get(['estimate_id', 'estimate_number', 'estimate_vat', 'site_id', 'seq', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'sale_price']);
        $lines = EstimateLine::hydrate($rows->all());
        $sites = Site::findMany($lines->pluck('site_id')->unique())->keyBy('id');
        relate($lines, 'site', 'site_id', $sites);

        return $lines->toBase()->groupBy('estimate_id')->map(function (Collection $lines) use ($sites) {
            $places = $lines->groupBy('site_id')->sortBy(fn (Collection $lines, int $id) => $sites[$id]->code)->map(function (Collection $lines, int $id) use ($sites) {
                $sections = $lines->groupBy('section')->map(fn (Collection $lines, string $name) => (object) ['name' => $name, 'total' => self::sum($lines->map->saleTotal()), 'lines' => $lines])->values();

                return (object) ['site' => $sites[$id], 'total' => self::sum($sections->pluck('total')), 'sections' => $sections];
            })->values();

            return (object) ['number' => $lines->first()->estimate_number, 'vat' => $lines->first()->estimate_vat, 'total' => self::sum($places->pluck('total')), 'sites' => $places];
        })->values();
    }

    /** @param Collection<int, BigDecimal> $sums */
    private static function sum(Collection $sums): BigDecimal
    {
        return $sums->reduce(fn (BigDecimal $all, BigDecimal $sum) => $all->plus($sum), BigDecimal::zero());
    }

    public function filename(): string
    {
        return "Teklif_{$this->offer->project->code}_v{$this->offer->version}.xlsx";
    }

    public function table(): LongTable
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Qiymət təklifi');
        // Whatever a person has typed stays a text, even if it starts like a formula.
        $text = fn (string $cell, ?string $value) => $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
        $text('A1', 'Qiymət təklifi');
        $sheet->getStyle('A1:G1')->getFont()->setBold(true);
        $row = 2;
        foreach ($this->facts() as $name => $value) {
            $text("A{$row}", $name);
            $text("B{$row}", $value);
            $row++;
        }
        $row++;
        foreach (array_keys(self::COLUMNS) as $index => $name) {
            $text(chr(65 + $index).$row, $name);
            $sheet->getColumnDimension(chr(65 + $index))->setWidth(self::COLUMNS[$name]);
        }
        $sheet->getStyle("E{$row}:G{$row}")->getAlignment()->setHorizontal('right');
        Workbook::forPaper($sheet, $row);
        // The patterns of the table: a sum and a heading are as bold as the titles, and below them stand the lines, by how many decimals the quantity has. "#,##0.####" would do for all of them, but Excel shows 100 with it as "100,".
        [$sum, $line, $last] = [$row + 1, $row + 2, $row + 6];
        $sheet->getStyle("A{$row}:G{$sum}")->getFont()->setBold(true);
        foreach (['#,##0', '#,##0', '#,##0.0', '#,##0.00', '#,##0.000', '#,##0.0000'] as $index => $format) {
            $sheet->getStyle('E'.($sum + $index))->getNumberFormat()->setFormatCode($format);
        }
        $sheet->getStyle("F{$sum}:F{$last}")->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle("G{$sum}:G{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("A1:G{$last}")->getAlignment()->setVertical('top');
        $sheet->getStyle("B1:C{$last}")->getAlignment()->setWrapText(true);

        $table = new LongTable($book, $sum);
        foreach ($this->estimates() as $part) {
            $table->add(['A' => "Smeta {$part->number}, {$part->vat}"], $sum);
            foreach ($part->sites as $place) {
                $table->add(['A' => "{$place->site->code} {$place->site->name}"], $sum);
                foreach ($place->sections as $section) {
                    foreach ($section->lines as $one) {
                        $quantity = BigDecimal::of($one->quantity)->strippedOfTrailingZeros();
                        $table->add(['A' => $one->code(), 'B' => $one->name, 'C' => $one->spec, 'D' => $one->unit, 'E' => $quantity, 'F' => BigDecimal::of($one->sale_price), 'G' => $one->saleTotal()], $line + $quantity->getScale());
                    }
                    $table->add(['B' => "{$section->name}, cəmi", 'G' => $section->total], $sum);
                }
                $table->add(['B' => "{$place->site->code}, cəmi", 'G' => $place->total], $sum);
            }
            $table->add(['B' => "Smeta {$part->number}, cəmi", 'G' => $part->total], $sum);
        }
        $table->add(['B' => 'Yekun, AZN', 'G' => BigDecimal::of($this->offer->amount)], $sum);

        return $table;
    }
}
