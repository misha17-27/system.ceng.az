<?php

namespace Tests\Feature;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\ChecksDrawings;
use Tests\TestCase;

/** The volumes of a drawing as an Excel table: it is taken from the page, filled in by an engineer, perhaps days later, and loaded back. */
class DrawingTableTest extends TestCase
{
    use ChecksDrawings, RefreshDatabase;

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

    private function sendTable(Drawing $drawing, array $cells, array $more = [], ?Spreadsheet $book = null): TestResponse
    {
        $file = $this->filled($book ?? $this->book($drawing), $cells);

        return $this->post(route('drawings.table', $drawing->id), ['file' => $file, 'version' => $this->versionOf(route('drawings.table', $drawing->id)), ...$more]);
    }

    /** @return array<string, ?string> name => quantity */
    private function written(Drawing $drawing): array
    {
        return $drawing->lines()->get()->mapWithKeys(fn (DrawingLine $line) => [$line->name => $line->quantity])->all();
    }

    public function test_the_table_has_every_line_of_the_estimate_and_comes_back_filled_in(): void
    {
        $this->line('2', '100', more: ['name' => 'PVC boru', 'unit' => 'm']);
        $this->line('3', '60', 'B02', ['name' => 'Kafel döşənməsi', 'spec' => 'Ağ, 30×30']);
        $this->line('4', '10', more: ['name' => 'Köhnə mövqe', 'removed_in' => 2]);
        $drawing = $this->drawing();
        $book = $this->book($drawing);
        $rows = $book->getActiveSheet()->rangeToArray('A1:I4', null, false, false);
        $this->assertSame(['Smeta №', 'Kod', 'Bina kodu', 'Ad', 'Marka, xüsusiyyət', 'Vahid', 'Smetada', 'Cizgidə', 'Vərəq və ya kod'], $rows[0]);
        $this->assertEquals(['S-1', 'B01-001', 'B01', 'Fasad suvağı', null, 'm²', 480, null, null], $rows[1]);
        $this->assertEquals(['S-1', 'B02-003', 'B02', 'Kafel döşənməsi', 'Ağ, 30×30', 'm²', 60, null, null], $rows[3]);
        $this->assertSame(4, $book->getActiveSheet()->getHighestDataRow());

        // One number, one that cannot be read, one line left alone and one thing that the estimate does not have.
        $this->sendTable($drawing, ['H2' => 520, 'I2' => 'vərəq 3', 'H3' => '?', 'C5' => 'b02', 'D5' => 'Hidroizolyasiya', 'F5' => 'm²', 'H5' => '150,5', 'I5' => 'AR-14'], book: $book)
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 3, dəyişən: 0.');
        $this->assertSame(['Fasad suvağı' => '520.0000', 'PVC boru' => null, 'Hidroizolyasiya' => '150.5000'], $this->written($drawing));
        $this->assertSame(['quantity', 'unread', 'missing'], $this->check()->gaps->map->kind->values()->all());
        $this->assertSame(1, $this->check()->silent()->count());
        $this->assertSame('B02', $drawing->lines()->with('site')->get()->last()->site->code);
        $this->assertSame(1, LogEntry::where('text', 'AR-12 Dam planı: Excel cədvəli yükləndi. Yeni: 3, dəyişən: 0.')->count());
    }

