<?php

namespace Tests\Feature;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\DrawingTable;
use App\Models\EstimateLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\ChecksDrawings;
use Tests\FillsTables;
use Tests\TestCase;

/** The table of volumes is with an engineer for days, is sorted, copied and loaded in portions, and in the meantime others go on working on the page: nothing is counted twice, brought back or undone. */
class DrawingTableChangesTest extends TestCase
{
    use ChecksDrawings, FillsTables, RefreshDatabase;

    private function drawn(EstimateLine $line): ?string
    {
        $drawn = $this->check()->find("s{$line->id}")?->drawn;

        return $drawn === null ? null : box($drawn);
    }

    /** A sheet has been put in at the beginning of the set, so every sheet has the next number now. */
    public function test_sheets_that_have_moved_up_by_one_stay_the_same_volumes(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '300', ['place' => 'vərəq 1']);
        $this->volume($drawing, $this->plaster, '180', ['place' => 'vərəq 2']);
        $this->sendTable($drawing, ['I2' => 'vərəq 2', 'I3' => 'vərəq 3'])
            ->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 2. Dəyişdi: Fasad suvağı, 300 m², vərəq 1 → Fasad suvağı, 300 m², vərəq 2; Fasad suvağı, 180 m², vərəq 2 → Fasad suvağı, 180 m², vərəq 3.');
        $this->assertSame(['Fasad suvağı | 180 m² | vərəq 3 | B01-001', 'Fasad suvağı | 300 m² | vərəq 2 | B01-001'], $this->volumes($drawing));
        // The same with "only what is in the table".
        $this->sendTable($drawing, ['I2' => 'vərəq 3', 'I3' => 'vərəq 4'], ['only' => '1'])->assertSessionHas('success', fn (string $text) => str_starts_with($text, 'Cədvəl yükləndi. Yeni: 0, dəyişən: 2, silinən: 0. Dəyişdi: '));
        $this->assertSame(['Fasad suvağı | 180 m² | vərəq 4 | B01-001', 'Fasad suvağı | 300 m² | vərəq 3 | B01-001'], $this->volumes($drawing));
        // Two of them change places.
        $this->sendTable($drawing, ['I2' => 'vərəq 4', 'I3' => 'vərəq 3'])->assertSessionHas('success', fn (string $text) => str_starts_with($text, 'Cədvəl yükləndi. Yeni: 0, dəyişən: 2. Dəyişdi: '));
        $this->assertSame(['Fasad suvağı | 180 m² | vərəq 3 | B01-001', 'Fasad suvağı | 300 m² | vərəq 4 | B01-001'], $this->volumes($drawing));
    }

    /** Every floor has the same four doors, so after the move one row says exactly what the next one has said before. */
    public function test_equal_volumes_whose_sheets_have_moved_are_not_doubled(): void
    {
        $door = $this->line('2', '12', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $drawing = $this->drawing();
        foreach (['vərəq 1', 'vərəq 2', 'vərəq 3'] as $sheet) {
            $this->volume($drawing, $door, '4', ['place' => $sheet]);
        }
        $this->sendTable($drawing, ['I3' => 'vərəq 2', 'I4' => 'vərəq 3', 'I5' => 'vərəq 4'])->assertSessionHas('success');
        $this->assertSame(['Qapı | 4 ədəd | vərəq 2 | B01-002', 'Qapı | 4 ədəd | vərəq 3 | B01-002', 'Qapı | 4 ədəd | vərəq 4 | B01-002'], $this->volumes($drawing));
    }

    /** The table is filled in and loaded, and then something in it turns out to be wrong. The engineer corrects the same file and loads it again. */
    public function test_a_mistake_is_corrected_in_the_same_file(): void
    {
        $tiles = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $book = $this->book($drawing);
        $typed = ['C4' => 'B01', 'D4' => 'Hidroizalyasiya', 'F4' => 'm²', 'H4' => 150];
        $this->sendTable($drawing, ['H2' => 480, 'I2' => 'vərəq 3', ...$typed], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 2, dəyişən: 0.');
        [$plaster, $film] = $drawing->lines()->get()->all();
        $this->decideGap($this->gap($film), 'customer')->assertSessionHasNoErrors();
        $say = fn (array $cells) => tap($this->sendTable($drawing, $cells, book: $book))->assertSessionHasNoErrors()->assertSessionHas('warning', '')->getSession()->get('success');
        foreach ([
            // The quantity, the unit, the sheet that it does not have after all, and the line of the estimate.
            [['H2' => 60], 'Fasad suvağı, 480 m², vərəq 3 → Fasad suvağı, 60 m², vərəq 3', '60 m² | vərəq 3 | B01-001'],
            [['F2' => 'm', 'H2' => 600], 'Fasad suvağı, 60 m², vərəq 3 → Fasad suvağı, 600 m, vərəq 3', '600 m | vərəq 3 | B01-001'],
            [['I2' => null], 'Fasad suvağı, 600 m, vərəq 3 → Fasad suvağı, 600 m', '600 m | - | B01-001'],
            [['I2' => 'vərəq 5'], 'Fasad suvağı, 600 m → Fasad suvağı, 600 m, vərəq 5', '600 m | vərəq 5 | B01-001'],
            [['B2' => 'B01-002'], 'Fasad suvağı, 600 m, vərəq 5 (B01-001) → Fasad suvağı, 600 m, vərəq 5 (B01-002)', '600 m | vərəq 5 | B01-002'],
        ] as [$cells, $change, $now]) {
            $this->assertSame("Cədvəl yükləndi. Yeni: 0, dəyişən: 1. Dəyişdi: {$change}.", str_replace("\u{00A0}", ' ', $say($cells)));
            $this->assertSame(["Fasad suvağı | {$now}", 'Hidroizalyasiya | 150 m² | - | -'], $this->volumes($drawing));
        }
        // A row that was typed in: with its volume stays what was decided about it.
        $this->assertStringContainsString('Hidroizalyasiya, 150 m² → Hidroizolyasiya, 150 m²', str_replace("\u{00A0}", ' ', $say(['D4' => 'Hidroizolyasiya'])));
        $this->assertSame([$plaster->id, $film->id], $drawing->lines()->pluck('id')->all());
        $this->assertSame([$tiles->id, 'Hidroizolyasiya', 1], [$plaster->fresh()->estimate_line_id, $film->fresh()->name, $this->gap($film)->history->count()]);
    }

    /** The file is filled in for one sheet after another, always in the same rows. The volumes of the former sheet stay, and whoever has only corrected the sheet is told about it. */
    public function test_the_next_sheet_does_not_take_the_place_of_the_former_one(): void
    {
        $this->line('2', '12', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $drawing = $this->drawing();
        $book = $this->book($drawing);
        $this->sendTable($drawing, ['H2' => 200, 'I2' => 'vərəq 1', 'H3' => 4, 'I3' => 'vərəq 1'], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 2, dəyişən: 0.')->assertSessionHas('warning', '');
        $this->sendTable($drawing, ['H2' => 280, 'I2' => 'vərəq 2', 'I3' => 'vərəq 2'], book: $book)
            ->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 2, dəyişən: 0. Cədvəldə olmayan 2 həcm olduğu kimi qaldı.')
            ->assertSessionHas('warning', "Əvvəl bu cədvəldən yüklədiyiniz, indi isə cədvəldə olmayan həcm sənəddə qaldı: Fasad suvağı, 200 m², vərəq 1; Qapı, 4 ədəd, vərəq 1. Lazım deyilsə, onu silin.");
        $this->assertSame(['Fasad suvağı | 200 m² | vərəq 1 | B01-001', 'Fasad suvağı | 280 m² | vərəq 2 | B01-001', 'Qapı | 4 ədəd | vərəq 1 | B01-002', 'Qapı | 4 ədəd | vərəq 2 | B01-002'], $this->volumes($drawing));
        // Both of them are seen on the page of the document.
        $page = $this->said($this->get(route('drawings.show', $drawing->id))->assertOk());
        $this->assertStringContainsString('Cədvəl yükləndi. Yeni: 2, dəyişən: 0.', $page);
        $this->assertStringContainsString('həcm sənəddə qaldı: Fasad suvağı, 200 m², vərəq 1; Qapı, 4 ədəd, vərəq 1. Lazım deyilsə, onu silin.', $page);
        // A cell that is cleared deletes nothing either, and that is said as well.
        $this->sendTable($drawing, ['H3' => null], book: $book)->assertSessionMissing('success')
            ->assertSessionHas('warning', fn (string $text) => str_starts_with($text, 'Cədvəldə yeni heç nə yoxdur: bu həcmlər artıq yazılıb. Əvvəl bu cədvəldən yüklədiyiniz') && str_contains($text, 'Qapı, 4 ədəd, vərəq 2'));
        $this->assertCount(4, $this->volumes($drawing));
    }

    /** A colleague has moved the sheets on the page, and the engineer fills in something else in the older table. */
    public function test_rows_that_nobody_has_touched_change_nothing(): void
    {
        $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $one = $this->volume($drawing, $this->plaster, '300', ['place' => 'vərəq 1']);
        $two = $this->volume($drawing, $this->plaster, '180', ['place' => 'vərəq 2']);
        $book = $this->book($drawing);
        $this->travel(1)->days();
        $this->correctVolume($two, ['place' => 'vərəq 3'], 'estimator')->assertSessionHasNoErrors();
        $this->correctVolume($one, ['place' => 'vərəq 2'], 'estimator')->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->sendTable($drawing, ['H4' => 40], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0. 2 həcm bu cədvəl götürüləndən sonra dəyişib və ya silinib, ona toxunulmadı.');
        $this->assertSame(['Fasad suvağı | 180 m² | vərəq 3 | B01-001', 'Fasad suvağı | 300 m² | vərəq 2 | B01-001', 'Kafel döşənməsi | 40 m² | - | B01-002'], $this->volumes($drawing));
    }

    /** The page lets one line be written down twice for one sheet, here for none. A colleague gives one of the two its sheet. */
    public function test_a_table_is_not_refused_because_a_colleague_has_corrected_one_of_two_volumes(): void
    {
        $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $one = $this->volume($drawing, $this->plaster, '300');
        $this->volume($drawing, $this->plaster, '180');
        $book = $this->book($drawing);
        $this->travel(1)->days();
        $this->correctVolume($one, ['place' => 'vərəq 1'], 'estimator')->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->sendTable($drawing, ['H4' => 100], book: $book)->assertSessionHas('success');
        $this->assertSame(['Fasad suvağı | 180 m² | - | B01-001', 'Fasad suvağı | 300 m² | vərəq 1 | B01-001', 'Kafel döşənməsi | 100 m² | - | B01-002'], $this->volumes($drawing));
    }

    /** The estimate has got a row in front of all others since the table was taken, so every code has moved on by one. */
    public function test_a_code_means_the_line_that_had_it_when_the_table_was_taken(): void
    {
        $tiles = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        [$typed, $sorted, $bare] = [$this->book($drawing), $this->sorted($this->book($drawing), [1, 0]), $this->book($drawing)];
        $this->travel(1)->days();
        $this->renewEstimate([$this->row('1', 'Dam örtüyü', '700'), $this->row('2', 'Fasad suvağı', '480'), $this->row('3', 'Kafel döşənməsi', '100')]);
        $this->assertSame('B01-003', $tiles->fresh()->load('site')->code());
        $this->travel(1)->days();
        // The second sheet of the tiles is typed in with the code that stands in the table.
        $this->sendTable($drawing, ['H3' => 80, 'I3' => 'vərəq 1', 'A4' => 'S-1', 'B4' => 'B01-002', 'C4' => 'B01', 'D4' => 'Kafel döşənməsi', 'F4' => 'm²', 'H4' => 20, 'I4' => 'vərəq 2'], book: $typed)->assertSessionHas('success');
        $this->assertSame(['100', null], [$this->drawn($tiles), $this->drawn($this->plaster)]);
        // The same after the table was sorted, and the hidden column has not moved along.
        $this->sendTable($drawing, ['H2' => 5, 'I2' => 'vərəq 3'], book: $sorted)->assertSessionHas('success');
        $this->assertSame(['105', null], [$this->drawn($tiles), $this->drawn($this->plaster)]);
        // Without that column nobody knows how old a code is. The name tells that it is another line.
        $bare->getActiveSheet()->removeColumn('J');
        $this->sendTable($drawing, ['H3' => 7, 'I3' => 'vərəq 4'], book: $bare)->assertSessionHas('problems');
        $this->assertStringContainsString('3 Kafel döşənməsi Bu kod başqa mövqeyindir: “Fasad suvağı”. Kodu və ya adı düzəldin', $this->mistakes($drawing));
        $this->assertSame(['105', null], [$this->drawn($tiles), $this->drawn($this->plaster)]);
    }

    /** Excel sorts only what is seen, and in the meantime a volume was deleted, corrected by oneself or by a colleague. The engineer has only filled in the paint. */
    public function test_a_sorted_table_undoes_nothing(): void
    {
        $tiles = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $paint = $this->line('3', '10', more: ['name' => 'Boya']);
        foreach (['erase' => null, 'manager' => '90', 'estimator' => '80'] as $what => $left) {
            $drawing = $this->drawing("AR-{$what}");
            $this->volume($drawing, $this->plaster, '480');
            $volume = $this->volume($drawing, $tiles, '100');
            $book = $this->sorted($this->book($drawing), [1, 0, 2]);
            $this->travel(1)->days();
            $what === 'erase' ? $this->eraseVolume($volume) : $this->correctVolume($volume, ['quantity' => $left], $what)->assertSessionHasNoErrors();
            $this->travel(1)->days();
            $this->sendTable($drawing, ['H4' => 10], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0. 1 həcm bu cədvəl götürüləndən sonra dəyişib və ya silinib, ona toxunulmadı.');
            $this->assertSame(['Boya | 10 m² | - | B01-003', 'Fasad suvağı | 480 m² | - | B01-001', ...$left ? ["Kafel döşənməsi | {$left} m² | - | B01-002"] : []], $this->volumes($drawing), $what);
            $this->dropDrawing($drawing)->assertSessionHasNoErrors();
        }
    }

    /** After the table was sorted every quantity in it was corrected as well, and the lines of two estimates have the same codes. */
    public function test_a_sorted_table_with_new_quantities_keeps_every_volume_in_its_place(): void
    {
        $second = $this->project->estimates()->create(['number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $tiles = $this->plaster->replicate()->forceFill(['estimate_id' => $second->id, 'name' => 'Kafel döşənməsi', 'quantity' => '60']);
        $tiles->save();
        $drawing = $this->drawing();
        $one = $this->volume($drawing, $this->plaster, '480');
        $two = $this->volume($drawing, $tiles, '60');
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'customer')->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['H2' => 155, 'H3' => 65, 'H4' => 485], book: $this->sorted($this->book($drawing), [2, 1, 0]))
            ->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 3. Dəyişdi: Hidroizolyasiya, 150 m² → Hidroizolyasiya, 155 m²; Kafel döşənməsi, 60 m² → Kafel döşənməsi, 65 m²; Fasad suvağı, 480 m² → Fasad suvağı, 485 m².');
        $this->assertSame(['485.0000', '65.0000', '155.0000'], [$one->fresh()->quantity, $two->fresh()->quantity, $film->fresh()->quantity]);
        $this->assertSame([$this->plaster->id, $tiles->id, null], [$one->fresh()->estimate_line_id, $two->fresh()->estimate_line_id, $film->fresh()->estimate_line_id]);
    }

    /** One of the rows is copied with everything that is hidden, for the next sheet. */
    public function test_a_copied_row_is_another_volume(): void
    {
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, $this->plaster, '300', ['place' => 'vərəq 1']);
        $book = $this->book($drawing);
        $sheet = $book->getActiveSheet();
        // The copy stands above the row itself.
        $sheet->insertNewRowBefore(2);
        foreach (range('A', 'J') as $column) {
            $sheet->setCellValueExplicit("{$column}2", $sheet->getCell("{$column}3")->getValue(), $sheet->getCell("{$column}3")->getDataType() ?: DataType::TYPE_STRING);
        }
        $this->sendTable($drawing, ['H2' => 180, 'I2' => 'vərəq 2'], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0.');
        $this->assertSame(['300.0000', 'vərəq 1'], [$volume->fresh()->quantity, $volume->fresh()->place]);
        $this->assertSame('480', $this->drawn($this->plaster));
        // Both are corrected later, and each stays what it is.
        $copy = $drawing->lines()->get()->last();
        $this->sendTable($drawing, ['H2' => 190, 'F3' => 'm'], book: $book)->assertSessionHas('success', fn (string $text) => str_starts_with($text, 'Cədvəl yükləndi. Yeni: 0, dəyişən: 2. '));
        $this->assertSame(['190.0000', 'm²', '300.0000', 'm'], [$copy->fresh()->quantity, $copy->fresh()->unit, $volume->fresh()->quantity, $volume->fresh()->unit]);
        // The copy is not needed any more: with its quantity it does not take the volume of the other one along.
        $this->sendTable($drawing, ['H2' => null, 'D3' => 'Fasad suvağı, 2-ci qat'], book: $book)->assertSessionHas('success', fn (string $text) => str_starts_with($text, 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1. '));
        $this->assertSame(['Fasad suvağı | 190 m² | vərəq 2 | B01-001', 'Fasad suvağı, 2-ci qat | 300 m | vərəq 1 | B01-001'], $this->volumes($drawing));
    }

    /** The table is filled in further and loaded once more. In the meantime a volume of it was linked with another line, or got another unit or another sheet. */
    public function test_a_table_that_is_loaded_in_portions_does_not_double_what_was_corrected_since(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $iron = $this->line('3', '4', more: ['name' => 'Dəmir qapı', 'unit' => 'ədəd']);
        $changes = [
            'line' => function (DrawingLine $volume) use ($iron): void {
                $this->unlinkVolume($volume, 'estimator');
                $this->linkGap($this->gap($volume->fresh()), $iron)->assertSessionHasNoErrors();
            },
            'unit' => fn (DrawingLine $volume) => $this->correctVolume($volume, ['unit' => 'm²'], 'estimator')->assertSessionHasNoErrors(),
            'sheet' => fn (DrawingLine $volume) => $this->correctVolume($volume, ['place' => 'vərəq 4'])->assertSessionHasNoErrors(),
            'name' => fn (DrawingLine $volume) => $this->eraseVolume($volume),
        ];
        foreach ($changes as $what => $change) {
            $drawing = $this->drawing("AR-{$what}");
            $book = $this->book($drawing);
            // One row of the estimate, and one that the engineer has typed in.
            $rows = ['H3' => 4, 'C5' => 'B01', 'D5' => 'Tutacaq', 'F5' => 'ədəd', 'H5' => 8];
            $this->sendTable($drawing, $rows, book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 2, dəyişən: 0.');
            [$volume, $handle] = $drawing->lines()->get()->all();
            $this->travel(1)->days();
            $change($volume);
            $what === 'name' ? $this->eraseVolume($handle) : $this->correctVolume($handle, ['name' => 'Qapı tutacağı'], 'estimator')->assertSessionHasNoErrors();
            $before = $this->volumes($drawing);
            $this->travel(1)->days();
            $this->sendTable($drawing, ['H2' => 480], book: $book)->assertSessionHas('success');
            $this->assertEqualsCanonicalizing([...$before, 'Fasad suvağı | 480 m² | - | B01-001'], $this->volumes($drawing), $what);
            $this->dropDrawing($drawing)->assertSessionHasNoErrors();
        }
        $this->assertSame(0, DrawingTable::count());
    }

    /** A quantity is corrected in the table once more. When it is again what it was at first, nobody can tell whether that was meant or whether it is an older copy of the file. */
    public function test_what_a_row_said_before_is_nothing_new(): void
    {
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, $this->plaster, '300');
        $book = $this->book($drawing);
        $this->travel(1)->hours();
        $this->sendTable($drawing, ['H2' => 320], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1. Dəyişdi: Fasad suvağı, 300 m² → Fasad suvağı, 320 m².');
        $this->sendTable($drawing, ['H2' => 340], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1. Dəyişdi: Fasad suvağı, 320 m² → Fasad suvağı, 340 m².');
        $this->sendTable($drawing, ['H2' => 300], book: $book)->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur: bu həcmlər artıq yazılıb. 1 həcm bu cədvəl götürüləndən sonra dəyişib və ya silinib, ona toxunulmadı.');
        $this->assertSame('340.0000', $volume->fresh()->quantity);
        // Something else is new in that row, so it is the row that counts and not an older copy of it.
        $this->sendTable($drawing, ['I2' => 'vərəq 1'], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1. Dəyişdi: Fasad suvağı, 340 m² → Fasad suvağı, 300 m², vərəq 1.');
    }

    /** Only the sheet was corrected in the table, and the unit and the quantity on the page: both stay. */
    public function test_only_what_was_written_in_the_row_goes_over(): void
    {
        $this->line('2', '20', more: ['name' => 'Boru', 'unit' => 'ədəd']);
        $drawing = $this->drawing();
        $pipe = $this->volume($drawing, 'Boru', '120', ['unit' => 'ədəd']);
        $book = $this->book($drawing);
        $this->travel(1)->days();
        $this->correctVolume($pipe, ['unit' => 'm', 'quantity' => '130'])->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['I3' => 'vərəq 2'], book: $book)->assertSessionHas('success');
        $this->assertSame(['Boru | 130 m | vərəq 2 | B01-002'], $this->volumes($drawing));
        // A colleague has corrected it since: then somebody has to look at it.
        $this->correctVolume($pipe, ['quantity' => '125'], 'estimator')->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['I3' => 'vərəq 3'], book: $book)->assertSessionHas('problems');
        $this->assertStringContainsString('3 Boru Bu cədvəl götürüləndən sonra Estimator bunu yazıb: Boru, 125 m, vərəq 2. Cədvəli yenidən götürün', $this->mistakes($drawing));
        $this->assertSame(['Boru | 125 m | vərəq 2 | B01-002'], $this->volumes($drawing));
    }

    /** One file for two engineers: each fills in their own copy, and one of them gets it from the other. */
    public function test_two_people_with_copies_of_one_table(): void
    {
        $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $file = $this->filled($this->book($drawing), [])->getRealPath();
        $copy = fn () => \PhpOffice\PhpSpreadsheet\IOFactory::load($file);
        $this->sendTable($drawing, ['H2' => 480], book: $mine = $copy())->assertSessionHas('success');
        // The other one does not know of it and has another number.
        $this->sendTable($drawing, ['H2' => 470], book: $copy(), who: 'estimator')->assertSessionHas('problems');
        $this->assertStringContainsString('2 Fasad suvağı Bu cədvəl götürüləndən sonra Manager bunu yazıb: Fasad suvağı, 480 m². Cədvəli yenidən götürün', $this->mistakes($drawing));
        // Another sheet is another volume.
        $this->sendTable($drawing, ['H2' => 20, 'I2' => 'vərəq 9'], book: $copy(), who: 'estimator')->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 1, dəyişən: 0. Cədvəldə olmayan 1 həcm olduğu kimi qaldı.');
        // The first one corrects the volume on the page and passes the file on: what was loaded from it already does not come back.
        $this->correctVolume($drawing->lines()->first(), ['quantity' => '490', 'place' => 'vərəq 1'])->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['H3' => 100], book: $mine, who: 'estimator')->assertSessionHas('success');
        $this->assertSame(['Fasad suvağı | 20 m² | vərəq 9 | B01-001', 'Fasad suvağı | 490 m² | vərəq 1 | B01-001', 'Kafel döşənməsi | 100 m² | - | B01-002'], $this->volumes($drawing));
    }

    /** One engineer fills the table in, and the other one, who has corrected the document on the page since, loads it. */
    public function test_a_table_of_a_colleague_does_not_undo_ones_own_correction(): void
    {
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, '520', ['place' => 'vərəq 3']);
        $book = $this->book($drawing, 'manager');
        $this->travel(1)->days();
        $this->correctVolume($line, ['quantity' => '480'], 'estimator')->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->sendTable($drawing, ['H2' => 530], book: $book, who: 'estimator')->assertSessionHas('problems');
        $this->assertStringContainsString('2 Fasad suvağı Bu cədvəl götürüləndən sonra siz bunu yazmısınız: Fasad suvağı, 480 m², vərəq 3. Cədvəli yenidən götürün', $this->mistakes($drawing));
        // Nor does it delete what they have added.
        $this->volume($drawing, 'Lent', '30', ['unit' => 'm']);
        DrawingLine::where('name', 'Lent')->update(['user_id' => $this->people['estimator']->id]);
        $this->travel(1)->hours();
        $this->sendTable($drawing, [], ['only' => '1'], $this->book($drawing, 'manager'), 'estimator')->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['H2' => 520], ['only' => '1'], $book, 'estimator')->assertSessionHasErrors(['project' => 'Bu cədvəl götürüləndən sonra sənəddə yazılmış həcm cədvəldə yoxdur: Lent, 30 m. Heç nə silinmədi: cədvəli yenidən götürün və həcmləri oraya yazın.']);
        $this->assertSame(['Fasad suvağı | 480 m² | vərəq 3 | B01-001', 'Lent | 30 m | - | -'], $this->volumes($drawing));
    }

    /** The table has only a part of the document, and a row of it gets the sheet of a volume that it does not have. */
    public function test_a_row_does_not_take_the_place_of_another_volume(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $iron = $this->line('3', '10', more: ['name' => 'Dəmir qapı', 'unit' => 'ədəd']);
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '300', ['place' => 'vərəq 1']);
        $this->volume($drawing, $this->plaster, '180', ['place' => 'vərəq 2']);
        $doors = $this->volume($drawing, $door, '4');
        $book = $this->book($drawing);
        $book->getActiveSheet()->removeRow(3);
        $this->sendTable($drawing, ['I2' => 'vərəq 2'], book: $book)->assertSessionHas('problems');
        $this->assertStringContainsString('2 Fasad suvağı Bu mövqe həmin vərəq üçün sənəddə artıq yazılıb: Fasad suvağı, 180 m², vərəq 2. Cədvəli yenidən götürün', $this->mistakes($drawing));
        $this->assertSame(['Fasad suvağı | 180 m² | vərəq 2 | B01-001', 'Fasad suvağı | 300 m² | vərəq 1 | B01-001', 'Qapı | 4 ədəd | - | B01-002'], $this->volumes($drawing));

        // A colleague has said that the doors are iron ones. The engineer fills in the row of the iron doors and has not touched the row of the doors.
        $book = $this->book($drawing);
        $this->travel(1)->days();
        $this->unlinkVolume($doors, 'estimator');
        $this->linkGap($this->gap($doors->fresh()), $iron)->assertSessionHasNoErrors();
        $this->sendTable($drawing, ['H5' => 6], book: $book)->assertSessionHas('problems');
        $this->assertStringContainsString('5 Dəmir qapı Bu mövqe həmin vərəq üçün sənəddə artıq yazılıb: Qapı, 4 ədəd. Cədvəli yenidən götürün', $this->mistakes($drawing));
        $this->assertSame([null, '4'], [$this->drawn($door), $this->drawn($iron)]);
    }

    /** The engineer clears or changes a code, and a colleague has said already which line it is. */
    public function test_a_code_does_not_undo_what_a_colleague_has_found_out(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $iron = $this->line('3', '4', more: ['name' => 'Dəmir qapı', 'unit' => 'ədəd']);
        $this->line('4', '4', more: ['name' => 'Şüşə qapı', 'unit' => 'ədəd']);
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, $door, '4');
        [$cleared, $same, $other] = [$this->book($drawing), $this->book($drawing), $this->book($drawing)];
        $this->travel(1)->days();
        $this->unlinkVolume($volume, 'estimator');
        $this->linkGap($this->gap($volume->fresh()), $iron)->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->sendTable($drawing, ['B3' => null], book: $cleared)->assertSessionHas('warning');
        $this->sendTable($drawing, ['B3' => 'B01-003'], book: $same)->assertSessionHas('warning');
        $this->sendTable($drawing, ['B3' => 'B01-004'], book: $other)->assertSessionHas('problems');
        $this->assertStringContainsString('3 Qapı Bu cədvəl götürüləndən sonra bu həcm smetanın başqa mövqeyi ilə tutuşdurulub: Dəmir qapı. Cədvəli yenidən götürün', $this->mistakes($drawing));
        $this->assertSame($iron->id, $volume->fresh()->estimate_line_id);
        // With a new table it is the engineer's word.
        $this->sendTable($drawing, ['B4' => 'B01-004'])->assertSessionHas('success');
        $this->assertSame(['Qapı | 4 ədəd | - | B01-004'], $this->volumes($drawing));
    }

    /** The code is cleared, and the estimate has the same line under another number since. */
    public function test_a_cleared_code_is_meant_for_the_line_that_has_come_in_its_place(): void
    {
        $pipe = $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, $pipe, '100');
        $book = $this->book($drawing);
        $this->travel(1)->minutes();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480')]);
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('7', 'PVC boru', '100', ['spec' => 'Ø20', 'unit' => 'm', 'section' => 'Su xətti'])]);
        $this->assertSame('B01-007', $volume->fresh()->load('estimateLine.site')->planned()?->code());
        $this->sendTable($drawing, ['B3' => null], book: $book)->assertSessionHas('success');
        $this->assertSame([null, 'missing'], [$volume->fresh()->estimate_line_id, $this->gap($volume)->kind]);
    }

    /** The engineer has copied what is seen into a file of their own. A table like that is accepted, but nobody knows how old it is. */
    public function test_a_table_without_its_hidden_column(): void
    {
        $this->line('2', '100', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, '520');
        $book = $this->book($drawing);
        $book->getActiveSheet()->removeColumn('J');
        $this->travel(1)->days();
        $this->correctVolume($line, ['quantity' => '480'], 'estimator')->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->sendTable($drawing, ['H3' => 100], book: $book)->assertSessionHas('problems');
        $this->assertStringContainsString('2 Fasad suvağı Sənəddə bu, başqa cür yazılıb: Fasad suvağı, 480 m². Cədvəldə gizli “Sistem” sütunu yoxdur, ona görə hansının doğru olduğu bilinmir. Cədvəli yenidən götürün', $this->mistakes($drawing));
        // Nothing is deleted with it either, for a colleague may have added something since.
        $this->sendTable($drawing, ['H2' => 480], ['only' => '1'], $book)->assertSessionHasNoErrors();
        $this->volume($drawing, 'Lent', '30', ['unit' => 'm']);
        DrawingLine::where('name', 'Lent')->update(['user_id' => $this->people['estimator']->id]);
        $this->sendTable($drawing, [], ['only' => '1'], $book)->assertSessionHasErrors(['project' => 'Cədvəldə gizli “Sistem” sütunu yoxdur, ona görə sənəddəki həcmlərin ondan sonra yazılıb-yazılmadığı bilinmir: Lent, 30 m. Heç nə silinmədi: cədvəli yenidən götürün və həcmləri oraya yazın.']);
        $this->assertSame(['Fasad suvağı | 480 m² | - | B01-001', 'Kafel döşənməsi | 100 m² | - | B01-002', 'Lent | 30 m | - | -'], $this->volumes($drawing));
        // What the engineer has loaded from it is their own, and can be corrected in the same file.
        $this->sendTable($drawing, ['H3' => 110], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 1. Cədvəldə olmayan 1 həcm olduğu kimi qaldı. Dəyişdi: Kafel döşənməsi, 100 m² → Kafel döşənməsi, 110 m².');
        $this->assertSame('110', $this->drawn(EstimateLine::where('name', 'Kafel döşənməsi')->sole()));
    }

    /** Somebody has written something into the hidden column. */
    public function test_a_broken_hidden_column_is_only_a_row_that_was_typed_in(): void
    {
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, $this->plaster, '300');
        $other = $this->volume($this->drawing('AR-2'), $this->plaster, '5');
        $memory = json_decode($this->book($drawing)->getActiveSheet()->getCell('J2')->getValue(), true);
        foreach (['x', '[]', '{}', 'null', 1e30, '[1,2,3,"a",5,6,[]]', json_encode([$drawing->id, 1, 1, 'a', 'b', 'c', $memory[6]]), json_encode([...array_slice($memory, 0, 4), $other->id, 0, $memory[6]]), json_encode([...array_slice($memory, 0, 4), 99999999999999999, 99999999999999999, $memory[6]])] as $broken) {
            $answer = $this->sendTable($drawing, ['J2' => $broken]);
            $this->assertSame(302, $answer->getStatusCode(), (string) $broken);
            $this->assertSame(['300.0000', '5.0000', 2], [$volume->fresh()->quantity, $other->fresh()->quantity, DrawingLine::count()], (string) $broken);
        }
    }

    /** A new version of the document begins with the volumes of the former one, and the table of the former version is still good. */
    public function test_a_table_outlives_a_new_version_of_the_document(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '300', ['place' => 'vərəq 1']);
        $book = $this->book($drawing);
        $this->sendTable($drawing, ['C3' => 'B01', 'D3' => 'Lent', 'F3' => 'm', 'H3' => 30], book: $book)->assertSessionHas('success');
        $this->travel(1)->days();
        $next = $this->newVersion($drawing);
        $this->sendTable($next, ['H2' => 310, 'H3' => 35], book: $book)->assertSessionHas('success', 'Cədvəl yükləndi. Yeni: 0, dəyişən: 2. Dəyişdi: Fasad suvağı, 300 m², vərəq 1 → Fasad suvağı, 310 m², vərəq 1; Lent, 30 m → Lent, 35 m.');
        $this->assertSame(['Fasad suvağı | 310 m² | vərəq 1 | B01-001', 'Lent | 35 m | - | -'], $this->volumes($next));
        $this->assertSame(['Fasad suvağı | 300 m² | vərəq 1 | B01-001', 'Lent | 30 m | - | -'], $this->volumes(Drawing::findOrFail($drawing->id)));
        $this->assertSame(1, DrawingTable::count());
    }
}
