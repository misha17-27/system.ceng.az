<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\DailyReport;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ScheduleVersion;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\Totals;
use App\Support\Report\Progress;
use App\Support\Role;
use App\Support\Schedule\Planning;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: the director approves a change of the contract, and the estimate, the contract, the project and the schedule change together, or none of them does. */
class ChangeApprovalTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
    }

    /** @return array{string, string, string} the sum of the contract, its last day and what the estimates cost */
    private function now(): array
    {
        $contract = ($project = Project::findOrFail($this->project->id))->contract;

        return [azn($contract->sum()), $contract->endsOn()->format('d.m.Y'), azn(Totals::of($project)->cost)];
    }

    /** @return list<string> "001: 500 at 25", as the estimate has it now */
    private function estimate(?Estimate $estimate = null): array
    {
        return ($estimate ?? $this->project->estimates()->first())->lines()->get()->map(fn (EstimateLine $line) => "{$line->seq}: ".qty($line->quantity).' at '.qty($line->sale_price))->all();
    }

    private function pageOf(Change $change, User|string $who): string
    {
        return $this->said($this->switchTo($who)->get(route('changes.show', $change->id))->assertOk());
    }

    // ---- what comes into force

    /** The contract is 200 000 until 30.06.2027, and 40 m² more at 25 come on top of it, for 18 inside, with three days. */
    public function test_the_example_of_the_customer(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25', 'purchase_price' => '12', 'labor_price' => '6']);
        $this->signed();
        $before = [azn('200000'), '30.06.2027', azn('144000')];
        $this->assertSame($before, $this->now());
        $change = $this->changeDays($this->changeRow($this->changeAsked(), $line, '40', '25'), 3);

        // Until somebody approves it, everything is as it was, and beside it stands what it will be.
        $page = $this->pageOf($change, 'director');
        $this->assertStringContainsString('Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +1 000,00 AZN Son gün 30.06.2027 03.07.2027 +3 iş günü Plan maya dəyəri 144 000,00 AZN 144 720,00 AZN +720,00 AZN', $page);
        $this->changeAgreed($change);
        $this->assertSame([$before, ['1: 8 000 at 25']], [$this->now(), str_replace("\u{00A0}", ' ', $this->estimate())]);

        $this->changeApproved($change);
        $this->assertSame([azn('201000'), '03.07.2027', azn('144720')], $this->now());
        $this->assertSame(['approved', '1000.00', 'director', '2026-12-23 10:00'], [$change->refresh()->status, $change->amount, $change->decider->username, $change->decided_at->format('Y-m-d H:i')]);
        $this->assertSame(['8040.0000', '25.0000', '12.0000'], array_values($line->refresh()->only(['quantity', 'sale_price', 'purchase_price'])));

        // The version of the contract opens with its numbers.
        $estimate = $this->project->estimates()->sole();
        $this->assertSame([2, 'change', 'Dəyişiklik № 1', 'Versiya 2, dəyişiklik'], [$estimate->version, $estimate->origin, $estimate->note, $estimate->versionName()]);
        $past = $this->said($this->switchTo('estimator')->get(route('estimates.version', [$estimate->id, 1]))->assertOk());
        $this->assertStringContainsString('8 000 m²', $past);
        $this->assertStringNotContainsString('8 040', $past);
        // What the row has changed stays as it was on this day, whatever becomes of the line later on.
        $row = $change->lines()->sole();
        $this->assertSame(['8000.0000', '25.0000', '12.0000', '6.0000'], [$row->was_quantity, $row->was_price, $row->purchase_price, $row->labor_price]);
        $line->forceFill(['purchase_price' => '99'])->save();
        $this->assertSame(azn('720'), azn((new ChangeSums($change->refresh()))->costs()[0]));
        $this->assertStringContainsString('Dəyişiklik № 1 təsdiqləndi. Müqavilə: məbləğ '.azn('200000').' → '.azn('201000').' AZN, son gün 30.06.2027 → 03.07.2027', LogEntry::latest('id')->first()->text);
        // From now on the page says what has changed, and not what the contract is at the moment.
        $this->assertStringContainsString('Məbləğ ƏDV-siz +1 000,00 AZN Son gün +3 iş günü', $this->pageOf($change, 'finance'));
    }

    /** Nobody buys anything for a work. That is no unknown price, before the approval and after it. */
    public function test_a_work_without_a_purchase_price_costs_the_same_afterwards(): void
    {
        $work = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '10']);
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $work, '40');
        $this->changeNew($change, 'Suvaq', '2', '150', ['kind' => 'work', 'labor_price' => '7']);
        $costs = fn () => array_map(strval(...), (new ChangeSums(Change::findOrFail($change->id)))->costs());
        $this->assertSame(['414.00', '0'], $costs());
        $this->changeApproved($this->changeAgreed($change));
        $this->assertSame(['414.00', '0'], $costs());
        $this->assertStringContainsString('Plan maya dəyəri +414,00 AZN', $this->pageOf($change, 'director'));
        // And it stays like that when somebody buys something for it later on.
        $work->refresh()->forceFill(['kind' => 'material', 'purchase_price' => '12'])->save();
        $this->assertSame(['414.00', '0'], $costs());
        // The new line has no price of a purchase either: that is not known to be zero, there is none.
        $this->assertSame(['work', null, '7.0000'], array_values(EstimateLine::where('name', 'Suvaq')->sole()->only(['kind', 'purchase_price', 'labor_price'])));
    }

    /** 500 m² at 25. Two requests wait at the same time: +40 and 3 days, +30 and 2 days. */
    public function test_two_requests_about_one_line_in_either_order(): void
    {
        foreach ([[0, 1], [1, 0]] as $try => $order) {
            $this->project = $this->makeProject("Obyekt {$try}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $line = $this->line('1', '500', more: ['sale_price' => '25']);
            $this->signed(['number' => "M-2{$try}"]);
            $waiting = array_map(fn (array $said) => $this->changeAgreed($this->changeDays($this->changeRow($this->changeAsked(), $line, $said[0]), $said[1])), [['40', 3], ['30', 2]]);
            foreach ($order as $index) {
                // The consent was given before the other one came into force, and nobody has to be asked again.
                $this->assertSame([], (new ChangeCheck($waiting[$index]->refresh()))->touched());
                $this->pressApprove($waiting[$index])->assertSessionHasNoErrors()->assertSessionHas('success');
            }
            $this->assertSame([azn('201750'), '06.07.2027', ['1: 570 at 25']], [...array_slice($this->now(), 0, 2), $this->estimate()], "order {$try}");
            $this->assertSame([3, 2], [$this->project->estimates()->sole()->version, $this->project->refresh()->contract->approvedChanges->count()]);
        }
    }

    public function test_a_part_at_another_price_becomes_a_line_of_its_own(): void
    {
        [$roof, $wall] = [$this->line('1', '100'), $this->line('2', '500', more: ['sale_price' => '25'])];
        $this->signed(['amount' => '14700']);
        $this->approve($this->reported([[$wall, '300']]))->assertSessionHasNoErrors();
        // 40 m² more at 25 beside 100 at 22, and what is left of the wall costs 27.
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $roof, '40', '25'), $wall, null, '27');
        $this->changeApproved($change);
        $this->assertSame(['1: 100 at 22', '2: 300 at 25', '3: 40 at 25', '4: 200 at 27'], $this->estimate());
        $this->assertSame([azn('16100'), azn('1400')], [$this->now()[0], azn($change->refresh()->amount)]);
        // It is called the same and costs the same.
        [$three, $four] = EstimateLine::whereIn('seq', ['3', '4'])->orderBy('id')->get();
        $this->assertSame([$roof->only($same = ['site_id', 'section', 'name', 'spec', 'kind', 'unit', 'purchase_price', 'labor_price']), $wall->only($same)], [$three->only($same), $four->only($same)]);
        $rows = $change->lines()->get();
        $this->assertSame([[null, $roof->id, $three->id], [$wall->id, null, $wall->id], [null, $wall->id, $four->id]], [
            [null, $rows[0]->from_line_id, $rows[0]->estimate_line_id], [$rows[1]->estimate_line_id, $rows[1]->from_line_id, $wall->id], [null, $rows[2]->from_line_id, $rows[2]->estimate_line_id],
        ]);
        // What was done of the wall is all of its line, and the percent counts it at its own price.
        $this->assertSame(azn('7500'), azn((new Progress($this->project))->done));
    }

    public function test_nothing_is_done_yet_and_the_line_itself_gets_the_price(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->changeInForce($line, '-20', '30');
        $this->assertSame([['1: 80 at 30'], azn('2400')], [$this->estimate(), $this->now()[0]]);
    }

    /** A number is never given twice. */
    public function test_the_number_of_a_line_that_is_gone_is_not_given_again(): void
    {
        foreach (range(1, 5) as $seq) {
            $lines[$seq] = $this->line((string) $seq, '10', more: ['name' => "İş {$seq}"]);
        }
        $this->line('9', '10', 'B02');
        $this->signed(['amount' => '1320']);
        $this->changeInForce($lines[5], isOut: true);
        $this->assertSame([1100, 5], [(int) $this->project->refresh()->contract->sum()->toInt(), $this->project->estimates()->sole()->lines()->count()]);
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Qapı', '2', '150', ['unit' => 'ədəd']);
        $this->changeApproved($change);
        $new = EstimateLine::findOrFail($row->refresh()->estimate_line_id)->load('site');
        $this->assertSame(['B01-006', 'Qapı', '2.0000', '150.0000', null], [$new->code(), $new->name, $new->quantity, $new->sale_price, $new->purchase_price]);

        // It comes back with everything that was done with it, and its number is still free.
        $back = $this->changeAsked();
        $this->changeRow($back, $lines[5]->refresh(), '12', '30');
        $this->changeApproved($back);
        $this->assertSame([null, '5', '12.0000', '30.0000'], array_values($lines[5]->refresh()->only(['removed_in', 'seq', 'quantity', 'sale_price'])));
        $this->assertSame(7, $this->project->estimates()->sole()->lines()->count());
    }

    /** The estimator writes a new line under the number of the one that is gone, before the contract is signed. */
    public function test_a_line_whose_number_is_taken_comes_back_with_the_next_one(): void
    {
        $gone = $this->line('5', '10', more: ['name' => 'Köhnə', 'removed_in' => 2, 'removed_after' => 0]);
        $this->line('5', '10', more: ['name' => 'Yeni']);
        $this->signed(['amount' => '220']);
        $change = $this->changeNew($asked = $this->changeAsked(), 'Qapı', '1', '5')->change_id;
        $this->changeRow($asked, $gone, '10', '22');
        $this->changeApproved($asked);
        $this->assertSame($change, $asked->id);
        $this->assertSame(['5' => 'Yeni', '6' => 'Qapı', '7' => 'Köhnə'], EstimateLine::whereNull('removed_in')->orderBy('seq')->pluck('name', 'seq')->all());
        $this->assertSame($gone->id, EstimateLine::where('seq', '7')->sole()->id);
    }

    /** Before the contract the number 5 belonged to two lines, one after the other, and both of them are gone. One request brings them back. */
    public function test_two_lines_that_had_one_number_come_back_together(): void
    {
        $this->line('1', '10', more: ['name' => 'Qapı']);
        $gone = array_map(fn (string $name, int $since) => $this->line('5', '10', more: ['name' => $name, 'removed_in' => $since, 'removed_after' => 0]), ['Kafel', 'Mərmər'], [2, 3]);
        $this->signed(['amount' => '220']);
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $gone[0], '10', '22'), $gone[1], '20', '30');
        $this->changeApproved($change);
        $this->assertSame(['1' => 'Qapı', '5' => 'Kafel', '6' => 'Mərmər'], EstimateLine::whereNull('removed_in')->orderBy('seq')->pluck('name', 'seq')->all());
    }

    public function test_two_estimates_in_one_request(): void
    {
        $first = $this->line('1', '100');
        $other = Estimate::create(['project_id' => $this->project->id, 'number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $third = Estimate::create(['project_id' => $this->project->id, 'number' => 'S-3', 'vat' => 'ƏDV-siz', 'file' => 'z.xlsx', 'user_id' => $this->people['director']->id]);
        $second = $this->line('1', '50', more: ['estimate_id' => $other->id, 'name' => 'Lampa']);
        $this->line('1', '5', more: ['estimate_id' => $third->id, 'name' => 'Kabel']);
        $this->signed(['amount' => '3410']);
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $first, '10'), $second, '5');
        $new = $this->changeNew($change, 'Rozetka', '4', '10', ['estimate_id' => $other->id, 'unit' => 'ədəd']);
        $this->changeApproved($change);
        $this->assertSame([['1: 110 at 22'], ['1: 55 at 22', '2: 4 at 10'], ['1: 5 at 22']], [$this->estimate(), $this->estimate($other), $this->estimate($third)]);
        // Only what has changed gets a new version.
        $this->assertSame([2, 2, 1], [$this->project->estimates()->first()->version, $other->refresh()->version, $third->refresh()->version]);
        $this->assertSame([$other->id, azn('3780')], [EstimateLine::findOrFail($new->refresh()->estimate_line_id)->estimate_id, $this->now()[0]]);
    }

    /** The contract is 190 000 while the estimates come to 200 000. The rows say +1 000, and 950 are agreed on. */
    public function test_another_sum_than_that_of_the_rows(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed(['amount' => '190000']);
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->switchTo('manager');
        app(Changes::class)->setAmount($change, $this->people['manager'], '950', 'Müqavilədə 5% endirim var', fn () => null);
        $page = $this->pageOf($change, 'manager');
        $this->assertStringContainsString('190 000,00 AZN 190 950,00 AZN +950,00 AZN', $page);
        $this->assertStringContainsString('Mövqelərin cəmi +1 000,00 AZN-dir. Fərqin səbəbi: Müqavilədə 5% endirim var', $page);
        $this->changeApproved($change);
        $this->assertSame([azn('190950'), azn('201000')], [$this->now()[0], azn(Totals::of($this->project)->sale)]);
    }

    /** Nobody can add up prices without VAT to a contract with VAT. */
    public function test_the_page_says_when_the_estimate_and_the_contract_are_with_and_without_vat(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2596', 'vat' => 'ƏDV ilə']);
        $change = $this->changeRow($this->changeAsked(), $line, '10');
        $said = 'Müqavilənin məbləği ƏDV ilə, S-1 smetasının qiymətləri isə ƏDV-siz yazılıb.';
        $this->assertStringContainsString($said, $this->pageOf($change, 'manager'));
        $this->assertStringNotContainsString($said, $this->pageOf($change, 'foreman'));
        // Somebody has thought of it.
        app(Changes::class)->setAmount($change, $this->people['manager'], '259.6', 'ƏDV 18%', fn () => null);
        $this->assertStringNotContainsString($said, $this->pageOf($change, 'manager'));
        $this->changeApproved($change);
        $this->assertSame(azn('2855.60'), $this->now()[0]);
    }

    /** 60 of 100 are done, and the customer wants 40 more: the percent becomes smaller. */
    public function test_the_percent_is_that_of_the_present_estimate_and_so_is_what_goes_beyond_it(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed(['amount' => '2500']);
        $this->approve($this->reported([[$line, '60']], daysAgo: 2))->assertSessionHasNoErrors();
        $this->assertSame('60.0', $this->percent());
        $this->changeInForce($line, '40');
        $this->assertSame('42.9', $this->percent());

        // 80 and 25 are done of 100: nobody has agreed to pay for five of them yet.
        $other = $this->line('2', '100', more: ['sale_price' => '25']);
        foreach (['80', '25'] as $day => $quantity) {
            $this->approve($this->reported([[$other, $quantity]], daysAgo: $day))->assertSessionHasNoErrors();
        }
        $beyond = fn () => azn((new Progress($this->project))->beyond);
        $this->assertSame([azn('125'), azn('4000')], [$beyond(), azn((new Progress($this->project))->done)]);
        $this->changeInForce($other, '5');
        $this->assertSame([azn('0'), azn('4125')], [$beyond(), azn((new Progress($this->project))->done)]);
        // Without a price it is counted, and not added up.
        $this->approve($this->reported([[$this->line('3', '10', more: ['sale_price' => null]), '12']], who: 'director'))->assertSessionHasNoErrors();
        $this->assertSame([azn('0'), 1], [$beyond(), (new Progress($this->project))->unpriced]);
    }

    public function test_without_a_difference_of_the_sum_and_the_days_the_director_decides_alone(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeAsked();
        $this->changeNew($change, 'Örtük lenti', '20', '0', ['purchase_price' => '3']);
        $this->changeForwarded($change);
        $this->assertStringContainsString('Müqavilənin məbləği və müddəti dəyişmir, ona görə sifarişçidən soruşulmur. Qərar sizindir.', $this->pageOf($change, 'director'));
        $this->assertSame(['project' => 'Müqavilənin məbləği və müddəti dəyişmir, ona görə sifarişçidən soruşulmur.'], $this->refusal(fn () => $this->changeSent($change)));
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame([['1: 100 at 22', '2: 20 at 0'], azn('2200'), '30.06.2027'], [$this->estimate(), ...array_slice($this->now(), 0, 2)]);
        $this->assertSame(0, $change->answers()->count());
        $this->assertStringContainsString('Müqavilə: məbləğ dəyişmir, son gün dəyişmir', LogEntry::latest('id')->first()->text);
    }

    // ---- the last day of the project

    public function test_the_project_ends_with_its_contract_unless_somebody_has_planned_it_otherwise(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->assertSame('2027-06-30', $this->project->refresh()->ends_on->format('Y-m-d'));
        $days = function (int $days): string {
            $change = $this->changeAgreed($this->changeDays($this->changeAsked(), $days));
            $this->pressApprove($change)->assertSessionHasNoErrors();

            return $this->project->refresh()->ends_on->format('d.m.Y').'|'.strstr(session('success'), 'Layihə');
        };
        $this->assertSame('03.07.2027|', $days(3));
        // The Sunday in between is no working day.
        $this->assertSame('06.07.2027|', $days(2));
        // Somebody has planned to be ready earlier.
        $this->project->update(['ends_on' => '2027-06-01']);
        $this->assertSame('01.06.2027|Layihənin öz son günü dəyişmədi: 01.06.2027.', $days(1));
        $this->project->update(['ends_on' => null]);
        $this->assertSame('06.07.2027|', $days(-1));
    }

    /** Somebody has opened the card of the project before the approval, and saves it after that. */
    public function test_an_old_page_of_the_project_does_not_bring_the_former_day_back(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $form = $this->projectForm(['address' => 'Nizami küçəsi 5'], 'manager');
        $this->assertSame('2027-06-30', $form['ends_on']);
        $this->changeApproved($this->changeDays($this->changeAsked(), 3));
        $this->switchTo('manager')->put(route('projects.update', $this->project->id), $form)->assertSessionHasErrors('project');
        $this->assertSame(['2027-07-03', null], [$this->project->refresh()->ends_on->format('Y-m-d'), $this->project->address]);
        // Pressed once more, after looking at it, the present day stands in the form.
        $this->saveProject(['address' => 'Nizami küçəsi 5'], 'manager')->assertSessionHasNoErrors();
        $this->assertSame(['2027-07-03', 'Nizami küçəsi 5'], [$this->project->refresh()->ends_on->format('Y-m-d'), $this->project->address]);
    }

    // ---- once, and only what was seen

    public function test_pressed_twice_it_comes_into_force_once(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '40'));
        $page = $this->switchTo('director')->get(route('changes.show', $change->id))->getContent();
        preg_match('~/tesdiq">.*?name="version" value="(\w+)"~s', $page, $found);
        $press = fn () => $this->post(route('changes.approve', $change->id), ['version' => $found[1]]);
        $press()->assertSessionHas('success', 'Dəyişiklik təsdiqləndi. Müqavilə indi '.azn('3080').' AZN, son gün 30.06.2027.');
        $entries = LogEntry::count();
        $press()->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu dəyişiklik artıq təsdiqlənib.');
        $this->assertSame([['1: 140 at 22'], 2, $entries], [$this->estimate(), $this->project->estimates()->sole()->version, LogEntry::count()]);
        // Nothing can be done to it any more.
        foreach (['changes.back' => ['reason' => 'x'], 'changes.withdraw' => ['reason' => 'x'], 'changes.refuse' => ['reason' => 'x'], 'changes.forward' => [], 'changes.ready' => []] as $route => $typed) {
            $this->post(route($route, $change->id), $typed)->assertSessionHasErrors(['project' => 'Bu dəyişiklik artıq təsdiqlənib.']);
        }
        $this->assertSame('approved', $change->refresh()->status);
    }

    public function test_the_director_approves_what_he_has_seen(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '40'));
        $mark = (new ChangeCheck($change->fresh()))->mark();
        // Purchase prices have gone up meanwhile: the consent of the customer holds, but the director has read another cost.
        $line->forceFill(['purchase_price' => '15'])->save();
        $this->switchTo('director')->post(route('changes.approve', $change->id), ['version' => $mark])->assertSessionHasErrors(['project' => 'Siz baxarkən rəqəmlər dəyişib. Səhifə yenilənib: yoxlayın və düyməni yenidən basın.']);
        $this->assertSame('deciding', $change->refresh()->status);
        $this->pressApprove($change)->assertSessionHas('success');
    }

    // ---- what stands in the way

    /** Only what touches its own lines and works calls for counting it again. */
    public function test_what_does_not_touch_its_lines_does_not_stand_in_the_way(): void
    {
        [$line, $other] = [$this->line('1', '500', more: ['sale_price' => '25']), $this->line('2', '10', more: ['name' => 'Boya'])];
        $this->signed(['amount' => '12720', 'starts_on' => '2026-12-23']);
        $task = $this->inForce($other, '10', '2027-03-01', '2027-03-06');
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '40'));
        // A report, another request about the same line, a purchase price, another version of the schedule.
        $this->approve($this->reported([[$line, '300']]))->assertSessionHasNoErrors();
        $this->changeInForce($line, '30');
        $this->changeInForce($other, null, '30');
        $line->refresh()->forceFill(['purchase_price' => '13'])->save();
        $edit = [...$this->scheduleForm($other, '10', '2027-03-08', '2027-03-13'), 'version' => $this->switchTo('manager')->versionOf(route('schedule.edit', $task->id))];
        $this->put(route('schedule.edit', $task->id), $edit)->assertSessionHasNoErrors();
        $this->approveSchedule('Boya gecikir')->assertSessionHasNoErrors();
        $this->assertSame([[], [], true], [(new ChangeCheck($change->refresh()))->touched(), $this->problemsOf($change), (new ChangeSums($change))->isAgreed()]);
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame(['1: 570 at 25', '2: 10 at 30'], $this->estimate());
    }

    public function test_what_has_changed_under_a_request_is_named(): void
    {
        foreach (range(1, 6) as $seq) {
            $lines[$seq] = $this->line((string) $seq, '100', more: ['name' => "İş {$seq}", 'sale_price' => '25']);
        }
        $this->signed(['amount' => '15000']);
        $gone = $this->line('7', '10', more: ['name' => 'Köhnə', 'removed_in' => 2, 'removed_after' => 0]);
        $change = $this->changeAsked();
        foreach ([[1, '40'], [2, '40'], [3, null, '30'], [4, null, '30'], [5, null, null, true], [6, '40', '30']] as $said) {
            $this->changeRow($change, $lines[$said[0]], $said[1], $said[2] ?? null, $said[3] ?? false);
        }
        $this->changeRow($change, $gone, '10', '25');
        $this->assertSame([], (new ChangeCheck($change->refresh()))->touched());
        $this->changeAgreed($change);
        // Six other requests were quicker, and something of the fourth line is done.
        $this->changeInForce($lines[1], isOut: true);
        $this->changeInForce($lines[2], null, '26');
        $this->changeInForce($lines[3], '5');
        $this->approve($this->reported([[$lines[4], '30']]))->assertSessionHasNoErrors();
        $this->changeInForce($lines[5], '10');
        $this->changeInForce($lines[6], isOut: true);
        $this->changeInForce($gone, '10', '25');
        $this->assertSame([
            'B01-001 İş 1: mövqe smetadan çıxarılıb', 'B01-002 İş 2: satış qiyməti dəyişib', 'B01-003 İş 3: həcmi dəyişib, indi 105 m²', 'B01-004 İş 4: artıq 30 m² görülüb, onun qiyməti dəyişmir', 'B01-005 İş 5: həcmi dəyişib, indi 110 m²',
            'B01, yeni: İş 6: mövqe smetadan çıxarılıb', 'B01-007 Köhnə: mövqe artıq smetaya qaytarılıb',
        ], array_column((new ChangeCheck($change->refresh()))->touched(), 'text'));

        // The page says so, and the button that is left is the one that puts it right.
        $page = $this->pageOf($change, 'director');
        $this->assertStringContainsString('Sorğu hesablanandan sonra bunlar dəyişib: B01-001 İş 1: mövqe smetadan çıxarılıb', $page);
        $this->assertStringContainsString('Əvvəlcə onu yenidən hesablayın.', $page);
        $this->assertStringNotContainsString('Təsdiqlə Yenidən', $page);
        $refused = $this->post(route('changes.approve', $change->id), ['version' => (new ChangeCheck($change->fresh()))->mark()])->assertSessionHasErrors('project');
        $this->assertStringContainsString('B01-002 İş 2: satış qiyməti dəyişib', implode(' ', $refused->getSession()->get('errors')->get('project')));
        $this->assertSame('deciding', $change->refresh()->status);
    }

    public function test_the_contract_does_not_become_less_than_nothing(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '1000', 'starts_on' => '2027-06-28', 'ends_on' => '2027-06-30']);
        $change = $this->changeDays($this->changeRow($this->changeAsked(), $line, '-50'), -3);
        $this->assertSame(['Müqavilənin məbləği sıfırdan az ola bilməz.', 'Müqavilənin son günü ilk günündən əvvəl ola bilməz.'], $this->problemsOf($change));
        $this->assertStringContainsString('Sorğu hələ irəli gedə bilməz: Müqavilənin məbləği sıfırdan az ola bilməz.', $this->pageOf($change, 'manager'));
        // The foreman cannot do anything about it.
        $this->assertStringNotContainsString('Sorğu hələ irəli gedə bilməz', $this->pageOf($change, 'foreman'));
        $this->switchTo('estimator')->post(route('changes.ready', $change->id))->assertSessionHasErrors('project');
        $change = $this->changeDays($this->changeRow($change, $line, '-45'), -2);
        $this->assertSame([], $this->problemsOf($change));
        $this->changeApproved($change);
        $this->assertSame([azn('10'), '28.06.2027'], array_slice($this->now(), 0, 2));
        $empty = $this->changeAsked();
        $this->assertSame(['Nə dəyişir? Mövqe əlavə edin və ya müddəti yazın.'], $this->problemsOf($empty));
        $this->switchTo('estimator')->post(route('changes.ready', $empty->id))->assertSessionHasErrors('project');
    }

    /** Something goes wrong while the schedule is written. */
    public function test_all_of_it_or_nothing(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200', 'starts_on' => '2026-12-23']);
        $this->inForce($line, '100', '2027-03-01', '2027-03-11');
        $change = $this->changeAgreed($this->changeDays($this->changeRow($this->changeAsked(), $line, '40'), 3));
        $tables = ['estimates', 'estimate_lines', 'estimate_versions', 'changes', 'change_lines', 'schedule_tasks', 'schedule_versions', 'projects', (new LogEntry)->getTable(), 'notifications'];
        $state = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(), $tables);
        // The director reads the page first, and with it what he was told.
        $this->pageOf($change, 'director');
        $before = $state();
        $this->app->instance(Planning::class, $planning = new class extends Planning
        {
            public bool $fails = true;

            public function enact(Project $project, User $user, string $reason, string $formKey, array $changes, array $written): ?ScheduleVersion
            {
                $version = parent::enact($project, $user, $reason, $formKey, $changes, $written);

                return $this->fails ? throw ValidationException::withMessages(['project' => 'Qrafik yazılmadı.']) : $version;
            }
        });
        $this->pressApprove($change)->assertSessionHasErrors(['project' => 'Qrafik yazılmadı.']);
        $this->assertEquals($before, $state());
        $planning->fails = false;
        // The warnings are counted once, when all of it is written.
        $counted = [];
        DB::listen(function (QueryExecuted $query) use (&$counted): void {
            if (str_starts_with($query->sql, 'update "projects" set "reminded_on"') || str_contains($query->sql, 'insert into "schedule_versions"')) {
                $counted[] = str_contains($query->sql, 'reminded_on') ? 'warnings' : 'schedule';
            }
        });
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame([['1: 140 at 22'], ['schedule', 'warnings']], [$this->estimate(), $counted]);
        $this->assertWarningsAreTrue();
    }

    /** A file of the customer may bring hundreds of lines. Neither the page nor the approval asks the database more often because of that. */
    public function test_a_long_request_asks_the_database_no_more_often_than_a_short_one(): void
    {
        $count = function (int $size): array {
            $this->project = $this->makeProject("Obyekt {$size}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $lines = array_map(fn (int $seq) => $this->line((string) $seq, '100', $seq % 2 ? 'B01' : 'B02', ['name' => "İş {$seq}"]), range(1, 2 * $size));
            $this->signed(['number' => "M-{$size}", 'amount' => (string) (4400 * $size), 'starts_on' => '2026-12-23']);
            foreach (array_slice($lines, 0, 2 * min(3, $size)) as $line) {
                $this->planned($line, '100', '2027-03-01', '2027-03-11');
            }
            $this->approveSchedule()->assertSessionHasNoErrors();
            $change = $this->changeAsked(['site_id' => '']);
            $about = ['estimate_id' => $lines[0]->estimate_id, 'unit' => 'm²'];
            $change->lines()->createMany([
                ...array_map(fn (EstimateLine $line) => [...$about, 'what' => 'volume', 'estimate_line_id' => $line->id, 'quantity' => '40', 'sale_price' => '22'], array_slice($lines, 0, $size)),
                ...array_map(fn (EstimateLine $line) => [...$about, 'what' => 'add', 'from_line_id' => $line->id, 'quantity' => '4', 'sale_price' => '25', ...$line->only(['site_id', 'section', 'name', 'spec', 'kind'])], array_slice($lines, $size)),
                ...array_map(fn (int $number) => [...$about, 'what' => 'add', 'site_id' => $lines[0]->site_id, 'section' => 'Fasad', 'name' => "Yeni {$number}", 'kind' => 'both', 'quantity' => '2', 'sale_price' => '10'], range(1, $size)),
            ]);
            $this->changeAgreed($change);
            $url = route('changes.show', $change->id);
            $this->switchTo('director')->get($url)->assertOk();
            $asked = [];
            DB::enableQueryLog();
            foreach ([fn () => $this->get($url), fn () => $this->post(route('changes.approve', $change->id), ['version' => (new ChangeCheck($change->fresh()))->mark()])->assertSessionHas('success'), fn () => $this->get($url)] as $open) {
                DB::flushQueryLog();
                $open();
                $asked[] = count(DB::getQueryLog());
            }
            DB::disableQueryLog();
            $this->assertSame(4 * $size, $this->project->estimates()->sole()->lines()->count());

            return $asked;
        };
        // The first project of the test has things to find out that the others know already.
        $count(1);
        $few = $count(3);
        $this->assertSame($few, $count(60));
        // With the mark of what was seen, the schedule and the warnings.
        $this->assertLessThanOrEqual(180, $few[1]);
    }

    /**
     * Whatever is asked for, in whatever order it comes into force, and whatever is done on the site meanwhile: the contract is worth what the estimates are worth, the planned cost follows, every number stands there once,
     * each version is what the estimate was before, and a request that is in force goes on saying what it said on the day of its approval.
     */
    public function test_after_many_requests_the_contract_and_the_estimates_still_agree(): void
    {
        // For the second nobody buys anything, and what the third costs is not known.
        foreach ([1 => [], 2 => ['kind' => 'work', 'purchase_price' => null], 3 => ['labor_price' => null]] as $seq => $more) {
            $this->line((string) $seq, '200', $seq === 3 ? 'B02' : 'B01', ['name' => "İş {$seq}", ...$more]);
        }
        $this->signed(['amount' => '13200']);
        $this->mayAgree('customer');
        $estimate = $this->project->estimates()->sole();
        // A generator of its own: others draw from the common one as well, and a run that has failed could not be repeated.
        $any = (new Randomizer(new Mt19937(18)))->getInt(...);
        $number = fn (int $most) => (string) $any(1, $most);
        $says = function (int $id): array {
            $sums = new ChangeSums(Change::findOrFail($id));
            [$cost, $unknown] = $sums->costs();

            return [(string) $sums->amount(), (string) ChangeSums::rows($sums->rows), (string) $cost, $unknown, $sums->rows->map(fn (ChangeLine $row) => "{$row->what} {$row->about()->name} {$row->quantity} {$row->sale_price} {$row->was_price}")->all()];
        };
        [$waiting, $said, $kinds] = [[], [], []];
        foreach (range(1, 60) as $step) {
            $lines = EstimateLine::where('estimate_id', $estimate->id)->with(['site', 'estimate'])->orderBy('id')->get();
            $line = $lines[$any(0, $lines->count() - 1)];
            if ($any(0, 3) === 0 && ! $line->isRemoved()) {
                $this->reportedAtOnce($line, $number(60), $step);
            }
            $change = $waiting && $any(0, 2) ? array_values($waiting)[$any(0, count($waiting) - 1)] : $this->changeAsked();
            try {
                match (true) {
                    $any(0, 4) === 0 => $this->changeNew($change, "Yeni {$step}", $number(50), $number(30).'.5', [...$step % 3 ? ['purchase_price' => $number(20)] : ['kind' => 'work'], 'labor_price' => '4.25']),
                    $line->isRemoved() => $this->changeRow($change, $line, $number(80), $number(30)),
                    default => $this->changeRow($change, $line, $any(0, 2) ? (string) $any(-90, 90) : null, $any(0, 1) ? $number(40) : null, $any(0, 7) === 0),
                };
            } catch (ValidationException) {
                // Less than what is done, nothing left, or nothing said at all.
            }
            $waiting[$change->id] = $change;
            foreach ($any(0, 1) ? array_filter($waiting, fn () => (bool) $any(0, 1)) : [] as $id => $ready) {
                $check = new ChangeCheck($ready->fresh());
                if ($check->problems() || $check->touched()) {
                    continue;
                }
                [$sale, $cost, $sums] = [Totals::of($this->project)->sale, Totals::of($this->project)->cost, $check->sums];
                $kinds = [...$kinds, ...$sums->rows->map(fn (ChangeLine $row) => $row->what.($row->from_line_id ? ' of a part' : ($row->isNew() && $row->estimate_line_id ? ' back' : '')))->all()];
                [$amount, $costs, $before] = [$sums->amount(), $sums->costs()[0], array_slice($says($id), 0, 4)];
                $this->changeAnswered($this->changeSent($ready));
                app(Changes::class)->approve($ready->refresh(), $this->people['director'], fn () => null);
                $now = Totals::of($this->project);
                $this->assertSame([(string) $sale->plus($amount), (string) $cost->plus($costs)], [(string) $now->sale, (string) $now->cost], "№ {$ready->number}");
                $this->assertSame($before, array_slice($said[$id] = $says($id), 0, 4), "№ {$ready->number}");
                $this->assertSame((string) $now->sale, (string) $this->project->refresh()->contract->sum());
                $version = $estimate->refresh()->versions()->first();
                $this->assertSame([(string) $sale, $version->version + 1], [(string) (new Totals(Estimates::linesOf($version)))->sale->toScale(2), $estimate->version]);
                $this->assertSame([], EstimateLine::where('estimate_id', $estimate->id)->get()->countBy(fn (EstimateLine $line) => "{$line->site_id} {$line->seq}")->filter(fn (int $times) => $times > 1)->all());
                unset($waiting[$id]);
            }
        }
        $kinds = array_unique($kinds);
        sort($kinds);
        $this->assertSame(['add', 'add back', 'add of a part', 'price', 'remove', 'volume'], $kinds);
        $this->assertGreaterThan(15, count($said));
        $this->assertGreaterThan(0, array_sum(array_column($said, 3)));
        // Others have come into force since then, and have changed or taken out the same lines.
        $this->assertSame($said, array_combine(array_keys($said), array_map($says, array_keys($said))));
    }

    /** What the approved report of a foreman says, without its pages. */
    private function reportedAtOnce(EstimateLine $line, string $quantity, int $daysAgo): void
    {
        $report = DailyReport::create(['project_id' => $this->project->id, 'site_id' => $line->site_id, 'user_id' => $this->people['foreman']->id, 'work_date' => today()->subDays($daysAgo), 'weather' => 'clear', 'workers' => 5, 'form_key' => $this->key()]);
        $report->works()->create(['estimate_line_id' => $line->id, 'quantity' => $quantity]);
        $report->forceFill(['status' => 'approved'])->save();
    }

    // ---- refused

    public function test_the_director_says_no_with_a_reason(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeForwarded($this->changeRow($this->changeAsked(), $line, '40'), 'Qiymət sifarişçi ilə razılaşdırılıb');
        $this->assertStringContainsString('Qiymət sifarişçi ilə razılaşdırılıb', $this->pageOf($change, 'director'));
        $this->assertStringNotContainsString('razılaşdırılıb', $this->pageOf($change, 'foreman'));
        $url = route('changes.refuse', $change->id);
        $this->switchTo('director')->post($url)->assertSessionHasErrorsIn('redd', ['reason' => 'Səbəbi yazın.']);
        $this->changeEnded('refuse', $change, 'Sərfəli deyil', 'director')->assertSessionHas('success', 'Dəyişiklik rədd edildi.');
        $this->post($url, ['reason' => 'Sərfəli deyil'])->assertSessionHas('warning', 'Bu dəyişiklik artıq rədd edilib.');
        $this->assertSame(['refused', 'director', 'Sərfəli deyil', null], [$change->refresh()->status, $change->decider->username, $change->decide_reason, $change->amount]);
        $this->assertSame([azn('2200'), ['1: 100 at 22']], [$this->now()[0], $this->estimate()]);
        $this->assertSame(['estimator', 'foreman', 'manager'], $this->told('change_result', $change));
        $this->assertStringContainsString('Rədd edib: Director, 23.12.2026 10:00. Səbəb: Sərfəli deyil', $this->pageOf($change, 'foreman'));
    }

    // ---- who is told of what

    /** @return list<string> who has something new to read about it */
    private function told(string $type, ?Change $change = null): array
    {
        return User::whereIn('id', Notice::where('type', $type)->when($change, fn ($query) => $query->where('subject', "change:{$change->id}"))->whereNull('read_at')->pluck('notifiable_id'))->pluck('username')->sort()->values()->all();
    }

    public function test_each_step_tells_the_next_one(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->assertSame(['estimator', 'manager'], $this->told('change', $change));
        $this->changeCounted($change);
        $this->assertSame(['manager'], $this->told('change', $change));
        $this->changeForwarded($change);
        $this->assertSame(['director'], $this->told('change', $change));
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change);
        $this->assertSame([[], ['customer']], [$this->told('change', $change), $this->told('change_ask')]);
        $this->changeAnswered($sheet);
        $this->assertSame([['director', 'manager'], []], [$this->told('change', $change), $this->told('change_ask')]);
        $this->pressApprove($change)->assertSessionHas('success');
        // Everybody whose work it is about, and the one who counts the money, because the sum is another one.
        $this->assertSame([[], ['estimator', 'finance', 'foreman', 'manager']], [$this->told('change', $change), $this->told('change_result', $change)]);
        $this->assertWarningsAreTrue();
        $texts = Notice::where('type', 'like', 'change%')->get()->map(fn (Notice $notice) => $notice->data['text'])->implode(' ');
        $this->assertDoesNotMatchRegularExpression('/AZN|880|3.080/u', $texts);

        // Without another sum the finance person has nothing to do with it, and work that is done has to be written into a report.
        $done = $this->changeAsked(['done_quantity' => '5', 'done_unit' => 'm²', 'files' => [$this->picture()]]);
        $this->changeNew($done, 'Lent', '5', '0');
        $this->changeApproved($done);
        $this->assertSame(['estimator', 'foreman', 'manager'], $this->told('change_result', $done));
        $this->assertSame('Dəyişiklik № 2: Təsdiqlənib. Artıq görülən iş (5 m²) gündəlik hesabatda hələ yoxdursa, yazılmalıdır', Notice::where('type', 'change_result')->where('subject', $done->subject())->first()->data['text']);
    }

    /** Each of them reads the words that were for them, and not those for whoever has the turn after them. */
    public function test_nobody_reads_that_the_turn_of_another_is_theirs(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $change = $this->changeForwarded($this->changeRow($this->changeAsked(), $line, '40'));
        $told = function (string $who): array {
            $notice = Notice::where('type', 'change')->where('notifiable_id', $this->people[$who]->id)->sole();

            return [$notice->read_at === null, $notice->data['text']];
        };
        $decides = 'Dəyişiklik № 1 qərarınızı gözləyir: Sifarişçi ikinci mərtəbədə daha 40 m² istəyir';
        $this->assertSame([[true, $decides], [false, 'Dəyişiklik № 1: hesab hazırdır. Yoxlayın və şirkət rəhbərinə göndərin'], [false, 'Dəyişiklik № 1: Sifarişçi ikinci mərtəbədə daha 40 m² istəyir']], array_map($told, ['director', 'manager', 'estimator']));
        // It comes back to those who count it, and only then theirs is a new one.
        $this->changeEnded('back', $change, 'Bir də baxın', 'director')->assertSessionHasNoErrors();
        $again = [true, 'Dəyişiklik № 1 yenidən hesablanmalıdır: Bir də baxın'];
        $this->assertSame([[false, $decides], $again, $again], array_map($told, ['director', 'manager', 'estimator']));
    }

    /** On the site nobody writes "m²". What stands in the report already must not be written there a second time only because it is called otherwise. */
    public function test_work_that_stands_in_the_report_is_not_asked_for_again(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $asked = fn (string $unit) => $this->changeAsked(['done_quantity' => '18', 'done_unit' => $unit, 'files' => [$this->picture()]]);
        $told = fn (Change $change) => str_contains(Notice::where('type', 'change_result')->where('subject', $change->subject())->first()->data['text'], 'gündəlik hesabatda hələ yoxdursa, yazılmalıdır');
        $first = $this->changeRow($asked('kv.m'), $line, '18');
        $this->approve($this->reported([[$line, '118']]))->assertSessionHasNoErrors();
        $this->assertFalse($told($this->changeApproved($first)));
        // Nothing of the next 18 is in a report.
        $this->assertTrue($told($this->changeApproved($this->changeRow($asked('kvadrat'), $line, '18'))));
        // Several units in one request, and none of them is his: then he has to look himself.
        $mixed = $this->changeRow($asked('kv m'), $line, '18');
        $this->changeNew($mixed, 'Su borusu', '18', '5', ['unit' => 'm']);
        $this->assertTrue($told($this->changeApproved($mixed)));
    }

    // ---- who sees what

    /** The foreman reads volumes and days and no sum, and nobody without the right to costs finds one, not even in the page source. */
    public function test_sums_and_costs_are_only_for_those_who_see_them(): void
    {
        $line = $this->line('1', '500', more: ['purchase_price' => '12.37', 'labor_price' => '6.41']);
        $this->signed(['amount' => '11000']);
        $change = $this->changeDays($this->changeRow($this->changeAsked(), $line, '40', '25.19'), 3);
        $this->changeNew($change, 'Qapı', '2', '153.17', ['purchase_price' => '91.23', 'labor_price' => '10.11']);
        $this->changeForwarded($change, 'Rəy: 25,19 bazar qiymətidir');
        $this->assertNotNull($change->refresh()->note);
        // 40 × 25,19 + 2 × 153,17 = 1 313,94; 40 × 18,78 + 2 × 101,34 = 953,88
        $sale = ['25,19', '153,17', '1 313,94', '12 313,94', '11 000', 'Rəy'];
        $costs = ['953,88', '12,37', '91,23', '101,34', 'maya'];
        $sees = ['director' => [true, true], 'manager' => [true, false], 'estimator' => [true, true], 'finance' => [true, false], 'foreman' => [false, false]];
        $check = function (string $when) use ($change, $sees, $sale, $costs): void {
            foreach ($sees as $who => [$seesSale, $seesCosts]) {
                $source = str_replace("\u{00A0}", ' ', html_entity_decode($this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent()));
                $this->assertStringContainsString('+40 m²', $source, "{$who} {$when}");
                $this->assertStringContainsString('+3 iş günü', $source, "{$who} {$when}");
                $this->assertSame([$seesSale, $seesCosts], [str_contains($source, '1 313,94'), str_contains($source, '953,88')], "{$who} {$when}");
                foreach ([...$seesSale ? [] : $sale, ...$seesCosts ? [] : $costs] as $secret) {
                    $this->assertStringNotContainsString($secret, $source, "{$who} {$when}");
                }
            }
        };
        $check('while it waits');
        $this->changeApproved($change);
        $check('in force');
    }

    public function test_the_button_belongs_to_the_director(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '40'));
        foreach (['manager', 'estimator', 'foreman', 'finance'] as $who) {
            $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
            $this->assertStringNotContainsString(route('changes.approve', $change->id), $page, $who);
            $this->post(route('changes.approve', $change->id))->assertForbidden();
        }
        $this->assertStringContainsString('Sifarişçi razıdır: Customer, 23.12.2026 10:00. Qərar sizindir.', $this->pageOf($change, 'director'));
        // He need not wait for the others: as soon as something is counted he can send it or decide.
        $second = $this->changeRow($this->changeAsked(), $line, '5');
        $this->assertStringContainsString('əvvəlcə sifarişçi razı olmalıdır', $this->pageOf($second, 'director'));
        $this->assertSame('asked', $this->changeSent($second)->change->refresh()->status);
        $third = $this->changeAsked();
        $this->changeNew($third, 'Lent', '5', '0');
        $this->pressApprove($third)->assertSessionHas('success');
        $this->assertSame(['approved', false], [$third->refresh()->status, $third->counted_at === null]);
        // A person of another project has nothing to approve here.
        $stranger = $this->person('stranger', [Role::Manager]);
        $this->switchTo($stranger)->post(route('changes.forward', $change->id))->assertNotFound();
    }
}