    /** What is in the document already stays the same line, and with it the decision about it. */
    public function test_the_table_adds_to_what_is_there_and_deletes_only_when_told(): void
    {
        $pipe = $this->line('2', '100', more: ['name' => 'PVC boru', 'unit' => 'm']);
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520', ['place' => 'vərəq 3']);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $pieces = $this->volume($drawing, $pipe, '20', ['unit' => 'ədəd']);
        $this->convertGap($this->gap($pipe), '1', '6')->assertSessionHasNoErrors();
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $rows = $this->book($drawing)->getActiveSheet()->rangeToArray('A2:I4', null, false, false);
        $this->assertEquals([['S-1', 'B01-001', 'B01', 'Fasad suvağı', null, 'm²', 480, 520, 'vərəq 3'], ['S-1', 'B01-002', 'B01', 'PVC boru', null, 'ədəd', 100, 20, null], [null, null, 'B01', 'Hidroizolyasiya', null, 'm²', null, 150, null]], $rows);

        // The same table once more changes nothing.
        $this->sendTable($drawing, [])->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur: bu həcmlər artıq yazılıb.');
        // A row that is empty now does not delete anything by itself.
        $this->sendTable($drawing, ['H2' => null, 'H3' => 25])->assertSessionHasNoErrors()->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1. Cədvəldə olmayan 1 həcm olduğu kimi qaldı.');
        $this->assertSame(['Fasad suvağı' => '520.0000', 'Hidroizolyasiya' => '150.0000', 'PVC boru' => '25.0000'], $this->written($drawing));
        // What one piece makes was confirmed and is not asked again.
        $this->assertNumbers(['150'], [$this->gap($pipe)->drawn]);
        $this->assertSame([$pieces->id, 'extra'], [$drawing->lines()->where('unit', 'ədəd')->sole()->id, $this->gap($film)->state()]);

        // Told to delete the rest, but somebody has added something in the meantime.
        $file = $this->filled($this->book($drawing), ['H2' => null]);
        $seen = $this->versionOf(route('drawings.table', $drawing->id));
        $this->volume($drawing, 'Lent', '30', ['unit' => 'm']);
        $this->post(route('drawings.table', $drawing->id), ['file' => $file, 'only' => '1', 'version' => $seen])->assertSessionHasErrors('project');
        $this->assertCount(4, $this->written($drawing));
        $this->sendTable($drawing, ['H2' => null], ['only' => '1'])->assertSessionHasNoErrors()->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 0, silinən: 1.');
        $this->assertSame(['Hidroizolyasiya', 'PVC boru', 'Lent'], array_keys($this->written($drawing)));
    }

