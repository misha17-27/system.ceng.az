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
use App\Support\Labour\Salary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** The pay of a month and of a day: how it is counted, and what is written when it is confirmed. */
class SalariesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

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

    /** Holidays of the company are no working days. Leave and illness are no absence, but a mark says more than they do. */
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
        $this->mark($deal, '2027-03-02', share: '0');
        $this->assertSame(['1227.27', '20', 22, 0, true], $this->pay($deal, '2027-03-01'));
        // The leave of somebody of the staff closes the place for nobody.
        DayOff::create(['kind' => 'leave', 'starts_on' => '2027-03-15', 'ends_on' => '2027-03-19', 'person_id' => $this->people['foreman']->id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->assertSame(['1227.27', '20', 22, 0, true], $this->pay($deal, '2027-03-01'));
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
        $this->assertStringStartsWith('Vaqif: başqa layihədə də maaşı var. Bu günlərdə harada işlədiyini qeyd edin: 01.12.2026', $done->left[0]);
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
        $this->assertLessThan(20, $count(fn () => app(Salary::class)->confirm($this->project, $this->people['manager'], Carbon::parse('2026-12-01'), [], false, $rows)));
        $this->assertSame([12, 0], [Accrual::count(), Attendance::whereNull('accrual_id')->whereIn('performer_id', Deal::where('kind', 'day')->select('performer_id'))->count()]);
    }
}
