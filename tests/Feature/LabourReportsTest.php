<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use App\Models\ReportLabour;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** "Bu işi kim görüb?" of the daily report: whom it asks about, what the answers mean, and what the approval makes of them. */
class LabourReportsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private const QUESTION = 'Bu işi kim görüb?';

    private EstimateLine $plaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 18:00');
        $this->buildProject();
        $this->plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
    }

    private function terms(string $who, string $price = '8', array $more = [], ?EstimateLine $line = null): Deal
    {
        return $this->deal($who, 'volume', $price, $line ?? $this->plaster, ['starts_on' => '2026-12-01', ...$more]);
    }

    private function page(DailyReport $report, ?EstimateLine $line = null): string
    {
        return route('reports.work', [$report->id, 'movqe' => ($line ?? $this->plaster)->ref()]);
    }

    /** Opens the page of a work, changes what is given here, and presses "Yaz": everything else goes as it stood there. */
    private function write(DailyReport $report, string $quantity, array $rows = [], array $ticked = [], ?EstimateLine $line = null): TestResponse
    {
        $this->switchTo('foreman');
        $form = $this->formOn($this->get($url = $this->page($report, $line)), route('reports.work', $report->id));
        $typed = ['quantity' => $quantity, 'rows' => $rows + ($form['rows'] ?? []), 'ticked' => $ticked + ($form['ticked'] ?? [])];

        return $this->from($url)->post(route('reports.work', $report->id), [...$form, ...array_filter($typed, fn ($box) => $box !== [])]);
    }

    /** @return array<string, string> what the report has written down about everybody */
    private function answers(DailyReport $report): array
    {
        return ReportLabour::with('deal.performer')->where('report_id', $report->id)->orderBy('deal_id')->get()->mapWithKeys(fn (ReportLabour $said) => [$said->deal->performer->name => box($said->quantity)])->all();
    }

    private function seen(DailyReport $report, string $who = 'manager'): string
    {
        return $this->said($this->switchTo($who)->get(route('reports.show', $report->id))->assertOk());
    }

    private function sendAndApprove(DailyReport $report): void
    {
        $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report->refresh())->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    /** 40 of the 60 m² are Elşən's: 320. The correction says 30: 240, and the former one is cancelled. */
    public function test_a_part_of_the_work_is_his(): void
    {
        $deal = $this->terms('Elşən');
        $report = $this->report();
        $this->switchTo('foreman')->get($this->page($report))->assertOk()->assertSeeInOrder(['Görülən həcm, m²', self::QUESTION, 'Elşən', 'Hamısı deyilsə, nə qədərini?', 'Yaz']);
        $this->assertSaidIn('isler', 'B01-001 yazıldı: 60 m².', $this->write($report, '60', [$deal->id => '40'])->assertSessionHasNoErrors());
        $this->assertSame(['Elşən' => '40'], $this->answers($report));
        $this->assertStringContainsString('Görüb: Elşən 40 m², öz işçilərimiz 20 m²', $this->seen($report, 'foreman'));
        $this->sendAndApprove($report);
        $this->assertSame([['320.00', '0.00', '320.00', '0.00'], "{$report->title()} üzrə hesablandı: Elşən, Suvaq (B01-001), 40 m²"], [$this->owed($deal), LogEntry::latest('id')->value('text')]);
        $this->assertStringContainsString('Görüb: Elşən 40 m², öz işçilərimiz 20 m²', $this->seen($report));

        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Həcm səhvdir'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->sole();
        $this->assertSame([['Elşən' => '40'], ['320.00', '0.00', '320.00', '0.00']], [$this->answers($copy), $this->owed($deal)]);
        // What was said before stands in the boxes.
        $this->assertSame(['60', '40', '1'], [($form = $this->formOn($this->get($this->page($copy)), route('reports.work', $copy->id)))['quantity'], $form['rows'][$deal->id], $form['ticked'][$deal->id]]);
        $this->write($copy, '60', [$deal->id => '30'])->assertSessionHasNoErrors();
        $this->sendAndApprove($copy);
        $this->assertSame(['240.00', '0.00', '240.00', '0.00'], $this->owed($deal));
        $this->assertSame([['cancelled', '40.0000', 'Hesabat düzəldilib'], ['confirmed', '30.0000', null]], Accrual::orderBy('id')->get()->map(fn (Accrual $accrual) => [$accrual->status, $accrual->quantity, $accrual->cancel_reason])->all());
    }

    /** 500 m² at 8 are 4 000. 180 were accepted: 1 440, and 320 are ahead. At 9 from today on 4 320 are agreed, and what was earned stays. */
    public function test_whoever_is_alone_has_done_all_of_it(): void
    {
        $deal = $this->terms('Elşən', more: ['quantity' => '500']);
        $agreed = fn () => (string) Deals::agreed($this->wages()->deals[$deal->id]);
        $this->assertSame('4000.00', $agreed());
        $report = $this->report(more: ['work_date' => '2026-12-19']);
        // Nobody has to press anything more than before: the tick is there already.
        $this->write($report, '180')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Görüb: Elşən 180 m²', $page = $this->seen($report, 'foreman'));
        $this->assertStringNotContainsString('öz işçilərimiz', $page);
        $this->sendAndApprove($report);
        $this->assertSame([['1440.00', '0.00', '1440.00', '0.00'], '4000.00', '320'], [$this->owed($deal), $agreed(), box(Deals::remaining($this->wages()->deals[$deal->id]))]);
        $this->price($deal, '9')->assertSessionHasNoErrors();
        $this->assertSame([['1440.00', '0.00', '1440.00', '0.00'], '4320.00'], [$this->owed($deal), $agreed()]);
    }

    /** The evening of a foreman in a project where nobody is paid by volume that day is the same as it was. */
    public function test_nobody_is_asked_about_without_a_reason(): void
    {
        $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work']);
        $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $this->deal('Tural', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->deal('Beton Servis', 'fixed', '900', $this->plaster, ['starts_on' => '2026-12-01', 'title' => 'Bütün suvaq']);
        $this->terms('Sabir', line: EstimateLine::firstWhere('name', 'Boya'));
        $this->terms('Nicat', more: ['starts_on' => '2026-12-21']);
        $gone = $this->terms('Elşən', more: ['job' => Deals::OTHER]);
        $this->leave($gone, '2026-12-19')->assertSessionHasNoErrors();
        $other = $this->makeProject('Körpü');
        $other->members()->attach(array_column($this->people, 'id'));
        $this->deal('Rauf', 'volume', '8', $this->line('1', '500', project: $other), ['starts_on' => '2026-12-01'], $other);
        $report = $this->report();
        $this->switchTo('foreman')->get($this->page($report))->assertOk()->assertDontSee(self::QUESTION);
        $this->write($report, '60')->assertSessionHasNoErrors();
        $page = $this->seen($report, 'foreman');
        foreach (['Görüb:', 'Kimin gördüyü', 'öz işçilərimiz', 'haqqı'] as $word) {
            $this->assertStringNotContainsString($word, $page);
        }
        $this->sendAndApprove($report);
        $this->assertSame([0, 0], [ReportLabour::count(), Accrual::count()]);
        // Yesterday Elşən was still there.
        $this->switchTo('foreman')->get($this->page($this->report(more: ['work_date' => '2026-12-19'])))->assertSeeInOrder([self::QUESTION, 'Elşən']);
    }

    public function test_several_share_a_job(): void
    {
        $first = $this->terms('Elşən');
        $second = $this->terms('Rauf', '7', ['job' => (string) $first->id]);
        $report = $this->report();
        $url = $this->page($report);
        $this->switchTo('foreman')->get($url)->assertOk()->assertSeeInOrder([self::QUESTION, 'Hər ustanın həcmini yazın, görməyibsə 0', 'Elşən, m²', 'Rauf, m²'])->assertDontSee('Hamısı deyilsə');
        $this->write($report, '60')->assertSessionHasErrors(["rows.{$first->id}" => 'Hər ustanın həcmini yazın, görməyibsə 0.']);
        $this->assertSame(0, $report->works()->count());
        // More than there is: the mistake stands at the last box, and says how much is too much.
        $this->write($report, '60', [$first->id => '40', $second->id => '25,5'])->assertSessionHasErrors(["rows.{$second->id}" => 'Görülən həcm 60 m², ustalara isə 65,5 m² yazılıb. 5,5 m² azaldın.']);
        $form = $this->formOn($this->get($url), route('reports.work', $report->id));
        $this->assertSame(['60', '40', '25,5'], [$form['quantity'], $form['rows'][$first->id], $form['rows'][$second->id]]);
        $this->write($report, '60', [$first->id => '40', $second->id => 'iyirmi'])->assertSessionHasErrors(["rows.{$second->id}" => 'Rəqəm yazın. Məsələn: 12,5']);
        // Whoever has no number beside others who have one did none of it.
        $this->write($report, '60', [$first->id => '40'])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '40', 'Rauf' => '0'], $this->answers($report));
        $this->assertStringContainsString('Görüb: Elşən 40 m², öz işçilərimiz 20 m²', $this->seen($report, 'foreman'));
        $this->write($report, '60', [$second->id => '20'])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '40', 'Rauf' => '20'], $this->answers($report));
        $this->sendAndApprove($report);
        $this->assertStringContainsString('Görüb: Elşən 40 m², Rauf 20 m²', $page = $this->seen($report));
        $this->assertStringNotContainsString('öz işçilərimiz', $page);
        $this->assertSame(['320.00', '140.00'], [$this->owed($first)[0], $this->owed($second)[0]]);
        // Nobody of them at all: our own people did it.
        $next = $this->report('foreman', 'B01', ['work_date' => '2026-12-19']);
        $this->write($next, '10', [$first->id => '0', $second->id => '0'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Görüb: öz işçilərimiz 10 m²', $this->seen($next, 'foreman'));
    }

    /** Two different works on one line, at 3 and at 5: both of them have all 180, so 540 and 900. */
    public function test_another_job_on_the_line_is_asked_about_apart(): void
    {
        $first = $this->terms('Dülgər', '3', ['title' => 'Karkas']);
        $second = $this->terms('Damçı', '5', ['title' => 'Örtük', 'job' => Deals::OTHER]);
        $report = $this->report();
        $this->switchTo('foreman')->get($this->page($report))->assertSeeInOrder(['Bu sətirdə bir neçə ayrı iş var', self::QUESTION, 'Karkas', 'Dülgər', self::QUESTION, 'Örtük', 'Damçı']);
        $this->write($report, '180')->assertSessionHasNoErrors();
        $this->sendAndApprove($report);
        $this->assertSame(['540.00', '900.00'], [$this->owed($first)[0], $this->owed($second)[0]]);
        $this->assertStringContainsString('Karkas. Görüb: Dülgər 180 m² Örtük. Görüb: Damçı 180 m²', $this->seen($report));
    }

    /** One set of the estimate, 120 points at 5: 600. The reports know nothing of points, so the box may stay empty, and there is no 121st. */
    public function test_another_unit_has_a_box_of_its_own(): void
    {
        $wiring = $this->line('2', '1', more: ['name' => 'Elektrik işləri', 'unit' => 'dəst', 'kind' => 'work']);
        $deal = $this->terms('Elşən', '5', ['unit' => 'nöqtə', 'quantity' => '120'], $wiring);
        $report = $this->report();
        $this->switchTo('foreman')->get($this->page($report, $wiring))->assertSeeInOrder([self::QUESTION, 'Elşən, nöqtə', 'istəyə bağlı', 'Razılaşılıb: 120 nöqtə, qalır: 120 nöqtə.']);
        $this->write($report, '1', line: $wiring)->assertSessionHasNoErrors();
        $this->assertSame([[], false], [$this->answers($report), str_contains($this->seen($report, 'foreman'), 'Kimin gördüyü')]);
        $this->write($report, '1', [$deal->id => '121'], line: $wiring)->assertSessionHasErrors(["rows.{$deal->id}" => 'Qalandan çox yazılıb. Həqiqətən çox görülübsə, layihə rəhbəri əvvəlcə razılaşmanı dəyişməlidir.']);
        $this->write($report, '1', [$deal->id => '120'], line: $wiring)->assertSessionHasNoErrors();
        // How much of it our own people did cannot be said in another unit.
        $this->assertStringContainsString('Görüb: Elşən 120 nöqtə', $page = $this->seen($report, 'foreman'));
        $this->assertStringNotContainsString('öz işçilərimiz', $page);
        $this->sendAndApprove($report);
        $this->assertSame([['600.00', '0.00', '600.00', '0.00'], 'confirmed'], [$this->owed($deal), Accrual::sole()->status]);
        // The correction may say the same once more: what the old report has taken is free again for it.
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->sole();
        $this->get($this->page($copy, $wiring))->assertSee('Razılaşılıb: 120 nöqtə, qalır: 120 nöqtə.');
        $this->write($copy, '1', [$deal->id => '110'], line: $wiring)->assertSessionHasNoErrors();
        $this->sendAndApprove($copy);
        $this->assertSame('550.00', $this->owed($deal)[0]);
        $this->switchTo('foreman')->get($this->page($this->report(more: ['work_date' => '2026-12-19']), $wiring))->assertSee('Razılaşılıb: 120 nöqtə, qalır: 10 nöqtə.');
    }

    /** The same work written again takes the place of what was said before, the volume and whoever did it. */
    public function test_an_answer_is_changed(): void
    {
        $deal = $this->terms('Elşən');
        $report = $this->report();
        $this->write($report, '60')->assertSessionHasNoErrors();
        // All of it stays all of it.
        $this->write($report, '80')->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '80'], $this->answers($report));
        $this->write($report, '80', ticked: [$deal->id => '0'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Görüb: öz işçilərimiz 80 m²', $this->seen($report, 'foreman'));
        $this->switchTo('foreman')->assertSame('0', $this->formOn($this->get($this->page($report)), route('reports.work', $report->id))['ticked'][$deal->id]);
        // A number says more than a tick that somebody has forgotten.
        $this->write($report, '80', [$deal->id => '15'])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '15'], $this->answers($report));
        $this->write($report, '10')->assertSessionHasErrors(["rows.{$deal->id}" => 'Görülən həcm 10 m², ustalara isə 15 m² yazılıb. 5 m² azaldın.']);
        $this->assertSame([['Elşən' => '15'], '80.0000'], [$this->answers($report), $report->works()->sole()->quantity]);
        // The work goes, and with it who did it.
        $this->delete(route('reports.remove', [$report->id, 'is', $report->works()->sole()->id]))->assertSessionHasNoErrors();
        $this->assertSame([], $this->answers($report));
    }

    /** Between opening the page and pressing the button the manager has written, changed or deleted terms. */
    public function test_the_terms_change_while_the_page_is_open(): void
    {
        $deal = $this->terms('Elşən');
        $report = $this->report();
        $url = $this->page($report);
        $form = $this->formOn($this->switchTo('foreman')->get($url), route('reports.work', $report->id));
        $second = $this->terms('Rauf', more: ['job' => (string) $deal->id]);
        $this->switchTo('foreman')->from($url)->post(route('reports.work', $report->id), [...$form, 'quantity' => '60'])->assertSessionHasNoErrors();
        // He was not asked about Rauf, and it is all said.
        $this->assertSame(['Elşən' => '60'], $this->answers($report));
        $shared = $this->formOn($this->get($url), route('reports.work', $report->id));
        $this->switchTo('director')->delete(route('deals.drop', [$this->project->id, $second->id]), ['version' => $this->versionOf(route('deals.show', $second->id))])->assertSessionHasNoErrors();
        $gone = 'Siz yazarkən bu işin razılaşması dəyişib. Aşağıda yoxlayın və yenidən yazın.';
        $this->switchTo('foreman')->from($url)->post(route('reports.work', $report->id), [...$shared, 'rows' => [$deal->id => '40', $second->id => '20']])->assertSessionHasErrors(['project' => $gone]);
        $this->assertSame(['Elşən' => '60'], $this->answers($report));
        // Whoever has done nothing is not missed.
        $this->from($url)->post(route('reports.work', $report->id), [...$shared, 'rows' => [$deal->id => '40', $second->id => '0']])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '40'], $this->answers($report));
        // Nobody writes down anything about terms of another work or project.
        $foreign = $this->terms('Sabir', line: $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work']));
        $this->switchTo('foreman');
        foreach ([$foreign->id => '5', 999999 => '5', 'abc' => '5'] as $who => $volume) {
            $this->from($url)->post(route('reports.work', $report->id), ['movqe' => $this->plaster->ref(), 'quantity' => '60', 'rows' => [$who => $volume]])->assertSessionHasErrors(['project' => $gone]);
        }
        $this->from($url)->post(route('reports.work', $report->id), ['movqe' => $this->plaster->ref(), 'quantity' => '60', 'ticked' => [$foreign->id => '1']])->assertSessionHasErrors(['project' => $gone]);
        $this->assertSame(['Elşən' => '40'], $this->answers($report));
    }

    /** The report moves to a day on which somebody had no terms yet. What was said about him cannot count there, and the foreman reads it at once. */
    public function test_a_report_that_moves_out_of_the_terms(): void
    {
        $first = $this->terms('Elşən', more: ['starts_on' => '2026-12-10']);
        $second = $this->terms('Rauf', more: ['starts_on' => '2026-12-18', 'job' => (string) $first->id]);
        $third = $this->terms('Nicat', more: ['starts_on' => '2026-12-01', 'title' => 'Astar', 'job' => Deals::OTHER]);
        $report = $this->report();
        $this->write($report, '60', [$first->id => '40', $second->id => '20', $third->id => '50'])->assertSessionHasNoErrors();
        $head = fn (string $day) => ['work_date' => $day, 'weather' => 'clear', 'workers' => '12'];
        $this->put(route('reports.edit', $report->id), $head('2026-12-19'))->assertSessionHas('success', 'Yadda saxlanıldı.');
        $this->assertSame(['Elşən' => '40', 'Rauf' => '20', 'Nicat' => '50'], $this->answers($report));
        // Without Rauf his twenty would look like those of our own people, so the whole question is asked again.
        $this->put(route('reports.edit', $report->id), $head('2026-12-17'))->assertRedirect(route('reports.show', $report->id))
            ->assertSessionHas('warning', 'Yadda saxlanıldı. Bu tarixdə razılaşması olmayan usta var, ona görə işi kimin gördüyünü yenidən yazın: Suvaq.');
        $this->assertSame(['Nicat' => '50'], $this->answers($report));
        $this->assertStringContainsString('Kimin gördüyü yazılmayıb', $this->seen($report, 'foreman'));
        // Of somebody who did none of it nothing is lost.
        $this->write($report, '60', [$first->id => '0', $third->id => '50'])->assertSessionHasNoErrors();
        $this->put(route('reports.edit', $report->id), $head('2026-12-09'))->assertSessionHas('success', 'Yadda saxlanıldı.');
        $this->assertSame(['Nicat' => '50'], $this->answers($report));
        $this->sendAndApprove($report);
        $this->assertSame(['0.00', '400.00'], [$this->owed($first)[0], $this->owed($third)[0]]);
    }

    /** The terms were written after the report. It is approved all the same, and the volume waits for somebody to say whose it is. */
    public function test_nobody_was_asked(): void
    {
        $report = $this->report();
        $this->write($report, '180')->assertSessionHasNoErrors();
        $deal = $this->terms('Elşən');
        $this->assertStringContainsString('Kimin gördüyü yazılmayıb “Dəyiş” düyməsini basın və yazın', $this->seen($report, 'foreman'));
        // Whoever decides hears what he can do about it.
        $choice = 'Kimin gördüyü yazılmayan iş var. Yazılması üçün hesabatı geri qaytarın və ya təsdiqləyib haqqı özünüz hesablayın.';
        $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame([true, false], [str_contains($this->seen($report, 'manager'), $choice), str_contains($this->seen($report, 'foreman'), $choice)]);
        $this->approve($report->refresh())->assertSessionHasNoErrors();
        $this->assertStringNotContainsString($choice, $this->seen($report, 'manager'));
        $this->assertSame([0, '180', ['0.00', '0.00', '0.00', '0.00']], [Accrual::count(), box($this->wages()->jobs[$deal->id]->left), $this->owed($deal)]);
        $page = $this->switchTo('manager')->get(route('reports.show', $report->id));
        $this->assertStringContainsString('Kimin gördüyü yazılmayıb Haqqı hesabla', $this->said($page));
        $page->assertSee(route('deals.show', $deal->id));
        // Only those who can do something about it are led there.
        $this->assertStringNotContainsString('Haqqı hesabla', $this->seen($report, 'estimator'));
    }

    /** The report says that Elşən did 40 of the 60. Whose the rest is nobody has been asked, if somebody who shares the job is written down only afterwards. */
    public function test_a_partner_is_written_down_after_the_report(): void
    {
        $deal = $this->terms('Elşən');
        $report = $this->report();
        $this->write($report, '60', [$deal->id => '40'])->assertSessionHasNoErrors();
        $this->sendAndApprove($report);
        $left = fn () => box($this->wages()->jobs[$deal->id]->left);
        $this->assertSame('0', $left());
        $tomorrow = $this->terms('Nicat', more: ['job' => (string) $deal->id, 'starts_on' => '2026-12-21']);
        $this->assertSame('0', $left());
        $this->assertStringContainsString('Görüb: Elşən 40 m², öz işçilərimiz 20 m²', $this->seen($report));
        // Rauf was there on that day.
        $partner = $this->terms('Rauf', more: ['job' => (string) $deal->id]);
        $this->assertSame('20', $left());
        $this->assertStringContainsString('Görüb: Elşən 40 m² 20 m² kimin gördüyü yazılmayıb Haqqı hesabla', $this->seen($report));
        // It leads to him: he was not asked, and Elşən has his pay.
        $this->switchTo('manager')->get(route('reports.show', $report->id))->assertSee('<a href="'.route('deals.show', $partner->id).'">Haqqı hesabla</a>', false);
        // Once it is decided the page of the report asks for nothing more.
        $accrual = $this->accrue($partner, '20');
        $this->assertSame('0', $left());
        $this->assertStringNotContainsString('Haqqı hesabla', $this->seen($report));
        app(Accruing::class)->cancel($accrual, $this->people['manager'], 'Səhv');
        // The correction asks about both of them.
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Usta yazılmayıb'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->sole();
        $this->write($copy, '60', [$partner->id => '5'])->assertSessionHasNoErrors();
        $this->sendAndApprove($copy);
        $this->assertSame(['0', '320.00', '40.00', '0.00'], [$left(), $this->owed($deal)[0], $this->owed($partner)[0], $this->owed($tomorrow)[0]]);
        $this->assertStringContainsString('Görüb: Elşən 40 m², Rauf 5 m², öz işçilərimiz 15 m²', $this->seen($copy));
    }

    public function test_what_was_cancelled_by_hand_is_asked_again(): void
    {
        $deal = $this->terms('Elşən');
        $partner = $this->terms('Rauf', more: ['job' => (string) $deal->id]);
        $report = $this->report();
        $this->write($report, '60', [$deal->id => '40', $partner->id => '20'])->assertSessionHasNoErrors();
        $this->sendAndApprove($report);
        $this->switchTo('manager');
        app(Accruing::class)->cancel(Accrual::firstWhere('deal_id', $deal->id), $this->people['manager'], 'Bunu başqası görüb');
        $waits = fn () => box($this->wages()->jobs[$deal->id]->left);
        $this->assertSame('40', $waits());
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Material səhvdir'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->sole();
        $this->assertSame(['Elşən' => '', 'Rauf' => '20'], $this->answers($copy));
        // Nobody has said that our own people did the rest, so it is not said here either.
        $this->assertStringContainsString('Görüb: Rauf 20 m² 40 m² kimin gördüyü yazılmayıb', $this->seen($copy, 'foreman'));
        // Only the volume of Rauf is put right, and nobody has thought of Elşən: he is still not said to have done nothing.
        $this->switchTo('foreman')->get($this->page($copy))->assertSee('Köhnə hesabat üzrə haqqı ləğv edilib: Elşən. Bu işi o görübsə, yenidən yazın.');
        $this->write($copy, '60', [$partner->id => '25'])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '', 'Rauf' => '25'], $this->answers($copy));
        $this->sendAndApprove($copy);
        // Whatever the report says, the volume waits until somebody has decided about it.
        $this->assertSame(['35', '200.00', '0.00'], [$waits(), $this->owed($partner)[0], $this->owed($deal)[0]]);
        // The next correction asks once more, and now it is said that he did none of it.
        $this->switchTo('foreman')->post(route('reports.correct', $copy->id), ['reason' => 'Usta səhvdir'])->assertSessionHasNoErrors();
        $last = $copy->corrections()->sole();
        $this->assertSame(['Elşən' => '', 'Rauf' => '25'], $this->answers($last));
        $this->write($last, '60', [$deal->id => '0'])->assertSessionHasNoErrors();
        $this->sendAndApprove($last);
        $this->assertSame('0', $waits());
        $this->assertStringContainsString('Görüb: Rauf 25 m², öz işçilərimiz 35 m²', $this->seen($last));
    }

    /** The same for somebody who has the job for himself: the tick is not there by itself any more. */
    public function test_the_tick_does_not_come_back_by_itself(): void
    {
        $deal = $this->terms('Elşən');
        $report = $this->report();
        $this->write($report, '60')->assertSessionHasNoErrors();
        $this->sendAndApprove($report);
        $this->switchTo('manager');
        app(Accruing::class)->cancel(Accrual::sole(), $this->people['manager'], 'Bunu başqası görüb');
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Həcm səhvdir'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->sole();
        $form = $this->formOn($this->get($this->page($copy))->assertSee('Köhnə hesabat üzrə haqqı ləğv edilib: Elşən.'), route('reports.work', $copy->id));
        $this->assertSame(['60', '0', ''], [$form['quantity'], $form['ticked'][$deal->id], $form['rows'][$deal->id]]);
        $this->write($copy, '70')->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => ''], $this->answers($copy));
        $this->assertStringContainsString('Kimin gördüyü yazılmayıb', $this->seen($copy, 'foreman'));
        $this->write($copy, '70', ticked: [$deal->id => '1'])->assertSessionHasNoErrors();
        $this->sendAndApprove($copy);
        $this->assertSame('560.00', $this->owed($deal)[0]);
    }

    /** Whoever approves has seen who did the work: when that has changed since, he is asked to look again. */
    public function test_whoever_approves_has_seen_the_answers(): void
    {
        $deal = $this->terms('Elşən');
        $report = $this->report();
        $this->write($report, '60')->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $page = $this->switchTo('manager')->get($url = route('reports.show', $report->id))->assertSee('Təsdiqlədikdə ustaların haqqı da hesablanacaq.');
        $seen = $this->formOn($page, route('reports.approve', $report->id));
        $this->switchTo('director')->post(route('reports.back', $report->id), ['reason' => 'Kim görüb?'])->assertSessionHasNoErrors();
        $this->write($report, '60', [$deal->id => '40'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->switchTo('manager')->from($url)->post(route('reports.approve', $report->id), $seen)->assertSessionHasErrors(['project' => 'Siz baxandan sonra hesabat dəyişib. Yenidən yoxlayın və təsdiqləyin.']);
        $this->assertSame(0, Accrual::count());
        $this->approve($report->refresh())->assertSessionHasNoErrors();
        $this->assertSame('320.00', $this->owed($deal)[0]);
    }

    /** Five of a crew, a master for half a day and three more: nine. Another report has five of them, so four are left for this one. */
    /** Four people on each of four works are asked about, written down and paid with the same questions to the database as two on each of two. */
    public function test_more_people_and_works_do_not_ask_the_database_more_often(): void
    {
        $asked = 0;
        DB::listen(function () use (&$asked): void {
            $asked++;
        });
        $counts = [];
        // The first time some things are asked that are not asked again.
        foreach ([1, 2, 4] as $size) {
            $this->project = $this->makeProject("Körpü {$size}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $works = [];
            foreach (range(1, $size) as $number) {
                $line = $this->line((string) $number, '500', more: ['name' => "İş {$number}", 'kind' => 'work', 'purchase_price' => null]);
                $first = null;
                $volumes = [];
                foreach (range(1, $size) as $at) {
                    $deal = $this->terms("Usta {$number}-{$at}", more: $first ? ['job' => (string) $first->id] : [], line: $line);
                    $first ??= $deal;
                    $volumes[$deal->id] = '10';
                }
                $works[] = [$line, '60', $volumes];
            }
            $report = $this->report();
            $this->fill($report, $works);
            $steps = [
                'the page of a work' => fn () => $this->switchTo('foreman')->get($this->page($report, $works[0][0]))->assertOk()->assertSee("Usta 1-{$size}"),
                'the work is written' => fn () => $this->post(route('reports.work', $report->id), ['movqe' => $works[0][0]->ref(), 'quantity' => '70', 'rows' => $works[0][2]])->assertSessionHasNoErrors()->assertSessionHas('success'),
                'the report of the foreman' => fn () => $this->get(route('reports.show', $report->id))->assertOk()->assertSee("Usta {$size}-{$size}"),
                'another day' => fn () => $this->put(route('reports.edit', $report->id), ['site_id' => $report->site_id, 'work_date' => '2026-12-19', 'weather' => 'clear', 'workers' => '12', 'version' => $this->versionOf(route('reports.edit', $report->id))])->assertSessionHasNoErrors(),
                'it is sent' => fn () => $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors(),
                'it is approved' => fn () => $this->approve($report->refresh())->assertSessionHasNoErrors(),
                'the report of the manager' => fn () => $this->get(route('reports.show', $report->id))->assertOk()->assertSee("Usta {$size}-{$size}"),
                'it is corrected' => fn () => $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors(),
                'the correction is approved' => function () use ($report) {
                    $copy = $report->corrections()->sole();
                    $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
                    $this->approve($copy->refresh())->assertSessionHasNoErrors();
                },
            ];
            foreach ($steps as $what => $step) {
                $asked = 0;
                $step();
                // The copy of a report writes its works one by one.
                $counts[$what][] = $asked - ($what === 'it is corrected' ? $size : 0);
            }
            $this->assertSame([$size * $size, $size * $size], [Accrual::where('project_id', $this->project->id)->where('status', 'confirmed')->count(), Accrual::where('project_id', $this->project->id)->where('status', 'cancelled')->count()]);
        }
        $this->assertSame(array_map(fn (array $asked) => $asked[1], $counts), array_map(fn (array $asked) => $asked[2], $counts));
    }

    public function test_how_many_people_were_there(): void
    {
        $box = fn () => $this->formOn($this->switchTo('foreman')->get(route('reports.create', $this->project->id)), route('reports.create', $this->project->id))['workers'];
        $report = $this->report('manager', more: ['workers' => '5']);
        // Nobody is there who could have been marked: the report is as it was.
        $this->assertSame(['', false], [$box(), str_contains($this->seen($report), 'Davamiyyət')]);
        $crew = $this->deal('Rəşadın dəstəsi', 'day', '30', more: ['starts_on' => '2026-12-01', 'performer_kind' => 'crew']);
        $this->assertStringContainsString('İşçi sayı 5 Davamiyyət hələ yazılmayıb', $this->seen($report));
        $people = array_map(fn (string $name) => $this->deal($name, 'day', '35', more: ['starts_on' => '2026-12-01']), ['Elşən', 'Rauf', 'Tural', 'Vaqif', 'Nicat']);
        $this->mark($crew, '2026-12-20', people: 5);
        foreach ($people as $at => $one) {
            $this->mark($one, '2026-12-20', share: ['0.5', '1', '1', '1', '0'][$at]);
        }
        $this->mark($people[4], '2026-12-19');
        $this->assertStringContainsString('İşçi sayı 5 Davamiyyətdə: 9 nəfər', $this->seen($report));
        $page = $this->switchTo('foreman')->get(route('reports.create', $this->project->id))->assertSee('Davamiyyətdə bu gün 9 nəfər var, 5 nəfər başqa hesabatlarda yazılıb.');
        $this->assertSame('4', $this->formOn($page, route('reports.create', $this->project->id))['workers']);
        // A correction that nobody has approved yet does not count the same people twice.
        $this->post(route('reports.send', $report->id));
        $this->report('foreman', 'B02', ['workers' => '4']);
        $this->switchTo('foreman')->get(route('reports.create', $this->project->id))->assertSee('Davamiyyətdə bu gün 9 nəfər var, hamısı başqa hesabatlarda yazılıb.');
        $this->assertSame('', $box());
        $this->travelTo('2026-12-21 18:00');
        $this->assertSame('', $box());
    }
}
