<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Attendance;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\Performer;
use App\Models\Project;
use App\Support\Labour\Accruing;
use App\Support\Labour\Attendance as Days;
use App\Support\Labour\Salary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\PressesButtons;
use Tests\TestCase;

/** The pay of a month and of a day: how it is counted, what is written when it is confirmed, and the page on which that is done. */
class SalariesTest extends TestCase
{
    use BuildsProject, PressesButtons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 18:00');
        $this->buildProject();
    }

    private function salary(string $price = '1500', array $more = [], ?Project $project = null): Deal
    {
        return $this->deal('Vaqif', 'month', $price, more: ['starts_on' => '2026-12-01', ...$more], project: $project);
    }

    /** @return array{string, string, int, int, bool} the sum, the days, out of how many, how many nobody has marked, whether it can be confirmed */
    private function pay(Deal $deal, string $month = '2026-12-01'): array
    {
        $row = Salary::of($deal->project_id, Carbon::parse($month))[$deal->id];

        return [(string) $row->amount, (string) $row->days->strippedOfTrailingZeros(), $row->of, count($row->unmarked), $row->isReady];
    }

    private function dayOff(string $kind, string $from, string $to, ?Performer $who = null): void
    {
        DayOff::create(['kind' => $kind, 'starts_on' => $from, 'ends_on' => $to, 'performer_id' => $who?->id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
    }

    private function bridge(): Project
    {
        return tap(Project::firstWhere('name', 'Körpü') ?? $this->makeProject('Körpü'), fn (Project $project) => $project->members()->syncWithoutDetaching([$this->people['foreman']->id, $this->people['manager']->id, $this->people['finance']->id]));
    }

    /** 1 500 for December, 600 of it in advance: 900 are left. In another project nothing has changed. */
    public function test_a_month_is_the_salary_and_the_advance_comes_off_it(): void
    {
        [$deal, $other] = [$this->salary(), $this->deal('Vaqif', 'fixed', '900', project: $this->bridge())];
        $this->accrue($other, who: 'director');
        $this->mark($deal, '2026-12-01', '2026-12-31');
        $this->payPerformer($deal, $this->account(), '600', isConfirmed: true);
        $this->assertSame([['0.00', '600.00', '0.00', '600.00'], ['1500.00', '27', 27, 0, true]], [$this->owed($deal), $this->pay($deal)]);
        // Rauf has not been marked once, and nobody has said that he was there.
        $this->assertSame(['1500.00', '27', 27, 27, true], $this->pay($this->deal('Rauf', 'month', '1500', more: ['starts_on' => '2026-12-01'])));
        $done = $this->confirmSalaries('2026-12-31');
        $this->assertSame([1, ['Rauf: 27 gün qeyd olunmayıb']], [$done->done, $done->left]);
        $this->assertSame([['1500.00', '600.00', '900.00', '0.00'], ['900.00', '0.00', '900.00', '0.00']], [$this->owed($deal), $this->owed($other)]);
        $this->assertSame(['confirmed', '1500.00', '27.0000', 27, '2026-12-01', '2026-12-31', '2026-12-31', '1500.0000', $this->people['manager']->id, $this->people['manager']->id], array_map(fn (mixed $value) => $value instanceof Carbon ? $value->format('Y-m-d') : $value, array_values(Accrual::where('deal_id', $deal->id)->sole()->only(['status', 'amount', 'quantity', 'month_days', 'from_on', 'to_on', 'posted_on', 'price', 'user_id', 'decided_by']))));
        $this->assertSame('Dekabr 2026 üzrə maaşlar təsdiqləndi: Vaqif', LogEntry::latest('id')->value('text'));
    }

    public function test_days_that_are_taken_off(): void
    {
        $deal = $this->salary();
        $this->mark($deal, '2026-12-01', '2026-12-31');
        $this->mark($deal, '2026-12-08', share: '0');
        $this->assertSame(['1444.44', '26', 27, 0, true], $this->pay($deal));
        $this->mark($deal, '2026-12-08', share: '0.5');
        $this->assertSame(['1472.22', '26.5', 27, 0, true], $this->pay($deal));
        // Half of that day he was in a project that pays him by the metre, and nobody has marked him here: the other half is asked about.
        Attendance::where('work_date', '>=', '2026-12-08')->where('work_date', '<', day_after('2026-12-08'))->delete();
        $this->mark($deal->performer, '2026-12-08', share: '0.5', project: $this->bridge());
        $row = Salary::of($this->project->id, Carbon::parse('2026-12-01'))[$deal->id];
        $this->assertSame([['1472.22', '26.5', 27, 1, true], ['2026-12-08'], 'Başqa layihədə'], [$this->pay($deal), $row->unmarked, $row->missed['2026-12-08']->why]);
        Attendance::where('project_id', $this->bridge()->id)->delete();
        // Seven days away: twenty out of twenty-seven.
        $this->mark($deal, '2026-12-08', '2026-12-15', share: '0');
        $this->assertSame(['1111.11', '20', 27, 0, true], $this->pay($deal));
        // Nobody pays more for a Sunday.
        $this->mark($deal, '2026-12-20');
        $this->assertSame(['1111.11', '20', 27, 0, true], $this->pay($deal));
        $missed = Salary::of($this->project->id, Carbon::parse('2026-12-01'))[$deal->id]->missed;
        $this->assertSame([['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-14', '2026-12-15'], ['Gəlməyib']], [array_keys($missed), array_values(array_unique(array_column($missed, 'why')))]);
    }

    public function test_part_of_a_month(): void
    {
        $calendar = $this->deal('Rauf', 'month', '1500', more: ['starts_on' => '2026-12-10', 'month_rule' => 'calendar']);
        $this->assertSame(['1064.52', '22', 31, 0, true], $this->pay($calendar));
        // He leaves on the 12th and comes back on the 16th for another salary.
        $left = $this->salary();
        $this->mark($left, '2026-12-01', '2026-12-12');
        $this->leave($left, '2026-12-12')->assertSessionHasNoErrors();
        $back = $this->salary('1800', ['starts_on' => '2026-12-16']);
        $this->mark($back, '2026-12-16', '2026-12-31');
        $this->assertSame([['611.11', '11', 27, 0, true], ['933.33', '14', 27, 0, true]], [$this->pay($left), $this->pay($back)]);
        $this->assertSame(3, $this->confirmSalaries('2026-12-01')->done);
        $this->assertSame(['1544.44', '0.00', '1544.44', '0.00'], $this->owed($back));
    }

    /** A day without a mark is no absence. The page names such days, and one tick says that they were worked. */
    public function test_days_that_nobody_has_marked(): void
    {
        $this->travelTo('2027-01-31 18:00');
        $deal = $this->salary('1300', ['starts_on' => '2027-01-01']);
        $this->mark($deal, '2027-01-01', '2027-01-31');
        Attendance::whereIn('work_date', array_map(fn (string $day) => Carbon::parse($day), ['2027-01-12', '2027-01-13', '2027-01-20']))->delete();
        $this->assertSame(['1300.00', '26', 26, 3, true], $this->pay($deal, '2027-01-01'));
        $this->assertSame(['2027-01-12', '2027-01-13', '2027-01-20'], Salary::of($this->project->id, Carbon::parse('2027-01-01'))[$deal->id]->unmarked);
        $first = $this->confirmSalaries('2027-01-01');
        $this->assertSame([0, ['Vaqif: 3 gün qeyd olunmayıb'], 0], [$first->done, $first->left, Accrual::count()]);
        $second = $this->confirmSalaries('2027-01-01', unmarkedWorked: true);
        $this->assertSame([1, [], '1300.00'], [$second->done, $second->left, Accrual::sole()->amount]);
    }

    /** Holidays of the company are no working days. Leave and illness are no absence, not even if the foreman has written that morning that he had not come. */
    public function test_holidays_leave_and_illness(): void
    {
        $this->travelTo('2027-03-31 18:00');
        $deal = $this->salary('1350', ['starts_on' => '2027-03-01']);
        $this->dayOff('holiday', '2027-03-08', '2027-03-08');
        $this->dayOff('holiday', '2027-03-20', '2027-03-20');
        $this->dayOff('holiday', '2027-03-22', '2027-03-24');
        $this->mark($deal, '2027-03-01', '2027-03-31');
        $this->assertSame(['1350.00', '22', 22, 0, true], $this->pay($deal, '2027-03-01'));
        $this->mark($deal, '2027-03-02', share: '0');
        $this->assertSame(['1288.64', '21', 22, 0, true], $this->pay($deal, '2027-03-01'));
        Attendance::where('work_date', '<', day_after('2027-03-06'))->delete();
        $this->dayOff('leave', '2027-03-01', '2027-03-06', $deal->performer);
        $this->assertSame(['1350.00', '22', 22, 0, true], $this->pay($deal, '2027-03-01'));
        // The leave of somebody else is his.
        $this->dayOff('illness', '2027-03-09', '2027-03-13', $this->performer('Rauf'));
        $this->mark($deal, '2027-03-09', share: '0');
        $this->assertSame(['1288.64', '21', 22, 0, true], $this->pay($deal, '2027-03-01'));
        foreach (['0', '0.5', '1'] as $share) {
            $this->mark($deal, '2027-03-02', share: $share);
            $this->assertSame(['1288.64', '21', 22, 0, true], $this->pay($deal, '2027-03-01'), $share);
        }
        // The leave of somebody of the staff closes the place for nobody.
        DayOff::create(['kind' => 'leave', 'starts_on' => '2027-03-15', 'ends_on' => '2027-03-19', 'person_id' => $this->people['foreman']->id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->assertSame(['1288.64', '21', 22, 0, true], $this->pay($deal, '2027-03-01'));
        // A month in which nobody works at all is paid like any other.
        $this->dayOff('holiday', '2027-03-01', '2027-03-31');
        $this->assertSame(['1350.00', '0', 0, 0, true], $this->pay($deal, '2027-03-01'));
    }

    /** 1 350 in two projects, fifteen days here and twelve there: 750 and 600. No day is paid twice. */
    public function test_two_salaries_of_one_man(): void
    {
        $bridge = $this->bridge();
        [$here, $there] = [$this->salary('1350'), $this->salary('1350', project: $bridge)];
        // Until somebody has marked them the days count nowhere, and no tick helps.
        $this->assertSame([['0.00', '0', 27, 27, true], ['0.00', '0', 27, 27, true]], [$this->pay($here), $this->pay($there)]);
        $done = $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame([0, 1], [$done->done, count($done->left)]);
        $this->assertSame('Vaqif: başqa layihədə də maaşı var. Bu günlərdə harada işlədiyini qeyd edin: 1 – 31 dekabr', $done->left[0]);
        $this->mark($here, '2026-12-01', '2026-12-17');
        $this->mark($there, '2026-12-18', '2026-12-31');
        $this->assertSame([['750.00', '15', 27, 0, true], ['600.00', '12', 27, 0, true]], [$this->pay($here), $this->pay($there)]);
        $this->assertSame([1, 1], [$this->confirmSalaries('2026-12-01')->done, $this->confirmSalaries('2026-12-01', project: $bridge)->done]);
        $this->assertSame([['750.00', '0.00', '750.00', '0.00'], ['600.00', '0.00', '600.00', '0.00']], [$this->owed($here), $this->owed($there)]);
        // A leave is paid by one of them, by the terms that were written first.
        $this->travelTo('2027-01-31 18:00');
        $this->mark($here, '2027-01-07', '2027-01-31');
        $this->dayOff('leave', '2027-01-01', '2027-01-06', $here->performer);
        $this->assertSame([['1350.00', '26'], ['0.00', '0']], [array_slice($this->pay($here, '2027-01-01'), 0, 2), array_slice($this->pay($there, '2027-01-01'), 0, 2)]);
    }

    /** In another project he is paid by the day, and that is no second salary: a day that nobody has marked counts here like that of anybody else. */
    public function test_a_day_wage_in_another_project(): void
    {
        $deal = $this->salary();
        $wage = $this->deal('Vaqif', 'day', '35', more: ['starts_on' => '2026-12-01'], project: $this->bridge());
        $this->mark($wage, '2026-12-08');
        $this->assertSame([['1444.44', '26', 27, 26, true], false], [$this->pay($deal), Salary::of($this->project->id, Carbon::parse('2026-12-01'))[$deal->id]->elsewhere]);
        $this->assertSame(1, $this->confirmSalaries('2026-12-01', unmarkedWorked: true)->done);
    }

    /** He works by the metre all the time, and from the 7th to the 12th by the day as well. Only these days are for a day wage, and nobody waits for the others. */
    public function test_days_of_other_terms(): void
    {
        $this->deal('Elşən', 'fixed', '900', more: ['starts_on' => '2026-12-01']);
        $wage = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-07', 'ends_on' => '2026-12-12']);
        $this->mark($wage, '2026-12-01', '2026-12-19');
        $rows = Salary::of($this->project->id, Carbon::parse('2026-12-01'));
        $this->assertSame([[$wage->id], '210.00'], [array_keys($rows), (string) $rows[$wage->id]->amount]);
        $isPart = fn () => $this->wages()->of($this->project->id)->isPart;
        $this->assertTrue($isPart());
        $this->confirmSalaries('2026-12-01');
        $this->travelTo('2027-01-01 08:00');
        $this->assertSame([false, 11], [$isPart(), Attendance::whereNull('accrual_id')->count()]);
    }

    /** By the calendar nobody looks at the marks, so a second salary needs a tick of its own. */
    public function test_a_second_salary_by_the_calendar_is_ticked_apart(): void
    {
        $this->salary('1350', project: $this->bridge());
        $deal = $this->salary('1500', ['month_rule' => 'calendar']);
        $first = $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame([0, ['Vaqif: başqa layihədə də maaşı var. Onun sətrini ayrıca işarələyin']], [$first->done, $first->left]);
        $this->assertSame([1, '1500.00'], [$this->confirmSalaries('2026-12-01', ticked: [$deal->id])->done, Accrual::sole()->amount]);
    }

    public function test_wages_by_the_day(): void
    {
        $deal = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-01', '2026-12-11');
        $this->mark($deal, '2026-12-12', share: '0.5');
        $this->assertSame(['367.50', '10.5'], array_slice($this->pay($deal), 0, 2));
        // Eight days at 30, then four and a half at 35.
        $other = $this->deal('Tural', 'day', '30', more: ['starts_on' => '2026-12-01']);
        $this->price($other, '35', '2026-12-10')->assertSessionHasNoErrors();
        $this->mark($other, '2026-12-01', '2026-12-09');
        $this->mark($other, '2026-12-10', '2026-12-14');
        $this->mark($other, '2026-12-15', share: '0.5');
        $this->assertSame(['397.50', '12.5'], array_slice($this->pay($other), 0, 2));
        // Of a crew every person counts.
        $crew = $this->deal('Rəşadın dəstəsi', 'day', '30', more: ['performer_kind' => 'crew', 'starts_on' => '2026-12-01']);
        foreach (['2026-12-01' => 6, '2026-12-02' => 4, '2026-12-03' => 5] as $day => $people) {
            $this->mark($crew, $day, people: $people);
        }
        $this->assertSame(['450.00', '15'], array_slice($this->pay($crew), 0, 2));
        $this->assertSame(3, $this->confirmSalaries('2026-12-01')->done);
        $this->assertSame([['367.50', 1], ['397.50', 1], ['450.00', 1]], array_map(fn (Deal $deal) => [Accrual::where('deal_id', $deal->id)->sole()->amount, Attendance::where('performer_id', $deal->performer_id)->distinct()->count('accrual_id')], [$deal, $other, $crew]));
        // Only a salary is confirmed for the month as a whole: whoever is paid by the day may come again tomorrow.
        $this->assertNull(Salary::of($this->project->id, Carbon::parse('2026-12-01'))[$deal->id]->accrual);
        // What had two prices has none of its own.
        $this->assertSame(['35.0000', null, '30.0000'], Accrual::orderBy('deal_id')->pluck('price')->all());
    }

    /** Whoever is paid by the day may be paid every week. A day is paid once, and it is free again when its pay is cancelled. */
    public function test_a_week_at_a_time(): void
    {
        $this->travelTo('2026-12-12 18:00');
        $deal = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-01', '2026-12-05');
        $this->assertSame([1, 0], [$this->confirmSalaries('2026-12-01')->done, $this->confirmSalaries('2026-12-01')->done]);
        $this->mark($deal, '2026-12-07', '2026-12-12');
        $this->assertSame(['210.00', '6'], array_slice($this->pay($deal), 0, 2));
        $this->assertSame(1, $this->confirmSalaries('2026-12-01')->done);
        [$first, $second] = Accrual::with('project')->orderBy('id')->get();
        $this->assertSame([['175.00', '01.12', '05.12'], ['210.00', '07.12', '12.12']], array_map(fn (Accrual $accrual) => [$accrual->amount, $accrual->from_on->format('d.m'), $accrual->to_on->format('d.m')], [$first, $second]));
        app(Accruing::class)->cancel($first, $this->people['manager'], 'Bir gün artıqdır');
        $this->assertSame([['175.00', '5'], 5], [array_slice($this->pay($deal), 0, 2), Attendance::whereNull('accrual_id')->count()]);
        $this->mark($deal, '2026-12-05', share: '0');
        $this->assertSame([1, ['350.00', '0.00', '350.00', '0.00']], [$this->confirmSalaries('2026-12-01')->done, $this->owed($deal)]);
        // As long as the month goes on nobody waits for his days, but whoever has left waits for them.
        $isPart = fn () => $this->wages()->of($this->project->id)->isPart;
        $gone = $this->deal('Tural', 'day', '30', more: ['starts_on' => '2026-12-01']);
        $this->mark($gone, '2026-12-10', '2026-12-12');
        $this->leave($gone, '2026-12-12')->assertSessionHasNoErrors();
        $this->assertFalse($isPart());
        $this->travelTo('2026-12-13 08:00');
        $this->assertTrue($isPart());
        $this->assertSame([1, false], [$this->confirmSalaries('2026-12-01')->done, $isPart()]);
        // The month is over, and the day on which Elşən was not there waits for no pay.
        $this->travelTo('2027-01-01 08:00');
        $this->assertSame([false, 1], [$isPart(), Attendance::whereNull('accrual_id')->count()]);
    }

    /** Somebody has marked days that have not come yet, or the clock of the computer was wrong. They are paid when they are over. */
    public function test_a_day_ahead_is_not_paid(): void
    {
        $deal = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-28', '2026-12-31');
        $this->travelTo('2026-12-29 18:00');
        $this->assertSame(['70.00', '2'], array_slice($this->pay($deal), 0, 2));
        $this->confirmSalaries('2026-12-01');
        $this->assertSame([['70.00'], 2], [Accrual::pluck('amount')->all(), Attendance::whereNull('accrual_id')->count()]);
        $this->travelTo('2026-12-31 18:00');
        $this->assertSame(['70.00', '2'], array_slice($this->pay($deal), 0, 2));
    }

    public function test_when_a_salary_can_be_confirmed(): void
    {
        $this->travelTo('2026-12-30 18:00');
        $deal = $this->salary();
        $this->mark($deal, '2026-12-01', '2026-12-30');
        // The month is not over.
        $this->assertSame([false, 0, []], [$this->pay($deal)[4], ...array_values((array) $this->confirmSalaries('2026-12-01'))]);
        // And of a day that has not come nobody expects a mark.
        $this->assertSame(0, $this->pay($deal)[3]);
        $this->assertFalse($this->wages()->of($this->project->id)->isPart);
        $this->travelTo('2026-12-31 18:00');
        $this->mark($deal, '2026-12-31');
        $this->assertTrue($this->pay($deal)[4]);
        $this->travelTo('2027-01-01 08:00');
        // A month that is over and not confirmed is missing in the cost.
        $this->assertTrue($this->wages()->of($this->project->id)->isPart);
        $this->assertSame(1, $this->confirmSalaries('2026-12-01')->done);
        $this->assertFalse($this->wages()->of($this->project->id)->isPart);
        // Pressed twice it is confirmed once.
        $this->assertSame([0, [], 1], [...array_values((array) $this->confirmSalaries('2026-12-01')), Accrual::count()]);
        $this->assertSame([Accrual::sole()->id, false], [Salary::of($this->project->id, Carbon::parse('2026-12-01'))[$deal->id]->accrual, $this->pay($deal)[4]]);
        // Cancelled it can be confirmed again.
        app(Accruing::class)->cancel(Accrual::sole(), $this->people['director'], 'Səhv');
        $this->assertSame([1, 2, 1], [$this->confirmSalaries('2026-12-01')->done, Accrual::count(), Accrual::live()->count()]);
        // Whoever has left does not wait for the end of the month.
        $this->travelTo('2027-01-09 18:00');
        $this->leave($deal, '2027-01-09')->assertSessionHasNoErrors();
        $this->assertSame([true, false], [$this->pay($deal, '2027-01-01')[4], $this->wages()->of($this->project->id)->isPart]);
        $this->travelTo('2027-01-10 08:00');
        $this->assertTrue($this->wages()->of($this->project->id)->isPart);
    }

    /** Without a price there is no sum, and the others do not wait for him. */
    public function test_a_salary_without_a_price(): void
    {
        $this->mark($this->salary(), '2026-12-01', '2026-12-31');
        $silent = $this->deal('Rauf', 'month', more: ['starts_on' => '2026-12-01'], who: 'manager');
        $this->mark($silent, '2026-12-01', '2026-12-31');
        $this->assertSame([null, false], [Salary::of($this->project->id, Carbon::parse('2026-12-01'))[$silent->id]->amount, $this->pay($silent)[4]]);
        $done = $this->confirmSalaries('2026-12-01');
        $this->assertSame([1, ['Rauf: qiymət yazılmayıb']], [$done->done, $done->left]);
        // Zero is a price.
        $this->price($silent, '0', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame([1, '0.00'], [$this->confirmSalaries('2026-12-01')->done, Accrual::where('deal_id', $silent->id)->sole()->amount]);
    }

    /** Whoever confirms has seen these very sums and days. */
    public function test_a_list_that_has_changed_since(): void
    {
        $deal = $this->salary();
        $this->mark($deal, '2026-12-01', '2026-12-31');
        $seen = Salary::version(Salary::of($this->project->id, Carbon::parse('2026-12-01')));
        $this->mark($deal, '2026-12-08', share: '0');
        $this->switchTo('manager');
        $press = fn (string $version) => app(Salary::class)->confirm($this->project, $this->people['manager'], Carbon::parse('2026-12-01'), [], false, $version);
        $this->assertRefused('project', 'Siz baxarkən qeydlər və ya qiymətlər dəyişib. Aşağıda indiki siyahıdır: yoxlayın və yenidən təsdiqləyin.', fn () => $press($seen));
        $this->assertSame(0, Accrual::count());
        $this->closeProject();
        $this->assertRefused('project', Project::CLOSED, fn () => $this->confirmSalaries('2026-12-01'));
    }

    /** The project was closed before his first day: he is in no list, and nothing waits for him. */
    public function test_terms_that_never_began(): void
    {
        $this->travelTo('2026-12-25 10:00');
        $this->salary(more: ['starts_on' => '2026-12-28']);
        $this->deal('Rauf', 'month', '1500', more: ['starts_on' => '2026-12-28', 'month_rule' => 'calendar']);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->travelTo('2027-02-01 08:00');
        $this->assertSame([[], [], false], [Salary::of($this->project->id, Carbon::parse('2026-12-01')), Salary::of($this->project->id, Carbon::parse('2027-01-01')), $this->wages()->of($this->project->id)->isPart]);
    }

    /** The list of a month does not ask the database once for every man. */
    public function test_a_long_list_asks_the_database_a_few_times(): void
    {
        $count = function (callable $work): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $work();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 12) as $at) {
            $deal = $this->deal("Usta {$at}", $at % 2 ? 'month' : 'day', '100', more: ['starts_on' => '2026-12-01']);
            $this->mark($deal, '2026-12-01', '2026-12-31');
        }
        $this->assertLessThan(10, $count(fn () => Salary::of($this->project->id, Carbon::parse('2026-12-01'))));
        $rows = Salary::version(Salary::of($this->project->id, Carbon::parse('2026-12-01')));
        $this->switchTo('manager');
        // The reminders about the masters are counted again with it.
        $this->assertLessThan(26, $count(fn () => app(Salary::class)->confirm($this->project, $this->people['manager'], Carbon::parse('2026-12-01'), [], false, $rows)));
        $this->assertSame([12, 0], [Accrual::count(), Attendance::whereNull('accrual_id')->whereIn('performer_id', Deal::where('kind', 'day')->select('performer_id'))->count()]);
    }

    private function url(?string $month = '2026-12', ?Project $project = null): string
    {
        return route('salaries', [$project->id ?? $this->project->id, ...$month === null ? [] : ['ay' => $month]]);
    }

    /** "Hamısını təsdiqlə", pressed by the manager, and the page that comes up afterwards. @param array<string, mixed> $ticks */
    private function confirm(?string $month = '2026-12', array $ticks = [], string $who = 'manager', ?Project $project = null): string
    {
        return $this->said($this->switchTo($who)->press($this->url($month, $project), 'Hamısını təsdiqlə', $ticks, looks: true));
    }

    /** @return array<string, list<string>> by name what stands in the cells beside it: the days, then the price and the sum for whoever sees them, and how it stands. A second row of the same person has a number */
    private function listed(string $who = 'director', ?string $month = '2026-12', ?Project $project = null): array
    {
        $path = $this->pageOf($this->switchTo($who)->get($this->url($month, $project)));
        $rows = [];
        foreach ($path->query('//main//table/tbody/tr') as $row) {
            $cells = array_map(fn ($cell) => trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $cell->textContent)), iterator_to_array($path->query('./td[not(contains(@class, "what"))]', $row)));
            $name = trim($path->query('.//strong', $row)->item(0)->textContent);
            $rows[isset($rows[$name]) ? "{$name} 2" : $name] = $cells;
        }

        return $rows;
    }

    /** What stands under a name, line by line. @return list<string> */
    private function about(TestResponse $page, string $name): array
    {
        $path = $this->pageOf($page);

        return array_map(fn ($line) => trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $line->textContent)), iterator_to_array($path->query("//main//table/tbody/tr[.//strong[normalize-space(.)=\"{$name}\"]]/td[contains(@class, \"what\")]//*[@class=\"hint\"]")));
    }

    public function test_a_month_is_confirmed_by_one_button(): void
    {
        $deal = $this->salary();
        $this->mark($deal, '2026-12-01', '2026-12-31');
        $this->payPerformer($deal, $this->account(), '600', isConfirmed: true);
        $this->switchTo('director')->get($this->url())->assertOk()->assertSee('Dekabr 2026')->assertSee('27 iş günü')->assertSee('Günləri və məbləğləri yoxlayın');
        $this->assertSame(['Vaqif' => ['27 / 27', '1 500,00', '1 500,00', 'Təsdiq gözləyir']], $this->listed());
        // The manager does not see the sums, and confirms the days.
        $this->assertSame(['Vaqif' => ['27 / 27', 'Təsdiq gözləyir']], $this->listed('manager'));
        $page = $this->confirm();
        $this->assertStringContainsString('Dekabr 2026 üzrə 1 hesablama təsdiqləndi.', $page);
        $this->assertStringContainsString('Bu ay üçün hamı təsdiqlənib.', $page);
        $this->assertStringNotContainsString('500', $page);
        $this->assertSame(['1500.00', '600.00', '900.00', '0.00'], $this->owed($deal));
        $this->assertSame([['Vaqif' => ['27 / 27', 'Təsdiqlənib']], ['Vaqif' => ['27 / 27', '1 500,00', '1 500,00', 'Təsdiqlənib']]], [$this->listed('manager'), $this->listed()]);
        $this->get($this->url())->assertDontSee('Hamısını təsdiqlə');
    }

    public function test_what_was_taken_off_is_named(): void
    {
        $deal = $this->salary();
        $this->mark($deal, '2026-12-01', '2026-12-31');
        $this->mark($deal, '2026-12-08', share: '0');
        $this->assertSame(['Vaqif' => ['26 / 27', '1 500,00', '1 444,44', 'Təsdiq gözləyir']], $this->listed());
        $this->assertSame(['Aylıq maaş, iş günləri üzrə', 'Gəlməyib: 8 dekabr'], $this->about($this->get($this->url()), 'Vaqif'));
        $this->mark($deal, '2026-12-08', share: '0.5');
        $this->mark($deal, '2026-12-09', share: '0');
        $this->mark($deal, '2026-12-10', share: '0');
        $this->assertSame('24,5 / 27', $this->listed()['Vaqif'][0]);
        $this->assertSame(['Aylıq maaş, iş günləri üzrə', 'Gəlməyib: 9, 10 dekabr', 'Yarım gün: 8 dekabr'], $this->about($this->get($this->url()), 'Vaqif'));

        // He leaves on the 12th and comes back on the 16th for another salary, and somebody else is paid by the calendar.
        $this->mark($deal, '2026-12-08', '2026-12-10');
        $this->leave($deal, '2026-12-12')->assertSessionHasErrors();
        Attendance::where('work_date', '>=', '2026-12-13')->delete();
        $this->leave($deal, '2026-12-12')->assertSessionHasNoErrors();
        $this->mark($back = $this->salary('1800', ['starts_on' => '2026-12-16']), '2026-12-16', '2026-12-31');
        $this->deal('Rauf', 'month', '1500', more: ['starts_on' => '2026-12-10', 'month_rule' => 'calendar']);
        $this->assertSame(['Rauf' => ['22 / 31', '1 500,00', '1 064,52', 'Təsdiq gözləyir'], 'Vaqif' => ['11 / 27', '1 500,00', '611,11', 'Təsdiq gözləyir'], 'Vaqif 2' => ['14 / 27', '1 800,00', '933,33', 'Təsdiq gözləyir']], $this->listed());
        $this->assertSame(['Aylıq maaş, təqvim üzrə', '10.12.2026 – 31.12.2026'], $this->about($page = $this->get($this->url()), 'Rauf'));
        $this->assertSame(['01.12.2026 – 12.12.2026', '16.12.2026 – 31.12.2026'], array_values(array_filter($this->about($page, 'Vaqif'), fn (string $line) => str_contains($line, '–'))));
        $this->assertStringContainsString('3 hesablama təsdiqləndi', $this->confirm());
        $this->assertSame(['1544.44', '0.00', '1544.44', '0.00'], $this->owed($back));
    }

    /** @return array<string, string> the names by what the link of a day says; the links have been opened */
    private function unmarked(string $month, string $who = 'manager'): array
    {
        $path = $this->pageOf($this->switchTo($who)->get($this->url($month)));
        $days = [];
        foreach ($path->query('//*[@id="qeydsiz"]//a[@class="row"]') as $link) {
            $day = $path->query('./strong', $link)->item(0)->textContent;
            $days[$day] = trim($path->query('./span', $link)->item(0)->textContent);
            $this->get($link->getAttribute('href'))->assertOk()->assertSee($day);
        }

        return $days;
    }

    public function test_days_that_nobody_has_marked_are_named_with_links(): void
    {
        $this->travelTo('2027-01-31 18:00');
        $deal = $this->salary('1300', ['starts_on' => '2027-01-01']);
        $other = $this->deal('Rauf', 'month', '1000', more: ['starts_on' => '2027-01-01']);
        $this->mark($deal, '2027-01-01', '2027-01-31');
        $this->mark($other, '2027-01-01', '2027-01-31');
        foreach (['2027-01-12' => [$deal], '2027-01-13' => [$deal], '2027-01-20' => [$deal, $other]] as $day => $deals) {
            Attendance::whereIn('performer_id', array_column($deals, 'performer_id'))->where('work_date', '>=', $day)->where('work_date', '<', day_after($day))->delete();
        }
        $this->assertSame(['12.01.2027, çərşənbə axşamı' => 'Vaqif', '13.01.2027, çərşənbə' => 'Vaqif', '20.01.2027, çərşənbə' => 'Rauf, Vaqif'], $this->unmarked('2027-01'));
        $this->assertSame(['Aylıq maaş, iş günləri üzrə', 'Qeyd olunmayıb: 12, 13, 20 yanvar'], $this->about($this->get($this->url('2027-01')), 'Vaqif'));
        $this->assertSame(['26 / 26', '1 300,00', '1 300,00', 'Qeyd olunmayan gün var'], $this->listed(month: '2027-01')['Vaqif']);

        // Without the tick both of them wait, and the page says why.
        $page = $this->confirm('2027-01');
        $this->assertStringContainsString('Təsdiqlənmədi: Vaqif: 3 gün qeyd olunmayıb; Rauf: 1 gün qeyd olunmayıb.', $page);
        $this->assertStringNotContainsString('hesablama təsdiqləndi', $page);
        $this->assertSame(0, Accrual::count());
        // One day turns out to be an absence, and of the others the manager says that they were worked.
        $this->mark($other, '2027-01-20', share: '0');
        $this->assertStringContainsString('Yanvar 2027 üzrə 2 hesablama təsdiqləndi.', $this->confirm('2027-01', ['unmarked' => true]));
        $this->assertSame(['1300.00', '961.54'], Accrual::orderBy('deal_id')->pluck('amount')->all());
        $this->assertSame([], $this->unmarked('2027-01'));
        // Whoever looks later sees what was decided about them.
        $this->assertSame('Qeyd olunmayıb, işlənmiş sayılıb: 12, 13, 20 yanvar', $this->about($this->get($this->url('2027-01')), 'Vaqif')[1]);
        $this->assertSame('Yanvar 2027 üzrə maaşlar təsdiqləndi: Vaqif; Rauf. Qeyd olunmayan günlər işlənmiş sayılıb: Vaqif, 3 gün', LogEntry::latest('id')->value('text'));
    }

    public function test_the_last_month_that_is_over_opens_first(): void
    {
        $opened = function (string $who = 'manager'): string {
            $path = $this->pageOf($this->switchTo($who)->get($this->url(null)));

            return $path->query('//main//h1/following-sibling::p/strong')->item(0)->textContent;
        };
        $deal = $this->salary(more: ['starts_on' => '2026-10-01']);
        $this->mark($deal, '2026-10-01', '2026-12-31');
        // On its last day December may be confirmed, and the months before it are not forgotten.
        $this->assertSame('Dekabr 2026', $opened());
        $page = $this->get($this->url(null))->assertSee('Təsdiqlənməyib:');
        foreach (['2026-10' => 'Oktyabr 2026', '2026-11' => 'Noyabr 2026'] as $month => $name) {
            $page->assertSee('<a href="'.e($this->url($month)).'">'.$name.'</a>', false);
        }
        $this->confirm(null);
        $this->assertSame([['2026-11-01', '2026-10-01'], 'Noyabr 2026'], [Salary::open($this->project->id), $opened()]);
        $this->confirm(null);
        $this->confirm(null);
        $this->assertSame([[], 3], [Salary::open($this->project->id), Accrual::where('amount', '1500.00')->count()]);
        // Nothing is left, so it is the month that is going on.
        $this->travelTo('2027-01-15 10:00');
        $this->mark($deal, '2027-01-01', '2027-01-14');
        $this->assertSame('Yanvar 2027', $opened());
        $this->get($this->url(null))->assertSee('Yanvar 2027 hələ bitməyib: aylıq maaşlar 31.01.2027 tarixindən təsdiqlənir.')->assertDontSee('Hamısını təsdiqlə')->assertDontSee('Təsdiqlənməyib:');
        $this->assertSame(['Vaqif' => ['26 / 26', '1 500,00', '1 500,00 qalan günlər işlənsə', '31.01.2027 tarixindən təsdiqlənir']], $this->listed(month: null));
        $this->travelTo('2027-02-03 10:00');
        $this->assertSame([['2027-01-01'], 'Yanvar 2027'], [Salary::open($this->project->id), $opened()]);

        // Any month since the first terms can be looked at.
        $path = $this->pageOf($this->get($this->url(null)));
        $this->assertSame(['2027-02', '2027-01', '2026-12', '2026-11', '2026-10'], array_map(fn ($option) => $option->getAttribute('value'), iterator_to_array($path->query('//select[@name="ay"]/option'))));
        $this->press($this->url(null), 'Göstər', ['ay' => '2026-11'])->assertOk()->assertSee('Noyabr 2026')->assertSee('Bu ay üçün hamı təsdiqlənib.');
        // What is no month, or none that has come, opens the same page as nothing.
        foreach (['2027-13', '2027-03', '0026-12', 'dekabr', '2027-01-01'] as $wrong) {
            $this->assertStringContainsString('Yanvar 2027', $this->said($this->get($this->url($wrong))->assertOk()), $wrong);
            $this->post($this->url($wrong), ['version' => 'x'])->assertNotFound();
        }
        $this->get(route('salaries', $this->project->id).'?ay[]=2026-12')->assertBadRequest();
    }

    /** Whoever left in the middle of a month is ready at once, and days at a day wage wait as soon as their month is over. */
    public function test_months_that_wait(): void
    {
        $this->travelTo('2027-01-15 10:00');
        $deal = $this->salary(more: ['starts_on' => '2026-12-01']);
        $wage = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-11-20']);
        $this->mark($wage, '2026-11-20', '2026-11-21');
        $this->mark($wage, '2027-01-11', '2027-01-12');
        $this->assertSame(['2026-12-01', '2026-11-01'], Salary::open($this->project->id));
        $this->leave($deal, '2027-01-14')->assertSessionHasNoErrors();
        $this->assertSame(['2027-01-01', '2026-12-01', '2026-11-01'], Salary::open($this->project->id));
        $this->confirmSalaries('2026-11-01');
        $this->confirmSalaries('2027-01-01', unmarkedWorked: true);
        $this->assertSame(['2026-12-01'], Salary::open($this->project->id));
        // Another project has its own.
        $this->assertSame([], Salary::open($this->bridge()->id));
    }

    /** After some years a project has tens of thousands of marks. Those that nobody has paid are looked for person by person: for each of them the days of everybody would take half a minute. */
    public function test_open_days_are_looked_for_by_the_person(): void
    {
        $this->mark($this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-11-01']), '2026-11-02', '2026-11-05');
        DB::enableQueryLog();
        $this->assertSame(['2026-11-01'], Salary::open($this->project->id));
        $asked = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], '"attendances"'));
        $this->assertCount(1, $asked);
        foreach (DB::getDriverName() === 'sqlite' ? $asked : [] as $query) {
            $plan = implode('; ', array_column(DB::select("explain query plan {$query['query']}", $query['bindings']), 'detail'));
            $this->assertMatchesRegularExpression('/SEARCH attendances [^;]*performer_id=\?/', $plan);
        }
    }

    public function test_wages_by_the_day_on_the_page(): void
    {
        $this->travelTo('2026-12-12 18:00');
        $deal = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-01', '2026-12-11');
        $this->mark($deal, '2026-12-12', share: '0.5');
        $crew = $this->deal('Rəşadın dəstəsi', 'day', '30', more: ['performer_kind' => 'crew', 'starts_on' => '2026-12-01']);
        foreach (['2026-12-01' => 6, '2026-12-02' => 4, '2026-12-03' => 5] as $day => $people) {
            $this->mark($crew, $day, people: $people);
        }
        $this->salary();
        $silent = $this->deal('Tural', 'day', '30', more: ['starts_on' => '2026-12-01']);
        $this->assertSame([
            'Elşən' => ['10,5', '35,00', '367,50', 'Təsdiq gözləyir'], 'Rəşadın dəstəsi' => ['3 gün cəmi 15 nəfər', '30,00 1 nəfər üçün', '450,00', 'Təsdiq gözləyir'],
            'Tural' => ['0', '', '', 'Bu ay günü yoxdur'], 'Vaqif' => ['27 / 27', '1 500,00', '1 500,00 qalan günlər işlənsə', '31.12.2026 tarixindən təsdiqlənir'],
        ], $this->listed());
        $this->assertStringContainsString('Dekabr 2026 hələ bitməyib: aylıq maaşlar 31.12.2026 tarixindən təsdiqlənir. “Təsdiq gözləyir” yazılanları indi təsdiqləmək olar.', $this->said($this->get($this->url())));
        $this->assertStringContainsString('Dekabr 2026 üzrə 2 hesablama təsdiqləndi.', $this->confirm());

        // Next week he comes again, and what has been confirmed stands beside the new days.
        $this->travelTo('2026-12-19 18:00');
        $this->mark($deal, '2026-12-14', '2026-12-19');
        $this->mark($silent, '2026-12-19');
        $this->assertSame([['6', '35,00', '210,00', 'Təsdiq gözləyir'], ['3 gün cəmi 15 nəfər', '30,00 1 nəfər üçün', '450,00', 'Təsdiqlənib']], array_values(array_intersect_key($this->listed(), ['Elşən' => 1, 'Rəşadın dəstəsi' => 1])));
        $this->assertSame(['Günlük', '14.12.2026 – 19.12.2026', 'Təsdiqlənib: 01.12.2026 – 12.12.2026, 10,5 gün, 367,50 AZN'], $this->about($this->get($this->url()), 'Elşən'));
        $this->assertSame(['Briqada', 'Günlük', '01.12.2026 – 03.12.2026', 'Qeyd olunmayıb: 4 – 19 dekabr'], $this->about($this->get($this->url()), 'Rəşadın dəstəsi'));
        // One day is one day, not a time that begins and ends with it.
        $this->assertSame(['Günlük', '19.12.2026', 'Qeyd olunmayıb: 1 – 18 dekabr'], $this->about($this->get($this->url()), 'Tural'));
        $this->assertSame(['Günlük', '14.12.2026 – 19.12.2026', 'Təsdiqlənib: 01.12.2026 – 12.12.2026, 10,5 gün'], $this->about($this->switchTo('manager')->get($this->url()), 'Elşən'));
        $this->confirm();
        $this->assertSame(['577.50', '30.00', '450.00'], array_map(fn (Deal $deal) => $this->owed($deal)[0], [$deal, $silent, $crew]));

        // Eight days at 30, then four and a half at 35.
        $this->travelTo('2026-12-31 18:00');
        $other = $this->deal('Zaur', 'day', '30', more: ['starts_on' => '2026-12-01']);
        $this->price($other, '35', '2026-12-10')->assertSessionHasNoErrors();
        $this->mark($other, '2026-12-01', '2026-12-14');
        $this->mark($other, '2026-12-15', share: '0.5');
        $this->assertSame(['12,5', 'qiymət dəyişib', '397,50', 'Təsdiq gözləyir'], $this->listed()['Zaur']);
    }

    /** Without a price there is no sum: he waits, the others do not, and everybody is told who can write it. */
    public function test_whoever_has_no_price_waits_alone(): void
    {
        $this->mark($this->salary(), '2026-12-01', '2026-12-31');
        $silent = $this->deal('Rauf', 'month', more: ['starts_on' => '2026-12-01'], who: 'manager');
        $this->mark($silent, '2026-12-01', '2026-12-31');
        $this->assertSame(['27 / 27', 'yazılmayıb', 'məlum deyil', 'Qiymət yazılmayıb Qiyməti yaz'], $this->listed()['Rauf']);
        $this->get($this->url())->assertSee(route('deals.show', $silent->id).'#qiymet')->assertSee('natamam');
        $this->assertSame(['27 / 27', 'Qiymət yazılmayıb Onu maliyyə əməkdaşı və ya rəhbər yazır'], $this->listed('manager')['Rauf']);
        $page = $this->confirm();
        $this->assertStringContainsString('Dekabr 2026 üzrə 1 hesablama təsdiqləndi.', $page);
        $this->assertStringContainsString('Təsdiqlənmədi: Rauf: qiymət yazılmayıb.', $page);
        // Only he is left, and there is no use in pressing again.
        $this->get($this->url())->assertDontSee('Hamısını təsdiqlə')->assertSee('Qiymət yazılandan sonra burada təsdiqləyə bilərsiniz.');
        $this->price($silent, '1000', '2026-12-01', who: 'finance')->assertSessionHasNoErrors();
        $this->confirm();
        $this->assertSame(['1500.00', '1000.00'], Accrual::orderBy('id')->pluck('amount')->all());
        // Before the last day of a month a price alone does not help.
        $this->travelTo('2027-01-10 10:00');
        $this->deal('Tural', 'month', more: ['starts_on' => '2027-01-01'], who: 'manager');
        $page = $this->switchTo('director')->get($this->url('2027-01'))->assertSee('Qiyməti yaz')->assertSee('Yanvar 2027 hələ bitməyib: aylıq maaşlar 31.01.2027 tarixindən təsdiqlənir.');
        $page->assertDontSee('Qiymət yazılandan sonra')->assertDontSee('natamam');
    }

    public function test_a_man_with_two_salaries_on_the_page(): void
    {
        $bridge = $this->bridge();
        [$here, $there] = [$this->salary('1350'), $this->salary('1350', project: $bridge)];
        // No tick helps him: somebody has to say where he was.
        $page = $this->switchTo('manager')->get($this->url())->assertOk()->assertSee('Vaqif: başqa layihədə də maaşı var, ona görə bu günlərdə harada işlədiyi mütləq qeyd olunmalıdır.')->assertDontSee('name="unmarked"', false);
        $page->assertSee('Təsdiqləmək üçün əvvəlcə aşağıda “Qeyd olunmayan günlər” siyahısındakı günləri qeyd edin.')->assertDontSee('Hamısını təsdiqlə');
        $this->assertSame(['Aylıq maaş, iş günləri üzrə', 'Qeyd olunmayıb: 1 – 31 dekabr'], $this->about($page, 'Vaqif'));
        $this->assertCount(27, $this->unmarked('2026-12'));
        $this->assertSame(['0 / 27', '1 350,00', '0,00 qeyd olunan günlər üçün', 'Qeyd olunmayan gün var'], $this->listed()['Vaqif']);
        $this->switchTo('manager')->post($this->url(), ['unmarked' => '1'])->assertSessionHasNoErrors()->assertSessionMissing('success')
            ->assertSessionHas('warning', 'Təsdiqlənmədi: Vaqif: başqa layihədə də maaşı var. Bu günlərdə harada işlədiyini qeyd edin: 1 – 31 dekabr.');
        $this->mark($here, '2026-12-01', '2026-12-17');
        $this->mark($there, '2026-12-18', '2026-12-31');
        $this->assertSame([['15 / 27', '1 350,00', '750,00', 'Təsdiq gözləyir'], ['12 / 27', '1 350,00', '600,00', 'Təsdiq gözləyir']], [$this->listed()['Vaqif'], $this->listed(project: $bridge)['Vaqif']]);
        // Where he was the rest of the month is not said to whoever does not lead that project.
        $bridge->members()->detach($this->people['manager']->id);
        $page = $this->switchTo('manager')->get($this->url());
        $this->assertSame('Başqa layihədə: 18 – 31 dekabr', $this->about($page, 'Vaqif')[1]);
        $page->assertDontSee('Körpü');
        $this->confirm();
        $this->confirm(who: 'director', project: $bridge);
        $this->assertSame(['750.00', '600.00'], Accrual::orderBy('id')->pluck('amount')->all());
    }

    /** Of two salaries only one pays for a leave or an illness. The other page says why it does not, in words that are true for both. */
    public function test_a_leave_that_the_other_salary_pays_for(): void
    {
        [$here, $there] = [$this->salary('1350'), $this->salary('1350', project: $this->bridge())];
        $this->dayOff('leave', '2026-12-01', '2026-12-05', $here->performer);
        $this->dayOff('illness', '2026-12-07', '2026-12-12', $here->performer);
        $this->mark($there, '2026-12-14', '2026-12-31');
        $this->assertSame(['11 / 27', '16 / 27'], [$this->listed()['Vaqif'][0], $this->listed(project: $this->bridge())['Vaqif'][0]]);
        $this->assertSame(['Başqa layihədə: 14 – 31 dekabr', 'İstirahət günü başqa layihədə hesablanır: 1 – 12 dekabr'], array_map(fn (Project $project) => $this->about($this->get($this->url(project: $project)), 'Vaqif')[1], [$this->project, $this->bridge()]));
    }

    /** By the calendar nobody looks at the marks, so for him alone somebody says that he is paid in full here as well. */
    public function test_a_second_salary_by_the_calendar_has_a_tick_of_its_own(): void
    {
        $this->salary('1350', project: $this->bridge());
        $deal = $this->salary('1500', ['month_rule' => 'calendar']);
        // Before the month is over the sum is the same whatever is marked, and nobody is asked for anything yet.
        $this->travelTo('2026-12-15 10:00');
        $this->assertSame(['31 / 31', '1 500,00', '1 500,00', '31.12.2026 tarixindən təsdiqlənir'], $this->listed()['Vaqif']);
        $this->get($this->url())->assertDontSee('name="ticked[]"', false);
        $this->travelTo('2026-12-31 18:00');
        $this->mark($other = $this->deal('Rauf', 'month', '1000', more: ['starts_on' => '2026-12-01']), '2026-12-01', '2026-12-31');
        $this->switchTo('manager')->get($this->url())->assertSee('Başqa layihədə də aylıq maaşı var. Burada da tam ödənilsin');
        $page = $this->confirm();
        $this->assertStringContainsString('Təsdiqlənmədi: Vaqif: başqa layihədə də maaşı var. Onun sətrini ayrıca işarələyin.', $page);
        $this->assertSame([$other->id], Accrual::pluck('deal_id')->all());
        $this->confirm(ticks: ['ticked[]' => [(string) $deal->id]]);
        $this->assertSame([$other->id, $deal->id], Accrual::orderBy('id')->pluck('deal_id')->all());
        // Terms of others are not touched by a tick, and what is no number is said to be wrong.
        $this->post($this->url(), ['ticked' => ['x'], 'version' => 'x'])->assertSessionHasErrors();
    }

    /** The page is slow and the button is pressed again, and somebody waits for his price: nobody has changed anything, so nobody is blamed. */
    public function test_pressed_twice_on_a_slow_page(): void
    {
        $this->mark($this->salary(), '2026-12-01', '2026-12-31');
        $this->mark($day = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']), '2026-12-01', '2026-12-04');
        $this->mark($silent = $this->deal('Rauf', 'month', more: ['starts_on' => '2026-12-01'], who: 'manager'), '2026-12-01', '2026-12-31');
        $form = ['version' => $this->switchTo('manager')->versionOf($this->url())];
        $this->post($this->url(), $form)->assertSessionHasNoErrors()->assertSessionHas('success', 'Dekabr 2026 üzrə 2 hesablama təsdiqləndi.')->assertSessionHas('warning', 'Təsdiqlənmədi: Rauf: qiymət yazılmayıb.');
        $this->post($this->url(), $form)->assertSessionHasNoErrors()->assertSessionMissing('success')->assertSessionHas('warning', 'Təsdiqlənmədi: Rauf: qiymət yazılmayıb.');
        $this->assertSame(2, Accrual::count());
        // Since then another day has been marked, and that is something nobody has seen on the page.
        $this->mark($day, '2026-12-05');
        $this->from($this->url())->switchTo('manager')->post($this->url(), $form)->assertRedirect($this->url())->assertSessionHasErrors(['project' => 'Siz baxarkən qeydlər və ya qiymətlər dəyişib. Aşağıda indiki siyahıdır: yoxlayın və yenidən təsdiqləyin.']);
        $this->price($silent, '1000', '2026-12-01')->assertSessionHasNoErrors();
        $this->switchTo('manager')->post($this->url(), $form)->assertSessionHasErrors('project');
        $this->assertSame(2, Accrual::count());
        $form = ['version' => $this->versionOf($this->url())];
        foreach (['Dekabr 2026 üzrə 2 hesablama təsdiqləndi.', 'Təsdiqlənəcək heç nə qalmayıb.'] as $text) {
            $this->post($this->url(), $form)->assertSessionHasNoErrors()->assertSessionHas('success', $text)->assertSessionMissing('warning');
        }
        $this->assertSame(4, Accrual::count());
    }

    /** What was ticked stays, although the list has changed in the meantime. */
    public function test_ticks_stay_when_the_list_has_changed(): void
    {
        $deal = $this->salary();
        $this->mark($deal, '2026-12-01', '2026-12-15');
        $version = $this->switchTo('manager')->versionOf($this->url());
        $this->mark($deal, '2026-12-16', share: '0');
        $page = $this->from($this->url())->followingRedirects()->post($this->url(), ['version' => $version, 'unmarked' => '1'])->assertOk()->assertSee('Siz baxarkən qeydlər və ya qiymətlər dəyişib.');
        $this->assertSame(1, $this->pageOf($page)->query('//input[@name="unmarked"][@checked]')->length);
        $this->assertSame(0, Accrual::count());
    }

    public function test_holidays_and_leave_on_the_page(): void
    {
        $this->travelTo('2027-03-31 18:00');
        $deal = $this->salary('1350', ['starts_on' => '2027-03-01']);
        foreach ([['2027-03-08', '2027-03-08'], ['2027-03-20', '2027-03-20'], ['2027-03-22', '2027-03-24']] as [$from, $to]) {
            $this->dayOff('holiday', $from, $to);
        }
        $this->mark($deal, '2027-03-01', '2027-03-31');
        $this->assertSame(['Vaqif' => ['22 / 22', '1 350,00', '1 350,00', 'Təsdiq gözləyir']], $this->listed(month: '2027-03'));
        $this->mark($deal, '2027-03-02', share: '0');
        $this->assertSame(['Vaqif' => ['21 / 22', '1 350,00', '1 288,64', 'Təsdiq gözləyir']], $this->listed(month: '2027-03'));
        Attendance::where('work_date', '<', day_after('2027-03-06'))->delete();
        $this->dayOff('leave', '2027-03-01', '2027-03-06', $deal->performer);
        $this->assertSame(['Vaqif' => ['22 / 22', '1 350,00', '1 350,00', 'Təsdiq gözləyir']], $this->listed(month: '2027-03'));
        $this->switchTo('manager')->get($this->url('2027-03'))->assertSee('22 iş günü')->assertSee('href="'.route('days-off').'"', false);
        $this->switchTo('finance')->get($this->url('2027-03'))->assertOk()->assertDontSee(route('days-off'));
        // What is confirmed says what was confirmed, whatever becomes of the days off.
        $this->confirm('2027-03');
        DayOff::where('kind', 'holiday')->delete();
        $this->assertSame(['Vaqif' => ['22 / 22', '1 350,00', '1 350,00', 'Təsdiqlənib']], $this->listed(month: '2027-03'));
    }

    public function test_who_sees_the_salaries_and_who_confirms_them(): void
    {
        $this->switchTo('manager')->get($this->url())->assertOk()->assertSee('Bu ay maaşla və ya günlük işləyən yoxdur')->assertSee(route('deals', $this->project->id))->assertDontSee('Hamısını təsdiqlə');
        $this->mark($this->salary('1331.13'), '2026-12-01', '2026-12-31');
        foreach (['director' => [true, true], 'manager' => [true, false], 'estimator' => [false, false], 'foreman' => [false, false], 'finance' => [false, true]] as $role => [$confirms, $sees]) {
            $page = $this->switchTo($role)->get($this->url())->assertOk();
            $this->assertSame([$confirms, $sees], [str_contains($page->getContent(), 'Hamısını təsdiqlə</button>'), str_contains($this->said($page), '1 331,13')], $role);
            $this->assertSame(! $confirms, str_contains($page->getContent(), 'Maaşları layihə rəhbəri təsdiqləyir.'), $role);
            if (! $confirms) {
                $this->post($this->url(), ['version' => 'x'])->assertForbidden();
            }
        }
        $this->people['foreman']->forceFill(['can_view_costs' => true])->save();
        $this->assertSame(['27 / 27', '1 331,13', '1 331,13', 'Təsdiq gözləyir'], $this->listed('foreman')['Vaqif']);
        // From the list of the masters the page is one press away.
        $this->switchTo('finance')->get(route('deals', $this->project->id))->assertSee(route('salaries', $this->project->id));
        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('manager')->get($this->url())->assertOk()->assertDontSee('Hamısını təsdiqlə');
        $this->post($this->url(), ['version' => 'x'])->assertRedirect(route('projects.show', $this->project->id));
        $this->assertSame(0, Accrual::count());
    }

    /** Everybody stands there once, however long the list is, and the database is not asked for every one of them. */
    public function test_the_page_of_a_long_list(): void
    {
        $count = function (): int {
            $this->switchTo('director')->withSession(array_fill_keys(['reminded_on', 'tenders_on', 'warned_on'], '2026-12-31'));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($this->url())->assertOk();

            return count(DB::getQueryLog());
        };
        $make = function (int $at): void {
            $deal = $this->deal("Usta {$at}", $at % 2 ? 'month' : 'day', '100', more: ['starts_on' => '2026-11-01']);
            $this->mark($deal, '2026-12-01', $at % 3 ? '2026-12-31' : '2026-12-20');
        };
        array_map($make, [1, 2, 3, 6]);
        $few = $count();
        array_map($make, range(7, 30));
        $this->assertSame($few, $count());
        $this->assertLessThan(30, $few);
        $this->assertCount(28, $this->listed());
    }

    /** Of two working days nobody has said anything. Whoever is paid by the day gets nothing for them, so they are named before and after the button is pressed, and hold nobody up. */
    public function test_days_that_nobody_has_marked_of_a_wage_by_the_day(): void
    {
        $deal = $this->deal('Orxan', 'day', '40', more: ['starts_on' => '2026-12-01']);
        $rauf = $this->deal('Rauf', 'day', '40', more: ['starts_on' => '2026-12-01']);
        foreach ([$deal, $rauf] as $whose) {
            $this->mark($whose, '2026-12-01', '2026-12-12');
            $this->mark($whose, '2026-12-16', '2026-12-31');
        }
        // On these he was elsewhere and ill: nothing is left open.
        $this->mark($rauf->performer, '2026-12-14', project: $this->bridge());
        $this->dayOff('illness', '2026-12-15', '2026-12-15', $rauf->performer);
        $this->assertSame([['1000.00', 2, true], ['1000.00', 0, true]], array_map(fn (Deal $deal) => [$this->pay($deal)[0], $this->pay($deal)[3], $this->pay($deal)[4]], [$deal, $rauf]));
        $page = $this->switchTo('manager')->get($this->url())->assertOk()->assertDontSee('Qeyd olunmayan günləri işlənmiş say');
        $this->assertContains('Qeyd olunmayıb: 14, 15 dekabr', $this->about($page, 'Orxan'));
        $this->assertStringContainsString('Qeyd olunmayan günlər Qeyd olunmayan gün “gəlməyib” demək deyil. Günə basın və kimin gəldiyini qeyd edin. Günlük işləyənə qeyd olunmayan gün üçün haqq hesablanmır: işləyibsə, həmin gün mütləq qeyd olunmalıdır. 14.12.2026, bazar ertəsi Orxan 15.12.2026, çərşənbə axşamı Orxan', $this->said($page));
        $this->assertStringContainsString('Dekabr 2026 üzrə 2 hesablama təsdiqləndi.', $this->confirm());
        $this->assertStringNotContainsString('işlənmiş sayılıb', LogEntry::pluck('text')->implode(' '));
        $page = $this->get($this->url())->assertSee('gun=2026-12-14', false);
        $this->assertContains('Qeyd olunmayıb: 14, 15 dekabr', $this->about($page, 'Orxan'));
        // Somebody presses the day, and he gets it.
        $this->mark($deal, '2026-12-14', '2026-12-15');
        $this->confirm();
        $this->assertSame(['1080.00', '1000.00'], [$this->owed($deal)[0], $this->owed($rauf)[0]]);
        $this->get($this->url())->assertDontSee('Qeyd olunmayan günlər');
        // The tick is about salaries by the month and about nobody else.
        $this->travelTo('2027-01-31 18:00');
        $this->salary(more: ['starts_on' => '2027-01-01']);
        $this->mark($deal, '2027-01-12');
        $this->get($this->url('2027-01'))->assertSee('İşarə yalnız aylıq maaşlara aiddir. Qoymasanız, günü qeyd olunmayan aylıq maaşlar təsdiqlənmir, qalanları təsdiqlənir.');
        $this->assertSame([1, ['Vaqif: 26 gün qeyd olunmayıb']], [($done = $this->confirmSalaries('2027-01'))->done, $done->left]);
    }

    /** Here until the 12th, there from the 14th: no day can be paid twice, so one tick is enough. */
    public function test_moved_to_another_project_in_the_middle_of_a_month(): void
    {
        $here = $this->salary(more: ['ends_on' => '2026-12-12']);
        $there = $this->salary(more: ['starts_on' => '2026-12-14'], project: $this->bridge());
        $this->assertSame([['611.11', '11', 27, 11, true], ['888.89', '16', 27, 16, true]], [$this->pay($here), $this->pay($there)]);
        $this->switchTo('manager')->get($this->url())->assertSee('Qeyd olunmayan günləri işlənmiş say')->assertDontSee('başqa layihədə də maaşı var');
        $this->assertSame([1, 1], [$this->confirmSalaries('2026-12', true)->done, $this->confirmSalaries('2026-12', true, project: $this->bridge())->done]);
        $this->assertSame(['611.11', '888.89'], [$this->owed($here)[0], $this->owed($there)[0]]);
        // By the calendar the same: nobody asks whether he is paid in full twice.
        $this->travelTo('2027-01-31 18:00');
        $first = $this->deal('Rauf', 'month', '3100', more: ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-10', 'month_rule' => 'calendar']);
        $this->deal('Rauf', 'month', '3100', more: ['starts_on' => '2027-01-11', 'month_rule' => 'calendar'], project: $this->bridge());
        $this->assertSame([false, '1000.00'], [($row = Salary::of($this->project->id, Carbon::parse('2027-01-01'))[$first->id])->asksTick, (string) $row->amount]);
    }

    /** The two salaries overlap on some days only: those have to be marked, and the tick is good for the others. */
    public function test_two_salaries_for_a_part_of_a_month(): void
    {
        $here = $this->salary(more: ['ends_on' => '2026-12-12']);
        $this->salary(more: ['starts_on' => '2026-12-11'], project: $this->bridge());
        $this->assertSame(['Vaqif: başqa layihədə də maaşı var. Bu günlərdə harada işlədiyini qeyd edin: 11, 12 dekabr'], $this->confirmSalaries('2026-12', true)->left);
        $this->mark($here, '2026-12-11', '2026-12-12');
        $this->assertSame(['Vaqif: 9 gün qeyd olunmayıb'], $this->confirmSalaries('2026-12')->left);
        $this->assertSame(1, $this->confirmSalaries('2026-12', true)->done);
        $this->assertSame('611.11', $this->owed($here)[0]);
    }

    /** On the 9th he was at home, and the first project has said so and is confirmed. The other one is still asked about that day, so it can still answer. */
    public function test_a_day_that_another_project_has_marked_and_paid(): void
    {
        $bridge = $this->bridge();
        [$here, $there] = [$this->salary('1350'), $this->salary('1350', project: $bridge)];
        $this->mark($here, '2026-12-01', '2026-12-08');
        $this->mark($here, '2026-12-09', share: '0');
        $this->mark($here, '2026-12-10', share: '0.5');
        $this->mark($here, '2026-12-11', '2026-12-31');
        $this->assertSame(1, $this->confirmSalaries('2026-12')->done);
        $this->assertSame('1275.00', $this->owed($here)[0]);
        $form = fn (string $day) => $this->switchTo('foreman')->from($url = route('attendance', [$bridge->id, 'gun' => $day]))->get($url)->assertOk();
        $answer = fn (string $day, string $share) => $this->post(route('attendance', [$bridge->id, 'gun' => $day]), [...$this->formOn($form($day), route('attendance', [$bridge->id, 'gun' => $day])), 'rows' => [$there->performer_id => $share]]);
        $this->assertSame('Vaqif: başqa layihədə də maaşı var. Bu günlərdə harada işlədiyini qeyd edin: 9, 10 dekabr', $this->confirmSalaries('2026-12', project: $bridge)->left[0]);
        $answer('2026-12-09', '1')->assertSessionHasNoErrors();
        // Half of the 10th is paid there, so only the other half is left, and of a whole day nothing.
        $answer('2026-12-10', '1')->assertSessionHasErrors("rows.{$there->performer_id}");
        $answer('2026-12-10', '0.5')->assertSessionHasNoErrors();
        $answer('2026-12-11', '1')->assertSessionHasErrors("rows.{$there->performer_id}");
        $this->assertSame(1, $this->confirmSalaries('2026-12', project: $bridge)->done);
        $this->assertSame(['1275.00', '75.00'], [$this->owed($here)[0], $this->owed($there)[0]]);
    }

    /** What the other project has paid without a mark is closed here, too: a leave, and days that count as worked. */
    public function test_a_day_that_another_project_has_paid_without_a_mark(): void
    {
        $this->salary('1350', ['ends_on' => '2026-12-20']);
        $this->assertSame(1, $this->confirmSalaries('2026-12', true)->done);
        $there = $this->salary('1350', project: $bridge = $this->bridge());
        $row = fn (string $day) => Days::sheet($bridge, Carbon::parse($day))->rows[$there->performer_id]->closed;
        $this->assertSame(['Bu gün üçün başqa layihədə maaşı təsdiqlənib, qeyd dəyişmir.', null], [$row('2026-12-09'), $row('2026-12-21')]);
    }

    /** The database has room for less than a trillion. */
    public function test_a_salary_that_is_much_too_high_waits_alone(): void
    {
        $deal = $this->deal('Orxanın dəstəsi', 'day', '9999999999', more: ['performer_kind' => 'crew', 'starts_on' => '2026-12-01']);
        $rauf = $this->deal('Rauf', 'day', '40', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-01', '2026-12-31', people: 12);
        $this->mark($rauf, '2026-12-01', '2026-12-31');
        $done = $this->confirmSalaries('2026-12');
        $this->assertSame([1, ['Orxanın dəstəsi: məbləğ həddən artıq böyük alınır, qiyməti yoxlamaq lazımdır']], [$done->done, $done->left]);
        $this->assertSame(['0.00', '1080.00'], [$this->owed($deal)[0], $this->owed($rauf)[0]]);
        $this->switchTo('director')->get($this->url())->assertOk();
    }
}