    /** Every mistake is named with its row, and until all of them are corrected nothing is saved. */
    public function test_mistakes_in_the_table_are_listed_and_nothing_is_saved(): void
    {
        $drawing = $this->drawing();
        $second = $this->project->estimates()->create(['number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $this->plaster->replicate()->forceFill(['estimate_id' => $second->id])->save();
        $this->sendTable($drawing, [
            'H2' => 'çox', 'H3' => -5,
            'B4' => 'B01-999', 'H4' => 1,
            'B5' => 'B01-001', 'H5' => 1,
            'A6' => 's-1', 'B6' => 'b01-001', 'C6' => 'B07', 'H6' => 1,
            'D7' => 'Lent', 'H7' => 3,
            'C8' => 'B09', 'D8' => 'Lent', 'F8' => 'm', 'H8' => 0,
            'C9' => 'B01', 'D9' => 'Mismar', 'F9' => 'kq',
            'C10' => 'B01', 'D10' => str_repeat('a', 301), 'F10' => 'kq', 'H10' => 1,
            'C11' => 'B01', 'D11' => 'Boya', 'F11' => 'kq', 'H11' => 1, 'C12' => 'B01', 'D12' => ' boya ', 'F12' => 'KQ', 'H12' => 2,
            'C13' => 'B01', 'D13' => 'Beton', 'F13' => 'm³', 'H13' => 1e12,
        ])->assertRedirect(route('drawings.table', $drawing->id));
        $page = $this->said($this->get(route('drawings.table', $drawing->id))->assertOk());
        foreach ([
            '12 səhv tapıldı', '2 Fasad suvağı Həcm rəqəm deyil: “çox”', '3 Fasad suvağı Həcm mənfi ola bilməz', '4 Adsız Bu kod smetada yoxdur: “B01-999”. Smetada olmayan materialda “Kod” sütununu boş saxlayın',
            '5 Adsız Bu kod bir neçə smetada var. “Smeta №” sütununu doldurun', '6 Fasad suvağı Bina kodu mövqenin koduna uyğun deyil', '7 Lent Boşdur: Bina kodu, Vahid', '8 Lent Belə bina yoxdur: “B09”',
            '8 Lent Smetada olmayan materialın həcmi sıfırdan böyük olmalıdır', '9 Mismar Cizgidəki həcm yazılmayıb. Oxunmursa, “?” yazın', 'Mətn çox uzundur (300 simvoldan artıq)', '12 boya Bu mövqe həmin vərəq üçün artıq yazılıb (11-ci sətir)', '13 Beton Həcm çox böyükdür',
        ] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertSame(0, DrawingLine::count());

        // What is no table at all.
        foreach (['PK', self::PDF] as $content) {
            $this->post(route('drawings.table', $drawing->id), ['file' => $this->upload('cedvel.xlsx', $content)])->assertSessionHasErrors(['file' => 'Fayl açılmadı. Bu səhifədən götürdüyünüz Excel cədvəlini (.xlsx) yükləyin.']);
        }
        $this->post(route('drawings.table', $drawing->id), ['file' => $this->upload('cedvel.pdf', self::PDF)])->assertSessionHasErrors('file');
        $this->sendTable($drawing, ['H1' => 'Həcm'])->assertSessionHasErrors(['file' => 'Bu sütunlar tapılmadı: Cizgidə. Cədvəlin başlıqlarını dəyişməyin.']);
        $this->sendTable($drawing, [])->assertSessionHasErrors(['file' => 'Cədvəldə həcm yoxdur. “Cizgidə” sütununu doldurun.']);
        $book = $this->book($drawing);
        $book->getActiveSheet()->setTitle('Vərəq1');
        $this->sendTable($drawing, ['H2' => 1], book: $book)->assertSessionHasErrors(['file' => '“Həcmlər” vərəqi tapılmadı. Bu səhifədən götürdüyünüz cədvəldən istifadə edin.']);
    }

    /** What somebody has typed is never carried out by Excel, and a formula counts with its result. */
    public function test_text_in_the_table_stays_text(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, '=1+1', '5', ['place' => '=HYPERLINK("http://a.az")']);
        $sheet = $this->book($drawing)->getActiveSheet();
        $this->assertSame(['s', '=1+1', 's'], [$sheet->getCell('D3')->getDataType(), $sheet->getCell('D3')->getValue(), $sheet->getCell('I3')->getDataType()]);
        $this->sendTable($drawing, ['H2' => '=500+20'])->assertSessionHasNoErrors();
        $this->assertSame('520.0000', $this->written($drawing)['Fasad suvağı']);
    }

    /** What is wrong with the table, as its page says it. */
    private function mistakes(Drawing $drawing): string
    {
        return $this->said($this->get(route('drawings.table', $drawing->id))->assertOk());
    }

    /** Two engineers take the same empty table, and each fills in the sheet of their own. */
    public function test_every_sheet_keeps_its_own_volume(): void
    {
        $drawing = $this->drawing();
        [$one, $two] = [$this->book($drawing), $this->book($drawing)];
        $this->sendTable($drawing, ['H2' => 300, 'I2' => 'vərəq 1'], book: $one)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0.');
        $this->sendTable($drawing, ['H2' => 220, 'I2' => 'vərəq 2'], book: $two)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0. Cədvəldə olmayan 1 həcm olduğu kimi qaldı.');
        $this->assertNumbers(['520'], [$this->gap($this->plaster)->drawn]);
        // Both are in the next table, and one of them moves to another sheet.
        $first = $drawing->lines()->where('place', 'vərəq 1')->sole();
        $this->sendTable($drawing, ['I2' => 'vərəq 7'])->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1.');
        $this->assertSame(['vərəq 7', '300.0000'], [$first->fresh()->place, $first->fresh()->quantity]);
        $this->assertSame(1, LogEntry::where('text', 'like', '%Dəyişdi: Fasad suvağı, 300 m², vərəq 1 → Fasad suvağı, 300 m², vərəq 7.')->count());
    }

    /** Ø20 and Ø32 have one name in the estimate, and it is the mark that tells them apart. */
    public function test_two_lines_with_one_name_do_not_take_each_others_volume(): void
    {
        $thin = $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $thick = $this->line('3', '200', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'm']);
        $drawing = $this->drawing();
        [$one, $two] = [$this->book($drawing), $this->book($drawing)];
        $this->assertSame([['PVC boru', 'Ø20'], ['PVC boru', 'Ø32']], $one->getActiveSheet()->rangeToArray('D3:E4'));
        $this->sendTable($drawing, ['H3' => 100], book: $one)->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['H4' => 200], book: $two)->assertSessionHasNoErrors();
        $this->assertSame(['none', 'none'], [$this->gap($thin)->kind, $this->gap($thick)->kind]);
    }

