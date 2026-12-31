<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Accrual;
use App\Models\Attendance;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\MoneyOperation;
use App\Models\Notice;
use App\Models\Performer;
use App\Models\ReportLabour;
use App\Support\Labour\Deals;
use App\Support\Money\PayList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\PressesButtons;
use Tests\TestCase;

/** Whoever rents out a machine stands in the same list as the masters, and may be one of them himself. What is about the man never touches his machine, what he is owed is one debt. */
class MachineOwnersTest extends TestCase
{
    use BuildsProject, PressesButtons, RefreshDatabase;

    private const LABEL = 'Ekskavator, 10-AB-123';

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday.
        $this->travelTo('2026-12-21 18:00');
        $this->buildProject();
        $this->line('002', '100');
        $this->cash = $this->account('Kassa', '10000', 'cash');
    }

    /** He digs with his own machine: an hour of it costs 50, and a day of his 40. @return array{Deal, Deal} the machine, and his own work */
    private function both(): array
    {
        $machine = $this->came(owner: $this->performer('Elçin Quliyev', more: ['speciality' => 'operator']), more: ['came_on' => '2026-12-14']);
        $this->price($machine, '50')->assertSessionHasNoErrors();

        return [$machine->refresh(), $this->deal($machine->performer, 'day', '40', more: ['starts_on' => '2026-12-14'])];
    }

    /** @return list<string> what finance has not read yet about wages */
    private function waits(): array
    {
        return Notice::whereNull('read_at')->where('type', 'wages')->where('notifiable_id', $this->people['finance']->id)->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
    }

    private function seen(string $url, string $who = 'finance'): string
    {
        return $this->said($this->switchTo($who)->get($url)->assertOk());
    }

    /** Three days of his at 40 and six hours of the machine at 50 are 420, and nobody can say which of the two a payment was for. */
    public function test_his_work_and_his_machine_are_one_debt(): void
    {
        [$machine, $own] = $this->both();
        // Somebody else only rents out a machine.
        $crane = $this->came('Kran', 'Murad Əliyev', ['number' => 'KK-1', 'came_on' => '2026-12-14']);
        $this->price($crane, '100')->assertSessionHasNoErrors();
        $this->mark($own, '2026-12-14', '2026-12-16');
        $this->worked([$machine->id => '6', $crane->id => '1'], 4);
        $this->travelTo('2027-01-04 10:00');
        $this->confirmSalaries('2026-12-01');
        $this->assertSame([['420.00', '0.00', '420.00', '0.00'], ['100.00', '0.00', '100.00', '0.00']], [$this->owed($own), $this->owed($crane)]);
        // The wages of December wait to be paid, and those are only his: the crane is no wage.
        $this->assertSame(['Dekabr 2026. Ödəniş gözləyir: 1 nəfər'], $this->waits());
        // On the list he stands once, with both.
        $list = new PayList($this->project->refresh());
        $this->assertSame([$own->performer_id, $crane->performer_id], $list->rows->keys()->all());
        $this->assertStringContainsString('Elçin Quliyev Usta, operator '.self::LABEL.' Günlük 420,00', $this->seen(route('payments.list', $this->project->id)));
        $this->assertStringContainsString('Elçin Quliyev Usta, operator '.self::LABEL.' Saat üzrə, 14.12.2026 tarixindən Günlük 14.12.2026 tarixindən yoxdur 420,00 0,00 420,00 0,00', $this->seen(route('deals', $this->project->id)));
        $this->account('Bank', '1000');
        $purpose = fn (): string => MoneyOperation::latest('id')->first()->purpose;
        // As much as his days were worth: he still waits for the rest.
        $this->payList($this->cash, [$own->performer_id => '120'])->assertSessionHasNoErrors();
        $this->assertSame([['420.00', '120.00', '300.00', '0.00'], 'part'], [$this->owed($own), $purpose()]);
        Notice::query()->update(['read_at' => null]);
        $this->payPerformer($own, $this->cash, '100');
        $this->assertSame(['Dekabr 2026. Ödəniş gözləyir: 1 nəfər'], $this->waits());
        // His own work is over, but the machine digs on, so all of the debt is not the last payment yet.
        $this->leave($own)->assertSessionHasNoErrors();
        $this->assertSame(['2027-01-04', null], [$own->refresh()->ends_on->format('Y-m-d'), $machine->refresh()->ends_on]);
        $payment = $this->payPerformer($own, $this->cash, '200');
        $this->assertSame([['420.00', '420.00', '0.00', '0.00'], 'part', []], [$this->owed($own), $payment->purpose, $this->waits()]);
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->left($machine, time: '09:30')->assertSessionHasNoErrors();
        $this->assertSame('last', $this->payPerformer($own, $this->cash, '200')->purpose);
    }

    /** "Getdi" and "İşdən çıxıb" are two buttons: neither presses the other. */
    public function test_the_machine_leaves_and_he_stays(): void
    {
        [$machine, $own] = $this->both();
        $this->mark($own, '2026-12-21');
        $this->left($machine)->assertSessionHasNoErrors();
        $this->assertSame(['21.12.2026 18:00', null], [$machine->refresh()->gone(), $own->refresh()->ends_on]);
        $this->travel(1)->days();
        $day = route('attendance', [$this->project->id, 'gun' => '2026-12-22']);
        $this->assertStringContainsString('Elçin Quliyev', $this->seen($day, 'foreman'));
        // Nobody asks for the time of what is not there any more.
        $report = $this->report('foreman', 'B01', ['work_date' => '2026-12-22']);
        $this->switchTo('foreman')->get(route('reports.machines', $report->id))->assertOk()->assertSee('Həmin gün bu binada texnika yazılmayıb');
        // What is written about his own terms leaves those of the machine alone.
        $this->price($own, '45', '2026-12-22')->assertSessionHasNoErrors();
        $this->assertSame([['50.0000'], ['40.0000', '45.0000']], array_map(fn (Deal $deal) => $deal->rates()->orderBy('starts_on')->pluck('price')->all(), [$machine, $own]));
    }

    /** The machine was written by mistake, and it goes away alone. The days on which he was marked are his own, and the salary of another project has left them out already. */
    public function test_a_machine_that_was_written_by_mistake_takes_none_of_his_days(): void
    {
        $this->travelTo('2026-12-31 18:00');
        [$machine, $own] = $this->both();
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['manager']->id, $this->people['foreman']->id]);
        $there = $this->deal($own->performer, 'month', '2700', more: ['starts_on' => '2026-12-01'], project: $bridge);
        $this->mark($own, '2026-12-29', '2026-12-30');
        $this->mark($there, '2026-12-01', '2026-12-28');
        $this->mark($there, '2026-12-31');
        $this->confirmSalaries('2026-12', project: $bridge, who: 'director');
        // 27 days of work in December, and two of them were here.
        $this->assertSame('2500.00', $this->owed($there)[0]);
        $this->assertSame([null, ['2026-12-29', '2026-12-30']], [Deals::marked($machine), Deals::marked($own)->days]);
        $url = route('deals.show', $machine->id);
        $this->assertStringContainsString(self::LABEL.' bu layihədən silinəcək. Onun vaxtı hələ yazılmayıb.', $this->seen($url, 'manager'));
        $this->from($url)->delete(route('deals.drop', [$this->project->id, $machine->id]), ['version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertSessionHas('success', 'Silindi: '.self::LABEL.'.');
        $this->assertSame([[$own->id, $there->id], 2, null], [Deal::orderBy('id')->pluck('id')->all(), Attendance::where('project_id', $this->project->id)->count(), $own->refresh()->ends_on]);
    }

    /** He was ill for three days, and somebody else sat in the machine. */
    public function test_a_day_off_leaves_the_hours_of_his_machine(): void
    {
        [$machine, $own] = $this->both();
        $this->mark($own, '2026-12-14', '2026-12-15');
        $this->worked([$machine->id => '6'], 5);
        $draft = $this->report('foreman', 'B01', ['work_date' => '2026-12-17']);
        $this->machineTime($draft, [$machine->id => '4'])->assertSessionHasNoErrors();
        $this->accrue($machine, '2', ['day' => '2026-12-18'], 'director');
        $before = [Accrual::orderBy('id')->get()->toArray(), ReportLabour::orderBy('id')->get()->toArray()];
        $write = fn (string $kind, string $whose, string $from, string $to) => $this->switchTo('manager')->press(route('days-off'), 'Yadda saxla', ['kind' => $kind, 'whose' => $whose, 'starts_on' => $from, 'ends_on' => $to, 'name' => $whose === '' ? 'Bayram' : ''])->assertSessionHasNoErrors();
        $write('illness', "p{$own->performer_id}", '2026-12-16', '2026-12-18');
        $write('holiday', '', '2026-12-17', '2026-12-17');
        $this->assertSame([2, $before], [DayOff::count(), [Accrual::orderBy('id')->get()->toArray(), ReportLabour::orderBy('id')->get()->toArray()]]);
        // The report of such a day is written and approved like any other.
        $page = $this->switchTo('foreman')->get($url = route('reports.machines', $draft->id));
        $this->assertSame('4', $this->formOn($page, $url)['rows'][$machine->id]);
        $this->machineTime($draft, [$machine->id => '5'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $draft->id))->assertSessionHasNoErrors();
        $this->approve($draft)->assertSessionHasNoErrors();
        $this->assertSame(['650.00', '0.00', '650.00', '0.00'], $this->owed($machine));
        // Taken back, the day off changes as little.
        foreach (DayOff::pluck('id') as $id) {
            $this->switchTo('manager')->delete(route('days-off.drop', $id))->assertSessionHasNoErrors();
        }
        $this->assertSame([0, ['650.00', '0.00', '650.00', '0.00']], [DayOff::count(), $this->owed($machine)]);
        // Of his own days only those count on which he was there.
        $this->travelTo('2027-01-04 10:00');
        $this->confirmSalaries('2026-12-01');
        $this->assertSame(['730.00', '0.00', '730.00', '0.00'], $this->owed($machine));
    }

    /** Two of them are called Elçin Quliyev: wherever a machine says whose it is, his phone stands beside the name. */
    public function test_two_owners_of_one_name_are_told_apart(): void
    {
        [$first, $second] = [$this->performer('Elçin Quliyev', 'company', ['phone' => '050 111 22 33']), $this->performer('Elçin Quliyev', 'company', ['phone' => '055 444 55 66'])];
        $digger = $this->came(owner: $first, more: ['came_on' => '2026-12-14']);
        $url = route('machines');
        // As long as there is only one of them in the list, his name is enough.
        $this->assertStringContainsString(self::LABEL.' Elçin Quliyev L-001', $this->seen($url));
        $crane = $this->came('Kran', $second, ['number' => 'KK-1', 'came_on' => '2026-12-14']);
        $names = [self::LABEL => 'Elçin Quliyev, 050 111 22 33', 'Kran, KK-1' => 'Elçin Quliyev, 055 444 55 66'];
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach($this->people['foreman']);
        $report = $this->report();
        $form = $this->said($this->switchTo('foreman')->get(route('reports.machines', $report->id))->assertOk());
        $this->machineTime($report, [$digger->id => '6', $crane->id => '1'])->assertSessionHasNoErrors();
        $pages = [
            $this->seen($url), $this->seen(route('deals', $this->project->id)), $this->seen(route('deals.machine', $bridge->id), 'foreman'), $this->seen(route('search', ['q' => 'Elçin'])), $this->seen(route('reports.show', $report->id), 'foreman'),
        ];
        foreach ($names as $machine => $owner) {
            foreach ($pages as $at => $page) {
                $this->assertStringContainsString("{$machine} {$owner}", $page, "page {$at}");
            }
            $this->assertStringContainsString("{$machine}, saat istəyə bağlı {$owner}", $form);
        }
        // What has left, too.
        $this->left($digger)->assertSessionHasNoErrors();
        $this->left($crane)->assertSessionHasNoErrors();
        $page = $this->seen(route('deals', $this->project->id));
        foreach ($names as $machine => $owner) {
            $this->assertStringContainsString("{$machine} {$owner}, 14.12.2026 08:00 – 21.12.2026 18:00", $page);
        }
        // One machine that both of them have rented out.
        $this->travel(1)->minutes();
        $this->came($digger->machine, $second, ['came_at' => '18:01']);
        $card = $this->seen(route('machines.show', $digger->machine_id));
        foreach (["L-001 Məktəb {$names['Kran, KK-1']}", 'L-001 Məktəb '.$names[self::LABEL]] as $stay) {
            $this->assertStringContainsString($stay, $card);
        }
    }

    /** The money was written for the wrong man and taken back: from then on nobody was paid, and everything can be put right. */
    public function test_a_payment_that_was_taken_back_stands_in_nobodys_way(): void
    {
        $deal = $this->came(more: ['came_on' => '2026-12-14']);
        $payment = $this->payPerformer($deal, $this->cash, '100', isConfirmed: true);
        $this->switchTo('manager')->get(route('deals.edit', $deal->id))->assertSee('ona görə texnikanın kimin olduğu dəyişmir');
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->switchTo('manager')->get(route('deals.edit', $deal->id))->assertSee('Kimindir?')->assertDontSee('ona görə texnikanın kimin olduğu dəyişmir');
        $this->rewriteMachine($deal, ['whose' => '', 'name' => 'Murad Əliyev'])->assertSessionHasNoErrors();
        $this->assertSame('Murad Əliyev', $deal->refresh()->performer->name);
        // The payment names the first one still, so his card stays and says why.
        $wrong = Performer::firstWhere('name', 'Elçin Quliyev');
        $this->switchTo('manager')->get(route('performers.show', $wrong->id))->assertOk()->assertDontSee('Kartı sil');
        $this->from(route('performers.show', $wrong->id))->delete(route('performers.drop', $wrong->id))->assertSessionHasErrors('project');
        // The machine was in another project after all.
        $version = $this->versionOf(route('deals.show', $deal->id));
        $this->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => $version])->assertSessionHasNoErrors();
        $this->assertSame([0, 2], [Deal::count(), Performer::count()]);
    }

    /** The payment opens out of the form of an expense. Whoever goes back in the browser and presses the other button writes nothing twice. */
    public function test_the_same_rent_is_not_an_expense_and_a_payment(): void
    {
        $deal = $this->came(more: ['came_on' => '2026-12-14']);
        $this->price($deal, '50')->assertSessionHasNoErrors();
        $this->worked([$deal->id => '6']);
        $rent = fn (): array => [...$this->expenseForm('300'), 'category_id' => ExpenseCategory::firstWhere('name', 'Texnika')->id, 'spent_on' => '2026-12-21', 'account_id' => $this->cash->id];
        $pays = function (array $sent): array {
            $url = $this->switchTo('finance')->post(route('expenses.create'), $sent)->assertRedirect()->headers->get('Location');

            return $this->formOn($this->get($url)->assertOk(), route('payments.create'));
        };
        // Paid as what it is, and then once more as an expense.
        $form = $pays($sent = [...$rent(), 'whom' => $deal->performer_id]);
        $this->post(route('payments.create'), $form)->assertSessionHasNoErrors();
        $this->assertSame(['300.00', '300.00', '0.00', '0.00'], $this->owed($deal));
        $payment = MoneyOperation::sole();
        $this->post(route('expenses.create'), [...$sent, 'whom' => 'none', 'payee' => 'Elçin'])->assertSessionHasErrors(['project' => "Bu pul artıq ödəniş kimi yazılıb: {$payment->title()}, Elçin Quliyev. Səhvdirsə, əvvəlcə onu geri alın."]);
        $this->assertSame([0, 1], [Expense::count(), MoneyOperation::count()]);
        // The other way round.
        $form = $pays($sent = [...$rent(), 'whom' => $deal->performer_id]);
        $this->post(route('expenses.create'), [...$sent, 'whom' => 'none', 'payee' => 'Elçin'])->assertSessionHasNoErrors();
        $expense = Expense::sole();
        $this->post(route('payments.create'), [...$form, 'advance' => '1'])->assertSessionHasErrors(['project' => "Bu pul artıq xərc kimi yazılıb: {$expense->title()}. Səhvdirsə, əvvəlcə onu ləğv edin."]);
        $this->assertSame(['300.00', '300.00', '0.00', '0.00'], $this->owed($deal));
    }
}
