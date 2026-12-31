<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\AccrualShare;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use App\Models\MontageAnswer;
use App\Models\Project;
use App\Models\ReportLabour;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\BuildsProject;
use Tests\TestCase;

/** What masters earn by volume, by a whole sum and by its stages: from a report and by hand, who confirms it, and how it is taken back. */
class AccrualsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private EstimateLine $plaster;

    private Accruing $accruing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00');
        $this->buildProject();
        $this->plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
        $this->accruing = new Accruing;
    }

    /** @return list<string> all that was ever written, the oldest first */
    private function written(): array
    {
        return Accrual::orderBy('id')->get()->map(fn (Accrual $accrual) => implode(' ', array_filter([$accrual->status, $accrual->quantity === null ? null : box($accrual->quantity), $accrual->amount ?? 'unknown', $accrual->posted_on->format('d.m')])))->all();
    }

    /** What the job of these terms has: may still be given to somebody, has been paid to nobody, was given too much. */
    private function job(Deal $deal): array
    {
        $job = $this->wages($deal->project)->jobs[$deal->refresh()->job_id];

        return array_map(fn ($volume) => (string) $volume->strippedOfTrailingZeros(), [$job->free, $job->left, $job->over]);
    }

    /** The foreman corrects an approved report. The copy says the same about who did the work: as long as the correction does not see to that itself, it is done here, and so are the accruals of its approval. */
    private function correction(DailyReport $report): DailyReport
    {
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $copy = DailyReport::where('corrects_id', $report->id)->latest('id')->first();
        if (! ReportLabour::where('report_id', $copy->id)->exists()) {
            Accruing::carry($report->id, $copy->id, array_combine($report->works()->orderBy('id')->pluck('id')->all(), $copy->works()->orderBy('id')->pluck('id')->all()));
        }

        return $copy;
    }

    private function approveCorrection(DailyReport $copy): void
    {
        $this->switchTo('foreman')->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy->refresh())->assertSessionHasNoErrors();
        if (! Accrual::where('report_id', $copy->id)->exists()) {
            Accruing::ofReport($copy->refresh(), DailyReport::find($copy->corrects_id), $this->people['manager']);
        }
    }

    /** 40 of the 60 m² are Elşən's: 320. The correction says 30: 240, and the former one is cancelled. */
    public function test_a_report_writes_what_was_earned_and_its_correction_writes_it_anew(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $partner = $this->deal('Rauf', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01', 'job' => (string) $deal->id]);
        $report = $this->accepted($this->plaster, '60', [$deal->id => '40', $partner->id => '0'], daysAgo: 2);
        $this->assertSame([['confirmed 40 320.00 18.12'], ['320.00', '0.00', '320.00', '0.00']], [$this->written(), $this->owed($deal)]);
        // The other twenty were done by our own people, so nobody waits for a pay for them.
        $this->assertSame([['20', '0', '0'], '20'], [$this->job($deal), (string) $this->wages()->jobs[$deal->id]->others->strippedOfTrailingZeros()]);
        $this->assertSame([$report->id, $this->people['manager']->id, '2026-12-18'], [Accrual::sole()->report_id, Accrual::sole()->decided_by, Accrual::sole()->to_on->format('Y-m-d')]);
        $this->assertSame("{$report->title()} üzrə hesablandı: Elşən, Suvaq (B01-001), 40 m²", LogEntry::latest('id')->value('text'));
        $copy = $this->correction($report);
        // Nothing has changed until it is approved. Of Rauf it was said that he did none of it, and nobody is asked that again.
        $this->assertSame([[$deal->id => '40.0000', $partner->id => '0.0000'], 1], [ReportLabour::where('report_id', $copy->id)->orderBy('deal_id')->pluck('quantity', 'deal_id')->all(), count($this->written())]);
        $this->workedBy($copy, [$deal->id => '30']);
        $this->approveCorrection($copy);
        $this->assertSame([['cancelled 40 320.00 18.12', 'confirmed 30 240.00 20.12'], ['240.00', '0.00', '240.00', '0.00']], [$this->written(), $this->owed($deal)]);
        $this->assertSame('Hesabat düzəldilib', Accrual::orderBy('id')->value('cancel_reason'));
    }

    public function test_what_was_cancelled_by_hand_does_not_come_back_with_a_correction(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster);
        $report = $this->accepted($this->plaster, '60', [$deal->id => '40']);
        $this->accruing->cancel(Accrual::sole(), $this->people['manager'], 'Bunu başqası görüb');
        $this->assertSame([['60', '40', '0'], ['0.00', '0.00', '0.00', '0.00']], [$this->job($deal), $this->owed($deal)]);
        $copy = $this->correction($report);
        $this->assertSame(0, ReportLabour::where('report_id', $copy->id)->count());
        $this->approveCorrection($copy);
        $this->assertSame([1, ['60', '60', '0'], 'Bunu başqası görüb'], [count($this->written()), $this->job($deal), Accrual::sole()->cancel_reason]);
    }

    /** The approval of a report must not stand still because of a price that nobody can mean. */
    public function test_nothing_stands_in_the_way_of_a_report(): void
    {
        $deal = $this->deal('Elşən', 'volume', '99999999', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '99999999', [$deal->id => '99999999'], daysAgo: 1);
        $this->assertSame([null, null, true], [Accrual::sole()->price, Accrual::sole()->amount, $this->wages()->of($this->project->id)->isPart]);
        // Who did none of it, or was not asked about, has earned nothing.
        $other = $this->deal('Rauf', 'volume', '8', $this->plaster, ['job' => Deals::OTHER]);
        $this->accepted($this->plaster, '10', [$other->id => '0']);
        $this->assertSame(1, Accrual::count());
    }

    /** Whatever a draft says: before his first day and after his last one nobody earns anything. That volume waits until somebody has said whose it is, and no accrual waits for a price that cannot come. */
    public function test_a_day_out_of_the_terms_earns_nothing(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-10']);
        $partner = $this->deal('Rauf', 'volume', '7', $this->plaster, ['starts_on' => '2026-12-01', 'job' => (string) $deal->id]);
        $this->leave($deal, '2026-12-16')->assertSessionHasNoErrors();
        foreach ([11, 3] as $daysAgo) {
            $this->accepted($this->plaster, '60', [$deal->id => '40', $partner->id => '20'], $daysAgo);
        }
        $this->assertSame([['confirmed 20 140.00 09.12', 'confirmed 20 140.00 17.12'], ['80', '80', '0'], 0], [$this->written(), $this->job($deal), $this->wages()->deals[$deal->id]->unpriced]);
        $report = $this->accepted($this->plaster, '5', [$deal->id => '5'], daysAgo: 2);
        $this->assertSame([2, "{$report->title()} təsdiqləndi"], [Accrual::count(), LogEntry::latest('id')->value('text')]);
    }

    /** 180 are accepted and two share them: 100 and 80 fit, 81 do not. */
    public function test_two_who_share_a_job_share_what_was_accepted(): void
    {
        $first = $this->deal('Elşən', 'volume', '8', $this->plaster);
        $second = $this->deal('Rauf', 'volume', '9', $this->plaster, ['job' => (string) $first->id]);
        $this->accepted($this->plaster, '180');
        $this->assertSame(['180', '180', '0'], $this->job($first));
        $this->accrue($first, '100');
        $this->assertRefused('quantity', 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m². Qalır: 80 m². Bundan çox hesablamaq olmaz.', fn () => $this->accrue($second, '81'));
        $this->accrue($second, '80');
        $this->assertSame([['0', '0', '0'], '800.00', '720.00'], [$this->job($second), $this->owed($first)[0], $this->owed($second)[0]]);
        $this->assertRefused('quantity', 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m², Rauf 80 m². Qalır: 0 m². Bundan çox hesablamaq olmaz.', fn () => $this->accrue($first, '1'));
    }

    /** Two different works on one line at 3 and at 5: 540 and 900, each out of the same 180. */
    public function test_two_jobs_on_a_line_have_a_limit_each(): void
    {
        $first = $this->deal('Dülgər', 'volume', '3', $this->plaster);
        $second = $this->deal('Damçı', 'volume', '5', $this->plaster, ['job' => Deals::OTHER]);
        $this->accepted($this->plaster, '180');
        $this->accrue($first, '180');
        $this->accrue($second, '180');
        $this->assertSame(['540.00', '900.00', ['0', '0', '0']], [$this->owed($first)[0], $this->owed($second)[0], $this->job($second)]);
    }

    /** Only the days in which somebody of those who share the job has terms count, and all that was accepted then, beyond the estimate too. */
    public function test_what_was_accepted(): void
    {
        $line = $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work']);
        $this->accepted($line, '30', daysAgo: 8);
        $first = $this->deal('Elşən', 'volume', '8', $line, ['starts_on' => '2026-12-14']);
        $this->accepted($line, '20', daysAgo: 6);
        $this->leave($first, '2026-12-16')->assertSessionHasNoErrors();
        $this->accepted($line, '7', daysAgo: 3);
        $this->assertSame(['20', '20', '0'], $this->job($first));
        // The next one shares the job from the 17th on: the seven are theirs together now.
        $second = $this->deal('Rauf', 'volume', '8', $line, ['starts_on' => '2026-12-17', 'job' => (string) $first->id]);
        $this->assertSame(['27', '27', '0'], $this->job($second));
        $report = $this->reported([[$line, '60']]);
        $report->works()->sole()->forceFill(['quantity' => '43', 'extra_quantity' => '17'])->save();
        // It was only sent, and nobody has accepted it yet.
        $this->assertSame(['sent', ['27', '27', '0']], [$report->status, $this->job($second)]);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['87', '87', '0'], $this->job($second));
    }

    /** 500 were accepted, and the supplier has installed 100 of them: 400 are left for the masters. */
    public function test_what_a_supplier_has_installed(): void
    {
        $facade = $this->line('2', '500', more: ['name' => 'Fasad']);
        $deal = $this->deal('Elşən', 'volume', '3', $facade);
        $this->accepted($facade, '500');
        $row = $this->invoice([[$facade, '100', '3']])->lines()->sole();
        $row->forceFill(['is_labour' => true])->save();
        // Until somebody has answered nobody may take these hundred.
        $this->assertRefused('quantity', 'Hesabatlarda qəbul edilib: 500 m², təchizatçı quraşdırıb: 100 m². Qalır: 400 m². Bundan çox hesablamaq olmaz.', fn () => $this->accrue($deal, '401'));
        $answer = fn (string $answer) => MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $row->id, 'answer' => $answer, 'user_id' => $this->people['manager']->id]);
        $answer('shared');
        $this->assertSame(['400', '400', '0'], $this->job($deal));
        $this->accrue($deal, '400');
        $this->assertSame(['0', '0', '0'], $this->job($deal));
        $answer('other');
        $this->assertSame(['100', '100', '0'], $this->job($deal));
        $this->accrue($deal, '100');
        $answer('shared');
        $this->assertSame(['-100', '0', '100'], $this->job($deal));
        $this->assertSame('Hesabatlarda qəbul edilib: 500 m², hesablanıb: Elşən 500 m², təchizatçı quraşdırıb: 100 m². Qəbul ediləndən çox hesablanıb: 100 m².', Accruing::room($deal)->text);
    }

    /** One set of the estimate, 120 points at 5: 600. The reports know nothing of points, so the director confirms, and there is no 121st. */
    public function test_another_unit_has_its_own_limit(): void
    {
        $wiring = $this->line('2', '1', more: ['name' => 'Elektrik işləri', 'unit' => 'dəst', 'kind' => 'work']);
        $deal = $this->deal('Elşən', 'volume', '5', $wiring, ['unit' => 'nöqtə', 'quantity' => '120']);
        $this->assertRefused('quantity', 'Razılaşılıb: 120 nöqtə. Qalır: 120 nöqtə. Bundan çox hesablamaq olmaz.', fn () => $this->accrue($deal, '121'));
        $first = $this->accrue($deal, '120');
        // What waits takes its part already.
        $this->assertSame(['waiting', '600.00', ['0.00', '0.00', '0.00', '0.00'], true], [$first->status, $first->amount, $this->owed($deal), $this->wages()->of($this->project->id)->isPart]);
        $this->assertRefused('quantity', 'Razılaşılıb: 120 nöqtə, hesablanıb: 120 nöqtə. Qalır: 0 nöqtə. Bundan çox hesablamaq olmaz.', fn () => $this->accrue($deal, '1', who: 'director'));
        $this->accruing->decide($first, $this->people['director'], true);
        $this->assertSame(['600.00', '0.00', '600.00', '0.00'], $this->owed($deal));
        // Twenty points were paid for before there were terms, so a hundred are left.
        $second = $this->deal('Rauf', 'volume', '5', $wiring, ['unit' => 'nöqtə', 'quantity' => '120', 'settled_quantity' => '20']);
        $this->assertRefused('quantity', 'Razılaşılıb: 120 nöqtə, əvvəl hesablaşılıb: 20 nöqtə. Qalır: 100 nöqtə. Bundan çox hesablamaq olmaz.', fn () => $this->accrue($second, '101'));
        // Fewer than that cannot be agreed any more.
        $this->assertRefused('quantity', 'Artıq 120 nöqtə hesablanıb. Həcm bundan az ola bilməz.', fn () => app(Deals::class)->update($deal, $this->people['director'], ['responsible_id' => null, 'quantity' => '119', 'settled_quantity' => '0'], fn () => null));
    }

    /** 800 were paid for 100 m² as an expense before there were terms. 500 at 8, 180 accepted: 80 may be accrued, the cost is 1 440, the debt 640, and 3 200 are agreed. */
    public function test_what_was_settled_before(): void
    {
        $this->account();
        $this->spend('800');
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '500', 'settled_quantity' => '100']);
        // Before any report knows of them nobody has taken too much.
        $this->assertSame([['-100', '0', '0'], '3200.00'], [$this->job($deal), (string) Deals::agreed($this->wages()->deals[$deal->id])]);
        $this->accepted($this->plaster, '180');
        $this->assertSame(['80', '80', '0'], $this->job($deal));
        $this->assertRefused('quantity', 'Hesabatlarda qəbul edilib: 180 m², əvvəl hesablaşılıb: 100 m². Qalır: 80 m². Bundan çox hesablamaq olmaz.', fn () => $this->accrue($deal, '81'));
        $this->accrue($deal, '80');
        $wages = $this->wages();
        $cost = $wages->of($this->project->id)->accrued->plus('800');
        $this->assertSame(['1440.00', '640.00', '3200.00', false], [(string) $cost, $this->owed($deal)[2], (string) Deals::agreed($wages->deals[$deal->id]), $wages->of($this->project->id)->isPart]);
    }

    /** The report was approved before anybody wrote the terms, so all of it was accrued by hand: 1 440. Then the report is corrected to 150. */
    public function test_less_is_accepted_than_was_accrued(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-18']);
        $report = $this->accepted($this->plaster, '180');
        $this->accrue($deal, '180');
        $copy = $this->correction($report);
        $copy->works()->sole()->forceFill(['quantity' => '150'])->save();
        $this->approveCorrection($copy);
        // Nothing changes by itself.
        $this->assertSame([['1440.00', '0.00', '1440.00', '0.00'], ['-30', '0', '30']], [$this->owed($deal), $this->job($deal)]);
        $text = 'Hesabatlarda qəbul edilib: 150 m², hesablanıb: Elşən 180 m². Qəbul ediləndən çox hesablanıb: 30 m².';
        $this->assertRefused('quantity', "{$text} Əvvəlcə artıq hesablamanı ləğv edin və ya “Əvvəl hesablaşılıb” həcmini azaldın.", fn () => $this->accrue($deal, '1'));
        $this->switchTo('foreman')->get(route('deals.show', $deal->id))->assertSee($text);
        $this->accruing->cancel(Accrual::sole(), $this->people['manager'], 'Hesabat düzəldilib');
        $this->accrue($deal, '150');
        $this->assertSame([['1200.00', '0.00', '1200.00', '0.00'], ['0', '0', '0']], [$this->owed($deal), $this->job($deal)]);
    }

    /** "Öz işçilərimiz görüb": the volume goes to what was settled, and nobody waits for a pay for it. */
    public function test_our_own_people_did_it(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster);
        $this->accepted($this->plaster, '180');
        $this->accrue($deal, '100');
        $this->switchTo('manager');
        $this->assertRefused('quantity', 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m². Qalır: 80 m².', fn () => $this->accruing->settle($deal, decimal('81'), fn () => null));
        $this->assertTrue($this->wages()->of($this->project->id)->isPart);
        $this->assertRefused('version', 'Köhnə səhifə', fn () => $this->accruing->settle($deal, decimal('30'), fn () => throw ValidationException::withMessages(['version' => 'Köhnə səhifə'])));
        $this->assertSame('0.0000', $deal->refresh()->settled_quantity);
        $this->accruing->settle($deal, decimal('30'), fn () => null);
        $this->accruing->settle($deal, decimal('50'), fn () => null);
        $this->assertSame([['0', '0', '0'], '80.0000', false, '800.00'], [$this->job($deal), $deal->refresh()->settled_quantity, $this->wages()->of($this->project->id)->isPart, $this->owed($deal)[0]]);
        $this->assertSame('Elşən, Suvaq (B01-001): 50 m² öz işçilərimiz görüb', LogEntry::latest('id')->value('text'));
        $gate = $this->deal('Rauf', 'fixed', '900');
        $this->assertRefused('project', 'Bu razılaşma hesabatlarla tutuşdurulmur.', fn () => $this->accruing->settle($gate, decimal('1'), fn () => null));
    }

    /** 50 were agreed with him, and of 130 that were accepted our own people did 80. That is no mistake in his terms, so whoever writes his last day is not asked about it. */
    public function test_our_own_people_did_more_than_was_agreed_with_him(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '50']);
        $this->accepted($this->plaster, '130');
        $this->switchTo('manager');
        $this->accruing->settle($deal, decimal('80'), fn () => null);
        $page = fn () => $this->switchTo('foreman')->get(route('deals.show', $deal->id))->assertOk();
        // Nothing was accrued yet, so nothing can be more than was agreed.
        $page()->assertSee('Əvvəl hesablaşılıb')->assertDontSee('razılaşmadan çox');
        $this->accrue($deal, '50');
        $page()->assertSee('razılaşmadan çox: 50 m²', false);
        $change = fn (array $typed) => app(Deals::class)->update($deal, $this->people['manager'], ['responsible_id' => null, 'quantity' => '50', 'settled_quantity' => '80', ...$typed], fn () => null);
        $change(['ends_on' => '2026-12-20']);
        $this->assertSame(['2026-12-20', '80.0000'], [$deal->refresh()->ends_on->format('Y-m-d'), $deal->settled_quantity]);
        foreach ([['quantity' => '60'], ['settled_quantity' => '81']] as $typed) {
            $this->assertRefused('settled_quantity', 'Əvvəl hesablaşılan həcm razılaşılan həcmdən çoxdur: '.($typed['quantity'] ?? '50').' m².', fn () => $change($typed));
        }
    }

    /** A whole sum counts once. The manager writes it, the director confirms it. */
    public function test_a_whole_sum(): void
    {
        $deal = $this->deal('Beton Servis', 'fixed', '900', more: ['performer_kind' => 'company']);
        $accrual = $this->accrue($deal);
        $this->assertSame(['waiting', '900.00', null], [$accrual->status, $accrual->amount, $accrual->quantity]);
        $this->assertSame(['director' => true, 'manager' => false, 'foreman' => false, 'finance' => false], array_map(fn (string $who) => $accrual->canBeDecidedBy($this->people[$who]), array_combine($roles = ['director', 'manager', 'foreman', 'finance'], $roles)));
        $this->assertRefused('project', "Bütün iş artıq hesablanıb: {$accrual->title()}.", fn () => $this->accrue($deal, who: 'director'));
        $this->switchTo('director');
        $this->assertRefused('reason', 'Səbəbi yazın.', fn () => $this->accruing->decide($accrual, $this->people['director'], false, ' '));
        $this->accruing->decide($accrual, $this->people['director'], false, 'İş bitməyib');
        $this->assertSame(['refused', 'İş bitməyib', $this->people['director']->id], array_values($accrual->only(['status', 'decide_reason', 'decided_by'])));
        $this->assertRefused('project', "{$accrual->title()}: artıq “Rədd edilib” vəziyyətindədir.", fn () => $this->accruing->decide($accrual, $this->people['director'], true));
        // Its author takes the next one back while nobody has decided.
        $second = $this->accrue($deal);
        $this->accruing->withdraw($second);
        $this->assertRefused('project', "{$second->title()}: artıq “Geri götürülüb” vəziyyətindədir.", fn () => $this->accruing->withdraw($second));
        // The director needs nobody else.
        $this->assertSame(['confirmed', ['900.00', '0.00', '900.00', '0.00']], [$this->accrue($deal, who: 'director')->status, $this->owed($deal)]);
        $this->assertStringNotContainsString('900', LogEntry::pluck('text')->implode(' '));
    }

    /** Nobody has decided about it yet, so a new price only says what it is worth now: nothing is cancelled, nobody has to say why, and it stays with whoever wrote it. */
    public function test_what_waits_takes_the_new_price(): void
    {
        $wiring = $this->line('2', '1', more: ['name' => 'Elektrik işləri', 'unit' => 'dəst', 'kind' => 'work']);
        $points = $this->deal('Elşən', 'volume', '5', $wiring, ['unit' => 'nöqtə', 'quantity' => '120']);
        $gate = $this->deal('Beton Servis', 'fixed', '900', more: ['performer_kind' => 'company']);
        [$volume, $whole] = [$this->accrue($points, '100'), $this->accrue($gate)];
        $this->assertSame(['waiting 100 500.00 20.12', 'waiting 900.00 20.12'], $this->written());
        $old = Accruing::version($volume);
        $this->price($points, '6', who: 'finance')->assertSessionHasNoErrors()->assertSessionHas('success', 'Qiymət yazıldı.');
        $this->price($gate, '1000', who: 'finance')->assertSessionHasNoErrors()->assertSessionHas('success', 'Qiymət yazıldı.');
        $this->assertSame(['waiting 100 600.00 20.12', 'waiting 1000.00 20.12'], $this->written());
        $this->assertSame([$this->people['manager']->id, $this->people['manager']->id], [$volume->refresh()->user_id, $whole->refresh()->user_id]);
        // Whoever decides has seen this very sum.
        $this->switchTo('director');
        $this->assertRefused('project', 'Siz baxarkən bu hesablama dəyişib. Yoxlayın və yenidən basın.', fn () => $this->accruing->decide($volume, $this->people['director'], true, version: $old));
        $this->accruing->decide($volume, $this->people['director'], true, version: Accruing::version($volume));
        $this->assertSame(['600.00', '0.00', '600.00', '0.00'], $this->owed($points));
        // From now on it is work that was counted with another price.
        $this->price($points, '7', who: 'finance')->assertSessionHasErrors(['price' => 'Bu gündən sonra artıq 1 hesablama başqa qiymətlə yazılıb. Belə qiyməti rəhbər və ya layihə rəhbəri dəyişir.']);
    }

    /** Each stage counts once. The foreman says that it is finished, the manager confirms it. */
    public function test_the_stages_of_a_whole_sum(): void
    {
        $deal = $this->deal('Beton Servis', 'fixed', '900', more: ['lines' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        [$posts, $gate] = $deal->stages()->with('deal.project')->get();
        $this->assertRefused('project', 'Bu iş mərhələlərlə ödənilir. Bitən mərhələnin yanındakı “Bitib” düyməsini basın.', fn () => $this->accrue($deal));
        $this->switchTo('foreman');
        $first = $this->accruing->finishStage($posts, $this->people['foreman'], $this->key());
        $this->assertSame(['waiting', '400.00', 'Mərhələ: Dirəklər', true], [$first->status, $first->amount, $first->about(), $first->canBeDecidedBy($this->people['manager'])]);
        // Two have pressed it, or one of them twice: it is the same stage.
        $this->assertTrue($first->is($this->accruing->finishStage($posts, $this->people['manager'], $this->key())));
        $this->accruing->decide($first, $this->people['manager'], true);
        $own = $this->accruing->finishStage($gate, $this->people['manager'], $this->key());
        $this->assertSame([false, ['400.00', '0.00', '400.00', '0.00']], [$own->canBeDecidedBy($this->people['manager']), $this->owed($deal)]);
        $this->accruing->decide($own, $this->people['director'], true);
        $this->assertSame(['900.00', '0.00', '900.00', '0.00'], $this->owed($deal));
        // What was accrued does not change with the stages.
        $this->price($deal, '1000', more: ['lines' => [$posts->id => ['amount' => '450'], $gate->id => ['amount' => '550']], 'reason' => 'Səhv'])->assertSessionHasErrors('stages');
        $later = $this->deal('Rauf', 'fixed', '100', more: ['starts_on' => '2026-12-25', 'lines' => [['name' => 'Rəng', 'amount' => '100']]]);
        $paint = $later->stages()->sole();
        $this->assertRefused('project', 'Bu razılaşma hələ başlamayıb: 25.12.2026 tarixindən.', fn () => $this->accruing->finishStage($paint, $this->people['foreman'], $this->key()));
        // Somebody has written other stages while the page was open.
        app(Deals::class)->update($later, $this->people['director'], ['kind' => 'fixed', 'title' => 'Rəng', 'starts_on' => '2026-12-20', 'responsible_id' => null, 'price' => '100', 'stages' => [['name' => 'Astar', 'amount' => '100']]], fn () => null);
        $this->assertRefused('project', 'Razılaşma dəyişdirilib, bu mərhələ artıq yoxdur: Rəng. Səhifəni yeniləyin.', fn () => $this->accruing->finishStage($paint, $this->people['foreman'], $this->key()));
    }

    /** Somebody has left and is paid afterwards for what he had finished: it stands on his last day, or on today while he is still at work. */
    public function test_a_stage_of_somebody_who_has_left(): void
    {
        $deal = $this->deal('Beton Servis', 'fixed', '900', more: ['starts_on' => '2026-12-01', 'lines' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        [$posts, $gate] = $deal->stages()->with('deal.project')->get();
        $this->switchTo('director');
        app(Deals::class)->update($deal, $this->people['director'], ['kind' => 'fixed', 'title' => 'Darvaza', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'responsible_id' => null, 'price' => '900', 'stages' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]], fn () => null);
        $this->accruing->finishStage($posts, $this->people['director'], $this->key());
        $this->travelTo('2026-12-24 10:00');
        $this->leave($deal, '2026-12-22')->assertSessionHasNoErrors();
        $this->switchTo('director');
        $this->accruing->finishStage($gate, $this->people['director'], $this->key());
        $this->assertSame(['confirmed 400.00 20.12', 'confirmed 500.00 22.12'], $this->written());
        // The project was closed before the first day of these, and it is open again: they are in force on no day, so there is none to put it on.
        $never = $this->deal('Rauf', 'fixed', '100', more: ['starts_on' => '2026-12-28', 'lines' => [['name' => 'Hasar', 'amount' => '100']]]);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->travelTo('2026-12-29 10:00');
        $this->reopenProject()->assertSessionHasNoErrors();
        $this->assertRefused('project', 'Razılaşmanın son günü ilk günündən əvvəldir. Əvvəlcə son günü düzəldin.', fn () => $this->accruing->finishStage($never->stages()->with('deal.project')->sole(), $this->people['director'], $this->key()));
    }

    /** A stage without a sum waits for it, and the sum comes with the price. */
    public function test_a_stage_that_waits_for_its_sum(): void
    {
        $deal = $this->deal('Beton Servis', 'fixed', more: ['lines' => [['name' => 'Dirəklər'], ['name' => 'Qapı']]], who: 'manager');
        [$posts, $gate] = $deal->stages()->with('deal.project')->get();
        $this->switchTo('director');
        $unknown = $this->accruing->finishStage($posts, $this->people['director'], $this->key());
        $this->assertSame(['confirmed unknown 20.12'], $this->written());
        $this->assertRefused('project', 'Məbləğ hələ məlum deyil. Əvvəlcə qiyməti yazın.', fn () => $this->accruing->divide($unknown, $this->people['director'], [['estimate_line_id' => $this->plaster->id, 'amount' => '1']], Accruing::version($unknown)));
        $this->price($deal, '900', more: ['lines' => [$posts->id => ['amount' => '400'], $gate->id => ['amount' => '500']]], who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame([['confirmed 400.00 20.12'], ['400.00', '0.00', '400.00', '0.00']], [$this->written(), $this->owed($deal)]);
    }

    /** What was paid for something that is cancelled becomes an advance. */
    public function test_what_was_confirmed_is_cancelled_with_a_reason(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster);
        $this->accepted($this->plaster, '180');
        $accrual = $this->accrue($deal, '180');
        $this->payPerformer($deal, $this->account(), '1000');
        $this->assertSame(['1440.00', '1000.00', '440.00', '0.00'], $this->owed($deal));
        $this->switchTo('manager');
        $this->accruing->cancel($accrual, $this->people['manager'], 'Başqası görüb');
        $this->assertSame([['0.00', '1000.00', '0.00', '1000.00'], ['180', '180', '0']], [$this->owed($deal), $this->job($deal)]);
        // Whoever is not in the project finds none of them.
        $this->project->members()->detach($this->people['foreman']);
        $this->assertSame([1, 0], [Accrual::visibleTo($this->people['manager'])->count(), Accrual::visibleTo($this->people['foreman'])->count()]);
        $this->assertSame(['cancelled', 'Başqası görüb', $this->people['manager']->id, true], [$accrual->status, $accrual->cancel_reason, $accrual->cancelled_by, $accrual->cancelled_at !== null]);
        $this->assertRefused('project', "{$accrual->title()}: “Ləğv edilib” vəziyyətindədir, onu ləğv etmək olmaz.", fn () => $this->accruing->cancel($accrual, $this->people['manager'], 'Yenə'));
    }

    public function test_when_nothing_can_be_written_by_hand(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-10']);
        $this->accepted($this->plaster, '180');
        $this->assertRefused('day', 'Razılaşma bu gün qüvvədə deyil: 10.12.2026 tarixindən.', fn () => $this->accrue($deal, '10', ['day' => '2026-12-09']));
        $this->assertRefused('day', 'Bu gün hələ gəlməyib. İşin görüldüyü günü yazın.', fn () => $this->accrue($deal, '10', ['day' => '2026-12-21']));
        foreach ([$this->deal('Vaqif', 'month', '1500'), $this->deal('Rauf', 'day', '35')] as $time) {
            $this->assertRefused('project', 'Aylıq maaş və günlük haqq “Maaşlar” səhifəsində təsdiqlənir.', fn () => $this->accrue($time));
        }
        $this->assertRefused('project', 'Əvvəlcə haqqın necə hesablandığını yazın.', fn () => $this->accrue($this->arrived('Tural')));
        $key = ['form_key' => $this->key()];
        $this->assertTrue($this->accrue($deal, '10', $key)->is($this->accrue($deal, '10', $key)));
        // Whoever goes back and writes another volume has the first one already, and does not pay for both.
        $this->accrue($deal, '20', $key);
        $this->assertSame(['confirmed 10 80.00 20.12'], $this->written());
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertRefused('project', Project::CLOSED, fn () => $this->accrue($deal, '10'));
        $this->assertRefused('project', Project::CLOSED, fn () => $this->accruing->cancel(Accrual::sole(), $this->people['director'], 'Səhv'));
    }

    /** From the 15th on it is 9. What was done on the 12th is written down later, at the price of that day. */
    public function test_by_hand_the_price_is_that_of_the_day(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->price($deal, '9', '2026-12-15')->assertSessionHasNoErrors();
        $this->accepted($this->plaster, '30');
        $first = $this->accrue($deal, '10', ['day' => '2026-12-12', 'note' => 'Hesabatda yazılmayıb']);
        $this->accrue($deal, '20', ['day' => '2026-12-15']);
        $this->assertSame(['confirmed 10 80.00 12.12', 'confirmed 20 180.00 15.12'], $this->written());
        $this->assertSame(['8.0000', 'Hesabatda yazılmayıb', '12.12.2026'], [$first->refresh()->price, $first->note, $first->about()]);
    }

    /** 1 500 of a salary: 900 and 400 belong to two works, 200 stand as not divided. 900 and 601 are more than there is. */
    public function test_a_pay_is_divided_between_works_and_buildings(): void
    {
        $this->travelTo('2026-12-31 18:00');
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $paint = $this->line('2', '100', more: ['name' => 'Boya']);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $accrual = Accrual::sole();
        [$finance, $line, $site] = [$this->people['finance'], fn (EstimateLine $line, string $amount) => ['estimate_line_id' => $line->id, 'amount' => $amount], fn (int $site, string $amount) => ['site_id' => $site, 'amount' => $amount]];
        $divide = fn (array $rows, ?string $version = null) => $this->accruing->divide($accrual, $finance, $rows, $version ?? Accruing::version($accrual));
        $shares = fn () => $accrual->shares()->get()->map(fn (AccrualShare $share) => [$share->estimate_line_id, $share->site_id, $share->amount])->all();
        $this->switchTo('finance');
        $this->assertRefused('rows', 'Cəmi '.azn('1501').' AZN bölünüb, hesablama isə '.azn('1500').' AZN-dir. 1,00 AZN azaldın.', fn () => $divide([$line($this->plaster, '900'), $line($paint, '601')]));
        $old = Accruing::version($accrual);
        $divide([$line($this->plaster, '900'), $line($paint, '400')]);
        $this->assertSame([[$this->plaster->id, null, '900.00'], [$paint->id, null, '400.00']], $shares());
        // The same again writes nothing. Whoever has not seen it is told.
        $divide([$line($this->plaster, '900.00'), $line($paint, '400')], $old);
        $this->assertSame(2, AccrualShare::count());
        $this->assertRefused('project', 'Siz yazarkən başqa əməkdaş bu hesablamanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.', fn () => $divide([$line($this->plaster, '900')], $old));
        $divide([$line($this->plaster, '900'), $site($this->plaster->site_id, '600')]);
        $this->assertSame([[[$this->plaster->id, null, '900.00'], [null, $this->plaster->site_id, '600.00']], 4], [$shares(), AccrualShare::count()]);
        $this->assertRefused('rows.7', 'Bu sətir artıq yuxarıda var. Məbləği orada yazın.', fn () => $divide([3 => $line($this->plaster, '1'), 7 => $line($this->plaster, '2')]));
        $foreign = $this->line('1', '5', project: $this->makeProject('Körpü'));
        $this->assertRefused('rows.0', 'Smeta sətrini və ya binanı seçin.', fn () => $divide([$line($foreign, '1')]));
        $this->assertRefused('rows.0', 'Smeta sətrini və ya binanı seçin.', fn () => $divide([$site($foreign->site_id, '1')]));
        // The next month finds the same works in its boxes.
        $this->travelTo('2027-01-31 18:00');
        $this->confirmSalaries('2027-01-01', unmarkedWorked: true);
        $next = Accrual::latest('id')->first();
        $this->assertSame([[$this->plaster->id, '900.00'], [null, '600.00']], Accruing::former($next)->map(fn (AccrualShare $share) => [$share->estimate_line_id, $share->amount])->all());
        // What was cancelled is divided no more, and nobody copies how it was.
        $this->switchTo('director');
        $this->accruing->cancel($accrual, $this->people['director'], 'Səhv');
        $this->assertRefused('project', "{$accrual->title()}: “Ləğv edilib” vəziyyətindədir, onu bölmək olmaz.", fn () => $divide([$line($paint, '1')]));
        $this->assertSame([], Accruing::former($next)->all());
        // What belongs to a line already is not divided.
        $volume = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2027-01-01']);
        $this->accepted($this->plaster, '10');
        $whole = $this->accrue($volume, '10');
        $this->assertRefused('project', 'Bu hesablama bütövlükdə bir işə aiddir: Suvaq (B01-001).', fn () => $this->accruing->divide($whole, $finance, [$line($paint, '1')], Accruing::version($whole)));
    }

    /** Somebody was written at the gate and marked. Nobody knew what he gets, and on the next day it was 35. */
    public function test_a_day_that_was_marked_before_there_was_a_price(): void
    {
        $deal = $this->arrived('Elşən');
        $this->assertSame([true, []], [$this->wages()->of($this->project->id)->isPart, $this->written()]);
        $this->travelTo('2026-12-21 10:00');
        app(Deals::class)->update($deal, $this->people['director'], ['kind' => 'day', 'starts_on' => '2026-12-20', 'responsible_id' => null, 'price' => '35'], fn () => null);
        $this->assertSame(1, $this->confirmSalaries('2026-12-01')->done);
        $this->assertSame(['35.00', '0.00', '35.00', '0.00'], $this->owed($deal));
        $free = $this->deal('Rauf', 'day', '0');
        $this->mark($free, '2026-12-21');
        $this->confirmSalaries('2026-12-01');
        $this->assertSame([['0.00', '0.00', '0.00', '0.00'], '0.00', false], [$this->owed($free), Accrual::latest('id')->value('amount'), $this->wages()->of($this->project->id)->isPart]);
    }

    /** Two people at once are stopped by a lock. Whatever goes past it, the database itself keeps no second live accrual of the same report, stage or month, and no second price of the same day. */
    public function test_the_database_keeps_no_second_one_of_the_same(): void
    {
        $volume = $this->deal('Elşən', 'volume', '8', $this->plaster);
        $this->accepted($this->plaster, '10', [$volume->id => '10']);
        $stages = $this->deal('Beton Servis', 'fixed', '900', more: ['lines' => [['name' => 'Dirəklər', 'amount' => '900']]]);
        $this->accruing->finishStage($stages->stages()->sole(), $this->people['director'], $this->key());
        $this->travelTo('2026-12-31 18:00');
        $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $again = fn (string $table, object $row) => DB::transaction(fn () => DB::table($table)->insert([...array_diff_key((array) $row, ['id' => 1]), ...$table === 'accruals' ? ['form_key' => $this->key()] : []]));
        $rows = [...DB::table('accruals')->orderBy('id')->get()->map(fn (object $row) => ['accruals', $row]), ['deal_rates', DB::table('deal_rates')->where('deal_id', $volume->id)->sole()]];
        $this->assertCount(4, $rows);
        foreach ($rows as [$table, $row]) {
            try {
                $again($table, $row);
                $this->fail("{$table}: written twice");
            } catch (UniqueConstraintViolationException) {
                // What was cancelled or corrected is in nobody's way.
                DB::table($table)->where('id', $row->id)->update($table === 'accruals' ? ['status' => 'cancelled'] : ['replaced_at' => now()]);
                $this->assertTrue($again($table, $row));
            }
        }
    }

    /** A report with many masters and a price for many days ask the database a few times. */
    public function test_many_at_once_ask_the_database_a_few_times(): void
    {
        $count = function (callable $work): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $work();

            return count(DB::getQueryLog());
        };
        $first = $this->deal('Usta 1', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $deals = [$first, ...array_map(fn (int $at) => $this->deal("Usta {$at}", 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01', 'job' => (string) $first->id]), range(2, 12))];
        $report = $this->reported([[$this->plaster, '120']]);
        $this->workedBy($report, array_fill_keys(array_column($deals, 'id'), '10'));
        $this->assertLessThan(12, $count(fn () => Accruing::ofReport($report, null, $this->people['manager'])));
        $this->assertSame([12, '960.00'], [Accrual::count(), (string) $this->wages()->of($this->project->id)->accrued]);
        $more = array_map(fn (int $day) => ['project_id' => $this->project->id, 'deal_id' => $first->id, 'from_on' => $on = sprintf('2026-12-%02d 00:00:00', $day), 'to_on' => $on, 'posted_on' => $on, 'quantity' => "{$day}.3333", 'price' => '8', 'amount' => '1', 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'created_at' => now(), 'updated_at' => now()], range(1, 19));
        DB::table('accruals')->insert($more);
        $this->switchTo('director');
        $this->assertLessThan(40, $count(fn () => $this->assertSame(20, app(Deals::class)->price($first, $this->people['director'], $first->starts_on, decimal('8.1112'), [], 'Səhv yazılıb', fn () => null))));
        // 1.3333 x 8.1112 = 10.8146…, 19.3333 x 8.1112 = 156.8162…
        $this->assertSame(['10.81', '156.82'], [Accrual::live()->where('quantity', '1.3333')->sole()->amount, Accrual::live()->where('quantity', '19.3333')->sole()->amount]);
    }
}
