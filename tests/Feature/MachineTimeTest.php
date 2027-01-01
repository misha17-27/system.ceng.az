<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Performer;
use App\Models\ReportLabour;
use App\Support\Control\Panel;
use App\Support\Labour\Accruing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** How long a machine has worked is written once, in the daily report, and the pay of whoever rents it out is made out of that. Where it stands is in MachinesTest. */
class MachineTimeTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Sunday, so that the days before it are behind everybody.
        $this->travelTo('2026-12-20 18:00');
        $this->buildProject();
        $this->line('002', '100');
        $this->line('003', '100', 'B02');
    }

    /** It has stood there for ten days. */
    private function digger(?string $price = '50', string $way = 'hour', array $more = [], ?string $owner = 'Elçin Quliyev', string $number = '10-AB-123'): Deal
    {
        $deal = $this->came(owner: $owner, more: ['came_on' => '2026-12-10', 'number' => $number, ...$more]);
        if ($way !== 'hour') {
            $this->rewriteMachine($deal, ['way' => $way])->assertSessionHasNoErrors();
        }
        if ($price !== null) {
            $this->price($deal, $price, '2026-12-10')->assertSessionHasNoErrors();
        }

        return $deal->refresh();
    }

    /** The correction of an approved report, written, sent and approved. */
    private function corrected(DailyReport $report, array $times): DailyReport
    {
        $copy = $this->copyOf($report);
        $this->machineTime($copy, $times)->assertSessionHasNoErrors();
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy)->assertSessionHasNoErrors()->assertSessionHas('success');

        return $copy->refresh();
    }

    private function copyOf(DailyReport $report): DailyReport
    {
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Vaxt səhvdir'])->assertSessionHasNoErrors();

        return $report->corrections()->latest('id')->firstOrFail();
    }

    private function seen(string $url, string $who): string
    {
        return $this->said($this->switchTo($who)->get($url)->assertOk());
    }

    private function terms(Deal $deal, string $who = 'finance'): string
    {
        return $this->seen(route('deals.show', $deal->id), $who);
    }

    /** What the project has cost, as the panel says it. */
    private function cost(): string
    {
        return $this->said(explode('</a>', explode('"'.e((new Panel($this->project))->url('maya')).'">', $this->switchTo('director')->get(route('panel'))->assertOk()->getContent(), 2)[1], 2)[0]);
    }

    /** Six hours at 50 are 300. 100 are paid, so 200 are owed. The hours are written once, in the report. */
    public function test_six_hours_at_fifty_are_three_hundred(): void
    {
        $deal = $this->digger();
        $report = $this->worked([$deal->id => '6']);
        $this->assertSame(['300.00', '0.00', '300.00', '0.00'], $this->owed($deal));
        $this->payPerformer($deal, $this->account(), '100');
        $this->assertSame(['300.00', '100.00', '200.00', '0.00'], $this->owed($deal));
        $accrual = Accrual::sole();
        $this->assertSame(['confirmed', '6.0000', '50.0000', '300.00', '2026-12-20', $report->id], [$accrual->status, $accrual->quantity, $accrual->price, $accrual->amount, $accrual->from_on->format('Y-m-d'), $accrual->report_id]);
        $this->assertSame(1, LogEntry::where('text', "{$report->title()} üzrə hesablandı: Elçin Quliyev, Ekskavator, 10-AB-123, 6 saat")->count());
        $said = $this->terms($deal);
        foreach (['İşləyib 6 saat', '1 saat üçün: 50,00 AZN', 'Hesablanıb 300,00 AZN', 'Ödənilib 100,00 AZN', 'Borc 200,00 AZN'] as $text) {
            $this->assertStringContainsString($text, $said);
        }
        $this->assertSame('300,00', $this->cost());
        // The page of the accrual says what it is for, and where it comes from.
        $said = $this->seen(route('accruals.show', $accrual->id), 'finance');
        foreach (['Texnika Ekskavator, 10-AB-123', 'Saat 6 saat', '1 saat üçün 50,00 AZN', 'Gündəlik hesabat təsdiqlənəndə yazılıb'] as $text) {
            $this->assertStringContainsString($text, $said);
        }
        $this->assertStringContainsString($report->title(), $this->seen(route('accruals.show', $accrual->id), 'manager'));
    }

    public function test_a_correction_counts_anew(): void
    {
        $deal = $this->digger();
        $report = $this->worked([$deal->id => '6']);
        // What was said before stands in the box.
        $copy = $this->copyOf($report);
        $this->assertSame('6', $this->formOn($this->get(route('reports.machines', $copy->id)), route('reports.machines', $copy->id))['rows'][$deal->id]);
        $this->assertSame('300.00', $this->owed($deal)[0]);
        $this->machineTime($copy, [$deal->id => '4'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        // Until it is approved the old report counts, and the hours of both are not added up.
        $this->assertStringContainsString('İşləyib 6 saat', $this->terms($deal));
        $this->approve($copy)->assertSessionHasNoErrors();
        $this->assertSame(['200.00', '0.00', '200.00', '0.00'], $this->owed($deal));
        $this->assertSame([['cancelled', '6.0000', 'Hesabat düzəldilib'], ['confirmed', '4.0000', null]], Accrual::orderBy('id')->get()->map(fn (Accrual $accrual) => [$accrual->status, $accrual->quantity, $accrual->cancel_reason])->all());
        $this->assertStringContainsString('İşləyib 4 saat', $this->terms($deal));
        // It has not worked at all: nothing is left of it.
        $this->switchTo('foreman');
        $last = $this->copyOf($copy);
        $this->fill($last, [[$this->line('9', '100'), '5']]);
        $this->machineTime($last, [$deal->id => ''])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $last->id))->assertSessionHasNoErrors();
        $this->approve($last)->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->owed($deal)[0]);
    }

    /** Until somebody writes the price nobody knows what it costs, and the cost of the project is not complete. */
    public function test_without_a_price_the_sum_is_not_known(): void
    {
        $deal = $this->digger(null);
        $this->worked([$deal->id => '6']);
        // It is confirmed by the approval of the report, with or without a price.
        $this->assertSame(['confirmed', null], [Accrual::sole()->status, Accrual::sole()->amount]);
        $this->assertStringContainsString('məlum deyil', $this->terms($deal));
        $this->assertStringContainsString('natamam', $this->cost());
        $this->price($deal, '50', '2026-12-10', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame(['300.00', '0.00', '300.00', '0.00'], $this->owed($deal));
        $this->assertSame('300,00', $this->cost());
        $this->assertStringNotContainsString('məlum deyil', $this->terms($deal));
    }

    /** Three trips at 40 are 120, half a day at 200 is 100. */
    public function test_trips_and_half_a_day(): void
    {
        $truck = $this->digger('40', 'trip');
        $roller = $this->digger('200', 'shift', ['kind' => 'Katok'], number: '10-AB-124');
        $report = $this->report();
        $this->switchTo('foreman')->get($url = route('reports.machines', $report->id))->assertOk()->assertSee(['Ekskavator, 10-AB-123, reys', 'Katok, 10-AB-124, gün', 'Yarım gün üçün 0,5 yazın.']);
        // There is no half of a trip, and no second day within one day.
        $this->machineTime($report, [$truck->id => '2,5'])->assertSessionHasErrors(["rows.{$truck->id}" => 'Reyslərin sayını tam rəqəmlə yazın. Məsələn: 3']);
        $this->machineTime($report, [$roller->id => '1,5'])->assertSessionHasErrors(["rows.{$roller->id}" => 'Bir gündən çox ola bilməz. Yarım gün üçün 0,5 yazın.']);
        $this->machineTime($report, [$truck->id => '3', $roller->id => '0,5'])->assertSessionHasNoErrors()->assertRedirect(route('reports.show', $report->id).'#texnika');
        $this->assertSame(['3', '0,5'], array_values($this->formOn($this->get($url), $url)['rows']));
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame([$truck->id => '120.00', $roller->id => '100.00'], Accrual::orderBy('deal_id')->pluck('amount', 'deal_id')->all());
        // Both of them belong to one owner, and he is paid for both together.
        $this->assertSame('220.00', $this->owed($truck)[0]);
    }

    /** The time of our own machine is known everywhere, and it costs nothing: the cost is complete all the same. */
    public function test_our_own_machine_costs_nothing(): void
    {
        $deal = $this->digger(null, owner: null);
        $report = $this->worked([$deal->id => '6']);
        $this->assertSame([0, '0,00'], [Accrual::count(), $this->cost()]);
        $this->assertStringContainsString('Ekskavator, 10-AB-123 Bizimdir 6 saat', $this->seen(route('reports.show', $report->id), 'manager'));
        $said = $this->terms($deal, 'director');
        $this->assertStringContainsString('İşləyib 6 saat', $said);
        foreach (['natamam', 'məlum deyil', 'AZN'] as $text) {
            $this->assertStringNotContainsString($text, $said);
        }
        $this->assertStringContainsString('6 saat', $this->seen(route('machines.show', $deal->machine_id), 'director'));
        // The correction takes the hours over: there never was anything that somebody could have cancelled.
        $this->assertSame('6.0000', $this->copyOf($report)->labours()->sole()->quantity);
    }

    /** It left on the 15th: nothing is written about the 20th, and whoever has the page open still cannot write it either. */
    public function test_time_is_written_only_for_the_days_on_which_it_was_there(): void
    {
        $deal = $this->digger();
        $report = $this->report();
        $this->left($deal, '2026-12-15')->assertSessionHasNoErrors();
        $this->switchTo('foreman')->get(route('reports.machines', $report->id))->assertOk()->assertSee('Həmin gün bu binada texnika yazılmayıb')->assertDontSee(['10-AB-123', 'boş saxlayın']);
        $this->machineTime($report, [$deal->id => '6'])->assertSessionHasErrors(['project' => 'Siz yazarkən texnikanın siyahısı dəyişib. Aşağıda yoxlayın və yenidən yazın.']);
        // By hand it is the same.
        $url = route('accruals.create', $deal->id);
        foreach (['2026-12-20', '2026-12-09'] as $day) {
            $this->switchTo('manager')->from($url)->post($url, ['quantity' => '6', 'day' => $day, 'form_key' => $this->key()])->assertSessionHasErrors(['day' => 'Texnika bu gün ərazidə olmayıb: gəlib 10.12.2026 08:00, gedib 15.12.2026 18:00.']);
        }
        // On the last day it was there, and on the first one too.
        foreach ([5, 10] as $daysAgo) {
            $this->worked([$deal->id => '2'], $daysAgo);
        }
        $this->assertSame('200.00', $this->owed($deal)[0]);
        // It cannot have left before the last time that is written.
        $this->rewriteMachine($deal, ['gone_on' => '2026-12-14'])->assertSessionHasErrors(['gone_on' => 'Onun 15.12.2026 tarixində işlədiyi yazılıb. Getdiyi gün bundan əvvəl ola bilməz.']);
        $this->rewriteMachine($deal, ['came_on' => '2026-12-11'])->assertSessionHasErrors(['came_on' => 'Onun 10.12.2026 tarixində işlədiyi yazılıb. Gəldiyi gün bundan sonra ola bilməz.']);
        $this->rewriteMachine($deal, ['gone_at' => '12:00'])->assertSessionHasNoErrors();
    }

    /** Four hours in the report of B01 and 21 in that of B02 would be a day of 25 hours. */
    public function test_two_reports_of_one_day_do_not_make_more_than_a_day(): void
    {
        $deal = $this->digger();
        $this->worked([$deal->id => '4']);
        $report = $this->report(site: 'B02');
        $url = route('reports.machines', $report->id);
        $this->switchTo('foreman')->get($url)->assertOk()->assertSee('Bu gün artıq yazılıb: 4 saat, B01.');
        $this->machineTime($report, [$deal->id => '21'])->assertSessionHasErrors(["rows.{$deal->id}" => 'Bu gün artıq yazılıb: 4 saat, B01. Birlikdə 25 saat olur. Gündə 24 saatdan çox ola bilməz.']);
        // What was typed stands in the box.
        $this->assertSame('21', $this->formOn($this->followingRedirects()->from($url)->post($url, ['rows' => [$deal->id => '21']])->assertSee('Birlikdə 25 saat olur'), $url)['rows'][$deal->id]);
        $this->assertSame(0, $report->labours()->count());
        $this->machineTime($report, [$deal->id => '20'])->assertSessionHasNoErrors();
        // Alone it is said more briefly.
        $this->machineTime($this->report(more: ['work_date' => '2026-12-18']), [$deal->id => '24,5'])->assertSessionHasErrors(["rows.{$deal->id}" => 'Gündə 24 saatdan çox ola bilməz.']);
        // The correction of the first report does not stand in its own way.
        $first = DailyReport::where('site_id', $this->project->sites()->where('code', 'B01')->value('id'))->whereDate('work_date', '2026-12-20')->sole();
        $copy = $this->copyOf($first);
        $this->get(route('reports.machines', $copy->id))->assertSee('Bu gün artıq yazılıb: 20 saat, B02.');
        $this->machineTime($copy, [$deal->id => '5'])->assertSessionHasErrors("rows.{$deal->id}");
        $this->machineTime($copy, [$deal->id => '3,5'])->assertSessionHasNoErrors();
    }

    /** Two people write about the same machine at the same time. What the other one has not sent yet nobody sees, so the second report is refused when it is sent. */
    public function test_a_report_that_does_not_fit_any_more_is_not_sent(): void
    {
        $deal = $this->digger();
        $mine = $this->report();
        $this->machineTime($mine, [$deal->id => '10'])->assertSessionHasNoErrors();
        $other = $this->report('manager', 'B02');
        $this->switchTo('manager')->get(route('reports.machines', $other->id))->assertDontSee('Bu gün artıq yazılıb');
        $this->machineTime($other, [$deal->id => '20'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $other->id))->assertSessionHasNoErrors();
        $this->switchTo('foreman')->from(route('reports.show', $mine->id))->post(route('reports.send', $mine->id))->assertSessionHasErrors(['project' => 'Ekskavator, 10-AB-123: Bu gün artıq yazılıb: 20 saat, B02. Birlikdə 30 saat olur. Gündə 24 saatdan çox ola bilməz. “Texnika” bölməsində düzəldin.']);
        $this->assertSame('draft', $mine->refresh()->status);
        $this->machineTime($mine, [$deal->id => '4'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $mine->id))->assertSessionHasNoErrors();
    }

    /** On some days there is nothing but an excavator that digs. */
    public function test_a_report_with_nothing_but_hours_is_a_report(): void
    {
        $deal = $this->digger();
        $report = $this->report();
        $url = route('reports.show', $report->id);
        $this->switchTo('foreman')->from($url)->post(route('reports.send', $report->id))->assertSessionHasErrorsIn('isler', ['works']);
        $this->get($url)->assertSee(['Ərazidə texnika var. İşləyibsə, vaxtını yazın.', 'Texnikanın vaxtını yaz'])->assertDontSee('Hesabatı göndər');
        $this->assertSaidIn('texnika', 'Texnikanın vaxtı yazıldı.', $this->machineTime($report, [$deal->id => '6'])->assertSessionHasNoErrors());
        $this->get($url)->assertSee('Hesabatı göndər');
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame('sent', $report->refresh()->status);
        $this->assertStringContainsString('texnika işləyib', $this->seen(route('reports', $this->project->id), 'manager'));
        $this->switchTo('manager')->get($url)->assertSee('Təsdiqlədikdə texnikanın haqqı da hesablanacaq.');
        // Nothing typed is no time, and the report is empty again.
        $this->post(route('reports.back', $report->id), ['reason' => 'Yoxlayın'])->assertSessionHasNoErrors();
        $this->machineTime($report->refresh(), [$deal->id => '0'])->assertSessionHasNoErrors();
        $this->from($url)->post(route('reports.send', $report->id))->assertSessionHasErrorsIn('isler', ['works']);
    }

    /** The machines of this building and those that stand in none. A report about the whole project knows only the latter. */
    public function test_who_is_asked_about(): void
    {
        $site = fn (string $code) => ['site_id' => $this->project->sites()->where('code', $code)->value('id')];
        $this->digger(null);
        $this->digger(null, more: ['kind' => 'Kran', ...$site('B01')], number: 'KK-1');
        $this->digger(null, more: ['kind' => 'Traktor', ...$site('B02')], number: 'TT-1');
        $this->digger(null, more: ['kind' => 'Katok', 'came_on' => '2026-12-19'], number: 'KT-1');
        $asked = function (string $code, string $day): array {
            $page = $this->switchTo('foreman')->get(route('reports.machines', $this->report(site: $code, more: ['work_date' => $day])->id))->assertOk()->getContent();

            return array_values(array_filter(['Ekskavator', 'Kran', 'Traktor', 'Katok'], fn (string $kind) => str_contains($page, "{$kind}, ")));
        };
        $this->assertSame(['Ekskavator', 'Kran', 'Katok'], $asked('B01', '2026-12-20'));
        $this->assertSame(['Ekskavator', 'Traktor'], $asked('B02', '2026-12-18'));
        $this->assertSame([], $asked('B01', '2026-12-09'));
        $this->assertSame(['Ekskavator'], $asked('UM', '2026-12-18'));
        // One that has gone to another building since stays in the report that names it.
        $crane = Deal::whereRelation('machine', 'number', 'KK-1')->sole();
        $report = $this->report(more: ['work_date' => '2026-12-17']);
        $this->machineTime($report, [$crane->id => '3'])->assertSessionHasNoErrors();
        $this->rewriteMachine($crane, $site('B02'))->assertSessionHasNoErrors();
        $this->switchTo('foreman')->get(route('reports.machines', $report->id))->assertSee('Kran, KK-1');
    }

    /** The report moves to a day on which the machine was not there yet: the foreman reads at once that its hours are gone. */
    public function test_a_report_that_moves_away_from_the_machine(): void
    {
        $deal = $this->digger(more: ['came_on' => '2026-12-18']);
        $report = $this->report();
        $this->machineTime($report, [$deal->id => '6'])->assertSessionHasNoErrors();
        $head = fn (string $day) => ['work_date' => $day, 'weather' => 'clear', 'workers' => '12'];
        $this->put(route('reports.edit', $report->id), $head('2026-12-18'))->assertSessionHas('success', 'Yadda saxlanıldı.');
        $this->assertSame('6.0000', $report->labours()->sole()->quantity);
        $this->put(route('reports.edit', $report->id), $head('2026-12-17'))->assertSessionHas('warning', 'Yadda saxlanıldı. Bu tarixdə ərazidə olmayan texnikanın vaxtı silindi: Ekskavator, 10-AB-123.');
        $this->assertSame(0, ReportLabour::count());
    }

    /** Somebody has cancelled the pay by hand. The correction does not bring it back by itself: the foreman says once more how long it has worked. */
    public function test_what_was_cancelled_by_hand_is_asked_again(): void
    {
        $deal = $this->digger();
        $report = $this->worked([$deal->id => '6']);
        $this->switchTo('manager');
        app(Accruing::class)->cancel(Accrual::sole(), $this->people['manager'], 'Bu gün işləməyib');
        $this->assertSame('0.00', $this->owed($deal)[0]);
        $copy = $this->copyOf($report);
        $this->assertNull($copy->labours()->sole()->quantity);
        $this->get(route('reports.show', $copy->id))->assertSee('Yenidən yazın')->assertDontSee('Hesabatı göndər');
        $form = $this->formOn($this->get(route('reports.machines', $copy->id))->assertSee('Köhnə hesabat üzrə haqqı ləğv edilib. İşləyibsə, vaxtını yenidən yazın.'), route('reports.machines', $copy->id));
        $this->assertSame('', $form['rows'][$deal->id]);
        $this->machineTime($copy, [$deal->id => '5'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy)->assertSessionHasNoErrors();
        $this->assertSame('250.00', $this->owed($deal)[0]);
    }

    /** Forgotten in the report: the manager writes it on the page of the machine, and it counts once the director has agreed. */
    public function test_forgotten_hours_are_written_by_hand(): void
    {
        $deal = $this->digger();
        $url = route('accruals.create', $deal->id);
        $this->switchTo('manager')->get(route('deals.show', $deal->id))->assertSee('Yaddan çıxan vaxtı yaz');
        $form = $this->formOn($this->get($url)->assertOk()->assertSee(['Yaddan çıxan vaxt', 'Neçə saat işləyib?', 'Hansı gün işləyib?', 'Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq.']), $url);
        $this->post($url, [...$form, 'quantity' => ''])->assertSessionHasErrors(['quantity' => 'Neçə saat işləyib? Yazın.']);
        $this->post($url, [...$form, 'quantity' => '6', 'day' => '2026-12-17'])->assertSessionHasNoErrors();
        $accrual = Accrual::sole();
        $this->assertSame(['waiting', '6.0000', null], [$accrual->status, $accrual->quantity, $accrual->report_id]);
        $this->assertSame('0.00', $this->owed($deal)[0]);
        $this->assertStringContainsString('İşləyib təsdiq gözləyir: 6 saat', $this->terms($deal));
        // A report of that day knows of it, and the two together are not more than a day.
        $report = $this->report(more: ['work_date' => '2026-12-17']);
        $this->get(route('reports.machines', $report->id))->assertSee('Bu gün artıq yazılıb: 6 saat, hesabatsız.');
        $this->machineTime($report, [$deal->id => '19'])->assertSessionHasErrors(["rows.{$deal->id}" => 'Bu gün artıq yazılıb: 6 saat, hesabatsız. Birlikdə 25 saat olur. Gündə 24 saatdan çox ola bilməz.']);
        $this->switchTo('manager')->from($url)->post($url, ['quantity' => '19', 'day' => '2026-12-17', 'form_key' => $this->key()])->assertSessionHasErrors(['quantity' => 'Bu gün artıq yazılıb: 6 saat, hesabatsız. Birlikdə 25 saat olur. Gündə 24 saatdan çox ola bilməz.']);
        // The manager cannot agree with himself.
        $decide = route('accruals.confirm', $accrual->id);
        $this->switchTo('manager')->post($decide, ['version' => $this->versionOf(route('accruals.show', $accrual->id))])->assertForbidden();
        $version = $this->switchTo('director')->versionOf(route('accruals.show', $accrual->id));
        $this->post($decide, ['version' => $version])->assertSessionHasNoErrors();
        $this->assertSame('300.00', $this->owed($deal)[0]);
        // What the director writes himself counts at once.
        $this->accrue($deal, '1', ['day' => '2026-12-16'], 'director');
        $this->assertSame('350.00', $this->owed($deal)[0]);
        $this->assertStringContainsString('İşləyib 7 saat', $this->terms($deal));
    }

    /** The director says no to one day. The manager is told of it until he has read it or has written that day anew, whatever he writes about other days meanwhile. */
    public function test_a_refused_day_is_not_forgotten_because_of_another_one(): void
    {
        $deal = $this->digger();
        $refused = $this->accrue($deal, '2', ['day' => '2026-12-15']);
        $this->switchTo('director');
        app(Accruing::class)->decide($refused, $this->people['director'], false, 'O gün işləməyib');
        $unread = fn () => Notice::where('type', 'accrual_back')->whereNull('read_at')->pluck('subject')->all();
        $this->assertSame(["accrual:{$refused->id}"], $unread());
        $this->accrue($deal, '3', ['day' => '2026-12-16']);
        $this->accrue($deal, '3', ['day' => '2026-12-14']);
        $this->assertSame(["accrual:{$refused->id}"], $unread());
        $this->accrue($deal, '6', ['day' => '2026-12-15']);
        $this->assertSame([], $unread());
    }

    /** 1 500 for the whole work are owed once, whatever the reports say. The hours are only there to know them. */
    public function test_a_whole_sum_is_owed_once(): void
    {
        $deal = $this->digger('1500', 'fixed');
        $this->worked([$deal->id => '8'], 1);
        $this->assertSame([0, '0.00'], [Accrual::count(), $this->owed($deal)[0]]);
        $this->assertStringContainsString('İşləyib 8 saat', $this->terms($deal));
        // There is no pay that somebody could have cancelled, so the correction takes the hours over.
        $this->assertSame('8.0000', $this->copyOf(DailyReport::sole())->labours()->sole()->quantity);
        $this->accrue($deal, who: 'director');
        $this->assertSame(['1500.00', '0.00', '1500.00', '0.00'], $this->owed($deal));
        $this->assertRefused('project', 'Bütün iş artıq hesablanıb: '.Accrual::sole()->title().'.', fn () => $this->accrue($deal, who: 'director'));
        $this->assertStringContainsString('İşləyib 8 saat', $this->terms($deal));
    }

    /** The price of the day on which it worked counts, not that of today. */
    public function test_another_price_from_a_day_on(): void
    {
        $deal = $this->digger();
        $this->worked([$deal->id => '6'], 3);
        $this->price($deal, '60', '2026-12-19')->assertSessionHasNoErrors();
        $this->worked([$deal->id => '6'], 1);
        $this->assertSame('660.00', $this->owed($deal)[0]);
        $this->worked([$deal->id => '1'], 2);
        $this->assertSame('710.00', $this->owed($deal)[0]);
    }

    /** One machine under two terms: it left at noon and came back in the evening. Both of them together do not have more than a day. */
    public function test_it_comes_back_on_the_same_day(): void
    {
        $deal = $this->digger();
        $this->left($deal, '2026-12-19', '12:00')->assertSessionHasNoErrors();
        $again = $this->digger(more: ['came_on' => '2026-12-19', 'came_at' => '17:00']);
        $report = $this->report(more: ['work_date' => '2026-12-19']);
        $this->machineTime($report, [$deal->id => '20', $again->id => '5'])->assertSessionHasErrors(["rows.{$again->id}" => 'Gündə 24 saatdan çox ola bilməz.']);
        $this->machineTime($report, [$deal->id => '4', $again->id => '2'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['300.00', 2], [$this->owed($deal)[0], Accrual::count()]);
    }

    /** Nobody who does not see prices reads one, wherever the machine is named. */
    public function test_the_foreman_reads_hours_and_no_money(): void
    {
        $deal = $this->digger('73');
        $report = $this->worked([$deal->id => '6']);
        $this->accrue($deal, '1', ['day' => '2026-12-19'], 'director');
        foreach (['foreman', 'manager'] as $who) {
            foreach ([route('reports.show', $report->id), route('deals.show', $deal->id), route('deals', $this->project->id), route('machines.show', $deal->machine_id), route('performers.show', $deal->performer_id), route('accruals.show', Accrual::latest('id')->value('id')), route('projects.show', $this->project->id)] as $url) {
                $page = $this->switchTo($who)->get($url)->assertOk()->getContent();
                foreach (['73,00', '438,00', '511,00'] as $sum) {
                    $this->assertStringNotContainsString($sum, $page, "{$who} {$url}");
                }
            }
            $this->assertStringContainsString('7 saat', $this->terms($deal, $who));
        }
    }

    /** Whoever rents out four machines is asked about with as many questions to the database as whoever rents out two. */
    public function test_more_machines_do_not_ask_the_database_more_often(): void
    {
        $counts = [];
        // Two of them have left already: the page of the project shows those as well.
        foreach (['N-1', 'N-2'] as $number) {
            $this->left($this->digger(number: $number, owner: "Sahib {$number}"), '2026-12-11')->assertSessionHasNoErrors();
        }
        foreach ([2, 4] as $size) {
            $deals = array_map(fn (int $number) => $this->digger(more: ['kind' => "Texnika {$number}"], number: "N-{$size}-{$number}", owner: "Sahib {$size}-{$number}"), range(1, $size));
            $day = today()->subDays($size)->format('Y-m-d');
            $report = $this->report(more: ['work_date' => $day]);
            $this->worked(array_fill_keys(array_column($deals, 'id'), '1'), $size, 'B02');
            $times = array_fill_keys(array_column($deals, 'id'), '6');
            foreach ([
                'the page asks' => fn () => $this->switchTo('foreman')->get(route('reports.machines', $report->id))->assertOk(),
                'the hours are written' => fn () => $this->machineTime($report, $times)->assertSessionHasNoErrors(),
                'the report shows them' => fn () => $this->get(route('reports.show', $report->id))->assertOk(),
                'it is sent' => fn () => $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors(),
                'it is approved' => fn () => $this->approve($report)->assertSessionHasNoErrors(),
                'it is corrected' => fn () => $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors(),
                'the terms' => fn () => $this->switchTo('director')->get(route('deals.show', $deals[0]->id))->assertOk(),
                'the machines of the project' => fn () => $this->get(route('deals', $this->project->id))->assertOk(),
                'the list' => fn () => $this->get(route('machines'))->assertOk(),
            ] as $what => $act) {
                DB::enableQueryLog();
                DB::flushQueryLog();
                $act();
                $counts[$what][] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            // They are gone before the next ones are counted.
            Deal::query()->update(['ends_on' => today()->subDays($size + 1), 'gone_time' => '18:00']);
        }
        foreach ($counts as $what => [$two, $four]) {
            $this->assertSame($two, $four, $what);
        }
        $this->assertSame(8, Performer::count());
    }
}
