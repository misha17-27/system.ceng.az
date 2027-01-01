<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Notice;
use App\Support\Labour\Accruing;
use App\Support\Labour\Labour;
use App\Support\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** Who hears of what about the masters. A person has one notification for a project and a reason, and it goes away by itself as soon as there is no reason any more. */
class LabourNoticesTest extends TestCase
{
    use BuildsProject, MakesWorkbook, RefreshDatabase;

    private const TYPES = ['terms', 'wage_price', 'accrual', 'accrual_back', 'salary', 'wages', 'package', 'montage', 'montage_off', 'wage_over'];

    private EstimateLine $plaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 10:00');
        $this->buildProject();
        $this->plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
    }

    /** @return list<string> what somebody still has to read about the masters: "manager, terms: Elşən: 18.12.2026 tarixindən" */
    private function unread(): array
    {
        $names = array_flip(array_map(fn ($user) => $user->id, $this->people));

        return Notice::whereNull('read_at')->whereIn('type', self::TYPES)->get()->map(fn (Notice $notice) => "{$names[$notice->notifiable_id]}, {$notice->type}: {$notice->data['text']}")->sort()->values()->all();
    }

    /** What the bell leads this person to, one after another. Whoever opens a notification has read it. @return list<string> */
    private function opened(string $who): array
    {
        $this->switchTo($who);

        return Notice::where('notifiable_id', $this->people[$who]->id)->whereIn('type', self::TYPES)->whereNull('read_at')->orderBy('type')->get()->map(function (Notice $notice) {
            $this->followingRedirects()->get(route('notices.open', $notice->id))->assertOk();

            return $notice->url();
        })->all();
    }

    /** "Siyahıda yoxdur": the foreman writes somebody down at the gate. */
    private function atTheGate(string $name, ?string $day = null): Deal
    {
        return Labour::change($this->project, fn () => $this->arrived($name, $day));
    }

    /** He is paid by the day. A manager who sees no prices writes that without one. */
    private function byTheDay(Deal $deal, string $who, ?string $price = null): void
    {
        $version = $this->switchTo($who)->versionOf(route('deals.edit', [$deal->id, 'nov' => 'gunluk']));
        $this->put(route('deals.edit', $deal->id), ['nov' => 'gunluk', 'starts_on' => $deal->starts_on->format('Y-m-d'), 'responsible_id' => $this->people['foreman']->id, 'version' => $version, ...$price === null ? [] : ['price' => $price]])->assertSessionHasNoErrors();
    }

    /** The report was approved, and then somebody noticed that it was less. */
    private function correct(DailyReport $report, string $quantity): DailyReport
    {
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $copy = DailyReport::where('corrects_id', $report->id)->sole();
        $copy->works()->sole()->forceFill(['quantity' => $quantity])->save();
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy->refresh())->assertSessionHasNoErrors();

        return $copy->refresh();
    }

    /** The manager writes how somebody from the gate is paid. The price is written by those who pay him, or by the director. */
    public function test_terms_and_prices_that_are_missing(): void
    {
        $elshan = $this->atTheGate('Elşən', '2026-12-18');
        $this->assertSame(['manager, terms: Elşən: 18.12.2026 tarixindən'], $this->unread());
        $this->assertSame([route('deals', $this->project->id).'#ne-etmeli'], $this->opened('manager'));
        // He has read of it and has not written anything yet. Only a second man is something new, and he stands beside the first one.
        $this->mark($elshan, '2026-12-21');
        $this->assertSame([], $this->unread());
        $rauf = $this->atTheGate('Rauf');
        $this->assertSame(['manager, terms: Cəmi 2. Elşən: 18.12.2026 tarixindən; Rauf: 21.12.2026 tarixindən'], $this->unread());
        $this->byTheDay($elshan, 'manager');
        $this->assertSame(['director, wage_price: Elşən, Günlük: 18.12.2026 tarixindən', 'finance, wage_price: Elşən, Günlük: 18.12.2026 tarixindən', 'manager, terms: Rauf: 21.12.2026 tarixindən'], $this->unread());
        $this->assertSame([route('deals', $this->project->id).'#ne-etmeli'], $this->opened('finance'));
        $this->price($elshan, '35', '2026-12-18', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame(['manager, terms: Rauf: 21.12.2026 tarixindən'], $this->unread());
        // Whoever writes everything at once leaves nothing to anybody.
        $this->byTheDay($rauf, 'director', '40');
        $this->deal('Vaqif', 'month', '1500');
        $this->assertSame([0, []], [Notice::whereIn('type', self::TYPES)->count(), $this->unread()]);
        // Somebody else was meant.
        $wrong = $this->deal('Tural', 'day', who: 'manager');
        $this->assertCount(2, $this->unread());
        $version = $this->switchTo('manager')->versionOf(route('deals.show', $wrong->id));
        $this->delete(route('deals.drop', [$this->project->id, $wrong->id]), ['version' => $version])->assertSessionHasNoErrors();
        $this->assertSame(0, Notice::whereIn('type', self::TYPES)->count());
    }

    /** The report about 180 m² was approved before anybody had written the terms, and all of it was accrued by hand, 1 440. The report is corrected to 150: one notification, and it goes away with what is too much. */
    public function test_more_is_accrued_than_was_accepted(): void
    {
        $report = $this->accepted($this->plaster, '180', daysAgo: 1);
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-14']);
        $accrual = $this->accrue($deal, '180');
        $this->assertSame([], $this->unread());
        $report = $this->correct($report, '150');
        $this->assertSame(['1440.00', ['manager, wage_over: 30 m², Suvaq (B01-001): Elşən']], [$this->owed($deal)[0], $this->unread()]);
        $this->assertSame(1, Notice::whereIn('type', self::TYPES)->count());
        // Less again: it is the same thing, and whoever has read of it knows it. Only the number is the present one.
        $this->opened('manager');
        $report = $this->correct($report, '140');
        $this->assertSame([[], '40 m², Suvaq (B01-001): Elşən'], [$this->unread(), Notice::firstWhere('type', 'wage_over')->data['text']]);
        $this->correct($report, '180');
        $this->assertSame(0, Notice::whereIn('type', self::TYPES)->count());
        // The report is as it was, but now somebody finds the accrual itself wrong. Accepted work without a pay stands in the list of the manager, and that is enough.
        app(Accruing::class)->cancel($accrual, $this->people['manager'], 'Səhv ölçülüb');
        $this->assertSame(0, Notice::whereIn('type', self::TYPES)->count());
    }

    /** What the manager has written himself waits for the director, and what the foreman has finished for the manager. The author hears only of a refusal. */
    public function test_an_accrual_waits_for_whoever_decides_it(): void
    {
        [$gate, $fence] = [$this->deal('Rauf', 'fixed', '900', more: ['title' => 'Darvaza']), $this->deal('Elşən', 'fixed', '400', more: ['title' => 'Hasar', 'lines' => [['name' => 'Dirək', 'amount' => '150'], ['name' => 'Tor', 'amount' => '250']]])];
        $first = $this->accrue($gate);
        $this->assertSame(['director, accrual: Rauf, Darvaza: 21.12.2026, yazıb: Manager'], $this->unread());
        $this->switchTo('foreman');
        $stage = app(Accruing::class)->finishStage($fence->stages()->where('name', 'Dirək')->sole(), $this->people['foreman'], $this->key());
        $this->assertSame(['director, accrual: Rauf, Darvaza: 21.12.2026, yazıb: Manager', 'manager, accrual: Elşən, Hasar: Mərhələ: Dirək, yazıb: Foreman'], $this->unread());
        app(Accruing::class)->decide($stage, $this->people['manager'], true);
        $this->assertSame(['director, accrual: Rauf, Darvaza: 21.12.2026, yazıb: Manager'], $this->unread());
        // Two of them are one notification.
        $second = $this->accrue($this->deal('Tural', 'fixed', '70', more: ['title' => 'Pilləkən']));
        $this->assertSame(['director, accrual: Cəmi 2. Rauf, Darvaza: 21.12.2026, yazıb: Manager; Tural, Pilləkən: 21.12.2026, yazıb: Manager'], $this->unread());
        // Why it is refused may say a sum, so only its page tells that, to those who may see it.
        $this->switchTo('director');
        app(Accruing::class)->decide($first, $this->people['director'], false, '900 yox, 800 olmalıdır');
        $this->assertSame(['director, accrual: Tural, Pilləkən: 21.12.2026, yazıb: Manager', 'manager, accrual_back: Rauf, Darvaza, 21.12.2026. Səbəbi hesablamanın səhifəsində yazılıb'], $this->unread());
        app(Accruing::class)->withdraw($second);
        $this->assertSame(['manager, accrual_back: Rauf, Darvaza, 21.12.2026. Səbəbi hesablamanın səhifəsində yazılıb'], $this->unread());
        // Written anew, the refusal is dealt with.
        $third = $this->accrue($gate);
        $this->assertSame(['director, accrual: Rauf, Darvaza: 21.12.2026, yazıb: Manager'], $this->unread());
        $this->switchTo('director');
        app(Accruing::class)->decide($third, $this->people['director'], false, 'Bitməyib');
        $this->assertCount(1, $this->opened('manager'));
        $this->assertSame([], $this->unread());
        // Whatever the director writes himself waits for nobody.
        $this->accrue($gate, who: 'director');
        $this->assertSame([], $this->unread());
    }

    /** Two managers lead the project. Neither decides about what he has written himself, so the other one does. */
    public function test_another_manager_decides(): void
    {
        $this->people['second'] = $this->person('second', [Role::Manager]);
        $this->project->members()->attach($this->people['second']);
        $this->accrue($this->deal('Rauf', 'fixed', '900', more: ['title' => 'Darvaza']));
        $this->accrue($this->deal('Tural', 'fixed', '70', more: ['title' => 'Pilləkən']), who: 'second');
        $this->assertSame(['manager, accrual: Tural, Pilləkən: 21.12.2026, yazıb: Second', 'second, accrual: Rauf, Darvaza: 21.12.2026, yazıb: Manager'], $this->unread());
    }

    /** December is over. The manager confirms it, and then finance pays. */
    public function test_a_month_that_is_over(): void
    {
        [$vaqif, $rauf] = [$this->deal('Vaqif', 'month', '1500'), $this->deal('Rauf', 'day', '35')];
        $this->mark($vaqif, '2026-12-21', '2026-12-30');
        $this->mark($rauf, '2026-12-21', '2026-12-22');
        $this->travelTo('2026-12-31 10:00');
        $this->switchTo('manager')->get(route('home'))->assertOk();
        $this->assertSame([], $this->unread());
        // Whoever has left is paid at once, so his days cannot wait for the end of the month.
        $this->leave($rauf, '2026-12-22')->assertSessionHasNoErrors();
        $this->assertSame(['manager, salary: Dekabr 2026: 1 nəfər: Rauf'], $this->unread());
        $this->opened('manager');
        // Nothing runs here at night: a new day begins with the first page that somebody opens. The month is over now, and that is new to him.
        $this->travelTo('2027-01-04 10:00');
        foreach (['foreman', 'finance', 'director'] as $who) {
            $this->switchTo($who)->get(route('home'))->assertOk();
            $this->assertSame([], $this->unread());
        }
        $this->switchTo('manager')->get(route('home'))->assertOk();
        $this->assertSame(['manager, salary: Dekabr 2026: 2 nəfər: Vaqif; Rauf'], $this->unread());
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame(['finance, wages: Dekabr 2026. Ödəniş gözləyir: 2 nəfər'], $this->unread());
        // It has been dealt with when both of them are paid.
        $bank = $this->account();
        $this->payPerformer($rauf, $bank, $this->owed($rauf)[2]);
        $this->assertSame(['finance, wages: Dekabr 2026. Ödəniş gözləyir: 1 nəfər'], $this->unread());
        $this->payPerformer($vaqif, $bank, $this->owed($vaqif)[2]);
        $this->assertSame([], $this->unread());
    }

    /** Confirmed one after another, they all wait for their money, and paid by the list none of them does any more. */
    public function test_everybody_who_waits_is_counted_until_the_list_is_paid(): void
    {
        [$vaqif, $rauf, $orxan] = [$this->deal('Vaqif', 'month', '1500'), $this->deal('Rauf', 'day', '35'), $this->deal('Orxan', 'month')];
        // He has got more than he will earn, so nobody owes him anything.
        $this->payPerformer($this->deal('Kamil', 'month', '100'), $bank = $this->account(), '500', isConfirmed: true);
        $this->mark($rauf, '2026-12-21', '2026-12-22');
        $this->travelTo('2027-01-04 10:00');
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $waits = fn (int $people) => ["finance, wages: Dekabr 2026. Ödəniş gözləyir: {$people} nəfər"];
        $wages = fn () => array_values(array_filter($this->unread(), fn (string $one) => str_starts_with($one, 'finance, wages')));
        $this->assertSame($waits(2), $wages());
        // His price was written later.
        $this->price($orxan, '900', '2026-12-21')->assertSessionHasNoErrors();
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame($waits(3), $wages());
        // Somebody has come into the team or left it, and the next action counts everything anew.
        $this->project->newQuery()->update(['reminded_on' => null]);
        app(Accruing::class)->cancel($vaqif->accruals()->sole(), $this->people['director'], 'Səhv');
        $this->assertSame($waits(2), $wages());
        $this->project->newQuery()->update(['reminded_on' => null]);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame($waits(3), $wages());
        $payment = $this->payPerformer($rauf, $bank, $this->owed($rauf)[2]);
        $this->assertSame($waits(2), $wages());
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->assertSame($waits(3), $wages());
        $this->payList($bank, array_combine(array_column([$vaqif, $rauf, $orxan], 'performer_id'), array_map(fn (Deal $deal) => $this->owed($deal)[2], [$vaqif, $rauf, $orxan])))->assertSessionHasNoErrors();
        $this->assertSame([], $wages());
    }

    /** Whoever comes from the menu reads the same as whoever comes from the bell. */
    public function test_the_page_itself_has_been_read(): void
    {
        $vaqif = $this->deal('Vaqif', 'month', '1500');
        $this->travelTo('2027-01-04 10:00');
        $this->switchTo('manager')->get(route('home'))->assertOk();
        $this->assertSame(['manager, salary: Dekabr 2026: 1 nəfər: Vaqif'], $this->unread());
        $this->get(route('salaries', $this->project->id))->assertOk();
        $this->assertSame([], $this->unread());
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertCount(1, $this->unread());
        $this->account();
        $this->switchTo('finance')->get(route('payments.list', $this->project->id))->assertOk()->assertSee('Vaqif');
        $this->assertSame([[], true], [$this->unread(), $this->wages()->debt($vaqif->performer_id, $this->project->id)->debt->isPositive()]);
    }

    /** What was confirmed by mistake is cancelled before anybody has paid it. Then nothing is left to pay, and the month waits again. */
    public function test_a_confirmed_month_that_is_cancelled(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-21']);
        // A machine of the company itself: it is nobody's and nobody is owed anything for it.
        Deal::create(['project_id' => $this->project->id, 'starts_on' => '2026-12-21', 'kind' => 'day', 'title' => 'Ekskavator', 'user_id' => $this->people['director']->id]);
        $this->travelTo('2027-01-04 10:00');
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame(['finance, wages: Dekabr 2026. Ödəniş gözləyir: 1 nəfər'], $this->unread());
        app(Accruing::class)->cancel(Accrual::sole(), $this->people['manager'], 'Yanlış ay');
        $this->assertSame(['manager, salary: Dekabr 2026: 1 nəfər: Vaqif'], $this->unread());
        // In a closed project he can still be paid, so whoever pays keeps the notification until then.
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->leave($deal, '2026-12-31');
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame(['finance, wages: Dekabr 2026. Ödəniş gözləyir: 1 nəfər'], $this->unread());
        $this->payPerformer($deal, $this->account(), $this->owed($deal)[2]);
        $this->assertSame([], $this->unread());
    }

    /** 900 for goods with their installation. Finance says how much of it that is, as soon as a master waits for that, and the manager whether it is the same work. */
    public function test_an_invoice_with_installation(): void
    {
        $line = $this->line('2', '100');
        $deal = $this->deal('Elşən', 'volume', '5', $line, ['starts_on' => '2026-12-14']);
        $invoice = $this->invoice([[$line, '100', '9']], ['number' => 'A-7']);
        $row = $invoice->lines()->sole();
        $this->divide($row, null);
        $asks = 'manager, montage: Elşən, Dam örtüyü (B01-002): İnvoys № A-7';
        $this->assertSame([$asks], $this->unread());
        $this->accepted($line, '60', [$deal->id => '60'], daysAgo: 1);
        $this->assertSame(['finance, package: İnvoys № A-7, Dam örtüyü (B01-002): haqqı gözləyir: Elşən', $asks], $this->unread());
        $this->divide($row, '300', '60');
        $this->assertSame([$asks], $this->unread());
        $this->sameWork($deal, $row, 'same');
        $this->assertSame([[], '0.00'], [$this->unread(), $this->owed($deal)[2]]);
        // The invoice was wrong. What he has earned is a debt again, and the manager has to know that.
        $this->switchTo('finance')->post(route('invoices.cancel', $invoice->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame([['manager, montage_off: İnvoys № A-7, Metal MMC. Bu işlər yenidən maya dəyərinə və borca yazılıb: Elşən, Dam örtüyü (B01-002)'], '300.00'], [$this->unread(), $this->owed($deal)[2]]);
        $again = Notice::where('type', 'montage_off')->sole();
        $this->assertSame([route('deals', $this->project->id).'#ne-etmeli'], $this->opened('manager'));
        // Whoever comes from the menu has read it as well.
        $again->forceFill(['read_at' => null])->save();
        $this->get(route('deals', $this->project->id))->assertOk();
        // Without an answer nobody's pay depended on it, and there is nothing to tell. The question goes away with the invoice.
        $next = $this->invoice([[$line, '10', '9']], ['number' => 'A-8']);
        $this->divide($next->lines()->sole(), '30', '10');
        $this->assertSame(['manager, montage: Elşən, Dam örtüyü (B01-002): İnvoys № A-8'], $this->unread());
        $this->switchTo('finance')->post(route('invoices.cancel', $next->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread());
    }

    /** A card is corrected, and a new version of the estimate, too: both were typed without the right letters. The notifications say it as it is now, and nobody is told once more because of that. */
    public function test_somebody_and_his_work_are_called_otherwise(): void
    {
        $deal = $this->deal('Elsen', 'volume', line: $this->line('2', '100', more: ['name' => 'Boru cekilisi']), who: 'manager');
        $this->opened('finance');
        $this->opened('director');
        $said = fn (): array => Notice::where('type', 'wage_price')->get()->map(fn (Notice $notice) => $notice->data['text'])->unique()->all();
        $this->assertSame(['Elsen, Boru cekilisi (B01-002): 21.12.2026 tarixindən'], $said());
        $page = route('performers.edit', $deal->performer_id);
        $this->put($page, ['kind' => 'person', 'name' => 'Elşən Quliyev', 'version' => $this->versionOf($page)])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən Quliyev, Boru cekilisi (B01-002): 21.12.2026 tarixindən'], $said());
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->renewEstimate([$this->row('1', 'Suvaq', '500'), $this->row('2', 'Boru çəkilişi', '100')]);
        $this->assertSame([['Elşən Quliyev, Boru çəkilişi (B01-002): 21.12.2026 tarixindən'], []], [$said(), $this->unread()]);
    }

    /** Other people pay and lead the project from now on. Whoever has left it is not asked any more. */
    public function test_the_team_is_changed(): void
    {
        $this->atTheGate('Elşən');
        $this->deal('Rauf', 'day', who: 'manager');
        $said = ['finance, wage_price: Rauf, Günlük: 21.12.2026 tarixindən', 'manager, terms: Elşən: 21.12.2026 tarixindən'];
        $this->assertSame(['director, wage_price: Rauf, Günlük: 21.12.2026 tarixindən', ...$said], $this->unread());
        $this->people['sona'] = $this->person('sona', [Role::Finance]);
        $save = fn (string $name, array $projects, array $had) => $this->switchTo('admin')->put(route('users.update', $this->people[$name]->id), [
            'full_name' => $name, 'username' => $name, 'roles' => ['finance'], 'projects' => $projects, 'had' => implode(',', $had), 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $save('sona', [$this->project->id], []);
        $save('finance', [], [$this->project->id]);
        // With the first page that she opens.
        $this->switchTo('sona')->get(route('home'))->assertOk();
        $this->assertSame(['director, wage_price: Rauf, Günlük: 21.12.2026 tarixindən', 'manager, terms: Elşən: 21.12.2026 tarixindən', 'sona, wage_price: Rauf, Günlük: 21.12.2026 tarixindən'], $this->unread());
    }

    /** The terms begin on Friday, and until then the price has time. */
    public function test_terms_that_begin_without_a_price(): void
    {
        $this->deal('Rauf', 'day', more: ['starts_on' => '2026-12-25'], who: 'manager');
        $this->assertSame([], $this->unread());
        $this->travelTo('2026-12-25 09:00');
        $this->switchTo('finance')->get(route('home'))->assertOk();
        $this->assertSame(['director, wage_price: Rauf, Günlük: 25.12.2026 tarixindən', 'finance, wage_price: Rauf, Günlük: 25.12.2026 tarixindən'], $this->unread());
        $this->price(Deal::sole(), '35', '2026-12-25', who: 'finance')->assertSessionHasNoErrors();
        // On other days nothing about the masters is new for them, so the project is not counted for their sake.
        $this->travelTo('2026-12-26 09:00');
        $this->switchTo('finance')->get(route('home'))->assertOk();
        $this->assertSame('2026-12-25', substr(DB::table('projects')->where('id', $this->project->id)->value('reminded_on'), 0, 10));
    }

    /** Nobody can see to anything in a closed project. When it is opened again, everything stands there as before. */
    public function test_a_closed_project(): void
    {
        $this->atTheGate('Elşən');
        $this->accrue($this->deal('Rauf', 'fixed', '900', more: ['title' => 'Darvaza']));
        $said = $this->unread();
        $this->assertCount(2, $said);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread());
        $this->reopenProject()->assertSessionHasNoErrors();
        $this->assertSame($said, array_map(fn (string $one) => str_replace('Elşən: 21.12.2026', 'Elşən: 21.12.2026 tarixindən', $one), $this->unread()));
    }

    /** After some years it takes longer to count the masters than to give out a sack of cement. So they are counted when something was done about them, and once with everything else on a new day. */
    public function test_other_work_does_not_count_the_masters_again(): void
    {
        $line = $this->line('2', '100');
        $this->inForce($line, '100', '2026-12-21', '2027-01-09');
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-14']);
        $this->bring($line, '10');
        $counted = ['schedule' => 0, 'deals' => 0];
        DB::listen(function (QueryExecuted $query) use (&$counted): void {
            $counted['schedule'] += (int) str_contains($query->sql, 'from "schedule_links"');
            $counted['deals'] += (int) str_contains($query->sql, 'from "deals" where "project_id" in (');
        });
        $this->bring($line, '20');
        $this->assertSame([true, 0], [$counted['schedule'] > 0, $counted['deals']]);
        $this->accepted($this->plaster, '20', [$deal->id => '20'], daysAgo: 1);
        $this->assertSame(1, $counted['deals']);
        $this->travelTo('2026-12-22 10:00');
        $this->bring($line, '5');
        $this->bring($line, '5');
        $this->assertSame(2, $counted['deals']);
        $this->assertWarningsAreTrue();
    }

    /** Whoever leaves is paid at once. The manager has read of the first one, and of the next one he has to be told as well. */
    public function test_the_next_one_who_leaves_in_the_same_month(): void
    {
        [$vaqif, $rauf] = [$this->deal('Vaqif', 'day', '35', more: ['starts_on' => '2026-12-14']), $this->deal('Rauf', 'day', '35', more: ['starts_on' => '2026-12-14'])];
        $this->mark($vaqif, '2026-12-14', '2026-12-19');
        $this->mark($rauf, '2026-12-14', '2026-12-19');
        $this->leave($vaqif, '2026-12-19')->assertSessionHasNoErrors();
        $this->assertSame(['manager, salary: Dekabr 2026: 1 nəfər: Vaqif'], $this->unread());
        $this->opened('manager');
        $this->leave($rauf, '2026-12-20')->assertSessionHasNoErrors();
        $this->assertSame(['manager, salary: Dekabr 2026: 2 nəfər: Vaqif; Rauf'], $this->unread());
        // One of the two is done: about the other one nothing is new.
        $this->opened('manager');
        $vaqif->refresh()->forceFill(['ends_on' => null])->save();
        Labour::recount([$this->project->id]);
        $this->assertSame([[], 'Dekabr 2026: 1 nəfər: Rauf'], [$this->unread(), Notice::where('type', 'salary')->sole()->data['text']]);
    }
}
