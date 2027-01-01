<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Support\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** The schedule as an Excel table: every line of the estimate is there already, a manager fills in days and people, and loads it back. */
class ScheduleTableTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    /** Where a field stands in the table. */
    private const AT = [
        'number' => 'A', 'code' => 'B', 'site' => 'C', 'line' => 'D', 'title' => 'E', 'unit' => 'F', 'planned' => 'G', 'quantity' => 'H', 'starts_on' => 'I', 'ends_on' => 'J', 'person' => 'K',
        'executor' => 'L', 'previous' => 'M', 'delivery_days' => 'N', 'acceptance_days' => 'O', 'approval_days' => 'P', 'reserve_days' => 'Q', 'memory' => 'R',
    ];

    /** The table as it is taken from the page. */
    private function book(): Spreadsheet
    {
        $path = $this->tempFile();
        file_put_contents($path, $this->switchTo('manager')->get(route('schedule.excel', $this->project->id))->assertOk()->streamedContent());

        return IOFactory::load($path);
    }

    /** What a person types into a row. Days are typed as Excel keeps them. @param array<int, array<string, mixed>> $rows by the number of the row */
    private function type(Spreadsheet $book, array $rows): Spreadsheet
    {
        $sheet = $book->getSheetByName('Qrafik');
        foreach ($rows as $row => $cells) {
            foreach ($cells as $field => $value) {
                $isDay = is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value);
                $sheet->setCellValueExplicit(self::AT[$field].$row, $isDay ? Date::PHPToExcel($value) : $value, match (true) {
                    $value === null => DataType::TYPE_NULL, $isDay, is_int($value), is_float($value) => DataType::TYPE_NUMERIC, default => DataType::TYPE_STRING
                });
            }
        }

        return $book;
    }

    /** Copies a row with everything that is hidden in it, as Excel does. */
    private function copy(Spreadsheet $book, int $from, int $to): Spreadsheet
    {
        $sheet = $book->getSheetByName('Qrafik');
        foreach (self::AT as $column) {
            $cell = $sheet->getCell("{$column}{$from}");
            $sheet->setCellValueExplicit("{$column}{$to}", $cell->getValue(), $cell->getDataType());
        }

        return $book;
    }

    /** Sorts only what is seen: Excel leaves the hidden column where it was. @param list<int> $order the rows from the second one on, as they stand afterwards */
    private function sort(Spreadsheet $book, array $order): Spreadsheet
    {
        $sheet = $book->getSheetByName('Qrafik');
        $rows = array_map(fn (int $row) => array_map(fn (string $column) => [$sheet->getCell("{$column}{$row}")->getValue(), $sheet->getCell("{$column}{$row}")->getDataType()], array_diff_key(self::AT, ['memory' => 0])), $order);
        foreach ($rows as $index => $cells) {
            foreach ($cells as $field => [$value, $type]) {
                $sheet->setCellValueExplicit(self::AT[$field].($index + 2), $value, $type);
            }
        }

        return $book;
    }

    private function load(Spreadsheet $book, string $who = 'manager'): TestResponse
    {
        $path = $this->tempFile();
        (new Xlsx($book))->save($path);

        return $this->switchTo($who)->post(route('schedule.load', $this->project->id), ['file' => new UploadedFile($path, 'qrafik.xlsx', null, null, true)])->assertSessionHasNoErrors();
    }

    private function assertLoaded(string $said, TestResponse $answer): void
    {
        $answer->assertSessionMissing('problems')->assertSessionHas('success', "Cədvəl yükləndi: {$said}. Yoxlayın və qrafiki təsdiqləyin.");
    }

    private const NOTHING = 'Cədvəldə yeni heç nə yoxdur: bu işlər artıq qrafikdədir.';

    private const OLDER = ' iş qrafikdə cədvəldəkindən fərqlidir: cədvəl götürüləndən sonra dəyişib və olduğu kimi qaldı. Dəyişmək istəyirsinizsə, cədvəli yenidən götürün.';

    private const CHANGED = 'Cədvəl götürüləndən sonra bu iş qrafikdə dəyişib. Cədvəli yenidən götürün və dəyişikliyi orada edin';

    private const GONE = 'Cədvəl götürüləndən sonra bu iş qrafikdən çıxarılıb. Bu sətri silin və ya cədvəli yenidən götürün';

    /** @param list<string> $said "row: what is wrong" */
    private function assertRefused(array $said, TestResponse $answer): void
    {
        $answer->assertRedirect(route('schedule.load', $this->project->id));
        $this->assertSame($said, array_map(fn (array $problem) => str_replace("\u{00A0}", ' ', "{$problem['row']}: {$problem['text']}"), session('problems') ?? []));
    }

    /** @return list<string> "title quantity from-to" of everything that is in the schedule or waits to be */
    private function works(): array
    {
        return ScheduleTask::present()->with('line')->orderBy('id')->get()->map(fn (ScheduleTask $task) => "{$task->title} ".box($task->wanted('quantity')).' '.$task->wanted('starts_on')->format('d.m').'-'.$task->wanted('ends_on')->format('d.m'))->all();
    }

    private const WEEK = ['starts_on' => '2027-03-01', 'ends_on' => '2027-03-06', 'person' => 'Foreman'];

    private const NEXT = ['starts_on' => '2027-03-08', 'ends_on' => '2027-03-13', 'person' => 'Foreman'];

    public function test_the_table_comes_with_the_estimate_and_goes_back_with_days(): void
    {
        $this->line('1', '300');
        $this->work('2', '120.5', more: ['name' => 'Suvaq']);
        $this->line('1', '40', 'B02', ['name' => '=SUM(A1:A9)', 'kind' => 'material', 'unit' => 'ədəd']);
        $this->line('9', '7', more: ['name' => 'Köhnə mövqe', 'removed_in' => 2]);
        $book = $this->book();
        $sheet = $book->getSheetByName('Qrafik');
        $this->assertSame(['№', 'Kod', 'Bina', 'Smeta mövqeyi', 'İşin adı', 'Vahid', 'Smetada', 'Həcm', 'Başlama', 'Bitmə', 'Məsul şəxs', 'İcraçı', 'Əvvəlki işlər (№)', 'Çatdırılma, gün', 'Qəbul, gün', 'Təsdiq, gün', 'Ehtiyat, gün', 'Sistem'], $sheet->rangeToArray('A1:R1')[0]);
        $this->assertEquals([1, 'B01-001', 'B01 Bina B01', 'Dam örtüyü', 'Dam örtüyü', 'm²', 300, 300, null, null, null], $sheet->rangeToArray('A2:K2', null, false, false)[0]);
        // What looks like a formula is a name.
        $this->assertSame([DataType::TYPE_STRING, '=SUM(A1:A9)'], [$sheet->getCell('E4')->getDataType(), $sheet->getCell('E4')->getValue()]);
        // Below it there is room for more, and nothing is written there.
        $this->assertSame([], array_filter(array_merge(...$sheet->rangeToArray('A5:R'.$sheet->getHighestRow()))));
        $this->assertFalse($sheet->getColumnDimension('R')->getVisible());
        $this->assertSame(['Buyer', 'Director', 'Estimator', 'Finance', 'Foreman', 'Manager', 'Pricer', 'Storekeeper'], collect($book->getSheetByName('Əməkdaşlar')->toArray())->flatten()->sort()->values()->all());

        // Two lines are planned, one is left for later.
        $this->type($book, [2 => [...self::WEEK, 'executor' => 'Briqada 1', 'delivery_days' => 5, 'reserve_days' => 2], 3 => [...self::NEXT, 'starts_on' => '08.03.2027', 'ends_on' => '13/03/2027', 'quantity' => '120,5', 'previous' => '1']]);
        $this->load($book)->assertSessionHas('success', 'Cədvəl yükləndi: 2 yeni iş. Yoxlayın və qrafiki təsdiqləyin.');
        $this->assertSame(['Dam örtüyü 300 01.03-06.03', 'Suvaq 120,5 08.03-13.03'], $this->works());
        [$roof, $plaster] = ScheduleTask::orderBy('id')->get()->all();
        $this->assertSame(['Briqada 1', $this->people['foreman']->id, [$roof->id]], [$roof->executor, $roof->responsible_id, $plaster->previous()->get()->modelKeys()]);
        $this->assertSame([5, 0, 2, null], [($row = ScheduleMaterial::sole())->delivery_days, $row->acceptance_days, $row->reserve_days, $row->quantity]);
        $this->assertSame(1, LogEntry::where('text', 'Qrafik Excel-dən yükləndi: 2 yeni iş')->count());
        $this->assertFalse($roof->isInForce());

        // The same file once more, and a new table that nobody has touched.
        $this->load($book)->assertSessionHas('warning', self::NOTHING);
        $this->load($again = $this->book())->assertSessionHas('warning', self::NOTHING);
        $this->assertEquals([1, 'B01-001', 300, Date::PHPToExcel('2027-03-01'), Date::PHPToExcel('2027-03-06'), 'Foreman', 'Briqada 1', null, 5, null, null, 2], array_values(array_map(fn (string $field) => $again->getSheetByName('Qrafik')->getCell(self::AT[$field].'2')->getValue(), ['number', 'code', 'quantity', 'starts_on', 'ends_on', 'person', 'executor', 'previous', 'delivery_days', 'acceptance_days', 'approval_days', 'reserve_days'])));
        $this->assertSame('1', $again->getSheetByName('Qrafik')->getCell('M3')->getValue());
        $this->assertSame([2, 1], [ScheduleTask::count(), ScheduleMaterial::count()]);
    }

    /** Copying a row divides a line of the estimate: whatever is hidden in it, the copy is another work. */
    public function test_a_line_is_divided_by_copying_its_row(): void
    {
        $this->line('1', '300');
        $this->work('2', '100', more: ['name' => 'Suvaq']);
        $book = $this->copy($this->book(), 2, 4);
        $this->type($book, [2 => [...self::WEEK, 'title' => '1-ci mərtəbə', 'quantity' => 180], 4 => [...self::NEXT, 'number' => 3, 'title' => '2-ci mərtəbə', 'quantity' => 121]]);
        $this->assertRefused(['4: B01-001: smetada 300 m² var, işlərə isə 301 m² yazılır'], $this->load($book));
        $this->assertSame(0, ScheduleTask::count());
        $this->load($this->type($book, [4 => ['quantity' => 100]]))->assertSessionHas('success');
        $this->assertSame(['1-ci mərtəbə 180 01.03-06.03', '2-ci mərtəbə 100 08.03-13.03'], $this->works());
        // The rest of the line stands in the next table as a row of its own, ready to be filled in.
        $sheet = ($book = $this->book())->getSheetByName('Qrafik');
        $this->assertEquals([['1-ci mərtəbə', 180], ['2-ci mərtəbə', 100], ['Dam örtüyü', 20], ['Suvaq', 100]], array_map(fn (int $row) => [$sheet->getCell("E{$row}")->getValue(), $sheet->getCell("H{$row}")->getValue()], range(2, 5)));
        // A work is divided as well: a copy of its row is a new one, and the first keeps what it was.
        $this->copy($book, 2, 6);
        $this->load($this->type($book, [2 => ['quantity' => 100], 6 => ['number' => 5, 'title' => '3-cü mərtəbə', 'quantity' => 80]]))->assertSessionHas('success', 'Cədvəl yükləndi: 1 yeni iş, 1 dəyişiklik. Yoxlayın və qrafiki təsdiqləyin.');
        $this->assertSame(['1-ci mərtəbə 100 01.03-06.03', '2-ci mərtəbə 100 08.03-13.03', '3-cü mərtəbə 80 01.03-06.03'], $this->works());
        // Whoever types a row anew writes only the code.
        $book = $this->type($this->book(), [7 => [...self::NEXT, 'code' => 'b01-001', 'title' => 'Dam pəncərəsi', 'quantity' => 20]]);
        $this->load($book)->assertSessionHas('success');
        $this->load($book)->assertSessionHas('warning');
        $this->assertCount(4, $this->works());
    }

    public function test_every_mistake_is_named_with_its_row_and_nothing_is_written(): void
    {
        foreach (range(1, 9) as $number) {
            $this->work((string) $number, '100', more: ['name' => "İş {$number}"]);
        }
        $namesake = $this->person('foreman2', [Role::Foreman]);
        $namesake->forceFill(['full_name' => 'Foreman'])->save();
        $this->project->members()->attach($namesake);
        $book = $this->type($this->book(), [
            2 => ['starts_on' => '2027-03-01'],
            3 => [...self::WEEK, 'person' => 'Foreman'],
            4 => [...self::WEEK, 'person' => 'Kimsə', 'starts_on' => '2027-03-07'],
            5 => [...self::WEEK, 'person' => 'Manager', 'quantity' => 'çox', 'starts_on' => 'sabah', 'ends_on' => '31.02.2027'],
            6 => [...self::WEEK, 'person' => 'Manager', 'quantity' => 0, 'ends_on' => '2027-02-27'],
            7 => [...self::WEEK, 'person' => 'Manager', 'previous' => '6; 8; 77'],
            8 => [...self::WEEK, 'person' => 'Manager', 'code' => 'B07-1', 'delivery_days' => 3],
            9 => [...self::WEEK, 'person' => 'Manager', 'delivery_days' => 3, 'reserve_days' => '1,5', 'previous' => 'birinci'],
            10 => [...self::WEEK, 'person' => 'manager', 'title' => str_repeat('a', 301), 'code' => null],
        ]);
        $this->assertRefused([
            '2: “Bitmə” tarixi yazılmayıb', '2: Məsul şəxs yazılmayıb',
            '3: Bu əməkdaş layihədə yoxdur: “Foreman”. Adı siyahıdan seçin',
            '4: “Başlama”: 07.03.2027 bazar günüdür, iş günü seçin', '4: Bu əməkdaş layihədə yoxdur: “Kimsə”. Adı siyahıdan seçin',
            '5: Həcm rəqəm deyil: “çox”', '5: “Başlama” tarixi düzgün deyil: “sabah”. Belə yazın: 05.03.2027', '5: “Bitmə” tarixi düzgün deyil: “31.02.2027”. Belə yazın: 05.03.2027',
            '6: Həcm sıfırdan böyük olmalıdır', '6: İş başlamazdan əvvəl bitə bilməz',
            '7: İş özündən asılı ola bilməz', '7: Əvvəlki iş tapılmadı: № 77. Həmin sətirdə tarixlər yazılmalıdır',
            '8: Bu kod smetada yoxdur: “B07-1”',
            '9: “Çatdırılma, gün”: bu mövqedə material yoxdur. Lazım olan materialı işin səhifəsində əlavə edin', '9: “Ehtiyat, gün”: 0 ilə 300 arasında tam rəqəm yazın', '9: Əvvəlki işlərin nömrələrini nöqtəli vergüllə ayırın. Məsələn: 3; 5',
            '10: Kod yazılmayıb. İş smetanın bir mövqeyinə bağlanmalıdır', '10: Mətn çox uzundur (300 simvoldan artıq): “aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa…”',
        ], $this->load($book));
        $this->assertSame(0, ScheduleTask::count());
        $this->assertSays(['18 səhv tapıldı. Heç nə saxlanılmadı.', '4 İş 3 “Başlama”: 07.03.2027 bazar günüdür, iş günü seçin'], $this->said($this->get(route('schedule.load', $this->project->id))));
        // The two foremen can be told apart by their user names.
        $names = collect($this->book()->getSheetByName('Əməkdaşlar')->toArray())->flatten()->filter(fn ($name) => str_starts_with($name, 'Foreman'))->values()->all();
        $this->assertEqualsCanonicalizing(['Foreman (foreman)', 'Foreman (foreman2)'], $names);
        $this->load($this->type($this->book(), [2 => [...self::WEEK, 'person' => 'foreman (FOREMAN2)']]))->assertSessionHas('success');
        $this->assertSame('foreman2', ScheduleTask::sole()->responsible->username);
    }

    /** A work begins after the one before it, and the links never go round in a circle, together with what is in the schedule already. */
    public function test_the_order_of_the_works_has_to_be_possible(): void
    {
        foreach (range(1, 4) as $number) {
            $this->work((string) $number, '100', more: ['name' => "İş {$number}"]);
        }
        $book = $this->type($this->book(), [2 => [...self::WEEK, 'previous' => '2'], 3 => [...self::NEXT, 'previous' => '1']]);
        $this->assertRefused(['2: Əvvəlki iş (№ 2) 13.03.2027 tarixində bitir. Bu iş ondan sonra başlamalıdır', '2: Əvvəlki işlər dairə təşkil edir: iş özünün bitməsini gözləyir', '3: Əvvəlki işlər dairə təşkil edir: iş özünün bitməsini gözləyir'], $this->load($book));
        $this->load($this->type($book, [2 => ['previous' => null]]))->assertSessionHas('success');
        [$first, $second] = ScheduleTask::orderBy('id')->get()->all();
        // Row 4 is a work of its own that waits for the second one and is to end before the first one.
        $book = $this->type($this->book(), [4 => ['starts_on' => '2027-03-15', 'ends_on' => '2027-03-16', 'person' => 'Foreman', 'previous' => '2'], 2 => ['previous' => 3]]);
        $this->assertRefused(['2: Əvvəlki iş (№ 3) 16.03.2027 tarixində bitir. Bu iş ondan sonra başlamalıdır', '2: Əvvəlki işlər dairə təşkil edir: iş özünün bitməsini gözləyir', '4: Əvvəlki işlər dairə təşkil edir: iş özünün bitməsini gözləyir'], $this->load($book));
        // The first one gets longer in the table, and the one that waits for it moves by itself if its row has not been touched.
        $this->load($this->type($this->book(), [2 => ['ends_on' => '2027-03-09']]))->assertSessionHas('success', 'Cədvəl yükləndi: 1 dəyişiklik, 1 asılı işin tarixi dəyişdi. Yoxlayın və qrafiki təsdiqləyin.');
        $this->assertSame(['İş 1 100 01.03-09.03', 'İş 2 100 10.03-16.03'], $this->works());
        // Taking the number away takes the link away.
        $this->load($this->type($this->book(), [3 => ['previous' => null]]))->assertSessionHas('success');
        $this->assertSame([], $second->fresh()->previous->modelKeys());
    }

    /** While somebody fills in the table, colleagues go on working. */
    public function test_what_a_colleague_has_done_in_the_meantime_is_not_undone(): void
    {
        foreach (range(1, 4) as $number) {
            $this->work((string) $number, '100', more: ['name' => "İş {$number}"]);
        }
        $this->load($this->type($this->book(), [2 => self::WEEK, 3 => [...self::NEXT, 'previous' => '1'], 4 => self::WEEK]))->assertSessionHas('success');
        [$first, $second, $third] = ScheduleTask::orderBy('id')->get()->all();
        $this->approveSchedule()->assertSessionHasNoErrors();
        $old = $this->book();
        $this->change($first, ['title' => 'Birinci iş', 'ends_on' => '2027-03-05'])->assertSessionHasNoErrors();
        $this->leave($third)->assertSessionHasNoErrors();
        // Nothing was typed into the old table: nothing happens, and what a colleague has taken away does not come back.
        $this->load($old)->assertSessionHas('warning');
        $this->assertSame(['Birinci iş 100 01.03-05.03', 'İş 2 100 08.03-13.03', 'İş 3 100 01.03-06.03'], $this->works());
        $this->assertTrue($third->refresh()->is_leaving);
        // Another row can still be filled in with it.
        $this->load($this->type($old, [5 => self::NEXT]))->assertSessionHas('success', 'Cədvəl yükləndi: 1 yeni iş. Yoxlayın və qrafiki təsdiqləyin.');
        // But not a work that somebody else has changed or taken away.
        $this->assertRefused([
            '2: '.self::CHANGED,
            '4: '.self::GONE,
        ], $this->load($this->type($old, [2 => ['executor' => 'Briqada 2'], 4 => ['executor' => 'Briqada 2']])));
        $this->assertNull($first->refresh()->executor);
        // Whoever writes the same as the colleague has nothing to be told.
        $this->load($this->type($old, [2 => ['executor' => null, 'title' => 'Birinci iş', 'ends_on' => '2027-03-05'], 4 => ['executor' => null]]))->assertSessionHas('warning');
    }

    /** A table is rarely right at once: somebody loads it, looks at the schedule, corrects the same file and loads it again. Whatever they change in a row, it is the same work. */
    public function test_the_same_table_is_corrected_and_loaded_again(): void
    {
        foreach (range(1, 4) as $number) {
            $this->work((string) $number, '100', more: ['name' => "İş {$number}"]);
        }
        $part = [...self::WEEK, 'code' => 'B01-004', 'title' => 'İş 4, bir hissəsi', 'quantity' => 30];
        $book = $this->type($this->book(), [2 => self::WEEK, 3 => [...self::NEXT, 'previous' => '1'], 6 => $part]);
        $this->assertLoaded('3 yeni iş', $this->load($book));
        [$first, $second, $third] = ScheduleTask::orderBy('id')->get()->all();
        // Their names, days and volumes are others now, and one has got a number.
        $this->assertLoaded('3 dəyişiklik', $this->load($this->type($book, [
            2 => ['title' => 'Birinci iş', 'quantity' => 90, 'ends_on' => '2027-03-09'], 3 => ['title' => 'İkinci iş', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-16'], 6 => ['number' => 9, 'title' => 'Pəncərə', 'quantity' => 40, 'ends_on' => '2027-03-05'],
        ])));
        $this->assertSame(['Birinci iş 90 01.03-09.03', 'İkinci iş 100 10.03-16.03', 'Pəncərə 40 01.03-05.03'], $this->works());
        // The second work moves with the first. That was not somebody else either, and its row can be corrected further.
        $this->assertLoaded('1 dəyişiklik, 1 asılı işin tarixi dəyişdi', $this->load($this->type($book, [2 => ['ends_on' => '2027-03-11']])));
        $this->assertLoaded('1 dəyişiklik', $this->load($this->type($book, [3 => ['starts_on' => '2027-03-12', 'ends_on' => '2027-03-13', 'executor' => 'Briqada 2']])));
        $this->assertSame(['Birinci iş 90 01.03-11.03', 'İkinci iş 100 12.03-13.03', 'Pəncərə 40 01.03-05.03'], $works = $this->works());
        $this->load($book)->assertSessionHas('warning', self::NOTHING);
        $this->assertSame([$works, 3], [$this->works(), ScheduleTask::count()]);

        // What has been done on the page since then stays, and what has been deleted there does not come back with the file.
        $this->change($first, ['title' => 'Səhifədə', 'ends_on' => '2027-03-10'])->assertSessionHasNoErrors();
        $this->leave($third)->assertSessionHasNoErrors();
        $this->load($book)->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur. 2'.self::OLDER);
        $answer = $this->load($this->type($book, [4 => self::NEXT]));
        $this->assertLoaded('1 yeni iş', $answer);
        $answer->assertSessionHas('warning', '2'.self::OLDER);
        $this->assertSame(['Səhifədə 90 01.03-10.03', 'İkinci iş 100 12.03-13.03', 'İş 3 100 08.03-13.03'], $this->works());
        $this->assertRefused(['2: '.self::CHANGED, '6: '.self::GONE], $this->load($this->type($book, [2 => ['executor' => 'Briqada 1'], 6 => ['executor' => 'Briqada 1']])));
        $this->assertSame('Briqada 2', $second->refresh()->executor);
        // The old days typed in again look like a table that nobody has filled in yet. Nothing changes then, and the person is told so.
        $old = $this->book();
        $this->assertLoaded('1 dəyişiklik', $this->load($this->type($old, [2 => ['ends_on' => '2027-03-06']])));
        $this->load($this->type($old, [2 => ['ends_on' => '2027-03-10']]))->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur. 1'.self::OLDER);
        $this->assertSame('06.03', $this->days($first, 'new_')[1]);
    }

    /** Excel sorts a hidden column only if it is chosen as well, and copies it with the row. */
    /** The first thing that somebody writes may be a row of their own, below those that the system has given. */
    public function test_a_row_typed_in_below_an_untouched_table_is_known_again(): void
    {
        $this->work('1', '300', more: ['name' => 'Kafel']);
        $book = $this->type($this->book(), [3 => ['code' => 'B01-001', 'title' => 'Kafel, 1-ci mərtəbə', 'quantity' => 100, ...self::WEEK]]);
        $this->assertLoaded('1 yeni iş', $this->load($book));
        // Another name for it is no second work.
        $this->assertLoaded('1 dəyişiklik', $this->load($this->type($book, [3 => ['title' => 'Kafel, zirzəmi']])));
        $this->assertSame(['Kafel, zirzəmi 100 01.03-06.03'], $this->works());
        // And what a colleague changes meanwhile is no mistake in the table.
        $this->change(ScheduleTask::sole(), ['quantity' => '90'], 'director')->assertSessionHasNoErrors();
        $this->load($book)->assertSessionMissing('problems')->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur. 1'.self::OLDER);
        $this->assertSame(['Kafel, zirzəmi 90 01.03-06.03'], $this->works());
    }

    public function test_a_row_is_known_wherever_it_stands(): void
    {
        $this->work('1', '300', more: ['name' => 'Suvaq']);
        $this->work('2', '100', more: ['name' => 'Boya']);
        $this->load($this->copy($this->type($this->book(), [2 => [...self::WEEK, 'title' => '1-ci mərtəbə', 'quantity' => 100], 3 => self::WEEK]), 2, 4))->assertSessionHas('success');
        ScheduleTask::orderByDesc('id')->first()->forceFill(['title' => '2-ci mərtəbə'])->save();
        // 1-ci mərtəbə, 2-ci mərtəbə, the rest of the line, Boya.
        $this->load($this->sort($this->book(), [5, 4, 3, 2]))->assertSessionHas('warning', self::NOTHING);
        $sorted = $this->type($this->sort($this->book(), [5, 4, 3, 2]), [2 => ['ends_on' => '2027-03-05'], 4 => ['title' => 'Yuxarı mərtəbə', 'quantity' => 120, 'ends_on' => '2027-03-04']]);
        $this->assertLoaded('2 dəyişiklik', $this->load($sorted));
        $this->assertSame(['1-ci mərtəbə 100 01.03-06.03', 'Boya 100 01.03-05.03', 'Yuxarı mərtəbə 120 01.03-04.03'], $this->works());
        // Only the two parts have changed places.
        $this->assertLoaded('1 dəyişiklik', $this->load($this->type($this->sort($this->book(), [3, 2]), [3 => ['ends_on' => '2027-03-03']])));
        $this->assertSame(['1-ci mərtəbə 100 01.03-03.03', 'Boya 100 01.03-05.03', 'Yuxarı mərtəbə 120 01.03-04.03'], $this->works());

        // Sorted like that, and then a row is deleted: with it goes what the system knew about another one. That one is found by what it says.
        $book = $this->sort($this->book(), [3, 4, 2, 5]);
        $book->getSheetByName('Qrafik')->removeRow(5);
        $this->load($book)->assertSessionHas('warning', self::NOTHING);
        $book = $this->sort($this->book(), [5, 2, 3, 4]);
        $book->getSheetByName('Qrafik')->removeRow(2);
        $this->load($book)->assertSessionHas('warning', self::NOTHING);
        $this->assertCount(3, $this->works());

        // The copy stands above the row that it was made of, and that one has not been touched.
        $book = $this->copy($this->book(), 2, 6);
        $this->assertLoaded('1 yeni iş', $this->load($this->type($book, [2 => ['number' => 7, 'title' => 'Dam örtüyü altı', 'quantity' => 50, 'ends_on' => '2027-03-02']])));
        $this->assertSame(['1-ci mərtəbə 100 01.03-03.03', 'Boya 100 01.03-05.03', 'Yuxarı mərtəbə 120 01.03-04.03', 'Dam örtüyü altı 50 01.03-02.03'], $this->works());
        // Both have been changed: the number says which of them is new.
        $book = $this->copy($this->book(), 2, 7);
        $this->assertLoaded('1 yeni iş, 1 dəyişiklik', $this->load($this->type($book, [2 => ['number' => 8, 'title' => 'Zirzəmi', 'quantity' => 20], 7 => ['title' => 'Birinci mərtəbə', 'quantity' => 90]])));
        $this->assertSame(['Birinci mərtəbə 90 01.03-03.03', 'Boya 100 01.03-05.03', 'Yuxarı mərtəbə 120 01.03-04.03', 'Dam örtüyü altı 50 01.03-02.03', 'Zirzəmi 20 01.03-03.03'], $this->works());
        // With another code it is about another line, and the work stays what it was.
        $this->line('3', '40', more: ['name' => 'Şüşə', 'kind' => 'work']);
        $book = $this->type($this->book(), [7 => ['code' => 'B01-003', 'title' => 'Şüşə', 'quantity' => 40]]);
        $this->assertLoaded('1 yeni iş', $this->load($book));
        $this->load($book)->assertSessionHas('warning', self::NOTHING);
        $this->assertCount(6, $this->works());
    }

    /** A new version of the estimate may give the codes to other lines. The table still means what it says. */
    public function test_the_codes_are_those_of_the_table(): void
    {
        [$plaster, $paint] = [$this->work('1', '300', more: ['name' => 'Suvaq']), $this->work('2', '100', more: ['name' => 'Boya'])];
        $book = $this->type($this->book(), [2 => [...self::WEEK, 'quantity' => 200], 4 => [...self::WEEK, 'code' => 'B01-001', 'title' => 'Suvaq, bağça tərəf', 'quantity' => 50]]);
        foreach ([[$plaster, '9'], [$paint, '1'], [$plaster, '2']] as [$line, $seq]) {
            $line->forceFill(['seq' => $seq])->save();
        }
        $this->assertSame(['B01-002', 'B01-001'], [$plaster->fresh()->code(), $paint->fresh()->code()]);
        $this->assertLoaded('2 yeni iş', $this->load($book));
        $this->assertSame([$plaster->id, $plaster->id], ScheduleTask::orderBy('id')->pluck('estimate_line_id')->all());
        $paint->forceFill(['removed_in' => 2])->save();
        $this->assertRefused(['3: Bu mövqe artıq smetada yoxdur: B01-002', '5: Bu mövqe artıq smetada yoxdur: B01-002'], $this->load($this->type($book, [3 => self::WEEK, 5 => [...self::WEEK, 'code' => 'B01-002', 'title' => 'Boya, dəhliz', 'quantity' => 1]])));
    }

    /** Two people fill in copies of one table. */
    public function test_two_people_with_the_same_table(): void
    {
        $this->work('1', '100', more: ['name' => 'İş 1']);
        $this->work('2', '100', more: ['name' => 'İş 2']);
        $book = $this->type($this->book(), [2 => self::WEEK]);
        $this->assertLoaded('1 yeni iş', $this->load($book));
        $this->load($book, 'director')->assertSessionHas('warning', self::NOTHING);
        $theirs = $this->type($book, [2 => ['ends_on' => '2027-03-05'], 3 => self::WEEK]);
        $this->assertRefused(['2: Cədvəl götürüləndən sonra bu iş qrafikə yazılıb. Cədvəli yenidən götürün və dəyişikliyi orada edin'], $this->load($theirs, 'director'));
        $this->assertSame(['İş 1 100 01.03-06.03'], $this->works());
        // The one who has written it corrects it.
        $this->assertLoaded('1 yeni iş, 1 dəyişiklik', $this->load($theirs));
        $this->assertSame(['İş 1 100 01.03-05.03', 'İş 2 100 01.03-06.03'], $this->works());
    }

    /** What is not in the table is not lost: a work that leaves the schedule, and one whose line has left the estimate. */
    public function test_links_to_works_that_are_not_in_the_table_stay(): void
    {
        $lines = array_map(fn (int $number) => $this->work((string) $number, '100', more: ['name' => "İş {$number}"]), range(1, 4));
        // A long schedule has thousands of links: they are not written one by one.
        $written = 0;
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            $written += (int) str_contains($query->sql, 'insert into "schedule_links"');
        });
        $this->load($this->type($this->book(), [2 => self::WEEK, 3 => self::WEEK, 4 => self::WEEK, 5 => [...self::NEXT, 'previous' => '1; 2; 3']]))->assertSessionHas('success');
        $this->assertSame(1, $written);
        [$first, $second, $third, $last] = ScheduleTask::orderBy('id')->get()->all();
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->leave($first);
        $lines[1]->forceFill(['removed_in' => 2])->save();
        $book = $this->book();
        $sheet = $book->getSheetByName('Qrafik');
        // The volume of the work that leaves is free again, so its line is there to be planned anew.
        $this->assertSame([['İş 1', null], ['İş 3', null], ['İş 4', '2']], array_map(fn (int $row) => [$sheet->getCell("E{$row}")->getValue(), $sheet->getCell("M{$row}")->getValue()], [2, 3, 4]));
        $this->load($book)->assertSessionHas('warning');
        $this->load($this->type($book, [4 => ['executor' => 'Briqada 4']]))->assertSessionHas('success');
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $third->id], $last->fresh()->previous->modelKeys());
        // The one that waits for a work must not become its previous one, even if that work is only about to leave: it may stay after all.
        $this->after($first, $third)->assertSessionHasNoErrors();
        $this->assertRefused(['3: Əvvəlki iş (№ 3) 13.03.2027 tarixində bitir. Bu iş ondan sonra başlamalıdır', '3: Əvvəlki işlər dairə təşkil edir: iş özünün bitməsini gözləyir'], $this->load($this->type($this->book(), [3 => ['previous' => 3]])));
        // Nobody in the table answers for a work any more, and nobody has touched its row: it stays as it is.
        $this->project->members()->detach($this->people['foreman']);
        $this->load($book = $this->book())->assertSessionHas('warning');
        $this->assertRefused(['3: Məsul şəxs yazılmayıb'], $this->load($this->type($book, [3 => ['executor' => 'Briqada 3']])));
        $this->assertRefused(['3: Bu əməkdaş layihədə yoxdur: “Kimsə”. Adı siyahıdan seçin'], $this->load($this->type($book, [3 => ['executor' => null, 'person' => 'Kimsə']])));
    }

    /** What the approved reports say goes first: a work that has begun may stay before the one that it was to follow. */
    public function test_a_work_that_has_begun_can_be_changed_whatever_stands_before_it(): void
    {
        [$a, $b] = [$this->work('1', '100', more: ['name' => 'İş 1']), $this->work('2', '100', more: ['name' => 'İş 2'])];
        $this->load($this->type($this->book(), [2 => self::WEEK, 3 => [...self::NEXT, 'previous' => '1']]));
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-03 18:00');
        $this->approve($this->reported([[$b, '40']]))->assertSessionHasNoErrors();
        $this->load($this->type($this->book(), [3 => ['starts_on' => '2027-03-03']]))->assertSessionHas('success', 'Cədvəl yükləndi: 1 dəyişiklik. Yoxlayın və qrafiki təsdiqləyin.');
        $this->assertSame(['İş 1 100 01.03-06.03', 'İş 2 100 03.03-13.03'], $this->works());
        $this->assertSame($a->id, ScheduleTask::orderBy('id')->first()->estimate_line_id);
    }

    public function test_a_table_that_is_not_ours_is_refused(): void
    {
        $this->line('1', '300');
        $file = fn (string $content) => $this->switchTo('manager')->post(route('schedule.load', $this->project->id), ['file' => $this->upload('q.xlsx', $content)]);
        $file('PK not a workbook')->assertSessionHasErrors('file');
        $this->post(route('schedule.load', $this->project->id))->assertSessionHasErrors('file');
        $save = function (Spreadsheet $book): string {
            (new Xlsx($book))->save($path = $this->tempFile());

            return file_get_contents($path);
        };
        $empty = new Spreadsheet;
        $file($save($empty))->assertSessionHasErrors(['file' => '“Qrafik” vərəqi tapılmadı. Bu səhifədən götürdüyünüz cədvəldən istifadə edin.']);
        $empty->getActiveSheet()->setTitle('Qrafik')->setCellValue('A1', 'Kod');
        $file($save($empty))->assertSessionHasErrors(['file' => 'Bu sütunlar tapılmadı: İşin adı, Həcm, Başlama, Bitmə, Məsul şəxs. Cədvəlin başlıqlarını dəyişməyin.']);
        // A table without anything that is not needed: only codes, names, volumes, days and people.
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Qrafik')->fromArray([['İşin adı', 'Kod', 'Həcm', 'Başlama', 'Bitmə', 'Məsul şəxs'], ['Dam', 'B01-001', 300, '01.03.2027', '06.03.2027', 'Foreman'], [null, 'B01-001', null, null, null, null]]);
        $file($save($book))->assertSessionHas('success');
        $this->assertSame(['Dam 300 01.03-06.03'], $this->works());
        // It has nothing hidden in it. It can be corrected like any other, but not over what a colleague has done on the page.
        $book->getActiveSheet()->setCellValue('C2', 200)->setCellValue('E2', '05.03.2027');
        $file($save($book))->assertSessionHas('success');
        $this->assertSame(['Dam 200 01.03-05.03'], $this->works());
        $book->getActiveSheet()->setCellValue('A2', 'Damın yarısı')->setCellValue('C2', 150);
        $file($save($book))->assertSessionHas('success');
        $this->assertSame(['Damın yarısı 150 01.03-05.03'], $this->works());
        $this->change(ScheduleTask::sole(), ['ends_on' => '2027-03-04'])->assertSessionHasNoErrors();
        $file($save($book))->assertSessionHas('warning', 'Cədvəldə yeni heç nə yoxdur. 1'.self::OLDER);
        $book->getActiveSheet()->setCellValue('C2', 140);
        $this->assertRefused(['2: '.self::CHANGED], $file($save($book)));
        // The table of another project.
        $mine = $this->book();
        $this->project = $this->makeProject('Bağça');
        $this->project->members()->attach($this->people['manager']);
        $this->line('1', '300');
        $file($save($this->type($mine, [2 => self::WEEK])))->assertSessionHasErrors(['file' => 'Bu cədvəl başqa layihədən götürülüb. Bu layihənin öz cədvəlini götürün və tarixləri oraya yazın.']);
        $this->assertSame(1, ScheduleTask::count());
    }

    /** One code may stand in two estimates. The rows of the table know which one they are about, and whoever types a code has to say it. */
    public function test_a_code_that_stands_in_two_estimates(): void
    {
        $this->line('1', '300');
        $second = $this->project->estimates()->create(['number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $this->line('1', '50', more: ['estimate_id' => $second->id, 'name' => 'Əlavə dam']);
        $book = $this->type($this->book(), [3 => self::WEEK, 4 => [...self::NEXT, 'code' => 'B01-001', 'title' => 'Hansı?', 'quantity' => 1]]);
        $this->assertRefused(['4: Bu kod bir neçə smetada var. Cədvəldəki hazır sətirlərdən birini köçürün'], $this->load($book));
        $this->load($this->type($book, [4 => array_fill_keys(['code', 'title', 'quantity', 'starts_on', 'ends_on', 'person'], null)]))->assertSessionHas('success');
        $this->assertSame('Əlavə dam', ScheduleTask::sole()->line->name);
    }

    /** Terms belong to the material that is the line itself. An empty box says nothing about how long the delivery takes, a zero does. */
    public function test_the_terms_of_the_material(): void
    {
        $line = $this->line('1', '300');
        $this->load($this->type($this->book(), [2 => self::WEEK]))->assertSessionHas('success');
        $task = ScheduleTask::sole();
        $this->assertNull(ScheduleMaterial::sole()->delivery_days);
        $this->load($this->type($this->book(), [2 => ['delivery_days' => 0, 'approval_days' => 3]]))->assertSessionHas('success');
        $this->assertSame([0, 0, 3], [($row = ScheduleMaterial::sole())->delivery_days, $row->acceptance_days, $row->approval_days]);
        $this->assertSame([0, null, 3, null], array_map(fn (string $column) => ($value = $this->book()->getSheetByName('Qrafik')->getCell("{$column}2")->getValue()) === null ? null : (int) $value, ['N', 'O', 'P', 'Q']));
        // Somebody has said on the page that the work needs no such material. The table does not bring it back, unless it says something about it.
        $this->dropMaterial($task, $row);
        $this->load($this->type($this->book(), [2 => ['executor' => 'Briqada 1']]))->assertSessionHas('success');
        $this->assertSame(0, ScheduleMaterial::count());
        $this->load($this->type($this->book(), [2 => ['delivery_days' => 4]]))->assertSessionHas('success');
        $this->assertSame([$line->id, 4], [ScheduleMaterial::sole()->estimate_line_id, ScheduleMaterial::sole()->delivery_days]);
    }
}
