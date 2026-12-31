<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeTask;
use App\Models\EstimateLine;
use App\Models\Notice;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeDays;
use App\Support\Change\Changes;
use App\Support\Role;
use App\Support\Schedule\LineProgress;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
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
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $day = fn (string $volume) => ChangeDays::propose($this->going($task), BigDecimal::of($volume), (new Schedule($this->project))->now);
        // Ten working days for 100 m². A day that is only begun is a day.
        $this->assertSame([4, 1, 1, 0, 0, -1, -8, -9, 10], array_map($day, ['140', '110', '100.5', '100', '99', '90', '20', '0.5', '200']));

        // All of it was done long ago, and 40 m² more are asked for on a Saturday: that day, Monday, Tuesday and Wednesday.
        $this->travelTo('2027-03-10 17:00');
        $this->approve($this->reported([[$line, '100']]))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-20 09:00');
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->assertSame(['Dam örtüyü' => '140 01.03–24.03'], $this->foreseen($change));
        // On the last day of the plan nothing is over yet.
        $this->travelTo('2027-03-11 09:00');
        $this->assertSame(['Dam örtüyü' => '140 01.03–16.03'], $this->foreseen($change));
        // In force since the 20th, the forty go on at ten a day, whatever came before them: forty more take four days again, and with half of them two go.
        $this->travelTo('2027-03-20 09:00');
        $this->changeApproved($change);
        $this->assertSame([4, 8, -2, -4], array_map($day, ['180', '220', '120', '100']));
        $this->assertSame(['Dam örtüyü' => '180 01.03–29.03'], $this->foreseen($this->changeRow($this->changeAsked(), $line->refresh(), '40')));
    }

    /** Ten days for 100 m², all of them over, and nobody has begun. With 40 m² more it is four days longer and as late as it was. */
    public function test_a_work_that_nobody_has_begun_is_as_late_as_before(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-04-05 09:00');
        $look = fn () => [($work = $this->going($task))->state(), qty($work->lag()), $work->endsOn()->format('d.m')];
        $this->assertSame(['late', '100', '15.04'], $look());
        $this->changeApproved($this->changeRow($this->changeAsked(), $line, '40'));
        $this->assertSame(['140 01.03–16.03', ['late', '140', '20.04']], [$this->plan($task), $look()]);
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
        $this->assertSame([[], ['B01-001 Suvaq. Qrafikdə 500 m² iş var, yeni həcm isə 200 m². İşləri bölün.']], [$this->foreseen($change), $this->problemsOf($change)]);
        $problem = (new ChangeCheck($change))->problems()[0];
        $this->assertSame(['editsSchedule', route('changes.days', $change->id)], [$problem->right, $problem->url]);
        // The estimator has done his part, and the manager cannot go on yet.
        $this->changeCounted($change);
        $this->pressForward($change)->assertSessionHasErrors('project');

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
        // The foreman reads his new days in the notice about the request itself and gets no second one, and the buyer has nothing to do with these two.
        $this->assertSame([[$keeper->id], 'Dəyişiklik № 1 təsdiqlənib, iş qrafiki dəyişib: “Kafel” 22.02.2027 – 01.03.2027'], [$told->pluck('notifiable_id')->all(), $told[0]->data['text']]);
        $result = fn (string $who) => Notice::where('type', 'change_result')->where('notifiable_id', $this->people[$who]->id)->sole()->data['text'];
        $this->assertSame(['Dəyişiklik № 1: Təsdiqlənib. Qrafikdə sizin işləriniz: “Qapı” 02.03.2027 – 03.03.2027', 'Dəyişiklik № 1: Təsdiqlənib'], [$result('foreman'), $result('manager')]);
        // It does not begin within a week any more, and nobody is reminded of the former day.
        $this->assertSame('', $soon());
        $this->assertWarningsAreTrue();
        $this->switchTo($keeper)->get($told[0]->url())->assertOk();
        $this->assertFalse($keeper->hasRole(Role::Manager));
        $this->assertNotNull($told[0]->fresh()->read_at);
    }

    // ---- the page

    /** All that stands in the form of a page, as a browser would send it back. */
    private function formOf(string $page): array
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$page);
        $sent = [];
        foreach ((new DOMXPath($document))->query('//main//form[1]//input') as $input) {
            if ($input->getAttribute('type') !== 'radio' || $input->hasAttribute('checked')) {
                $sent[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));
            }
        }
        parse_str(implode('&', $sent), $form);

        return $form;
    }

    /** Opens the page, types something else into some of its boxes and presses the button. */
    private function typeDays(Change $change, array $typed = [], string $who = 'manager', ?string $seen = null, int $page = 1): TestResponse
    {
        $url = route('changes.days', [$change->id, ...$page > 1 ? ['sehife' => $page] : []]);
        $form = $this->formOf($this->switchTo($who)->get($url)->assertOk()->getContent());

        return $this->from($url)->post($url, [...array_replace_recursive($form, $typed), ...$seen ? ['version' => $seen] : []]);
    }

    /** @return array{0: ?string, 1: string, 2: string} which way, how many days and why, as they stand in the boxes */
    private function boxes(Change $change): array
    {
        $form = $this->formOf($this->switchTo('manager')->get(route('changes.days', $change->id))->assertOk()->getContent());

        return [$form['way'] ?? null, $form['days'], $form['days_reason']];
    }

    public function test_the_days_of_the_contract_are_typed_with_a_reason(): void
    {
        $line = $this->line('1', '500', more: ['sale_price' => '25']);
        $this->signed(['starts_on' => '2027-02-22']);
        $change = $this->changeRow($this->changeAsked(), $line, '40', '25');
        $url = route('changes.show', $change->id);
        $this->switchTo('manager')->get($url)->assertSee('href="'.route('changes.days', $change->id).'"', false);
        $this->assertSame(['same', '', ''], $this->boxes($change));
        $this->typeDays($change, ['way' => 'longer', 'days' => '3', 'days_reason' => 'Əlavə 40 m² vaxt aparır'])->assertSessionHasNoErrors()->assertRedirect("{$url}#mebleg");
        $page = $this->said($this->get($url)->assertSee('Müddət və işlər yazıldı. Müqavilə və qrafik yalnız təsdiqdən sonra dəyişəcək.'));
        $this->assertStringContainsString('200 000,00 AZN 201 000,00 AZN +1 000,00 AZN Son gün 30.06.2027 03.07.2027 +3 iş günü', $page);
        $this->assertStringContainsString('Müddət niyə dəyişir: Əlavə 40 m² vaxt aparır', $page);
        $this->assertSame(['longer', '3', 'Əlavə 40 m² vaxt aparır'], $this->boxes($change));
        $this->typeDays($change)->assertSessionHasNoErrors()->assertSessionHas('warning', 'Burada yazılanlar artıq belədir, heç nə dəyişmədi.');

        $day = function (array $typed) use ($change): string {
            $this->typeDays($change, $typed)->assertSessionHasNoErrors();
            preg_match('/Bu dəyişikliklə (\S+), (\S+ iş günü)/u', $this->said($this->get(route('changes.days', $change->id))), $found);

            return implode(' ', array_slice($found, 1));
        };
        $this->assertSame('06.07.2027 +5 iş günü', $day(['days' => '5']));
        $this->assertSame('26.06.2027 -3 iş günü', $day(['way' => 'shorter', 'days' => '3']));
        $this->assertSame(['shorter', '3', 'Əlavə 40 m² vaxt aparır'], $this->boxes($change));
        // The number that was there before is only left over, whoever chooses that nothing changes need not empty the box.
        $this->assertSame('', $day(['way' => 'same']));
        $this->assertSame([0, null], [$change->refresh()->days, $change->days_reason]);
    }

    /** A contract may end on a Sunday, and without any days it goes on ending then. */
    public function test_without_days_the_last_day_stays_even_if_it_is_a_sunday(): void
    {
        $line = $this->line('1', '500');
        $this->signed(['starts_on' => '2026-12-01', 'ends_on' => '2027-01-31']);
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->assertStringContainsString('Son gün 31.01.2027 31.01.2027 dəyişmir', $this->said($this->switchTo('manager')->get(route('changes.show', $change->id))));
        $this->typeDays($change, ['way' => 'longer', 'days' => '1', 'days_reason' => 'Yağış'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Son gün 31.01.2027 01.02.2027 +1 iş günü', $this->said($this->get(route('changes.show', $change->id))));
    }

    /** Five working days from the 16th are three more than the contract has. */
    public function test_the_form_offers_the_days_that_the_schedule_needs(): void
    {
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-12']);
        $task = $this->inForce($line = $this->line('1', '100', more: ['name' => 'Kafel']), '100', '2027-03-01', '2027-03-11');
        $change = $this->changeRow($this->changeAsked(), $line, '10');
        $told = 'İş qrafiki bu dəyişiklikdən sonra 16.03.2027 tarixində bitəcək. Bu, müqavilənin son günündən 3 iş günü gecdir.';
        // Until the 12th it still fits.
        $this->assertSame(['same', '', ''], $this->boxes($change));
        $this->get(route('changes.days', $change->id))->assertDontSee('İş qrafiki bu dəyişiklikdən sonra');
        $this->changeRow($change, $line, '40');
        $this->assertSame(['longer', '3', ''], $this->boxes($change));
        $this->get(route('changes.days', $change->id))->assertSee("{$told} Müddəti uzatmaq lazımdırsa, aşağıda yazın.");
        // It is only offered: somebody has to say why.
        $this->typeDays($change)->assertSessionHasErrors(['days_reason' => 'Müddət niyə dəyişir? Səbəbini yazın.']);
        $this->typeDays($change, ['days_reason' => 'Əlavə iş'])->assertSessionHasNoErrors();
        $this->assertSame([3, 'Əlavə iş'], [$change->refresh()->days, $change->days_reason]);
        $this->get(route('changes.days', $change->id))->assertDontSee('İş qrafiki bu dəyişiklikdən sonra');
        // Whoever does not want it, and has written something here, is not offered it again. That the schedule ends later is still said, here and on the page of the request.
        $this->typeDays($change, ['way' => 'same', 'works' => [$task->id => ['ends_on' => '2027-03-17']]])->assertSessionHasNoErrors();
        $this->assertSame(['same', '', ''], $this->boxes($change));
        $this->get(route('changes.days', $change->id))->assertSee('17.03.2027 tarixində bitəcək. Bu, müqavilənin son günündən 4 iş günü gecdir.');
        foreach (['manager', 'director'] as $who) {
            $this->switchTo($who)->get(route('changes.show', $change->id))->assertSee('Qrafik 17.03.2027 tarixində bitəcək, müqavilə isə 12.03.2027 tarixində bitir.');
        }
        $this->switchTo('foreman')->get(route('changes.show', $change->id))->assertDontSee('müqavilə isə');
    }

    public function test_the_form_of_the_days_says_what_is_missing_at_its_box(): void
    {
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-13']);
        $task = $this->inForce($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-11');
        $change = $this->changeRow($this->changeAsked(), $line, '10');
        $work = fn (array $typed) => ['works' => [$task->id => $typed]];
        foreach ([
            [['way' => null], ['way' => 'Müddət uzanır, qısalır, yoxsa dəyişmir? Seçin.']],
            [['way' => 'longer', 'days' => '', 'days_reason' => ''], ['days' => 'Neçə iş günü? Yazın.', 'days_reason' => 'Müddət niyə dəyişir? Səbəbini yazın.']],
            [['way' => 'longer', 'days' => 'üç', 'days_reason' => 'x'], ['days' => 'Gün sayını tam rəqəmlə yazın.']],
            [['way' => 'longer', 'days' => '0', 'days_reason' => 'x'], ['days' => 'Gün sayını 1-dən başlayaraq yazın.']],
            [['way' => 'longer', 'days' => '1001', 'days_reason' => 'x'], ['days' => 'Ən çox 1000 iş günü yazmaq olar.']],
            [['way' => 'same', 'days' => '3'], ['days' => 'Müddət dəyişmirsə, bu xananı boşaldın. Dəyişirsə, “Uzanır” və ya “Qısalır” seçin.']],
            [['way' => 'shorter', 'days' => '30', 'days_reason' => 'x'], ['days' => 'Müqavilənin son günü ilk günündən (22.02.2027) əvvəl ola bilməz.']],
            [['way' => 'longer', 'days' => '3', 'days_reason' => str_repeat('a', 301)], ['days_reason']],
            [$work(['quantity' => '']), ["works.{$task->id}.quantity" => 'Həcmi yazın. İş lazım deyilsə, 0 yazın.']],
            [$work(['quantity' => 'yüz']), ["works.{$task->id}.quantity" => 'Rəqəm yazın. Məsələn: 12,5']],
            [$work(['quantity' => '111']), ["works.{$task->id}.quantity" => 'Mövqenin yeni həcmi: 110 m². İşə bundan çox yazmaq olmaz.']],
            [$work(['starts_on' => '']), ["works.{$task->id}.starts_on" => 'İş nə vaxt başlayır? Yazın.']],
            [$work(['ends_on' => '2027-02-27']), ["works.{$task->id}.ends_on" => 'İş başlamazdan əvvəl bitə bilməz.']],
            [$work(['ends_on' => '2027-03-14']), ["works.{$task->id}.ends_on" => 'Bazar günü iş günü deyil. Başqa gün seçin.']],
            [$work(['ends_on' => '2207-03-12']), ["works.{$task->id}.ends_on" => 'İli düzgün yazın.']],
        ] as [$typed, $wrong]) {
            $this->typeDays($change, $typed)->assertRedirect(route('changes.days', $change->id))->assertSessionHasErrors($wrong);
        }
        $this->assertSame([0, 0], [$change->refresh()->days, $change->tasks()->count()]);
        // What was typed comes back, right and wrong.
        $this->typeDays($change, ['way' => 'longer', 'days' => '12', 'days_reason' => 'Yağış', ...$work(['quantity' => '105', 'ends_on' => '2027-03-14'])]);
        $page = $this->get(route('changes.days', $change->id))->assertSee('Bazar günü iş günü deyil. Başqa gün seçin.')->assertSee('Qırmızı xanaları düzəldin.');
        $form = $this->formOf($page->getContent());
        $this->assertSame(['longer', '12', 'Yağış', ['quantity' => '105', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-14']], [$form['way'], $form['days'], $form['days_reason'], $form['works'][$task->id]]);
    }

    /** The example of the task on the page: 100 m² until 11.03 become 140 until 16.03, and the work that waits for it goes from 12–15.03 to 17–19.03. */
    public function test_the_page_shows_the_works_as_they_will_be(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint, $doors] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya']), $this->line('3', '10', more: ['name' => 'Qapı'])];
        [$first, $second, $other] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '60', '2027-03-12', '2027-03-15'), $this->inForce($doors, '10', '2027-03-01', '2027-03-06')];
        $this->after($second, $first)->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $tiles, '40');
        $form = $this->formOf($this->switchTo('manager')->get($url = route('changes.days', $change->id))->assertOk()->getContent());
        $this->assertSame([$first->id => ['quantity' => '140', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-16']], $form['works']);
        $page = $this->said($this->get($url));
        $this->assertStringContainsString('Kafel B01-001 . Mövqenin yeni həcmi: 140 m² İndiki plan: 100 m², 01.03.2027 – 11.03.2027', $page);
        $this->assertStringContainsString('Boya B01-002 12.03.2027 – 15.03.2027 17.03.2027 – 19.03.2027', $page);
        $this->assertStringNotContainsString('Qapı', $page);
        // Nobody has changed anything: nothing is written, and the work goes on following its line.
        $this->typeDays($change)->assertSessionHasNoErrors()->assertSessionHas('warning')->assertRedirect(route('changes.show', $change->id).'#isler');
        $this->assertSame(0, $change->tasks()->count());

        // Everybody who sees requests reads the same, and only those who write it get the button.
        $row = 'Kafel B01-001 100 m², 01.03.2027 – 11.03.2027 140 m², 01.03.2027 – 16.03.2027 Boya B01-002 Başqa işi gözləyir, ona görə sürüşür 60 m², 12.03.2027 – 15.03.2027 60 m², 17.03.2027 – 19.03.2027';
        foreach (['director' => true, 'manager' => true, 'estimator' => false, 'foreman' => false, 'finance' => false] as $who => $writes) {
            $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk();
            $this->assertStringContainsString($row, $this->said($page), $who);
            $this->assertSame($writes, str_contains($page->getContent(), $url), $who);
        }

        // Longer than the system thinks, and the other one goes with it.
        $this->typeDays($change, ['works' => [$first->id => ['ends_on' => '2027-03-18']]])->assertSessionHasNoErrors()->assertRedirect(route('changes.show', $change->id).'#isler');
        $this->assertSame(['Kafel' => '140 01.03–18.03', 'Boya' => '60 19.03–22.03'], $this->foreseen($change));
        $this->assertStringContainsString('60 m², 19.03.2027 – 22.03.2027', $this->said($this->get(route('changes.show', $change->id))->assertSee('Müddət və işlər yazıldı.')));
        // As the system counts it again: then nothing is kept of it.
        $this->typeDays($change, ['works' => [$first->id => ['ends_on' => '2027-03-16']]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(0, $change->tasks()->count());
        // The work can also stay as it is, although its line grows.
        $this->typeDays($change, ['works' => [$first->id => ['quantity' => '100', 'ends_on' => '2027-03-11']]])->assertSessionHasNoErrors();
        $this->assertSame([[], 1], [$this->foreseen($change), $change->tasks()->count()]);

        // In force it is what came into force with it, whatever happens to the works later.
        $this->typeDays($change, ['works' => [$first->id => ['quantity' => '140', 'ends_on' => '2027-03-16']]])->assertSessionHasNoErrors();
        $this->changeApproved($change);
        $this->changeInForce($tiles->refresh(), '30');
        $page = $this->switchTo('foreman')->get(route('changes.show', $change->id))->assertSeeInOrder(['İş qrafikində dəyişənlər', 'Əvvəl', 'Oldu']);
        $this->assertStringContainsString('Kafel B01-001 100 m², 01.03.2027 – 11.03.2027 140 m², 01.03.2027 – 16.03.2027 Boya B01-002 60 m², 12.03.2027 – 15.03.2027 60 m², 17.03.2027 – 19.03.2027', $this->said($page));
        $this->assertStringNotContainsString('Müddət və işlər', $this->said($this->switchTo('manager')->get(route('changes.show', $change->id))));
        $this->get($url)->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Sorğunun vəziyyəti: “Təsdiqlənib”. Onu indi dəyişmək olmaz.');
    }

    /** 500 m² in two works, and only 200 of them are left. */
    public function test_the_manager_divides_the_volume_on_the_page(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->line('1', '500', more: ['name' => 'Suvaq']);
        [$first, $second] = [$this->planned($line, '300', '2027-03-01', '2027-03-06', ['title' => 'Birinci mərtəbə']), $this->planned($line, '200', '2027-03-08', '2027-03-11', ['title' => 'İkinci mərtəbə'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $line, '-300');
        [$show, $url] = [route('changes.show', $change->id), route('changes.days', $change->id)];
        $this->switchTo('manager')->get($show)->assertSee('<a href="'.$url.'">B01-001 Suvaq. Qrafikdə 500 m² iş var, yeni həcm isə 200 m². İşləri bölün.</a>', false);
        // The estimator reads it too, but it is not for him to write.
        $this->switchTo('estimator')->get($show)->assertSee('İşləri bölün.')->assertDontSee($url);
        $page = $this->said($this->switchTo('manager')->get($url));
        $this->assertStringContainsString('B01-001 Suvaq Mövqenin yeni həcmi: 200 m². Onun 2 işi var, cəmi 500 m². 300 m² artıqdır: yeni həcmi işlər arasında özünüz bölün.', $page);
        $volumes = fn (string $one, string $two) => ['works' => [$first->id => ['quantity' => $one], $second->id => ['quantity' => $two]]];
        $this->typeDays($change, $volumes('150', '80'))->assertSessionHasErrors(["works.{$first->id}.quantity" => 'İşlərin cəmi: 230 m², mövqenin yeni həcmi: 200 m². 30 m² azaldın.']);
        // Nought: that one leaves the schedule, and nobody asks for its days.
        $typed = $volumes('200', '0');
        $typed['works'][$second->id] += ['starts_on' => '', 'ends_on' => ''];
        $typed['works'][$first->id]['ends_on'] = '2027-03-04';
        $this->typeDays($change, $typed)->assertSessionHasNoErrors()->assertRedirect("{$show}#isler");
        $this->assertSame([['Birinci mərtəbə' => '200 01.03–04.03', 'İkinci mərtəbə' => null], []], [$this->foreseen($change), $this->problemsOf($change)]);
        $this->assertStringContainsString('İkinci mərtəbə B01-001 200 m², 08.03.2027 – 11.03.2027 qrafikdən çıxacaq', $this->said($this->get($show)));
        $this->assertSame(['quantity' => '0', 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-11'], $this->formOf($this->get($url)->getContent())['works'][$second->id]);
        // More than there is work for: that is said, but it is no mistake.
        $this->changeRow($change, $line, '40');
        $this->switchTo('manager');
        $this->assertStringContainsString('Mövqenin yeni həcmi: 540 m². Onun 2 işi var, cəmi 500 m². 40 m² hələ heç bir işə yazılmayıb: onu işlər arasında bölün.', $this->said($this->get($url)));
    }

    /** With a line that is taken out its works go by themselves. What somebody else has written about a work of the request goes too, and the page says so before. */
    public function test_the_page_says_which_works_and_which_edits_go(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya'])];
        [$first, $second] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '60', '2027-03-12', '2027-03-15')];
        $this->put(route('schedule.edit', $first->id), [...$this->scheduleForm($tiles, '100', '2027-03-03', '2027-03-13'), 'version' => $this->versionOf(route('schedule.edit', $first->id))])->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $tiles, '40'), $paint, isOut: true);
        $edits = 'Bu işlərin təsdiq gözləyən başqa düzəlişləri var: “Kafel”. Dəyişiklik təsdiqlənəndə həmin düzəlişlər silinəcək.';
        $this->switchTo('manager')->get(route('changes.show', $change->id))->assertSee($edits)->assertSee('qrafikdən çıxacaq');
        $page = $this->get(route('changes.days', $change->id))->assertSee($edits)->assertSee('Smetadan çıxan mövqelərin işləri qrafikdən özü çıxacaq: “Boya”.');
        $this->assertSame([$first->id], array_keys($this->formOf($page->getContent())['works']));
    }

    public function test_what_the_page_says_when_no_work_changes(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->line('1', '100');
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $url = route('changes.days', $change->id);
        // Nobody has approved a schedule yet: the days of the contract can be written all the same.
        $this->planned($line, '100', '2027-03-01', '2027-03-11');
        $this->switchTo('manager')->get($url)->assertSee('İş qrafiki hələ təsdiqlənməyib, ona görə bu dəyişiklik ona toxunmayacaq.')->assertSee('Neçə iş günü?')->assertDontSee('Yeni həcm və son gün');
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->get($url)->assertSee('Yeni həcm və son gün indiki sürətlə hesablanıb.');
        // A new line has no work yet, and its time is in none of these numbers.
        $new = $this->changeNew($this->changeAsked(), 'Qapı', '2', '150')->change;
        $this->switchTo('manager')->get(route('changes.days', $new->id))->assertSee('Bu sorğunun mövqeləri üzrə qrafikdə dəyişən iş yoxdur.')->assertSee('Yeni mövqelər hələ qrafikdə yoxdur və onların vaxtı burada hesablanmayıb: 1.');
        // Once it is with the director, the days stay as they are and the works can still be put right.
        $this->changeForwarded($change);
        $page = $this->switchTo('manager')->get($url)->assertDontSee('Neçə iş günü?')->assertSee('Sorğunun hesabı bitib, ona görə müddət burada dəyişmir.');
        $this->typeDays($change, ['works' => [array_key_first($this->formOf($page->getContent())['works']) => ['ends_on' => '2027-03-20']]])->assertSessionHasNoErrors();
        $this->assertSame([0, ['Dam örtüyü' => '140 01.03–20.03'], 'deciding'], [$change->refresh()->days, $this->foreseen($change), $change->status]);
        $this->changeForwarded($new);
        $this->switchTo('manager')->get(route('changes.days', $new->id))->assertDontSee('Yadda saxla');
    }

    /** The manager reads the form while a colleague writes, and presses the button twice. */
    public function test_the_days_and_the_works_are_written_by_two_people(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $doors] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('3', '10', more: ['name' => 'Qapı'])];
        [$task, $other] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($doors, '10', '2027-03-01', '2027-03-06')];
        $change = $this->changeRow($this->changeAsked(), $tiles, '40');
        $url = route('changes.days', $change->id);
        $seen = $this->switchTo('manager')->versionOf($url);
        // Another work and another request do not matter.
        $this->changeInForce($doors, '5');
        $this->assertSame($seen, $this->switchTo('manager')->versionOf($url));
        $mine = ['way' => 'longer', 'days' => '3', 'days_reason' => 'Əlavə iş', 'works' => [$task->id => ['ends_on' => '2027-03-18']]];
        $this->typeDays($change, $mine, seen: $seen)->assertSessionHasNoErrors();
        // The same once more from the same page: that is no colleague.
        $this->typeDays($change, $mine, seen: $seen)->assertSessionHasNoErrors()->assertSessionHas('warning', 'Burada yazılanlar artıq belədir, heç nə dəyişmədi.');
        $this->typeDays($change, ['days' => '5'], 'director', $seen)->assertRedirect($url)->assertSessionHasErrors(['project' => 'Siz yazarkən bu sorğu və ya iş qrafiki dəyişib. Yeni rəqəmlərə baxın və yenidən saxlayın.']);
        $this->assertSame(3, $change->refresh()->days);
        // The page says so and keeps what was typed. The next press is about what stands there now.
        $page = $this->from($url)->followingRedirects()->post($url, [...$mine, 'days' => '5', 'version' => $seen, 'works' => [$task->id => ['quantity' => '140', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-18']]]);
        $this->assertSame('5', ($form = $this->formOf($page->assertSee('Siz yazarkən bu sorğu və ya iş qrafiki dəyişib.')->getContent()))['days']);
        $this->post($url, $form)->assertSessionHasNoErrors();
        $this->assertSame(5, $change->refresh()->days);
        // The volume of its line is another one now, so what was foreseen for the work is too.
        $seen = $this->versionOf($url);
        $this->changeRow($change, $tiles, '50');
        $this->typeDays($change, ['works' => [$task->id => ['ends_on' => '2027-03-19']]], seen: $seen)->assertSessionHasErrors('project');
    }

    /** The manager types the days, and meanwhile the director lets the request go on. From then on the days stay, but nobody may find that out by chance. */
    public function test_days_that_come_too_late_are_not_lost_in_silence(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($tiles = $this->line('1', '100', more: ['name' => 'Kafel']), '100', '2027-03-01', '2027-03-11');
        $change = $this->changeRow($this->changeAsked(), $tiles, '40');
        $url = route('changes.days', $change->id);
        $form = $this->formOf($this->switchTo('manager')->get($url)->getContent());
        $this->changeForwarded($change);
        $mine = [...$form, 'way' => 'longer', 'days' => '5', 'days_reason' => 'Əlavə iş', 'works' => [$task->id => ['quantity' => '140', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-18']]];
        $page = $this->switchTo('manager')->from($url)->followingRedirects()->post($url, $mine);
        $page->assertSee('Siz yazarkən bu sorğunun hesabı bitib, ona görə heç nə saxlanılmadı. Müddəti (+5 iş günü) dəyişmək üçün sorğunu yenidən hesablamağa qaytarın. İşləri aşağıda yoxlayıb saxlaya bilərsiniz.');
        $this->assertSame([0, 0], [$change->refresh()->days, $change->tasks()->count()]);
        // What was typed about the work is still there, and can be written: the works are put right until the decision.
        $again = $this->formOf($page->getContent());
        $this->assertSame(['2027-03-18', false], [$again['works'][$task->id]['ends_on'], isset($again['way'])]);
        $this->post($url, $again)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([0, 1], [$change->refresh()->days, $change->tasks()->count()]);

        // Whoever has left the days as they are loses nothing.
        $this->post($url, [...$form, 'way' => 'same', 'days' => '', 'version' => $this->versionOf($url), 'works' => [$task->id => ['quantity' => '140', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-17']]])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_a_long_list_of_works_is_put_right_page_by_page(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        for ($seq = 1; $seq <= 53; $seq++) {
            $this->planned($this->line((string) $seq, '100', more: ['name' => "İş növü {$seq}"]), '100', '2027-03-01', '2027-03-11');
        }
        $this->approveSchedule()->assertSessionHasNoErrors();
        $change = $this->changeAsked();
        foreach (EstimateLine::with(['site', 'estimate'])->orderBy('id')->get() as $line) {
            $this->changeRow($change, $line, '40');
        }
        $url = route('changes.days', $change->id);
        $works = fn (int $page) => array_keys($this->formOf($this->switchTo('manager')->get("{$url}?sehife={$page}")->getContent())['works']);
        [$one, $two] = [$works(1), $works(2)];
        $this->assertSame([50, 3], [count($one), count($two)]);
        // Whatever is pressed, what was typed is kept first.
        $this->typeDays($change, ['action' => 'next', 'works' => [$one[0] => ['ends_on' => '2027-03-20']]])->assertSessionHasNoErrors()->assertRedirect("{$url}?sehife=2");
        $this->get("{$url}?sehife=2")->assertSee('Müddəti birinci səhifədə yazmaq olar.')->assertDontSee('Neçə iş günü?')->assertSee('method="post" action="'.$url.'?sehife=2"', false);
        $this->typeDays($change, ['action' => 'back', 'works' => [$two[2] => ['quantity' => '0']]], page: 2)->assertSessionHasNoErrors()->assertRedirect($url);
        $this->assertSame([$one[0], $two[2]], $change->tasks()->pluck('task_id')->all());
        $this->typeDays($change, ['way' => 'longer', 'days' => '2', 'days_reason' => 'Əlavə iş'])->assertSessionHasNoErrors();
        $this->assertSame([2, 2], [$change->refresh()->days, $change->tasks()->count()]);
        $this->typeDays($change, ['works' => [$two[0] => ['quantity' => 'on']]], page: 2)->assertRedirect("{$url}?sehife=2")->assertSessionHasErrors("works.{$two[0]}.quantity");
        // Many works, and no more questions to the database than for a few.
        $asked = function (string $url): int {
            $this->switchTo('manager');
            $count = 0;
            DB::listen(function () use (&$count): void {
                $count++;
            });
            $this->get($url)->assertOk();

            return $count;
        };
        $asked($url);
        $many = $asked($url);
        $change->lines()->whereNotIn('estimate_line_id', EstimateLine::whereIn('seq', ['1', '2', '3'])->pluck('id'))->delete();
        $this->assertSame($asked($url), $many);
        $this->get(route('changes.show', $change->id))->assertOk();
    }

    /** The manager was about to approve a schedule that ends after the contract, and has opened a request for the days that are missing. The estimator has nothing to count in it yet. */
    public function test_a_request_opened_from_the_schedule_is_about_the_days(): void
    {
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-13']);
        $this->planned($line = $this->line('1', '100'), '100', '2027-03-01', '2027-03-16');
        $change = $this->changeAsked(who: 'manager');
        $change->forceFill(['source' => 'schedule'])->save();
        $turn = function (string $who) use ($change): array {
            $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
            preg_match_all('~<(?:a|button|summary) class="btn"[^>]*>([^<]+)<~', Str::between($page, '<main', '</main>'), $buttons);
            preg_match('~<p class="note">([^<]+)</p>~', $page, $text);

            return [$text[1], $buttons[1]];
        };
        $mine = ['Növbə sizdədir: müqavilənin müddəti neçə iş günü dəyişməlidir? Yazın.', ['Müddət və işlər']];
        $theirs = ["Layihə rəhbəri müddəti yazır: {$this->people['manager']->full_name}.", []];
        // The director may write them as well.
        $both = ["{$theirs[0]} Siz də yaza bilərsiniz.", $mine[1]];
        $this->assertSame([$mine, $both, $theirs, $theirs, $theirs], array_map($turn, ['manager', 'director', 'estimator', 'foreman', 'finance']));
        $this->assertSame(['longer', '2', ''], $this->boxes($change));
        $this->typeDays($change, ['days_reason' => 'Qrafik uzanır'])->assertSessionHasNoErrors();
        // Now they stand there, and there is nothing to count: the manager goes on with it.
        $checks = "Layihə rəhbəri yoxlayır: {$this->people['manager']->full_name}.";
        $this->assertSame([['Növbə sizdədir: hesabı yoxlayın və şirkət rəhbərinə göndərin.', ['Rəhbərə göndər']], [$checks, []], [$checks, []]], array_map($turn, ['manager', 'estimator', 'foreman']));
        // Do these days cost anything? Then it is counted like every other.
        $this->changeRow($change, $line, '5');
        $this->assertSame(['Növbə sizdədir: hesabı yoxlayın, sonra “Hesab hazırdır” düyməsini basın.', ['Hesab hazırdır']], $turn('estimator'));
        $this->assertSame([], $turn('manager')[1]);
    }

    /** The plan in force ends on 24.03, the manager has shortened it to 17.03 and asks for the days that are still missing: the contract ends on 13.03. The form speaks of the schedule that is about to be approved, as the request does. */
    public function test_a_schedule_that_gets_shorter_needs_only_the_days_that_are_missing(): void
    {
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-13']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya'])];
        $task = $this->inForce($tiles, '100', '2027-03-01', '2027-03-24');
        $url = route('schedule.edit', $task->id);
        $this->switchTo('manager')->put($url, [...$this->scheduleForm($tiles, '100', '2027-03-01', '2027-03-17'), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $change = $this->changeAsked(who: 'manager');
        $change->forceFill(['source' => 'schedule'])->save();
        $this->assertSame(['longer', '3', ''], $this->boxes($change));
        $this->get(route('changes.days', $change->id))->assertSee('17.03.2027 tarixində bitəcək')->assertDontSee('24.03.2027 tarixində bitəcək');
        // A work that the request itself moves ends as the request says, whatever waits: 125 m² at the speed of the plan in force.
        $this->changeRow($change, $tiles, '25');
        $this->assertSame(['Kafel' => '125 01.03–31.03'], $this->foreseen($change));
        $this->assertSame(['longer', '15', ''], $this->boxes($change));
    }

    /** 100 m² until the 11th at 10 m² a day, and the paint after them until the 15th, when the contract ends. All 105 m² are laid on the 10th: there is nothing left to wait for. */
    public function test_what_is_done_already_takes_no_day(): void
    {
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-15']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel', 'kind' => 'work']), $this->line('2', '60', more: ['name' => 'Boya', 'kind' => 'work'])];
        $first = $this->inForce($tiles, '100', '2027-03-01', '2027-03-11');
        $second = $this->inForce($paint, '60', '2027-03-12', '2027-03-15');
        $this->after($second, $first)->assertSessionHasNoErrors();
        $this->travelTo('2027-03-10 17:00');
        $this->approve($this->reported([[$tiles, '105']]))->assertSessionHasNoErrors();
        // A week later the days of the plan are over, and still nothing is left to do.
        $this->travelTo('2027-03-18 09:00');
        $change = $this->changeRow($this->changeAsked(), $tiles, '5');
        $this->assertSame(['Kafel' => '105 01.03–11.03'], $this->foreseen($change));
        $this->assertSame(['same', '', ''], $this->boxes($change));
        $page = $this->said($this->get(route('changes.days', $change->id)));
        $this->assertStringContainsString('Görülüb: 105 m²', $page);
        $this->assertStringNotContainsString('gecdir', $page);
        // Of 40 more 30 are done, and one of them waits for the manager still: what is left takes a day, and that is today.
        $this->travelTo('2027-03-17 17:00');
        $this->approve($this->reported([[$tiles, '24']]))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-18 09:00');
        $this->reported([[$tiles, '1']]);
        $this->changeRow($change, $tiles, '40');
        $this->assertSame('140 01.03–18.03', $this->foreseen($change)['Kafel']);
        $this->assertStringContainsString('Görülüb: 130 m²', $this->said($this->switchTo('manager')->get(route('changes.days', $change->id))));
        // In force: the work has its volume and its days, and the painter begins when it was planned.
        $this->changeRow($change, $tiles, '30');
        $this->changeApproved($change);
        $this->assertSame(['130 01.03–11.03', '60 12.03–15.03'], [$this->plan($first), $this->plan($second)]);
        $this->assertTrue($this->going($first)->isReported());
    }

    /** 10 m² a day, and a week later only 20 of 100 are laid. One m² more does not make up for that: only whoever writes other days himself lets the work begin anew. */
    public function test_a_change_does_not_make_up_for_what_a_work_is_behind(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel', 'kind' => 'work']), $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work'])];
        [$first, $second] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '100', '2027-03-01', '2027-03-11')];
        $this->travelTo('2027-03-02 17:00');
        $this->approve($this->reported([[$tiles, '20'], [$paint, '20']]))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-09 09:00');
        $look = fn (ScheduleTask $task) => [($work = $this->going($task))->state(), $work->daysBehind(), $work->endsOn()->format('d.m')];
        $this->assertSame([['behind', 5, '17.03'], ['behind', 5, '17.03']], [$look($first), $look($second)]);
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $tiles, '1'), $paint, '1');
        // The manager writes that the paint will be ready on the 13th all the same.
        $this->changeDays($change, 0, [$second->id => ['101', '01.03.2027', '13.03.2027']]);
        $this->changeApproved($change);
        $this->assertSame(['101 01.03–12.03', '101 01.03–13.03'], [$this->plan($first), $this->plan($second)]);
        $this->assertSame([['behind', 5, '18.03'], ['working', 0, '13.03']], [$look($first), $look($second)]);
        $this->assertStringContainsString('Plandan geri qalan iş 1', $this->said($this->switchTo('manager')->get(route('schedule', $this->project->id))));
        $this->assertWarningsAreTrue();
    }

    /** The plan has ended on the 11th, 60 of 100 m² are laid by the 17th, and 40 m² more are agreed on: at 10 m² a day the 80 that are left take eight days from the 18th. */
    public function test_a_late_work_goes_no_faster_after_a_change(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($line = $this->line('1', '100', more: ['kind' => 'work']), '100', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-03-17 17:00');
        $this->approve($this->reported([[$line, '60']]))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-18 09:00');
        $look = fn () => [($work = $this->going($task))->state(), qty($work->lag()), $work->endsOn()->format('d.m')];
        $this->assertSame(['late', '40', '22.03'], $look());
        $this->changeApproved($this->changeRow($this->changeAsked(), $line, '40'));
        $this->assertSame(['140 01.03–22.03', ['behind', '40', '26.03']], [$this->plan($task), $look()]);
        // Less is agreed on, and nothing is left but what is missing.
        $this->changeApproved($this->changeRow($this->changeAsked(), $line, '-60'));
        $this->assertSame(['80 01.03–12.03', ['late', '20', '20.03']], [$this->plan($task), $look()]);
    }

    /** The paint waits for the tiles. Somebody has written that the tiles end on the 17th, so the paint is to begin on the 18th, and both wait for an approval. Meanwhile changes of the paint come into force. */
    public function test_a_work_goes_on_waiting_for_an_edit_that_nobody_has_approved(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel', 'kind' => 'work']), $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work'])];
        [$first, $second] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '100', '2027-03-12', '2027-03-23')];
        $this->after($second, $first)->assertSessionHasNoErrors();
        $url = route('schedule.edit', $first->id);
        $this->switchTo('manager')->put($url, [...$this->scheduleForm($tiles, '100', '2027-03-01', '2027-03-17'), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame('100 18.03–29.03', $this->wanted($second));
        // As many days as before, and then one more.
        foreach ([['-5', '95 12.03–23.03', '95 18.03–29.03'], ['5', '100 12.03–24.03', '100 18.03–30.03']] as [$more, $plan, $wanted]) {
            $this->changeApproved($this->changeRow($this->changeAsked(), $paint->refresh(), $more));
            $this->assertSame([$plan, $wanted], [$this->plan($second), $this->wanted($second)], $more);
        }
        $this->approveSchedule('Kafel uzanır')->assertSessionHasNoErrors();
        $this->assertSame(['100 01.03–17.03', '100 18.03–30.03'], [$this->plan($first), $this->plan($second)]);
    }

    /** Two works share a line. The request leaves the first one less than is done already, so the rest of that belongs to the second: it has begun, and nothing holds it up any more. */
    public function test_a_work_that_has_begun_by_the_new_division_waits_for_no_edit(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel', 'kind' => 'work']), $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work'])];
        $before = $this->inForce($tiles, '100', '2027-03-01', '2027-03-06');
        [$first, $second] = [$this->inForce($paint, '50', '2027-03-01', '2027-03-06', ['title' => 'Boya, giriş']), $this->inForce($paint, '50', '2027-03-08', '2027-03-13', ['title' => 'Boya, zal'])];
        $this->after($second, $before)->assertSessionHasNoErrors();
        $url = route('schedule.edit', $before->id);
        $this->switchTo('manager')->put($url, [...$this->scheduleForm($tiles, '100', '2027-03-01', '2027-03-17'), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 09:00');
        $this->approve($this->reported([[$paint, '40']]))->assertSessionHasNoErrors();
        $this->assertSame([false, '50 18.03–24.03'], [$this->going($second)->hasBegun(), $this->wanted($second)]);
        $this->changeApproved($this->changeDays($this->changeRow($this->changeAsked(), $paint, '10'), 0, [$first->id => ['30', '2027-03-01', '2027-03-06'], $second->id => ['80', '2027-03-08', '2027-03-20']]));
        $this->assertSame([true, '80 08.03–20.03', null], [$this->going($second)->hasBegun(), $this->plan($second), $this->wanted($second)]);
        $this->assertSame('100 01.03–17.03', $this->wanted($before));
    }

    /** A line was taken out before the contract was signed, and its work still stands in the schedule. A request brings the line back, and its work with it. */
    public function test_the_work_of_a_line_that_comes_back_counts_again(): void
    {
        [$tiles, $paint] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya'])];
        $this->inForce($tiles, '100', '2027-03-08', '2027-03-18');
        $this->inForce($paint, '60', '2027-03-01', '2027-03-04');
        $tiles->forceFill(['removed_in' => $tiles->estimate_id])->save();
        $this->signed(['starts_on' => '2027-02-22', 'ends_on' => '2027-03-15', 'amount' => '1320']);
        $change = $this->changeRow($this->changeAsked(), $paint, '1');
        $this->assertSame(0, (new ChangeCheck($change->fresh()))->days()->contractDays());
        $new = 'Yeni mövqelər hələ qrafikdə yoxdur';
        $this->changeRow($change, $tiles->refresh(), '100', '22');
        $this->assertSame(3, (new ChangeCheck($change->fresh()))->days()->contractDays());
        $this->switchTo('manager')->get(route('changes.days', $change->id))->assertSee('18.03.2027 tarixində bitəcək')->assertDontSee($new);
        // Of a line that is quite new there is no work yet.
        $this->changeNew($change, 'Qapı', '4', '80', ['unit' => 'ədəd']);
        $this->switchTo('manager')->get(route('changes.days', $change->id))->assertSee("{$new} və onların vaxtı burada hesablanmayıb: 1.");
    }

    /** The director has the page open, and meanwhile the manager writes other days for the same work. They would go with the approval, so the director looks at the page once more. */
    public function test_an_edit_that_would_go_is_seen_by_the_director_first(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $task = $this->inForce($tiles = $this->line('1', '100', more: ['name' => 'Kafel']), '100', '2027-03-01', '2027-03-11');
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $tiles, '40'));
        $seen = fn () => (new ChangeCheck($change->fresh()))->mark();
        $edit = function (string $to) use ($task, $tiles) {
            $url = route('schedule.edit', $task->id);
            $this->switchTo('manager')->put($url, [...$this->scheduleForm($tiles, '100', '2027-03-08', $to), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        };
        $approve = fn (string $mark) => $this->switchTo('director')->from(route('changes.show', $change->id))->post(route('changes.approve', $change->id), ['version' => $mark]);
        $mark = $seen();
        $edit('2027-03-18');
        $approve($mark)->assertSessionHasErrors();
        $this->assertSame(['deciding', '100 08.03–18.03'], [$change->refresh()->status, $this->wanted($task)]);
        $this->get(route('changes.show', $change->id))->assertSee('Bu işlərin təsdiq gözləyən başqa düzəlişləri var: “Kafel”.');
        // Other days of the same edit are another thing to look at.
        $mark = $seen();
        $edit('2027-03-20');
        $approve($mark)->assertSessionHasErrors();
        $approve($seen())->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['approved', null, '140 01.03–16.03'], [$change->refresh()->status, $this->wanted($task), $this->plan($task)]);
    }

    /** Two requests one after the other, and somebody who has not looked in between: each of them is told of by itself. */
    public function test_a_second_request_does_not_take_the_place_of_what_nobody_has_read_yet(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$keeper, $buyer] = [$this->people['storekeeper'], $this->people['buyer']];
        [$tiles, $doors] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('3', '10', more: ['name' => 'Qapı'])];
        $this->inForce($tiles, '100', '2027-02-22', '2027-02-26', ['responsible_id' => $keeper->id]);
        $this->inForce($doors, '10', '2027-03-08', '2027-03-10', ['responsible_id' => $buyer->id]);
        [$first, $second] = [$this->changeInForce($tiles, '40'), $this->changeInForce($doors, '10')];
        $told = fn (User $who) => Notice::where('type', 'change_work')->where('notifiable_id', $who->id)->whereNull('read_at')->pluck('subject')->all();
        $this->assertSame([["schedule:{$this->project->id}/{$first->id}"], ["schedule:{$this->project->id}/{$second->id}"]], [$told($keeper), $told($buyer)]);
        $this->changeInForce($tiles, '20');
        $this->assertCount(2, $told($keeper));
        // One look at the schedule is enough for all of them.
        $notice = Notice::where('type', 'change_work')->where('notifiable_id', $keeper->id)->first();
        $this->assertSame(route('schedule', $this->project->id), $notice->url());
        $this->switchTo($keeper)->get($notice->url())->assertOk();
        $this->assertSame([[], 1], [$told($keeper), count($told($buyer))]);
    }

    /** A new work or new days that nobody has approved yet: they wait for the tiles as well, and move with them as if the manager had made the tiles longer. */
    public function test_works_and_edits_that_wait_for_approval_do_not_begin_before_what_they_wait_for(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$tiles, $paint, $door] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '60', more: ['name' => 'Boya']), $this->line('3', '4', more: ['name' => 'Qapı'])];
        [$first, $second] = [$this->inForce($tiles, '100', '2027-03-01', '2027-03-11'), $this->inForce($door, '4', '2027-03-29', '2027-03-31')];
        $new = $this->planned($paint, '60', '2027-03-12', '2027-03-15');
        $this->after($new, $first)->assertSessionHasNoErrors();
        $this->after($second, $first)->assertSessionHasNoErrors();
        // The doors can come earlier: right after the tiles.
        $url = route('schedule.edit', $second->id);
        $this->switchTo('manager')->put($url, [...$this->scheduleForm($door, '4', '2027-03-12', '2027-03-15'), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $wanted = fn (ScheduleTask $task) => "{$task->refresh()->wanted('starts_on')->format('d.m')}–{$task->wanted('ends_on')->format('d.m')}";
        $this->assertSame(['12.03–15.03', '12.03–15.03'], [$wanted($new), $wanted($second)]);
        $this->changeInForce($tiles, '40');
        $this->assertSame(['01.03–16.03', '17.03–19.03', '17.03–19.03'], [$wanted($first), $wanted($new), $wanted($second)]);
        // They still wait: what is in force is what was approved.
        $this->assertSame([false, '2027-03-29'], [$new->refresh()->isInForce(), $second->refresh()->starts_on->format('Y-m-d')]);
        $this->approveSchedule('Boya əlavə olundu')->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [$this->going($new)->delay(), $this->going($second)->delay()]);
    }
}
