<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeTask;
use App\Models\Notice;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeDays;
use App\Support\Change\Changes;
use App\Support\Role;
use App\Support\Schedule\LineProgress;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: what a change of the contract does to the works of the schedule, and how many days more the contract needs because of that. */
class ChangeDaysTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    /** A Monday, a week before the first work begins. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-22 09:00');
        $this->buildProject();
    }

    /** "100 01.03–11.03", what is in force now */
    private function plan(ScheduleTask $task): string
    {
        $task = ScheduleTask::findOrFail($task->id);

        return $task->removed_in !== null ? 'gone' : qty($task->quantity)." {$task->starts_on->format('d.m')}–{$task->ends_on->format('d.m')}";
    }

    /** What still waits to be approved. */
    private function wanted(ScheduleTask $task): ?string
    {
        $task = ScheduleTask::findOrFail($task->id);

        return ! $task->isChanged() ? null : ($task->is_leaving ? 'leaves' : qty($task->wanted('quantity'))." {$task->wanted('starts_on')->format('d.m')}–{$task->wanted('ends_on')->format('d.m')}");
    }

    /** @return array<string, ?string> by the name of the work: what the page says before anybody decides */
    private function foreseen(Change $change): array
    {
        $days = (new ChangeCheck($change->fresh()))->days();
        $said = [];
        foreach ($days->foreseen() as $id => $new) {
            $said[$days->schedule->tasks[$id]->title] = $new === null ? null : qty($new[0]).' '.date('d.m', strtotime($new[1])).'–'.date('d.m', strtotime($new[2]));
        }

        return $said;
    }

    // ---- the example of the task

    /** 100 m² from 01.03 to 11.03.2027 become 140: until 16.03 at the same speed. The work that waits for it moves, and what somebody else has written about another work goes on waiting. */
    public function test_more_volume_takes_longer_and_what_waits_for_it_moves(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint, $doors] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya']), $this->line('3', '10', more: ['name' => 'Qapı'])];
        $first = $this->inForce($tiles, '100', '2027-03-01', '2027-03-11');
        $second = $this->inForce($paint, '60', '2027-03-12', '2027-03-15');
        $other = $this->inForce($doors, '10', '2027-03-01', '2027-03-06');
        $this->after($second, $first)->assertSessionHasNoErrors();
        $versions = ScheduleVersion::count();
        // The manager is about to move the doors, and nobody has approved that yet.
        $edit = [...$this->scheduleForm($doors, '10', '2027-03-08', '2027-03-13'), 'version' => $this->versionOf(route('schedule.edit', $other->id))];
        $this->put(route('schedule.edit', $other->id), $edit)->assertSessionHasNoErrors();
        $this->assertSame('10 08.03–13.03', $this->wanted($other));

        $change = $this->changeRow($this->changeAsked(), $tiles, '40', null);
        $this->assertSame(['Kafel' => '140 01.03–16.03', 'Boya' => '60 17.03–19.03'], $this->foreseen($change));
        // Nothing has changed yet.
        $this->assertSame(['100 01.03–11.03', '60 12.03–15.03', $versions], [$this->plan($first), $this->plan($second), ScheduleVersion::count()]);
        $this->changeApproved($change);
        $this->assertSame(['140 01.03–16.03', '60 17.03–19.03', '10 01.03–06.03', '10 08.03–13.03'], [$this->plan($first), $this->plan($second), $this->plan($other), $this->wanted($other)]);

        $version = ScheduleVersion::latest('id')->first();
        $this->assertSame([$versions + 1, 'Dəyişiklik № 1', $version->id], [ScheduleVersion::count(), $version->reason, $change->refresh()->schedule_version_id]);
        $this->assertSame(['Kafel', 'Boya'], array_column($version->changes, 'title'));
        // The plan that was approved first stays to be compared with.
        $this->assertSame('11.03.2027', $first->refresh()->first_ends_on->format('d.m.Y'));
        // What waited can still be approved.
        $this->approveSchedule('Qapılar gecikir')->assertSessionHasNoErrors();
        $this->assertSame('10 08.03–13.03', $this->plan($other));
        $this->assertSame([], (new Schedule($this->project))->excess()->all());
    }

    public function test_the_speed_stays_and_what_is_over_goes_on_from_today(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $day = fn (string $volume, int $today = 0) => ChangeDays::propose($task, BigDecimal::of($volume), $today ?: (new Schedule($this->project))->now);
        // Ten working days for 100 m². A day that is only begun is a day.
        $this->assertSame([4, 1, 1, 0, 0, -1, -8, -9, 10], array_map($day, ['140', '110', '100.5', '100', '99', '90', '20', '0.5', '200']));

        // All of it was done long ago, and 40 m² more are asked for on a Saturday: that day, Monday, Tuesday and Wednesday.
        $this->travelTo('2027-03-20 09:00');
        $change = $this->changeRow($this->changeAsked(), $task->line, '40');
        $this->assertSame(['Dam örtüyü' => '140 01.03–24.03'], $this->foreseen($change));
        // On the last day of the plan nothing is over yet.
        $this->travelTo('2027-03-11 09:00');
        $this->assertSame(['Dam örtüyü' => '140 01.03–16.03'], $this->foreseen($change));
    }

    /** What the reports have brought stays with the work that has it, and the rest is planned from there. */
    public function test_a_work_that_has_begun_goes_on(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->line('1', '100');
        [$task, $next] = [$this->inForce($line, '100', '2027-03-01', '2027-03-11'), $this->inForce($this->line('2', '10', more: ['name' => 'Boya']), '10', '2027-03-12', '2027-03-13')];
        $this->after($next, $task)->assertSessionHasNoErrors();
        $this->travelTo('2027-03-03 18:00');
        $this->approve($this->reported([[$line, '30']]))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 09:00');
        $this->changeApproved($this->changeRow($this->changeAsked(), $line, '40'));
        $this->assertSame(['140 01.03–16.03', '10 17.03–18.03'], [$this->plan($task), $this->plan($next)]);
        $going = $this->going($task);
        // 110 m² are left for the eleven days from 04.03 to 16.03.
        $this->assertNumbers(['30', '0', '10'], [$going->done, $going->lag(), $going->on($going->now)]);
        $this->assertSame(['working', 0], [$going->state(), $going->daysBehind()]);
    }

    /** Since when a work is over is asked when the material is shared out, see WorkMaterial: a request can end a work and can open it again. */
    public function test_a_request_ends_a_work_and_opens_it_again(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-03-03 18:00');
        $this->approve($this->reported([[$line, '30']]))->assertSessionHasNoErrors();
        $over = fn (): ?string => ScheduleTask::findOrFail($task->id)->over_at?->format('d.m H:i');
        $this->travelTo('2027-03-04 09:00');
        $this->changeInForce($line, '-20');
        $this->assertNull($over());
        // Nobody wants more of it than is done already.
        $this->travelTo('2027-03-05 09:00');
        $this->changeInForce($line, '-50');
        $this->assertSame('05.03 09:00', $over());
        $this->travelTo('2027-03-06 09:00');
        $this->changeInForce($line, '20');
        $this->assertNull($over());
    }

    public function test_two_requests_about_one_work_in_either_order(): void
    {
        foreach ([[0, 1], [1, 0]] as $try => $order) {
            $this->project = $this->makeProject("Obyekt {$try}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $this->signed(['number' => "M-2{$try}", 'starts_on' => '2027-02-22']);
            $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
            $waiting = [$this->changeRow($this->changeAsked(), $line, '40'), $this->changeRow($this->changeAsked(), $line, '30')];
            foreach ($order as $index) {
                $this->changeApproved($waiting[$index]);
            }
            $this->assertSame('170 01.03–19.03', $this->plan($task), "order {$try}");
            $this->assertSame('170.0000', $line->refresh()->quantity);
        }
    }

    public function test_works_of_the_request_that_wait_for_each_other(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya'])];
        [$first, $second] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '60', '2027-03-12', '2027-03-15')];
        $this->after($second, $first)->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $tiles, '40'), $paint, '20');
        // Four days later, and one day longer.
        $this->assertSame(['Kafel' => '140 01.03–16.03', 'Boya' => '80 17.03–20.03'], $this->foreseen($change));
        // The manager says otherwise, but nothing begins before what has to end first.
        $this->changeDays($change, 0, [$second->id => ['80', '2027-03-12', '2027-03-13']]);
        $this->assertSame(['Kafel' => '140 01.03–16.03', 'Boya' => '80 17.03–18.03'], $this->foreseen($change));
    }

    // ---- who divides the volume

    /** A request about hundreds of works asks once what waits for all of them, and not for each of them again. */
    public function test_what_waits_for_several_works_is_what_waits_for_each_of_them(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $works = [];
        foreach ([1 => '01', '02', '03', '04', '05', '06', '08'] as $number => $day) {
            $works[$number] = $this->inForce($this->line((string) $number, '10', more: ['name' => "İş {$number}"]), '10', "2027-03-{$day}", "2027-03-{$day}");
        }
        // 5 waits for 2 and 3, and 2 for 1; 6 waits for 4, and that for 3. 7 stands alone.
        foreach ([[2, 1], [5, 2], [5, 3], [4, 3], [6, 4]] as [$later, $before]) {
            $this->after($works[$later], $works[$before])->assertSessionHasNoErrors();
        }
        $schedule = new Schedule($this->project->fresh());
        $waits = function (int ...$numbers) use ($schedule, $works): array {
            $found = array_keys($schedule->dependents(...array_map(fn (int $number) => $schedule->tasks[$works[$number]->id], $numbers)));

            return collect($works)->filter(fn (ScheduleTask $work) => in_array($work->id, $found, true))->keys()->all();
        };
        $this->assertSame([[1, 2, 5], [3, 4, 5, 6], [7], []], [$waits(1), $waits(3), $waits(7), $waits()]);
        $this->assertSame([[1, 2, 3, 4, 5, 6], [2, 5, 7]], [$waits(1, 3), $waits(7, 2)]);
    }

    public function test_between_several_works_a_person_divides_the_volume(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->line('1', '500', more: ['name' => 'Suvaq']);
        [$first, $second] = [$this->planned($line, '300', '2027-03-01', '2027-03-06', ['title' => 'Birinci mərtəbə']), $this->planned($line, '200', '2027-03-08', '2027-03-11', ['title' => 'İkinci mərtəbə'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $line, '-300');
        // The system does not know which of the floors it is.
        $this->assertSame([[], ['B01-001 Suvaq. Qrafikdə 500 m² iş var, yeni həcm 200 m²-dir. İşləri bölün.']], [$this->foreseen($change), $this->problemsOf($change)]);
        $problem = (new ChangeCheck($change))->problems()[0];
        $this->assertSame(['editsSchedule', route('changes.days', $change->id)], [$problem->right, $problem->url]);
        // The estimator has done his part, and the manager cannot go on yet.
        $this->changeCounted($change);
        $this->switchTo('manager')->post(route('changes.forward', $change->id))->assertSessionHasErrors('project');

        $this->changeDays($change, 0, [$first->id => ['200', '2027-03-01', '2027-03-04'], $second->id => ['0', '2027-03-08', '2027-03-11']]);
        $this->assertSame([['Birinci mərtəbə' => '200 01.03–04.03', 'İkinci mərtəbə' => null], []], [$this->foreseen($change), $this->problemsOf($change)]);
        $this->assertSame([['-100.0000', 0, -2], [null, 0, 0]], $change->tasks()->get()->map(fn (ChangeTask $row) => [$row->quantity, $row->starts, $row->ends])->all());
        $this->changeApproved($change);
        $this->assertSame(['200 01.03–04.03', 'gone'], [$this->plan($first), $this->plan($second)]);

        // More of it is not planned by itself either, and that is no reason to stop.
        $more = $this->changeRow($this->changeAsked(), $line, '50');
        $this->assertSame([['Birinci mərtəbə' => '250 01.03–05.03'], []], [$this->foreseen($more), $this->problemsOf($more)]);
    }

    /** Each of the two requests leaves something of the work, both together do not. */
    public function test_a_work_that_two_requests_make_smaller_does_not_become_less_than_nothing(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->line('1', '500', more: ['name' => 'Suvaq']);
        [$first, $second] = [$this->planned($line, '100', '2027-03-01', '2027-03-06', ['title' => 'Giriş']), $this->planned($line, '400', '2027-03-08', '2027-03-20', ['title' => 'Mərtəbələr'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        [$one, $other, $late] = array_map(fn (string $more) => $this->changeRow($this->changeAsked(), $line, $more), ['-60', '-50', '-5']);
        $this->assertSame(["works.{$first->id}" => '“Giriş”: həcm sıfırdan böyük olmalıdır. İş qrafikdən çıxırsa, 0 yazın.'], $this->refusal(fn () => $this->changeDays($one, 0, [$first->id => ['-1', '2027-03-01', '2027-03-06']])));
        $this->changeDays($one, 0, [$first->id => ['40', '2027-03-01', '2027-03-02']]);
        $this->changeDays($other, 0, [$first->id => ['50', '2027-03-01', '2027-03-03']]);
        $this->changeDays($late, 0, [$first->id => ['95', '2027-03-03', '2027-03-06']]);
        $this->assertSame([[], [], []], array_map($this->problemsOf(...), [$one, $other, $late]));
        $this->changeAgreed($other);
        $this->changeApproved($one);
        $this->assertSame(['40 01.03–02.03', '400 08.03–20.03'], [$this->plan($first), $this->plan($second)]);
        $this->assertSame([['“Giriş”: işin həcmi sıfırdan böyük olmalıdır. İşləri yenidən bölün.'], ['“Giriş”: son gün ilk gündən əvvəl ola bilməz. Tarixləri düzəldin.']], array_map($this->problemsOf(...), [$other, $late]));
        // The works can still be put right while it is with the director, and the customer need not be asked again.
        $this->pressApprove($other)->assertSessionHasErrors('project');
        $this->changeDays($other, null, [$first->id => ['40', '2027-03-01', '2027-03-02'], $second->id => ['350', '2027-03-08', '2027-03-19']]);
        $this->pressApprove($other)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['40 01.03–02.03', '350 08.03–19.03'], [$this->plan($first), $this->plan($second)]);
    }

    public function test_a_part_of_a_line_that_is_planned_stays_as_long_as_it_fits(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->line('1', '500', more: ['name' => 'Suvaq']);
        $this->inForce($line, '300', '2027-03-01', '2027-03-06');
        $change = $this->changeAsked();
        $this->assertSame([], $this->foreseen($this->changeRow($change, $line, '40')));
        $this->assertSame([], $this->foreseen($this->changeRow($change, $line, '-200')));
        $this->assertSame(['Suvaq' => '250 01.03–05.03'], $this->foreseen($this->changeRow($change, $line, '-250')));
        // A line of which only the price changes leaves its works alone.
        $this->assertSame([], $this->foreseen($this->changeRow($change, $line, null, '30')));
    }

    public function test_with_a_line_go_all_its_works(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$line, $other] = [$this->line('1', '500', more: ['name' => 'Suvaq']), $this->line('2', '10', more: ['name' => 'Boya'])];
        [$first, $next] = [$this->inForce($line, '300', '2027-03-01', '2027-03-06'), $this->inForce($other, '10', '2027-03-08', '2027-03-09')];
        $this->after($next, $first)->assertSessionHasNoErrors();
        // This one is not approved yet, so it is in no version.
        $draft = $this->planned($line, '200', '2027-03-08', '2027-03-11');
        $change = $this->changeRow($this->changeAsked(), $line, isOut: true);
        $this->assertSame([['Suvaq' => null], []], [$this->foreseen($change), $this->problemsOf($change)]);
        $this->changeApproved($change);
        $this->assertSame(['gone', '10 08.03–09.03'], [$this->plan($first), $this->plan($next)]);
        $this->assertModelMissing($draft);
        $this->assertSame([], (new Schedule($this->project))->changed()->all());
        $this->assertSame(0, LineProgress::of($this->project, [$line->id => []], 1)[$line->id]->loose()->toInt());
    }

    public function test_the_edit_of_a_colleague_goes_only_with_the_works_of_the_request(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $form = [...$this->scheduleForm($line, '100', '2027-03-03', '2027-03-13'), 'version' => $this->versionOf(route('schedule.edit', $task->id))];
        $this->put(route('schedule.edit', $task->id), $form)->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        // The page can say so before anybody decides.
        $this->assertSame([$task->id], (new ChangeCheck($change))->days()->dropped()->keys()->all());
        $this->changeApproved($change);
        $this->assertSame(['140 01.03–16.03', null], [$this->plan($task), $this->wanted($task)]);
    }

    /** Somebody has written down a smaller volume and a longer time for the work that waits. It moves on with the plan, and what was written about it goes on waiting, moved as well. */
    public function test_the_edit_of_a_work_that_moves_on_goes_on_waiting(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya'])];
        [$first, $second] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '60', '2027-03-12', '2027-03-15')];
        $this->after($second, $first)->assertSessionHasNoErrors();
        $edit = [...$this->scheduleForm($paint, '50', '2027-03-12', '2027-03-18'), 'version' => $this->versionOf(route('schedule.edit', $second->id))];
        $this->put(route('schedule.edit', $second->id), $edit)->assertSessionHasNoErrors();
        $this->assertSame('50 12.03–18.03', $this->wanted($second));
        $this->changeInForce($tiles, '40');
        // Three working days in the plan, and six as they are wanted.
        $this->assertSame(['140 01.03–16.03', '60 17.03–19.03', '50 17.03–23.03'], [$this->plan($first), $this->plan($second), $this->wanted($second)]);
        $this->approveSchedule('Boya az qalıb')->assertSessionHasNoErrors();
        $this->assertSame('50 17.03–23.03', $this->plan($second));
    }

    public function test_a_schedule_that_nobody_has_approved_is_left_alone(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->planned($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->assertSame([[], 0], [$this->foreseen($change), (new ChangeCheck($change))->days()->contractDays()]);
        $this->changeApproved($change);
        $this->assertSame([null, 0, '100 01.03–11.03', '140.0000'], [$change->refresh()->schedule_version_id, ScheduleVersion::count(), $this->wanted($task), $line->refresh()->quantity]);
    }

    /** Reports, edits of a colleague and requests one after another. What comes into force is what the page has said before, nothing else moves, and what others have written goes on waiting. */
    public function test_after_many_requests_the_schedule_is_what_was_foreseen(): void
    {
        // A generator of its own: others draw from the common one as well, and a run that has failed could not be repeated.
        $any = (new Randomizer(new Mt19937(26)))->getInt(...);
        $day = fn (int $more, CarbonInterface $from) => Workdays::day(Workdays::from($from) + $more)->format('Y-m-d');
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-12-31']);
        [$lines, $before, $last] = [[], null, 4];
        // One work after the other. The second line has two of them.
        foreach (range(1, 5) as $seq) {
            $lines[] = $line = $this->line((string) $seq, '100', more: ['name' => "İş {$seq}"]);
            foreach ($seq === 2 ? ['40', '30'] : ['100'] as $volume) {
                [$first, $last] = [$last + 1, $last + $any(3, 9)];
                $work = $this->planned($line, $volume, $day($first, today()), $day($last, today()), ['title' => "İş {$seq}/{$volume}"]);
                $before && $this->after($work, $before)->assertSessionHasNoErrors();
                $before = $work;
            }
        }
        $this->approveSchedule()->assertSessionHasNoErrors();
        $present = fn () => ScheduleTask::present()->where('project_id', $this->project->id)->orderBy('id')->get();
        $plans = fn () => $present()->mapWithKeys(fn (ScheduleTask $task) => [$task->id => $this->plan($task)])->all();
        // The days of an edit move with its work, its volume and its length do not. If the work moves as far as the edit wanted, nothing waits any more.
        $wishes = fn () => $present()->mapWithKeys(fn (ScheduleTask $task) => [$task->id => [qty($task->wanted('quantity')), $task->length()]])->all();
        $seen = ['approved' => 0, 'own' => 0, 'moved' => 0, 'gone' => 0, 'edits' => 0];
        foreach (range(1, 12) as $step) {
            $this->travel($any(1, 3))->days();
            // On the site they go on one after the other as well. What has begun does not move any more.
            [$site, $line] = [$lines[intdiv($step, 4)]->refresh(), $lines[$any(0, 4)]->refresh()];
            if (! $site->isRemoved() && $any(0, 1)) {
                $this->approve($this->reported([[$site, (string) $any(1, 30)]]))->assertSessionHasNoErrors();
            }
            $tasks = $present()->load(['line.estimate', 'line.site']);
            [$task, $first] = [$tasks[$any(0, $tasks->count() - 1)], $any(0, 3)];
            $edit = ['title' => $task->title, 'version' => $this->switchTo('manager')->versionOf($url = route('schedule.edit', $task->id))];
            $this->put($url, [...$this->scheduleForm($task->line, (string) $any(5, 60), $day($first, $task->starts_on), $day($first + $any(0, 9), $task->starts_on)), ...$edit]);
            $change = $this->changeAsked();
            try {
                $this->changeRow($change, $line, (string) $any(-60, 90), isOut: $any(0, 5) === 0);
            } catch (ValidationException) {
                continue;
            }
            $check = new ChangeCheck($change->refresh());
            if ($check->touched() || $check->problems()) {
                continue;
            }
            $foreseen = array_map(fn (?array $plan) => $plan === null ? null : qty($plan[0]).' '.date('d.m', strtotime($plan[1])).'–'.date('d.m', strtotime($plan[2])), $check->days()->foreseen());
            [$old, $wanted, $own, $gone] = [$plans(), $wishes(), $check->days()->works(), array_filter($foreseen, is_null(...))];
            $this->changeApproved($change);
            $this->assertSame(array_filter(array_replace($old, $foreseen)), $plans(), "step {$step}");
            $this->assertSame(array_diff_key($wanted, $own), array_diff_key($wishes(), $own), "step {$step}");
            foreach (['approved' => 1, 'own' => count(array_intersect_key($foreseen, $own)), 'moved' => count(array_diff_key($foreseen, $own, $gone)), 'gone' => count($gone), 'edits' => $present()->filter->isChanged()->count()] as $what => $times) {
                $seen[$what] += $times;
            }
        }
        $this->assertWarningsAreTrue();
        // Each of these has happened at least once.
        $this->assertGreaterThan(0, min($seen), json_encode($seen));
    }

    // ---- the days of the contract

    public function test_days_are_proposed_only_if_the_new_schedule_ends_after_the_contract(): void
    {
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-13']);
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $days = fn (Change $change) => (new ChangeCheck($change->fresh()))->days()->contractDays();
        $change = $this->changeAsked();
        $this->assertSame([0, 0, 2], [$days($change), $days($this->changeRow($change, $line, '20')), $days($this->changeRow($change, $line, '40'))]);
        // They are only proposed: somebody has to say so, and why.
        $this->assertSame(0, $change->refresh()->days);
        $this->changeApproved($this->changeDays($change, 2));
        $this->assertSame('16.03.2027', $this->project->refresh()->contract->endsOn()->format('d.m.Y'));
        $this->assertSame(1, $days($this->changeRow($this->changeAsked(), $line->refresh(), '0.5')));

        // Somebody was about to approve a schedule that ends too late.
        $edit = [...$this->scheduleForm($line, '140', '2027-03-01', '2027-03-20'), 'version' => $this->switchTo('manager')->versionOf(route('schedule.edit', $task->id))];
        $this->put(route('schedule.edit', $task->id), $edit)->assertSessionHasNoErrors();
        $this->assertSame([0, 4], [$days($this->changeAsked()), $days($this->changeAsked(['source' => 'schedule']))]);
    }

    public function test_the_days_need_a_reason_and_stand_still_once_they_are_with_the_director(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $set = fn (?int $days, ?string $reason, array $works = [], string $who = 'manager') => app(Changes::class)->setDays($change->refresh(), $this->people[$who], $days, $reason, $works, fn () => null);
        $this->assertSame(['days_reason' => 'Müddət niyə dəyişir? Səbəbini yazın.'], $this->refusal(fn () => $set(3, null)));
        $this->assertArrayHasKey('project', $this->refusal(fn () => $set(3, 'x', who: 'estimator')));
        $own = [$task->id => ChangeDays::difference($task, BigDecimal::of('140'), '2027-03-01', '2027-03-18')];
        $this->assertSame([$task->id => ['quantity' => '40.0000', 'starts' => 0, 'ends' => 6]], $own);
        $this->assertSame([true, false], [$set(3, 'Əlavə iş', $own), $set(3, 'Əlavə iş', $own)]);
        $this->assertSame([3, 'Əlavə iş', ['Dam örtüyü' => '140 01.03–18.03']], [$change->refresh()->days, $change->days_reason, $this->foreseen($change)]);
        $this->assertSame(["works.{$task->id}" => '“Dam örtüyü”: son gün ilk gündən əvvəl ola bilməz.'], $this->refusal(fn () => $set(3, 'Əlavə iş', [$task->id => ['quantity' => '40', 'starts' => 0, 'ends' => -10]])));
        $this->assertArrayHasKey('project', $this->refusal(fn () => $set(3, 'Əlavə iş', [999 => ['quantity' => '40', 'starts' => 0, 'ends' => 0]])));

        $this->changeForwarded($change);
        // The customer will read the days, and only the works can still be put right.
        $this->assertSame(['project' => 'Dəyişiklik № 1, vəziyyəti: “Şirkət rəhbərinin qərarı”. Bunu indi etmək olmaz.'], $this->refusal(fn () => $set(5, 'Əlavə iş', $own)));
        $this->assertTrue($set(null, null, [$task->id => ['quantity' => '40', 'starts' => 1, 'ends' => 4]]));
        $this->assertSame([3, ['Dam örtüyü' => '140 02.03–16.03']], [$change->refresh()->days, $this->foreseen($change)]);
        // Other rows, other works: what was written about them was about the former volume.
        $change->forceFill(['status' => 'counting'])->save();
        $this->changeRow($change, $line, '60');
        $this->assertSame([0, ['Dam örtüyü' => '160 01.03–18.03']], [$change->tasks()->count(), $this->foreseen($change)]);
    }

    // ---- who is told

    public function test_whoever_answers_for_the_works_is_told_that_the_schedule_has_changed(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $keeper = $this->people['storekeeper'];
        [$tiles, $doors] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('3', '10', more: ['name' => 'Qapı'])];
        $first = $this->inForce($tiles, '100', '2027-02-22', '2027-02-26', ['responsible_id' => $keeper->id]);
        $this->inForce($this->line('2', '100', more: ['name' => 'Boya']), '100', '2027-03-01', '2027-03-11', ['responsible_id' => $this->people['buyer']->id]);
        // It waits for the first one and has to begin soon.
        $this->after($this->inForce($doors, '10', '2027-02-27', '2027-03-01', ['responsible_id' => $this->people['foreman']->id]), $first)->assertSessionHasNoErrors();
        $soon = fn () => Notice::where('type', 'work_start')->where('notifiable_id', $this->people['foreman']->id)->get()->map(fn (Notice $notice) => $notice->data['text'])->implode('; ');
        $this->assertStringContainsString('Qapı (B01-003): 27.02.2027 tarixində başlamalıdır', $soon());
        $this->changeInForce($tiles, '40');
        $told = Notice::where('type', 'change_work')->get();
        // The foreman is told of the request itself and not once more of the work, and the buyer has nothing to do with these two.
        $this->assertSame([[$keeper->id], 'Dəyişiklik № 1 təsdiqlənib, iş qrafiki dəyişib: “Kafel” 22.02.2027 – 01.03.2027; “Qapı” 02.03.2027 – 03.03.2027'], [$told->pluck('notifiable_id')->all(), $told[0]->data['text']]);
        $this->assertSame(1, Notice::where('type', 'change_result')->where('notifiable_id', $this->people['foreman']->id)->count());
        // It does not begin within a week any more, and nobody is reminded of the former day.
        $this->assertSame('', $soon());
        $this->assertWarningsAreTrue();
        $this->switchTo($keeper)->get($told[0]->url())->assertOk();
        $this->assertFalse($keeper->hasRole(Role::Manager));
        $this->assertNotNull($told[0]->fresh()->read_at);
    }
}
