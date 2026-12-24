<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\Offer;
use App\Models\Site;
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
        $lines->each(fn (EstimateLine $line) => $line->setRelation('site', $sites[$line->site_id]));

        return $lines->toBase()->groupBy('estimate_id')->map(fn (Collection $lines) => (object) [
            'number' => $lines->first()->estimate_number, 'vat' => $lines->first()->estimate_vat, 'total' => self::sum($lines),
            'sites' => $lines->groupBy('site_id')->sortBy(fn (Collection $lines, int $id) => $sites[$id]->code)->map(fn (Collection $lines, int $id) => (object) [
                'site' => $sites[$id], 'total' => self::sum($lines),
                'sections' => $lines->groupBy('section')->map(fn (Collection $lines, string $name) => (object) ['name' => $name, 'total' => self::sum($lines), 'lines' => $lines])->values(),
            ])->values(),
        ])->values();
    }

    private static function sum(Collection $lines): BigDecimal
    {
        return $lines->reduce(fn (BigDecimal $sum, EstimateLine $line) => $sum->plus($line->saleTotal()), BigDecimal::zero());
    }

    public function filename(): string
    {
        return "Teklif_{$this->offer->project->code}_v{$this->offer->version}.xlsx";
    }

    public function book(): Spreadsheet
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Qiymət təklifi');
        // Whatever a person has typed stays a text, even if it starts like a formula.
        $text = fn (string $cell, ?string $value) => $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
        $number = fn (string $cell, BigDecimal|string $value) => $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_NUMERIC);
        $bold = fn (int $row) => $sheet->getStyle("A{$row}:G{$row}")->getFont()->setBold(true);
        $text('A1', 'Qiymət təklifi');
        $bold(1);
        $row = 2;
        foreach ($this->facts() as $name => $value) {
            $text("A{$row}", $name);
            $text("B{$row}", $value);
            $row++;
        }
        $row++;
        foreach (array_keys(self::COLUMNS) as $index => $name) {
            $text(chr(65 + $index).$row, $name);
        }
        $bold($row);
        $sheet->getStyle("E{$row}:G{$row}")->getAlignment()->setHorizontal('right');
        Workbook::forPaper($sheet, $row);
        [$first, $fractions] = [++$row, []];
        foreach ($this->estimates() as $part) {
            $text("A{$row}", "Smeta {$part->number}, {$part->vat}");
            $bold($row++);
            foreach ($part->sites as $place) {
                $text("A{$row}", "{$place->site->code} {$place->site->name}");
                $bold($row++);
                foreach ($place->sections as $section) {
                    foreach ($section->lines as $line) {
                        $text("A{$row}", $line->code());
                        $text("B{$row}", $line->name);
                        $text("C{$row}", $line->spec);
                        $text("D{$row}", $line->unit);
                        $number("E{$row}", $line->quantity);
                        $fractions[$row] = BigDecimal::of($line->quantity)->strippedOfTrailingZeros()->getScale();
                        $number("F{$row}", $line->sale_price);
                        $number("G{$row}", $line->saleTotal());
                        $row++;
                    }
                    $text("B{$row}", "{$section->name}, cəmi");
                    $number("G{$row}", $section->total);
                    $bold($row++);
                }
                $text("B{$row}", "{$place->site->code}, cəmi");
                $number("G{$row}", $place->total);
                $bold($row++);
            }
            $text("B{$row}", "Smeta {$part->number}, cəmi");
            $number("G{$row}", $part->total);
            $bold($row++);
        }
        $text("B{$row}", 'Yekun, AZN');
        $number("G{$row}", $this->offer->amount);
        $bold($row);
        // "#,##0.####" would be shorter, but Excel shows 100 with it as "100,".
        $sheet->getStyle("E{$first}:E{$row}")->getNumberFormat()->setFormatCode('#,##0');
        foreach (array_filter($fractions) as $at => $places) {
            $sheet->getStyle("E{$at}")->getNumberFormat()->setFormatCode('#,##0.'.str_repeat('0', $places));
        }
        $sheet->getStyle("F{$first}:F{$row}")->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle("G{$first}:G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("A1:G{$row}")->getAlignment()->setVertical('top');
        $sheet->getStyle("B1:C{$row}")->getAlignment()->setWrapText(true);
        foreach (array_values(self::COLUMNS) as $index => $width) {
            $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
        }

        return $book;
    }
}
