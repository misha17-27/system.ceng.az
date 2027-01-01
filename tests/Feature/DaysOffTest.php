<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Performer;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Control\Mark;
use App\Support\Control\Score;
use App\Support\Labour\Salary;
use App\Support\Role;
use App\Support\Schedule\Workdays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\PressesButtons;
use Tests\TestCase;

/** Holidays, leave and illness: who writes them down, and what follows from them. It is December 2026: the 14th, the 21st and the 28th are Mondays. */
class DaysOffTest extends TestCase
{
    use BuildsProject, PressesButtons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 08:30');
        $this->buildProject();
    }

    private static function ref(User|Performer|null $whose): string
    {
        return $whose === null ? '' : ($whose instanceof User ? 'u' : 'p').$whose->id;
    }

    /** Presses "Yadda saxla". Without a person it is for the whole company, and a single day has no last one. */
    private function write(string $kind, string $from, string $to = '', User|Performer|null $whose = null, string $name = '', string $who = 'manager', bool $looks = false): TestResponse
    {
        return $this->switchTo($who)->press(route('days-off'), 'Yadda saxla', ['kind' => $kind, 'whose' => self::ref($whose), 'starts_on' => $from, 'ends_on' => $to, 'name' => $name], $looks);
    }

    /** @return list<string> in the order in which they were written */
    private function written(): array
    {
        return DayOff::with(['performer', 'person'])->orderBy('id')->get()->map(fn (DayOff $off) => "{$off->said()}, {$off->period()}")->all();
    }

    /** @return list<string> what the page lists, from top to bottom */
    private function listed(string $who = 'manager', array $page = []): array
    {
        $path = $this->pageOf($this->switchTo($who)->get(route('days-off', $page)));

        return array_map(fn ($row) => trim($path->query('.//strong', $row)->item(0)->textContent).', '.trim($path->query('.//span[@class="hint"]', $row)->item(0)->textContent), iterator_to_array($path->query('//main//div[@class="row"]')));
    }

    /** Whom the page offers. @return list<string> */
    private function offered(string $who): array
    {
        $path = $this->pageOf($this->switchTo($who)->get(route('days-off')));

        return array_map(fn ($option) => trim($option->textContent), iterator_to_array($path->query('//select[@name="whose"]//option')));
    }

    public function test_a_holiday_is_written_for_everybody(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1350', more: ['starts_on' => '2027-03-01']);
        $this->switchTo('manager')->get(route('control'))->assertOk()->assertSee('href="'.route('days-off').'"', false);
        $this->get(route('days-off'))->assertOk()->assertSee('Hələ istirahət günü yoxdur. Bayramları əvvəlcədən yazın.');
        $this->assertStringContainsString('Yazıldı: Bayram: Novruz, 20.03.2027 – 24.03.2027.', $this->said($this->write('holiday', '2027-03-20', '2027-03-24', name: 'Novruz', looks: true)));
        // For one day nobody has to write a last one.
        $this->write('holiday', '2027-03-08')->assertSessionHasNoErrors()->assertRedirect(route('days-off'))->assertSessionHas('success', 'Yazıldı: Bayram, 08.03.2027.');
        $this->assertSame(['Bayram: Novruz, 20.03.2027 – 24.03.2027', 'Bayram, 08.03.2027'], $this->written());
        $this->assertSame(['İstirahət günü yazıldı: Bayram, 08.03.2027', 'İstirahət günü yazıldı: Bayram: Novruz, 20.03.2027 – 24.03.2027'], LogEntry::where('text', 'like', 'İstirahət%')->orderByDesc('id')->pluck('text')->all());
        // Whatever comes next stands first.
        $this->assertSame(['Bayram, 08.03.2027', 'Bayram: Novruz, 20.03.2027 – 24.03.2027'], $this->listed());

        // The month has 27 days on which work is done. On the 21st, a Sunday, nobody works anyway.
        $this->assertSame(22, Salary::of($this->project->id, Carbon::parse('2027-03-01'))[$deal->id]->of);
        $this->travelTo('2027-03-22 08:30');
        $this->switchTo('foreman')->get(route('attendance', $this->project->id))->assertOk()->assertSee('Bayramdır: Novruz. Kim işləyibsə, onu qeyd edin.');
        // The schedule knows nothing of holidays.
        $this->assertTrue(Workdays::isWorkday('2027-03-22'));
    }

    public function test_leave_and_illness_belong_to_one_person(): void
    {
        $samir = $this->deal('Samir', 'month', '1000')->performer;
        $this->deal('Rəşadın dəstəsi', 'day', '30', more: ['performer_kind' => 'crew']);
        $left = $this->deal('Vaqif', 'day', '35', more: ['starts_on' => '2026-10-01'])->performer;
        Deal::where('performer_id', $left->id)->update(['ends_on' => '2026-10-31']);
        // A crew has no leave, and whoever left long ago needs none.
        $offered = $this->offered('manager');
        $this->assertSame('Bütün şirkət', $offered[0]);
        $this->assertContains('Foreman', $offered);
        $this->assertContains('Samir', $offered);
        $this->assertSame([], array_intersect(['Rəşadın dəstəsi', 'Vaqif', 'Customer', 'Admin'], $offered));

        $this->write('leave', '2026-12-28', '2027-01-09', $samir)->assertSessionHasNoErrors()->assertSessionHas('success', 'Yazıldı: Məzuniyyət: Samir, 28.12.2026 – 09.01.2027.');
        $this->write('illness', '2026-12-28', whose: $this->people['foreman'])->assertSessionHasNoErrors();
        $this->assertSame(['Məzuniyyət: Samir, 28.12.2026 – 09.01.2027', 'Xəstəlik: Foreman, 28.12.2026'], $this->written());
        $this->switchTo('foreman')->get(route('attendance', $this->project->id))->assertOk()->assertSee('Məzuniyyət');

        // Whose it is and what it is must agree. What was chosen stays.
        foreach ([['leave', null, 'Kim məzuniyyətdədir? Siyahıdan seçin.'], ['illness', null, 'Kim xəstədir? Siyahıdan seçin.'], ['holiday', $samir, 'Bayram bütün şirkət üçündür.']] as [$kind, $whose, $text]) {
            $page = $this->write($kind, '2027-02-01', '2027-02-03', $whose, 'Qeyd', looks: true);
            $path = $this->pageOf($page->assertSee($text));
            $this->assertSame([$kind, self::ref($whose), '2027-02-01', '2027-02-03', 'Qeyd'], array_map(fn (string $query) => $path->query($query)->item(0)->getAttribute('value'), [
                '//input[@name="kind"][@checked]', $whose ? '//select[@name="whose"]//option[@selected]' : '//select[@name="whose"]//option', '//input[@name="starts_on"]', '//input[@name="ends_on"]', '//input[@name="name"]',
            ]));
        }
        // Whoever is not in the list cannot be written either.
        $crew = Performer::firstWhere('kind', 'crew');
        foreach ([self::ref($crew), self::ref($left), self::ref($this->people['customer']), 'u999999999', 'x1', 'p', '7'] as $whose) {
            $this->switchTo('manager')->from(route('days-off'))->post(route('days-off'), ['kind' => 'leave', 'whose' => $whose, 'starts_on' => '2027-02-01', 'form_key' => $this->key()])->assertSessionHasErrors(['whose' => 'Siyahıdan seçin.']);
        }
        $this->assertSame(2, DayOff::count());
    }

    public function test_days_that_cannot_be_right(): void
    {
        $right = ['kind' => 'holiday', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-02'];
        foreach ([
            ['kind', null, 'Nə olduğunu seçin: bayram, məzuniyyət, yoxsa xəstəlik?'], ['kind', 'party', 'Nə olduğunu seçin: bayram, məzuniyyət, yoxsa xəstəlik?'], ['starts_on', '', 'İlk günü yazın.'], ['starts_on', '0027-01-01', null], ['starts_on', 'sabah', null],
            ['ends_on', '2026-12-31', 'Son gün ilk gündən əvvəl ola bilməz.'], ['ends_on', '2028-01-02', 'Bir dəfəyə ən çox bir il yazmaq olar. Tarixləri yoxlayın.'], ['ends_on', '02.01.2027', null], ['name', str_repeat('a', 151), null],
        ] as [$field, $value, $text]) {
            $answer = $this->switchTo('manager')->from(route('days-off'))->post(route('days-off'), array_filter([...$right, $field => $value, 'form_key' => $this->key()], fn ($typed) => $typed !== null));
            $answer->assertRedirect(route('days-off'))->assertSessionHasErrors($text === null ? [$field] : [$field => $text]);
        }
        $this->assertSame(0, DayOff::count());
        $this->write('holiday', '2027-01-01', '2027-12-31')->assertSessionHasNoErrors();
        $this->assertSame(['Bayram, 01.01.2027 – 31.12.2027'], $this->written());
    }

    public function test_nothing_is_written_twice(): void
    {
        $samir = $this->deal('Samir', 'month', '1000')->performer;
        // The page is slow, and the button is pressed once more.
        $form = ['kind' => 'holiday', 'whose' => '', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-24', 'name' => 'Novruz', 'form_key' => $this->key()];
        foreach ([1, 2] as $press) {
            $this->switchTo('manager')->post(route('days-off'), $form)->assertSessionHasNoErrors()->assertSessionHas('success', 'Yazıldı: Bayram: Novruz, 20.03.2027 – 24.03.2027.');
        }
        // Somebody goes back and writes the next holiday in the same form: that is another one.
        $this->post(route('days-off'), [...$form, 'starts_on' => '2027-03-08', 'ends_on' => '', 'name' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['Bayram: Novruz, 20.03.2027 – 24.03.2027', 'Bayram, 08.03.2027'], $this->written());

        // The director does not know that it has been done.
        foreach ([['2027-03-20', '2027-03-24'], ['2027-03-22', ''], ['2027-03-21', '2027-03-23']] as [$from, $to]) {
            $this->write('holiday', $from, $to, who: 'director')->assertSessionHasErrors(['starts_on' => 'Bu günlər artıq yazılıb: Bayram: Novruz, 20.03.2027 – 24.03.2027.']);
        }
        $this->write('leave', '2027-03-15', '2027-03-19', $samir)->assertSessionHasNoErrors();
        $this->write('leave', '2027-03-16', whose: $samir)->assertSessionHasErrors(['starts_on' => 'Bu günlər artıq yazılıb: Məzuniyyət: Samir, 15.03.2027 – 19.03.2027.']);
        // His leave becomes longer, he falls ill during it, and somebody else has leave as well.
        $this->write('leave', '2027-03-15', '2027-03-26', $samir)->assertSessionHasNoErrors();
        $this->write('illness', '2027-03-16', whose: $samir)->assertSessionHasNoErrors();
        $this->write('leave', '2027-03-16', whose: $this->people['foreman'])->assertSessionHasNoErrors();
        $this->write('holiday', '2027-03-24', '2027-03-25')->assertSessionHasNoErrors();
        $this->assertSame(7, DayOff::count());
    }

    public function test_a_day_is_taken_back(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1350', more: ['starts_on' => '2026-11-01']);
        $this->write('holiday', '2026-11-09', '2026-11-10', name: 'Bayraq günü');
        $this->write('holiday', '2027-01-01', '2027-01-02', name: 'Yeni il');
        // 25 days on which work is done, and two of them are a holiday.
        $this->confirmSalaries('2026-11-01', unmarkedWorked: true);
        $paid = fn () => [Accrual::sole()->only(['amount', 'month_days', 'status'])];
        $this->assertSame([23, '1350.00'], [Accrual::sole()->month_days, Accrual::sole()->amount]);
        $before = $paid();

        $flag = DayOff::firstWhere('name', 'Bayraq günü');
        $page = $this->switchTo('manager')->get(route('days-off'))->assertSee('Təsdiqlənmiş maaşlar dəyişmir.');
        $this->assertSame(['Bayram: Yeni il, 01.01.2027 – 02.01.2027', 'Bayram: Bayraq günü, 09.11.2026 – 10.11.2026'], $this->listed());
        $page->assertSee(route('days-off.drop', $flag->id));
        foreach ([1, 2] as $press) {
            $this->delete(route('days-off.drop', $flag->id))->assertRedirect(route('days-off').'#siyahi')->assertSessionHas('success', 'Silindi.');
        }
        $this->assertSame(['Bayram: Yeni il, 01.01.2027 – 02.01.2027'], $this->listed());
        $this->assertSame(['İstirahət günü silindi: Bayram: Bayraq günü, 09.11.2026 – 10.11.2026'], LogEntry::where('text', 'like', 'İstirahət günü silindi%')->pluck('text')->all());
        // What has been confirmed stays as it was.
        $this->assertSame($before, $paid());
        $this->assertSame($deal->id, Accrual::sole()->deal_id);
    }

    public function test_who_writes_days_off(): void
    {
        $away = $this->person('elvin', [Role::Foreman]);
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach($away->id);
        $samir = $this->deal('Samir', 'month', '1000')->performer;
        $this->write('leave', '2027-02-01', whose: $away, who: 'director')->assertSessionHasNoErrors();
        $this->write('illness', '2027-02-02', whose: $samir, who: 'director')->assertSessionHasNoErrors();
        $this->write('holiday', '2027-03-08', who: 'director')->assertSessionHasNoErrors();
        [$elvins, , $holiday] = DayOff::orderBy('id')->pluck('id')->all();

        foreach (['director' => true, 'manager' => true, 'admin' => false, 'estimator' => false, 'foreman' => false, 'buyer' => false, 'storekeeper' => false, 'finance' => false, 'customer' => false] as $role => $may) {
            $this->switchTo($role);
            $this->assertSame($may ? 200 : 403, $this->get(route('days-off'))->getStatusCode(), $role);
            foreach ([route('control'), route('attendance', $this->project->id)] as $url) {
                $page = $this->get($url);
                $this->assertSame($may, $page->isOk() && str_contains($page->getContent(), 'href="'.route('days-off').'"'), "{$url} for {$role}");
            }
            if (! $may) {
                $this->post(route('days-off'), ['kind' => 'holiday', 'starts_on' => '2027-01-01', 'form_key' => $this->key()])->assertForbidden();
                $this->delete(route('days-off.drop', $holiday))->assertForbidden();
            }
        }
        $this->assertSame(3, DayOff::count());

        // The leave of the staff is the business of those who lead them, and the masters are one list for the whole company.
        $this->assertContains('Elvin', $this->offered('director'));
        $this->assertNotContains('Elvin', $this->offered('manager'));
        $this->assertSame(['Məzuniyyət: Elvin, 01.02.2027', 'Xəstəlik: Samir, 02.02.2027', 'Bayram, 08.03.2027'], $this->listed('director'));
        $this->assertSame(['Xəstəlik: Samir, 02.02.2027', 'Bayram, 08.03.2027'], $this->listed('manager'));
        $this->post(route('days-off'), ['kind' => 'leave', 'whose' => self::ref($away), 'starts_on' => '2027-02-10', 'form_key' => $this->key()])->assertSessionHasErrors(['whose' => 'Siyahıdan seçin.']);
        $this->delete(route('days-off.drop', $elvins))->assertNotFound();
        $this->delete(route('days-off.drop', $holiday))->assertSessionHas('success');
        $this->assertSame(2, DayOff::count());
        // Whoever has left needs no leave.
        $away->forceFill(['is_active' => false])->save();
        $this->assertNotContains('Elvin', $this->offered('director'));
        $this->assertCount(2, $this->listed('director'));
    }

    /** @return list<string> of whom the page says that no report has come */
    private function missing(string $who = 'director'): array
    {
        $path = $this->pageOf($this->switchTo($who)->get(route('control')));

        return array_map(fn ($name) => $name->textContent, iterator_to_array($path->query('//main//section[1]//a[@class="row"]/strong')));
    }

    private function sendReport(string $day, string $sent, string $who = 'foreman'): DailyReport
    {
        $this->travelTo("2026-12-{$sent}");
        $report = $this->report($who, 'B01', ['work_date' => "2026-12-{$day}", 'idle_reason' => 'Yağış yağıb']);
        $this->switchTo($report->user)->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame('sent', $report->fresh()->status);

        return $report;
    }

    /** @return array<string, string> the newest day first: the mark of its report and the reason */
    private function marks(string $today, string $who = 'foreman', string $from = '14', string $to = '31'): array
    {
        $this->travelTo("2026-12-{$today} 10:00");
        $score = Score::of(array_column([$this->people['foreman'], $this->people['elvin']], 'id'), "2026-12-{$from}", "2026-12-{$to}")[$this->people[$who]->id];

        return collect($score->marks)->mapWithKeys(fn (Mark $mark) => [substr($mark->day, 8) => trim(['0', '½', '1'][$mark->halves]." {$mark->why}")])->all();
    }

    /** From Thursday the 17th to Saturday the 19th the foreman has leave, Tuesday the 22nd is a holiday, and on the 24th Elvin is ill. */
    public function test_no_report_is_expected_on_a_day_off(): void
    {
        $this->people['elvin'] = $this->person('elvin', [Role::Foreman]);
        $this->project->members()->attach($this->people['elvin']);
        $this->travelTo('2026-12-14 07:00');
        DB::table('report_duties')->delete();
        Duties::sync();
        $this->write('leave', '2026-12-17', '2026-12-19', $this->people['foreman'])->assertSessionHasNoErrors();
        $this->write('holiday', '2026-12-22', name: 'Bayram günü')->assertSessionHasNoErrors();
        $this->write('illness', '2026-12-24', whose: $this->people['elvin'])->assertSessionHasNoErrors();
        // What masters do has nothing to do with reports.
        $this->write('leave', '2026-12-14', '2026-12-31', $this->deal('Samir', 'month', '1000')->performer)->assertSessionHasNoErrors();

        // On Friday, on Saturday and on Monday only Elvin is asked for the day before.
        foreach (['18' => '17.12.2026', '19' => '18.12.2026', '21' => '19.12.2026'] as $today => $day) {
            $this->travelTo("2026-12-{$today} 09:00");
            $this->assertSame(['Elvin'], $this->missing(), $day);
            $this->get(route('control'))->assertSee("Hesabat verməyənlər, {$day}");
        }
        // On Wednesday the last day on which anybody has worked is Monday.
        $this->travelTo('2026-12-23 09:00');
        $this->assertSame(['Elvin', 'Foreman'], $this->missing());
        $this->get(route('control'))->assertSee('Hesabat verməyənlər, 21.12.2026');
        $this->travelTo('2026-12-25 09:00');
        $this->assertSame(['Foreman'], $this->missing());

        // Before the leave there was a Wednesday: its report may come until Monday is over, when he is back. Of Elvin it was expected on Thursday.
        $this->sendReport('14', '14 18:00');
        $this->sendReport('15', '15 18:00');
        $this->assertSame(['15' => '1', '14' => '1'], $this->marks('19'));
        $this->assertSame(['17' => '0 göndərilməyib', '16' => '0 göndərilməyib', '15' => '0 göndərilməyib', '14' => '0 göndərilməyib'], $this->marks('19', 'elvin'));
        $this->sendReport('16', '21 18:00');
        $this->sendReport('16', '21 18:00', 'elvin');
        // Monday may be reported until Wednesday is over: the day between them is a holiday.
        $this->sendReport('21', '23 23:00');
        $this->sendReport('21', '24 09:00', 'elvin');
        $this->assertSame(['21' => '1', '16' => '1', '15' => '1', '14' => '1'], $this->marks('24'));
        $this->assertSame(['21' => '½ 1 gün gec göndərilib', '19' => '0 göndərilməyib', '18' => '0 göndərilməyib', '17' => '0 göndərilməyib', '16' => '½ 4 gün gec göndərilib'], array_diff_key($this->marks('24', 'elvin'), ['14' => 1, '15' => 1]));
        // Wednesday of Elvin may come until Friday is over: on Thursday he was ill. That of the foreman is missing by then.
        $this->assertSame(['23' => '0 göndərilməyib'], array_diff_key($this->marks('25'), array_flip(['14', '15', '16', '21'])));
        $this->assertArrayNotHasKey('23', $this->marks('25', 'elvin'));
        $this->assertSame(['25' => '0 göndərilməyib', '23' => '0 göndərilməyib'], array_slice($this->marks('29', 'elvin'), 1, 2, true));
    }

    /** Whoever was ill owes nothing about that day, and before a holiday there is more time to write. */
    public function test_nobody_is_told_of_a_report_that_a_day_off_has_taken_away(): void
    {
        DB::table('report_duties')->delete();
        $this->travelTo('2026-12-14 07:00');
        Duties::sync();
        $told = function (string $at): array {
            $this->travelTo("2026-12-{$at}");
            $this->switchTo('foreman')->get(route('home'));

            return Notice::where('type', 'report_due')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
        };
        $owed = fn (string $day, string $until) => ["{$day} üçün gündəlik hesabat yazılmayıb. {$until} sonuna qədər yazsanız, vaxtında sayılacaq."];
        $this->assertSame($owed('14.12.2026', 'Bu gün günün'), $told('15 08:00'));
        // On Monday he was ill, and only now somebody writes it down. Then it was a mistake.
        $this->write('illness', '2026-12-14', whose: $this->people['foreman'])->assertSessionHasNoErrors();
        $this->assertSame(0, Notice::where('type', 'report_due')->count());
        $this->switchTo('manager')->press(route('days-off'), 'Bəli, sil')->assertSessionHasNoErrors();
        $this->assertSame(0, DayOff::count());
        $this->travelTo('2026-12-16 08:00');
        $this->assertSame($owed('15.12.2026', 'Bu gün günün'), $told('16 08:00'));

        $this->assertSame($owed('21.12.2026', 'Bu gün günün'), $told('22 08:00'));
        // It turns out to be a holiday, so there is time until Wednesday is over.
        $this->write('holiday', '2026-12-22', name: 'Bayram günü')->assertSessionHasNoErrors();
        $this->assertSame($owed('21.12.2026', '23.12.2026 tarixinin'), Notice::where('type', 'report_due')->get()->map(fn (Notice $notice) => $notice->data['text'])->all());
        $this->assertSame($owed('21.12.2026', 'Bu gün günün'), $told('23 08:00'));
        // With leave from Thursday on Wednesday may wait until he is back.
        $this->write('leave', '2026-12-24', '2026-12-26', $this->people['foreman'])->assertSessionHasNoErrors();
        $this->assertSame($owed('23.12.2026', '28.12.2026 tarixinin'), $told('24 08:00'));
        $this->assertSame([], $told('25 08:00'));
    }

    /** The period is over, and the last report of it could still come after it, for everybody until another day. */
    public function test_the_last_day_of_a_period_counts_although_somebody_was_on_leave_after_it(): void
    {
        $this->people['elvin'] = $this->person('elvin', [Role::Foreman]);
        $this->project->members()->attach($this->people['elvin']);
        $this->travelTo('2026-12-16 07:00');
        DB::table('report_duties')->delete();
        Duties::sync();
        $this->write('leave', '2026-12-17', '2026-12-23', $this->people['foreman'])->assertSessionHasNoErrors();
        $this->assertSame([[], ['16' => '0 göndərilməyib']], [$this->marks('24', to: '16'), $this->marks('24', 'elvin', to: '16')]);
        $this->assertSame([['16' => '0 göndərilməyib'], ['16' => '0 göndərilməyib']], [$this->marks('25', to: '16'), $this->marks('25', 'elvin', to: '16')]);
    }

    public function test_a_long_list_comes_page_by_page(): void
    {
        $samir = $this->deal('Samir', 'month', '1000')->performer;
        foreach (range(1, 60) as $number) {
            DayOff::create(['kind' => 'illness', 'starts_on' => $day = Carbon::parse('2026-01-01')->addDays($number), 'ends_on' => $day, 'performer_id' => $samir->id, 'user_id' => $this->people['manager']->id]);
        }
        $this->write('holiday', '2027-01-01', '2027-01-02')->assertSessionHasNoErrors();
        [$first, $second] = [$this->listed(), $this->listed(page: ['sehife' => 2])];
        $this->assertSame([51, 'Bayram, 01.01.2027 – 02.01.2027', 'Xəstəlik: Samir, 02.03.2026', 'Xəstəlik: Samir, 12.01.2026'], [count($first), $first[0], $first[1], $first[50]]);
        $this->assertSame([11, 'Bayram, 01.01.2027 – 02.01.2027', 'Xəstəlik: Samir, 11.01.2026', 'Xəstəlik: Samir, 02.01.2026'], [count($second), $second[0], $second[1], $second[10]]);
        DB::enableQueryLog();
        $this->get(route('days-off'))->assertOk();
        $this->assertLessThan(20, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_what_people_type_is_shown_as_text(): void
    {
        $evil = '<script>alert(1)</script>';
        $samir = $this->deal("Samir {$evil}", 'month', '1000')->performer;
        $this->write('leave', '2027-01-11', whose: $samir, name: $evil)->assertSessionHasNoErrors();
        $this->write('holiday', '2027-01-12', name: $evil)->assertSessionHasNoErrors();
        $this->get(route('days-off'))->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        $this->travelTo('2027-01-12 09:00');
        $this->get(route('attendance', $this->project->id))->assertOk()->assertDontSee($evil, false)->assertSee($evil);
    }
}
