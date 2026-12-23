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
        $path = tempnam(sys_get_temp_dir(), 'smeta');
        $writer = IOFactory::createWriter($book, 'Xlsx');
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);

        return new UploadedFile($path, 'smeta.xlsx', null, null, true);
    }
}
