<?php

namespace Tests\Feature;

use App\Support\ImportProblem;
use App\Support\LongTable;
use App\Support\Workbook;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;
use ZipArchive;

/** Excel files come from many programs, and some of them unpack into much more than people have written into them. */
class WorkbookTest extends TestCase
{
    private const LINKS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @param string $rows of the sheet "Smeta", as they stand in the file */
    private function file(string $rows, string $texts = '', string $settings = '', string $before = ''): string
    {
        $links = fn (array $links) => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', array_map(fn (string $kind, string $to) => "<Relationship Id=\"{$kind}\" Type=\"".self::LINKS."/{$kind}\" Target=\"{$to}\"/>", array_keys($links), $links)).'</Relationships>';
        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="'.self::LINKS.'"';
        $path = $this->tempFile();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('_rels/.rels', $links(['officeDocument' => 'xl/workbook.xml']));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $links(['worksheet' => 'worksheets/sheet1.xml', 'sharedStrings' => '/xl/sharedStrings.xml']));
        $zip->addFromString('xl/workbook.xml', "<workbook {$main}>{$settings}<sheets><sheet name=\"Smeta\" sheetId=\"1\" r:id=\"worksheet\"/></sheets></workbook>");
        // Some programs do not write the names of the parts as they call them.
        $zip->addFromString('xl/SharedStrings.xml', "<sst {$main}>{$texts}</sst>");
        $zip->addFromString('xl/worksheets/Sheet1.xml', "{$before}<worksheet {$main}><sheetData>{$rows}</sheetData></worksheet>");
        $zip->close();

