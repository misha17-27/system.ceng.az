<?php

namespace App\Support;

use App\Models\Estimate;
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
    private const COLUMNS = ['Kod' => 12, 'Ad' => 50, 'Marka, xüsusiyyət' => 30, 'Vahid' => 10, 'Miqdar' => 14, 'Qiymət, AZN' => 16, 'Məbləğ, AZN' => 18];

    public function __construct(public readonly Offer $offer)
    {
        $offer->loadMissing(['project.customer', 'project.tender']);
    }

    /** @return array<string, string> what stands above the table */
    public function facts(): array
    {
        $project = $this->offer->project;

        return array_filter([
            'Sifarişçi' => $project->customer->name, 'Obyekt' => $project->name, 'Ünvan' => $project->address, 'Tender nömrəsi' => $project->tender?->number,
            'Təklif' => "{$project->code}, versiya {$this->offer->version}", 'Tarix' => $this->offer->approved_at->format('d.m.Y'),
        ]);
    }

    /** @return Collection<int, object{estimate: Estimate, total: BigDecimal, sites: Collection}> estimates, their buildings, the sections of each and the lines, every part with its own sum */
    public function estimates(): Collection
    {
        $rows = DB::table('offer_lines')->where('offer_id', $this->offer->id)->orderBy('estimate_id')->orderBy('position')
            ->get(['estimate_id', 'site_id', 'seq', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'sale_price']);
        $lines = EstimateLine::hydrate($rows->all());
        [$estimates, $sites] = [Estimate::findMany($lines->pluck('estimate_id')->unique())->keyBy('id'), Site::findMany($lines->pluck('site_id')->unique())->keyBy('id')];
        $lines->each(fn (EstimateLine $line) => $line->setRelation('site', $sites[$line->site_id]));

        return $lines->toBase()->groupBy('estimate_id')->map(fn (Collection $lines, int $id) => (object) [
            'estimate' => $estimates[$id], 'total' => self::sum($lines),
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
        $first = ++$row;
        foreach ($this->estimates() as $part) {
            $text("A{$row}", "Smeta {$part->estimate->number}, {$part->estimate->vat}");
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
            $text("B{$row}", "Smeta {$part->estimate->number}, cəmi");
            $number("G{$row}", $part->total);
            $bold($row++);
        }
        $text("B{$row}", 'Yekun, AZN');
        $number("G{$row}", $this->offer->amount);
        $bold($row);
        $sheet->getStyle("E{$first}:E{$row}")->getNumberFormat()->setFormatCode('#,##0.####');
        $sheet->getStyle("F{$first}:F{$row}")->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle("G{$first}:G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("B1:C{$row}")->getAlignment()->setWrapText(true)->setVertical('top');
        foreach (array_values(self::COLUMNS) as $index => $width) {
            $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
        }

        return $book;
    }
}