    /** While the table was being filled in, the estimate has lost Ø20: what is written in its row is not for Ø32. */
    public function test_a_row_of_a_lost_line_keeps_its_mark(): void
    {
        $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $thick = $this->line('3', '200', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'm']);
        $drawing = $this->drawing();
        $book = $this->book($drawing);
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('3', 'PVC boru', '200', ['spec' => 'Ø32', 'unit' => 'm'])]);
        $this->sendTable($drawing, ['H3' => 100, 'H4' => 200], book: $book)->assertSessionHasNoErrors()->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 2, dəyişən: 0.');
        $this->assertSame(['PVC boru Ø20: missing undecided', 'PVC boru: none none'], $this->questions());
        $this->assertNumbers(['200'], [$this->gap($thick)->drawn]);

        // A row that somebody types in has its mark in the same column.
        $rows = ['C5' => 'B01', 'D5' => 'PVC boru', 'E5' => 'Ø25', 'F5' => 'm', 'H5' => 70, 'C6' => 'B01', 'D6' => 'PVC boru', 'E6' => 'ø32', 'F6' => 'm', 'H6' => 5, 'I6' => 'vərəq 2'];
        $this->sendTable($drawing, $rows)->assertSessionHasNoErrors();
        $this->assertSame(['PVC boru', 'PVC boru Ø20', 'PVC boru Ø25', 'PVC boru ø32'], $drawing->lines()->pluck('name')->sort()->values()->all());
        $this->assertNumbers(['205'], [$this->gap($thick)->drawn]);
    }

    /** Two estimates number their lines alike. The engineer sorts what is seen, and the hidden column stays where it was. */
    public function test_sorted_rows_of_two_estimates_with_the_same_codes(): void
    {
        $second = $this->project->estimates()->create(['number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $tiles = $this->plaster->replicate()->forceFill(['estimate_id' => $second->id, 'name' => 'Kafel döşənməsi', 'quantity' => '60']);
        $tiles->save();
        $drawing = $this->drawing();
        $book = $this->book($drawing);
        [$one, $two] = $book->getActiveSheet()->rangeToArray('A2:G3', null, false, false);
        $this->assertSame([$one[1], $one[3], $two[3]], [$two[1], 'Fasad suvağı', 'Kafel döşənməsi']);
        $book->getActiveSheet()->fromArray([$two, $one], null, 'A2', true);
        $this->sendTable($drawing, ['H2' => 60, 'H3' => 480], book: $book)->assertSessionHasNoErrors();
        $this->assertSame([[$tiles->id, 'Kafel döşənməsi', '60.0000'], [$this->plaster->id, 'Fasad suvağı', '480.0000']], $drawing->lines()->get()->map(fn (DrawingLine $line) => [$line->estimate_line_id, $line->name, $line->quantity])->all());
        // The estimate has got another number since the table was taken: the row is still the same.
        $book = $this->book($drawing);
        $second->update(['number' => 'S-2a']);
        $this->sendTable($drawing, ['H3' => 65], book: $book)->assertSessionHasNoErrors();
        $this->assertSame('65.0000', $drawing->lines()->where('estimate_line_id', $tiles->id)->sole()->quantity);
    }

    /** The same material in two units: the rows come back in another order, one of them does not come back at all. */
    public function test_the_order_of_the_rows_means_nothing(): void
    {
        $drawing = $this->drawing();
        $area = $this->volume($drawing, 'Hidroizolyasiya', '100');
        $rolls = $this->volume($drawing, 'Hidroizolyasiya', '7', ['unit' => 'rulon']);
        foreach ([$area, $rolls] as $line) {
            $this->decideGap($this->gap($line), 'customer')->assertSessionHasNoErrors();
        }
        // Excel does not take a hidden column along when only the rest is sorted.
        $this->sendTable($drawing, ['F3' => 'rulon', 'H3' => 7, 'F4' => 'm²', 'H4' => 100])->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur: bu həcmlər artıq yazılıb.');
        $book = $this->book($drawing);
        $book->getActiveSheet()->removeRow(3);
        $this->sendTable($drawing, [], book: $book)->assertSessionHas('warning');
        $this->assertSame([[$area->id, 'm²', '100.0000'], [$rolls->id, 'rulon', '7.0000']], $drawing->lines()->get()->map(fn (DrawingLine $line) => [$line->id, $line->unit, $line->quantity])->all());
        $this->assertSame(0, $this->check()->open()->count());
    }

    /** Before the table is filled in the estimate gets a new version, and a line is put in above: the codes are other ones now. */
    public function test_a_table_from_before_a_new_estimate_still_means_the_same_lines(): void
    {
        $tiles = $this->line('2', '60', more: ['name' => 'Kafel döşənməsi']);
        $this->line('3', '900', more: ['name' => 'Fasad boyası']);
        $drawing = $this->drawing();
        $book = $this->book($drawing);
        $this->renewEstimate([$this->row('1', 'Dam örtüyü', '500'), $this->row('2', 'Fasad suvağı', '480'), $this->row('3', 'Kafel döşənməsi', '60')]);
        $this->assertSame('B01-003', $tiles->fresh()->load('site')->code());
        // The paint has left the estimate: then it is something that the estimate does not have.
        $this->sendTable($drawing, ['H2' => 480, 'H3' => 60, 'H4' => 900], book: $book)->assertSessionHasNoErrors()->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 3, dəyişən: 0.');
        $this->assertSame(['Fasad boyası: missing undecided', 'Fasad suvağı: none none', 'Kafel döşənməsi: none none'], $this->questions());
    }

    /** The tables of two drawings look the same. */
    public function test_a_table_of_another_document_is_refused(): void
    {
        [$one, $two] = [$this->drawing('AR-1 Fasad'), $this->drawing('AR-2 Dam')];
        $this->volume($one, $this->plaster, '480');
        $text = 'Bu cədvəl başqa sənəddən götürülüb: “AR-1 Fasad”. Bu sənədin öz cədvəlini götürün və həcmləri oraya yazın.';
        $this->sendTable($two, [], book: $this->book($one))->assertSessionHasErrors(['file' => $text]);
        // The next version is the same document.
        $book = $this->book($one);
        $this->sendTable($this->newVersion($one), ['H2' => 500], book: $book)->assertSessionHasNoErrors();
        $this->assertSame([0, '500.0000'], [$two->lines()->count(), Drawing::latest('id')->first()->lines()->sole()->quantity]);
        // A document of another project is not called by its name.
        $other = $this->makeProject('Körpü');
        $other->members()->attach($this->people['manager']);
        $theirs = $this->drawing('KM-1', $other);
        $this->line('1', '10', project: $other);
        $answer = $this->sendTable($two, ['H2' => 5], book: $this->book($theirs));
        $answer->assertSessionHasErrors(['file' => 'Bu cədvəl başqa sənəddən götürülüb. Bu sənədin öz cədvəlini götürün və həcmləri oraya yazın.']);
    }

    /** The table is with the engineer for two days, and a colleague goes on working on the page. */
    public function test_a_table_does_not_undo_what_a_colleague_has_written(): void
    {
        $tiles = $this->line('2', '60', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, '520', ['place' => 'vərəq 3']);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $path = tempnam(sys_get_temp_dir(), 'tbl');
        (new Xlsx($this->book($drawing)))->save($path);
        $book = fn () => IOFactory::load($path);
        $this->travel(2)->days();
        $this->correctVolume($line, ['quantity' => '480'], 'estimator')->assertSessionHasNoErrors();
        $this->eraseVolume($film);
        // The engineer has only filled in the tiles.
        $this->sendTable($drawing, ['H3' => 60], book: $book())->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0. 2 həcm siz cədvəli götürəndən sonra dəyişib və ya silinib, ona toxunulmadı.');
        $this->assertSame(['Fasad suvağı' => '480.0000', 'Kafel döşənməsi' => '60.0000'], $this->written($drawing));
        // Both have corrected the same volume: somebody has to look at it.
        $this->sendTable($drawing, ['H2' => 530, 'H4' => 160], book: $book())->assertRedirect(route('drawings.table', $drawing->id));
        $page = $this->mistakes($drawing);
        $this->assertStringContainsString('2 Fasad suvağı Siz cədvəli götürəndən sonra Estimator bunu yazıb: Fasad suvağı, 480 m², vərəq 3. Cədvəli yenidən götürün', $page);
        $this->assertStringContainsString('4 Hidroizolyasiya Siz cədvəli götürəndən sonra bu həcm sənəddən silinib. Cədvəli yenidən götürün', $page);
        $this->assertSame('480.0000', $line->fresh()->quantity);
        // Deleting the rest would take a volume away that the engineer has never seen.
        $this->volume($drawing, 'Lent', '30', ['unit' => 'm']);
        $line->fresh()->update(['user_id' => $this->people['estimator']->id]);
        $this->sendTable($drawing, ['H2' => null, 'H3' => 60], ['only' => '1'], $book())->assertSessionHasErrors('project');
        $this->assertCount(3, $this->written($drawing));
    }

    /** One's own table may be loaded again and again: whatever the engineer has written since is their own. */
    public function test_ones_own_table_can_be_loaded_again(): void
    {
        $drawing = $this->drawing();
        $path = tempnam(sys_get_temp_dir(), 'tbl');
        (new Xlsx($this->book($drawing)))->save($path);
        foreach (['520' => 'Yeni: 1, dəyişən: 0', '540' => 'Yeni: 0, dəyişən: 1'] as $quantity => $said) {
            $this->travel(1)->hours();
            $this->sendTable($drawing, ['H2' => $quantity], book: IOFactory::load($path))->assertSessionHas('success', "Cədvəl yükləndi. {$said}.");
        }
        $this->assertSame(['Fasad suvağı' => '540.0000'], $this->written($drawing));
    }

    /** One position on one sheet stands in the table once, with its code or without it. */
    public function test_nothing_is_counted_twice(): void
    {
        $drawing = $this->drawing();
        $this->sendTable($drawing, ['H2' => 480, 'C3' => 'B01', 'D3' => 'Fasad suvağı', 'F3' => 'm²', 'H3' => 480])->assertSessionHas('problems');
        $this->assertStringContainsString('3 Fasad suvağı Bu mövqe həmin vərəq üçün artıq yazılıb (2-ci sətir)', $this->mistakes($drawing));
        $this->assertSame(0, DrawingLine::count());
        // On another sheet it is another volume, and it is recognised by its name.
        $this->sendTable($drawing, ['H2' => 300, 'I2' => '1', 'C3' => 'B01', 'D3' => 'Fasad suvağı', 'F3' => 'm²', 'H3' => 180, 'I3' => '2'])->assertSessionHasNoErrors();
        $this->assertSame('none', $this->gap($this->plaster)->kind);
        // The page lets the same be written twice and says so. The table that is taken then is accepted as it is.
        $this->volume($drawing, $this->plaster, '5', ['place' => '1']);
        $this->sendTable($drawing, [])->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->assertNumbers(['485'], [$this->gap($this->plaster)->drawn]);
    }

    /** A typing error is corrected in Excel, or a row turns out to be no line of the estimate. */
    public function test_a_corrected_row_stays_the_same_volume(): void
    {
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, '520');
        $film = $this->volume($drawing, 'Hidroizalyasiya', '150');
        $this->decideGap($this->gap($film), 'customer', ['comment' => 'Məktub 12.12'])->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['D3' => 'Hidroizolyasiya'], ['only' => '1'])->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1, silinən: 0.');
        $this->assertSame(['Hidroizolyasiya', 'Məktub 12.12'], [$film->fresh()->name, $this->gap($film)->last()->comment]);
        // The code is taken away, and the name is another one.
        $this->sendTable($drawing, ['B2' => null, 'D2' => 'Daş üzlük'])->assertSessionHasNoErrors();
        $this->assertSame([null, 'Daş üzlük', 'missing'], [$line->fresh()->estimate_line_id, $line->fresh()->name, $this->gap($line)->kind]);
    }

    /** One row gets the unit that another one has, and both are corrected in one table: what a piece makes is known already. */
    public function test_a_confirmed_unit_is_known_to_all_rows_of_a_table(): void
    {
        $pipe = $this->line('2', '60', more: ['name' => 'PVC boru', 'unit' => 'm']);
        $drawing = $this->drawing();
        $this->volume($drawing, $pipe, '60', ['place' => '1']);
        $this->volume($drawing, $pipe, '10', ['unit' => 'ədəd', 'place' => '2']);
        $this->convertGap($this->gap($pipe), '1', '6')->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['F3' => 'ədəd', 'H3' => 5, 'H4' => 12])->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 2.');
        $this->assertNumbers(['102'], [$this->gap($pipe)->drawn]);
        // Boxes are something else again.
        $this->sendTable($drawing, ['F3' => 'qutu', 'F4' => 'qutu'])->assertSessionHas('success');
        $this->assertSame(['unit', [['qutu', null, null]]], [$this->gap($pipe)->kind, $this->gap($pipe)->units()]);
    }

    /** Without its code a row says that it is not that line of the estimate, whatever it is called and in whichever building that line stands. */
    public function test_a_code_that_is_taken_away_does_not_come_back(): void
    {
        $gate = $this->line('2', '5', 'B02', ['name' => 'Darvaza', 'spec' => 'dəmir', 'unit' => 'ədəd']);
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, 'Darvaza', '5', ['unit' => 'ədəd']);
        $this->linkGap($this->gap($volume), $gate)->assertSessionHasNoErrors();
        // The row shows the building of the estimate, and the volume stands in its own one.
        $this->sendTable($drawing, ['B3' => null])->assertSessionHasNoErrors()->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1.');
        $this->assertSame(['Darvaza', $volume->site_id, null], array_values($volume->fresh()->only(['name', 'site_id', 'estimate_line_id'])));
        $this->assertSame('B01 Darvaza', $this->gap($volume)->title());
        // Here the building is corrected as well.
        $this->linkGap($this->gap($volume), $gate)->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['B3' => null, 'C3' => 'UM'])->assertSessionHasNoErrors();
        $this->assertSame('UM Darvaza', $this->gap($volume)->title());

        // A volume that is not written yet, and one that is called like its line.
        $this->sendTable($drawing, ['B2' => null, 'H2' => 30, 'I2' => '1'])->assertSessionHasNoErrors();
        $plaster = $drawing->lines()->where('name', 'Fasad suvağı')->sole();
        $this->assertSame(['missing', true], [$this->gap($plaster)->kind, $plaster->is_apart]);
        $this->linkGap($this->gap($plaster), $this->plaster)->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['B2' => null])->assertSessionHasNoErrors();
        $this->assertSame(['missing', true], [$this->gap($plaster)->kind, $plaster->fresh()->is_apart]);
    }

    /** The system has matched a volume by its name since the table was taken, and that name was a mistake. */
    public function test_a_corrected_name_is_looked_up_anew(): void
    {
        $drawing = $this->drawing();
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $this->travel(1)->minutes();
        $book = $this->book($drawing);
        $names = [$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '150')];
        $this->renewEstimate($names);
        $this->assertSame('none', $this->gap($film)->kind);
        $this->sendTable($drawing, ['D3' => 'Buxar izolyasiyası'], book: $book)->assertSessionHas('success');
        $this->assertSame(['Buxar izolyasiyası: missing undecided'], $this->questions());
        // The right name is there as well: then it is that line.
        $book = $this->book($drawing);
        $this->renewEstimate([...$names, $this->row('3', 'Buxar izolyasiyası', '150'), $this->row('4', 'Buxar bariyeri', '150')]);
        $this->sendTable($drawing, ['D4' => 'Buxar bariyeri'], book: $book)->assertSessionHas('success');
        $this->assertSame(['B01-004', 'none'], [$this->gap($film)->code(), $this->gap($film)->kind]);
        // With its code a row says which line it is, whatever name the drawing has for it.
        $this->travel(1)->minutes();
        $at = collect(range(2, 5))->first(fn (int $row) => $this->book($drawing)->getActiveSheet()->getCell("D{$row}")->getValue() === 'Buxar bariyeri');
        $this->sendTable($drawing, ["D{$at}" => 'Bariyer'])->assertSessionHas('success');
        $this->assertSame(['Bariyer', 'B01-004', false], [$film->fresh()->name, $this->gap($film)->code(), $film->fresh()->is_found]);
    }
}
