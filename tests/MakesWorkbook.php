<?php

namespace Tests;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** The template of the estimate, filled in as a person does it in Excel. */
trait MakesWorkbook
{
    /** @param array<array> $rows in the order of the columns of the template */
    protected function workbook(array $rows, string $number = 'S-1'): UploadedFile
    {
        $book = IOFactory::load(resource_path('templates/Smeta_sablonu.xlsx'));
        $info = $book->getSheetByName('Layihə');
        $info->setCellValue('B6', $number)->setCellValue('B7', 46378)->setCellValue('B8', 'ƏDV-siz');
        $info->fromArray([['B01', 'Bina 1'], ['B02', 'Bina 2']], null, 'A14');
        $book->getSheetByName('Smeta')->fromArray($rows, null, 'A2', true);
        $path = $this->tempFile();
        $writer = IOFactory::createWriter($book, 'Xlsx');
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);
        // A book and its sheets hold each other: a hundred of them would stay in memory until the last test.
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'smeta.xlsx', null, null, true);
    }

    /** One row of an estimate in Excel, in the order of its template. */
    protected function row(string $seq, string $name, string $quantity, array $more = []): array
    {
        return array_values([
            'seq' => $seq, 'site' => 'B01', 'section' => 'Dam işləri', 'name' => $name, 'spec' => null, 'kind' => 'İş və material', 'unit' => 'm²', 'quantity' => $quantity,
            'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5', 'sum' => null, 'note' => null, ...$more,
        ]);
    }

    /** A corrected file for the estimate of the project. @param list<array> $rows */
    protected function renewEstimate(array $rows): void
    {
        $estimate = $this->project->estimates()->first();
        $this->switchTo('estimator')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook($rows, $estimate->number)])->assertSessionHasNoErrors();
        $url = route('estimates.compare', $estimate->id);
        $this->post($url, ['action' => 'save', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertRedirect(route('estimates.show', $estimate->id));
    }
}