        return $path;
    }

    private function read(string $path, int $rows = 100): array
    {
        return Workbook::read($path, ['Layihə', 'Smeta'], $rows, 'Açılmadı');
    }

    public function test_every_kind_of_cell_is_read_as_excel_shows_it(): void
    {
        $texts = '<si><t xml:space="preserve"> İki  söz </t></si><si><r><t>Ya</t></r><r><rPr><b/></rPr><t>rı</t></r></si><si><t>=1+1</t></si>';
        $rows = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="inlineStr"><is><t>yerində</t></is></c></row>'
            .'<row r="3"><c r="A3"><v>12</v></c><c r="B3"><v>0.125</v></c><c r="C3" t="b"><v>0</v></c><c r="D3" t="e"><v>#N/A</v></c><c r="E3" s="1"/><c r="Z3" t="d"><v>2026-12-22</v></c><c r="AA3"><v>5</v></c></row>'
            // Of a formula there is what Excel has counted last.
            .'<row r="4"><c r="A4"><f>A3*2</f><v>24</v></c><c r="B4" t="str"><f>"S-"&amp;7</f><v>S-7</v></c><c r="C4"><f>A3*3</f></c></row>';
        $this->assertSame(['Smeta' => [
            1 => [1 => ' İki  söz ', 2 => 'Yarı', 3 => '=1+1', 4 => 'yerində'],
            3 => [1 => 12, 2 => 0.125, 3 => false, 4 => '#N/A', 26 => 46378.0],
            4 => [1 => 24, 2 => 'S-7'],
        ]], $this->read($this->file($rows, $texts)));
        // A program may leave out where the cells stand: then they stand one after another.
        $this->assertSame(['Smeta' => [1 => [1 => 5, 3 => 7], 3 => [1 => 1]]], $this->read($this->file('<row><c><v>5</v></c><c/><c><v>7</v></c></row><row/><row><c><v>1</v></c></row>')));
    }

    public function test_a_cell_stands_where_its_own_name_says(): void
    {
        // The rows have no numbers of their own, an empty one is left out, and one stands before another.
        $rows = '<row><c r="A5"><v>5</v></c></row><row><c r="A2"><v>2</v></c><c r="B2" t="inlineStr"><is><t>köhnə</t></is></c><c r="B2" t="inlineStr"><is><t>yeni</t></is></c></row><row><c r="A200"><v>9</v></c></row>';
        $this->assertSame(['Smeta' => [2 => [1 => 2, 2 => 'yeni'], 5 => [1 => 5]]], $this->read($this->file($rows)));
        // How a word is said stands next to it, and is no part of it.
        $texts = '<si><r><t>漢</t></r><rPh sb="0" eb="1"><t>カン</t></rPh><r><t>字</t></r></si>';
        $this->assertSame(['Smeta' => [1 => [1 => '漢字']]], $this->read($this->file('<row r="1"><c r="A1" t="s"><v>0</v></c></row>', $texts)));
    }

    /** A browser copies a word that a PDF divides at the end of a line with a mark in it that no Excel file may have. */
    public function test_a_name_out_of_a_pdf_does_not_spoil_our_own_file(): void
    {
        ($book = new Spreadsheet)->getActiveSheet()->setTitle('Smeta')->setCellValueExplicit('A1', "Ə\u{FFFF}v", DataType::TYPE_STRING)->setCellValue('A2', 'ad');
        $table = new LongTable($book);
        $table->add(['A' => "Beton konst\u{FFFE}ruksiya"], 2);
        $table->save($path = $this->tempFile());
        $this->assertSame(['Smeta' => [1 => [1 => 'Əv'], 2 => [1 => 'Beton konstruksiya']]], $this->read($path));
    }

    public function test_days_are_counted_from_the_year_that_the_file_says(): void
    {
        $day = fn (string $settings) => Date::excelToDateTimeObject($this->read($this->file('<row r="1"><c r="A1"><v>46378</v></c></row>', settings: $settings))['Smeta'][1][1])->format('Y-m-d');
        $this->assertSame(['2030-12-23', '2026-12-22'], [$day('<workbookPr date1904="1"/>'), $day('<workbookPr/>')]);
    }

    public function test_a_book_beside_its_folders_and_a_sheet_that_is_only_a_name(): void
    {
        $zip = new ZipArchive;
        $zip->open($path = $this->file('<row r="1"><c r="A1" t="s"><v>0</v></c></row>', '<si><t>Beton</t></si>'));
        $zip->addFromString('_rels/.rels', str_replace('xl/workbook.xml', 'workbook.xml', $zip->getFromName('_rels/.rels')));
        $zip->addFromString('_rels/workbook.xml.rels', str_replace('worksheets/', 'xl/worksheets/', $zip->getFromName('xl/_rels/workbook.xml.rels')));
        $zip->addFromString('workbook.xml', str_replace('</sheets>', '<sheet name="Köhnə" sheetId="2" r:id="yox"/></sheets>', $zip->getFromName('xl/workbook.xml')));
        $zip->close();
        $this->assertSame([1 => [1 => 'Beton']], $this->read($path)['Smeta']);
    }

    public function test_what_stands_below_the_last_row_costs_nothing(): void
    {
        $file = $this->file('<row r="2"><c r="A2"><v>5</v></c></row>'.str_repeat('<row r="3"/>', 1000).'<row r="4"><c r="A4"><v>6</v></row>');
        $this->assertSame(['Smeta' => [2 => [1 => 5]]], $this->read($file, 2));
        // A file that is damaged where it is read is not taken in half.
        $this->assertThrows(fn () => $this->read($file, 4), ImportProblem::class, 'Açılmadı');
    }

    public function test_a_file_that_could_unfold_into_anything_is_refused(): void
    {
        $file = $this->file('<row r="1"><c r="A1"><v>&a;</v></c></row>', before: '<!DOCTYPE worksheet [<!ENTITY a "1">]>');
        $this->assertThrows(fn () => $this->read($file), ImportProblem::class, 'Açılmadı');
        // One text that every cell says.
        $file = $this->file(str_repeat('<row>'.str_repeat('<c t="s"><v>0</v></c>', 20).'</row>', 90), '<si><t>'.str_repeat('a', 30000).'</t></si>');
        $this->assertCount(80, $this->read($file, 80)['Smeta']);
        $this->assertThrows(fn () => $this->read($file, 90), ImportProblem::class, 'Açılmadı');
        // Twenty megabytes of empty cells in one row take no room in the file, but seconds and more to go through.
        $file = $this->file('<row r="1"><c t="inlineStr"><is>'.str_repeat('<t>a</t>', 1000).'</is></c></row><row r="2">'.str_repeat('<c/>', 5_000_000).'</row>');
        $this->assertSame(['Smeta' => [1 => [1 => str_repeat('a', 1000)]]], $this->read($file, 1));
        $this->assertThrows(fn () => $this->read($file, 2), ImportProblem::class, 'Açılmadı');
    }
}
