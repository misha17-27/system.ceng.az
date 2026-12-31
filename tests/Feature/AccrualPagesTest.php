<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\AccrualShare;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use App\Models\Site;
use App\Support\Labour\Accruing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** The pages on which somebody writes what a master has earned, decides about it, cancels it and says which works it belongs to. How it is counted is in AccrualsTest. */
class AccrualPagesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private EstimateLine $plaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 18:00');
        $this->buildProject();
        $this->plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
    }

    /** Opens a page, changes some boxes of its form and presses the button. */
    private function press(string $url, array $typed = [], ?string $action = null): TestResponse
    {
        $page = $this->get($url)->assertOk();

        return $this->from($url)->post($action ?? $url, array_replace_recursive($this->formOn($page, $action ?? $url), $typed));
    }

    private function terms(Deal $deal, string $who = 'manager'): TestResponse
    {
        return $this->switchTo($who)->get(route('deals.show', $deal->id))->assertOk();
    }

    /** Presses a button of a page that has a form of its own. */
    private function button(string $url, string $action, array $typed = []): TestResponse
    {
        return $this->press($url, $typed, $action);
    }

    /** 180 were accepted before anybody was asked, and Elşən has 100 of them. The other 80 stand in the box of Rauf, who shares the job. */
    public function test_what_nobody_has_been_paid_for_is_written_by_hand(): void
    {
        $first = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $second = $this->deal('Rauf', 'volume', '7', $this->plaster, ['starts_on' => '2026-12-01', 'job' => (string) $first->id]);
        $this->accepted($this->plaster, '180', daysAgo: 2);
        $url = route('accruals.create', $first->id);
        $page = $this->terms($first);
        $this->assertStringContainsString('İş haqqı hesablanmayıb: 180 m². Elşən görübsə, “Hesabla” düyməsini basın. Maaş alan öz işçilərimiz görübsə, “Öz işçilərimiz görüb” düyməsini basın. Hesabla Öz işçilərimiz görüb', $this->said($page));
        $page->assertSee('<a class="btn" href="'.$url.'">Hesabla</a>', false);
        // Others only read it.
        foreach (['foreman', 'estimator', 'finance'] as $who) {
            $this->assertStringContainsString('İş haqqı hesablanmayıb: 180 m². Haqqı layihə rəhbəri hesablayır.', $this->said($this->terms($first, $who)->assertDontSee($url)));
        }

        // The number and the day of the report stand there already.
        $form = $this->formOn($this->switchTo('manager')->get($url)->assertOk()->assertSee('Hesabatlarda qəbul edilib: 180 m². Qalır: 180 m².'), $url);
        $this->assertSame(['180', '2026-12-18', ''], [$form['quantity'], $form['day'], $form['note']]);
        $this->assertSaidIn('hesablamalar', 'Hesablandı: 100 m².', $this->press($url, ['quantity' => '100', 'note' => 'Hesabatda yazılmayıb'])->assertSessionHasNoErrors()->assertSessionHas('success'));
        $this->assertSame(['confirmed', '100.0000', '800.00', '2026-12-18', 'Hesabatda yazılmayıb', $this->people['manager']->id], array_values([...Accrual::sole()->only(['status', 'quantity', 'amount']), 'day' => Accrual::sole()->to_on->format('Y-m-d'), ...Accrual::sole()->only(['note', 'user_id'])]));

        $other = route('accruals.create', $second->id);
        $this->assertSame('80', $this->formOn($this->get($other)->assertSee('Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m². Qalır: 80 m².'), $other)['quantity']);
        // One more than there is: the mistake stands at its field, and nothing that was typed is lost.
        $this->press($other, ['quantity' => '80,5', 'day' => '2026-12-19', 'note' => 'Axşam növbəsi'])->assertRedirect($other)->assertSessionHasErrors(['quantity' => 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m². Qalır: 80 m². Bundan çox hesablamaq olmaz.']);
        $kept = $this->formOn($this->get($other), $other);
        $this->assertSame(['80,5', '2026-12-19', 'Axşam növbəsi'], [$kept['quantity'], $kept['day'], $kept['note']]);
        // The same form twice is one accrual.
        $form = $this->formOn($this->get($other), $other);
        $this->post($other, $form)->assertSessionHas('success');
        $this->post($other, $form)->assertRedirect(route('deals.show', $second->id).'#hesablamalar')->assertSessionHas('warning', 'Bu hesablama artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame([2, ['560.00', '0.00', '560.00', '0.00']], [Accrual::count(), $this->owed($second)]);

        // Nothing is left: there is no button, and an old page says why.
        $this->terms($second)->assertDontSee('hesablanmayıb')->assertDontSee('Hesabla</a>', false);
        $this->get($other)->assertRedirect(route('deals.show', $second->id))->assertSessionHas('warning', 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m², Rauf 80 m². Qalır: 0 m². Bundan çox hesablamaq olmaz.');
    }

    /** The other of the two buttons: nobody gets anything for it. */
    public function test_our_own_people_have_done_the_rest(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '180');
        $this->accrue($deal, '100');
        $url = route('deals.settle', $deal->id);
        $this->terms($deal)->assertSee('<a class="btn quiet" href="'.$url.'">Öz işçilərimiz görüb</a>', false);
        $form = $this->formOn($this->get($url)->assertOk()->assertSee('Qalır: 80 m².'), $url);
        $this->assertSame('80', $form['quantity']);
        $this->press($url, ['quantity' => '81'])->assertRedirect($url)->assertSessionHasErrors(['quantity' => 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 100 m². Qalır: 80 m².']);
        $this->assertSame('81', $this->formOn($this->get($url), $url)['quantity']);
        $this->post($url, [...$form, 'quantity' => '30'])->assertRedirect(route('deals.show', $deal->id))->assertSessionHas('success', 'Yazıldı: 30 m² işi öz işçilərimiz görüb.');
        // The second press of the same button does not take 30 more.
        $this->post($url, [...$form, 'quantity' => '30'])->assertRedirect(route('deals.show', $deal->id))->assertSessionHas('warning', 'Bu həcm artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame('30.0000', $deal->refresh()->settled_quantity);
        // Somebody who still has the old page open wants to write something else.
        $this->from($url)->post($url, [...$form, 'quantity' => '20'])->assertSessionHasErrors(['project' => 'Siz yazarkən başqa əməkdaş bu razılaşmanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.']);
        $this->press($url, ['quantity' => '50'])->assertSessionHas('success', 'Yazıldı: 50 m² işi öz işçilərimiz görüb.');
        $this->assertSame(['80.0000', '800.00'], [$deal->refresh()->settled_quantity, $this->owed($deal)[0]]);
        $this->terms($deal)->assertDontSee('hesablanmayıb')->assertSee('Əvvəl hesablaşılıb');
        $this->get($url)->assertRedirect(route('deals.show', $deal->id))->assertSessionHas('warning');
        // There is nothing to compare a whole sum with.
        $gate = $this->deal('Beton Servis', 'fixed', '900');
        $this->switchTo('manager')->get(route('deals.settle', $gate->id))->assertRedirect(route('deals.show', $gate->id))->assertSessionHas('warning', 'Bu razılaşma hesabatlarla tutuşdurulmur.');
    }

    /** The reports give 20 of the 60 to our own people. If Elşən says that he did them too, the manager still can write that. */
    public function test_what_the_reports_give_to_others_can_still_be_his(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '60', [$deal->id => '40']);
        $page = $this->terms($deal)->assertSee('<a class="btn quiet" href="'.route('accruals.create', $deal->id).'">Hesabla</a>', false)->assertDontSee('hesablanmayıb')->assertDontSee('Öz işçilərimiz görüb');
        $this->assertStringContainsString('Hesabatlara görə qalan işi öz işçilərimiz görüb. Elşən görübsə, “Hesabla” düyməsini basın.', $this->said($page));
        // Both numbers of the page add up: 20 of what is left belong to our own people.
        $this->assertStringContainsString('Hesabatlarda qəbul edilib: 60 m², hesablanıb: Elşən 40 m². Qalır: 20 m² (20 m² işi hesabatlara görə öz işçilərimiz görüb).', $this->said($page));
        $this->assertSame('', $this->formOn($this->get($url = route('accruals.create', $deal->id)), $url)['quantity']);
        $this->press($url, ['quantity' => ''])->assertSessionHasErrors(['quantity' => 'Həcmi yazın.']);
        $this->press($url, ['quantity' => '20'])->assertSessionHasNoErrors();
        $this->assertSame('480.00', $this->owed($deal)[0]);
    }

    /** 120 points at 5, and no report knows of them. The manager writes them, the director confirms them: 600. */
    public function test_another_unit_waits_for_the_director(): void
    {
        $wiring = $this->line('2', '1', more: ['name' => 'Elektrik işləri', 'unit' => 'dəst', 'kind' => 'work']);
        $deal = $this->deal('Elşən', 'volume', '5', $wiring, ['unit' => 'nöqtə', 'quantity' => '120', 'starts_on' => '2026-12-01']);
        $page = $this->terms($deal)->assertSee('<a class="btn quiet" href="'.($url = route('accruals.create', $deal->id)).'">Hesabla</a>', false)->assertDontSee('Öz işçilərimiz görüb');
        $this->assertStringContainsString('Görülən həcmi “Hesabla” düyməsi ilə yazın.', $this->said($page));
        $this->assertSame(['', '2026-12-20'], array_values(array_intersect_key($this->formOn($this->get($url)->assertSee('Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq.'), $url), ['quantity' => 1, 'day' => 1])));
        $this->press($url, ['quantity' => '121'])->assertSessionHasErrors(['quantity' => 'Razılaşılıb: 120 nöqtə. Qalır: 120 nöqtə. Bundan çox hesablamaq olmaz.']);
        $this->assertSaidIn('hesablamalar', 'Hesablama yazıldı. Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq.', $this->press($url, ['quantity' => '120']));
        $accrual = Accrual::sole();
        $show = route('accruals.show', $accrual->id);
        // The author waits, and may take it back.
        $page = $this->get($show)->assertOk()->assertDontSee('Təsdiqlə</button>', false)->assertDontSee('Rədd et');
        $this->assertStringContainsString("{$accrual->title()} {$this->project->title()} Təsdiq gözləyir Şirkət rəhbərinin qərarı gözlənilir. Təsdiqlənənə qədər borca daxil olmur.", $this->said($page));
        $this->assertSame(['0.00', '0.00', '0.00', '0.00'], $this->owed($deal));
        $page = $this->switchTo('director')->get($show)->assertOk()->assertDontSee('Geri götür');
        foreach (['Elşən', 'Elektrik işləri (B01-002)', '20.12.2026', '120 nöqtə', '1 nöqtə üçün 5,00 AZN', '600,00 AZN'] as $text) {
            $this->assertStringContainsString($text, $this->said($page));
        }
        $this->button($show, route('accruals.confirm', $accrual->id))->assertRedirect($show)->assertSessionHas('success', 'Təsdiqləndi.');
        $this->assertSame([['600.00', '0.00', '600.00', '0.00'], $this->people['director']->id], [$this->owed($deal), $accrual->refresh()->decided_by]);
        $this->post(route('accruals.confirm', $accrual->id))->assertRedirect($show)->assertSessionHas('warning', "{$accrual->title()} artıq “Təsdiqlənib” vəziyyətindədir.");
        $this->assertStringContainsString('Yazdı Manager', $page = $this->said($this->get($show)));
        $this->assertStringContainsString('Təsdiqlədi Director', $page);
    }

    /** A price that somebody has written in the meantime: whoever confirms has seen another sum. */
    public function test_a_sum_that_has_changed_is_looked_at_again(): void
    {
        $gate = $this->deal('Beton Servis', 'fixed', '900', more: ['title' => 'Darvaza', 'starts_on' => '2026-12-01']);
        $url = route('accruals.create', $gate->id);
        $page = $this->terms($gate);
        $this->assertStringContainsString('İş bitəndə “Hesabla” düyməsini basın: bütün məbləğ bir dəfəyə hesablanır.', $this->said($page));
        $this->assertArrayNotHasKey('quantity', $this->formOn($this->get($url)->assertDontSee('900,00'), $url));
        $this->press($url)->assertSessionHasNoErrors();
        $accrual = Accrual::sole();
        $show = route('accruals.show', $accrual->id);
        $seen = $this->formOn($this->switchTo('director')->get($show)->assertSee('900,00'), $confirm = route('accruals.confirm', $accrual->id));
        $this->price($gate, '1000', who: 'finance')->assertSessionHasNoErrors();
        $this->switchTo('director')->from($show)->post($confirm, $seen)->assertRedirect($show)->assertSessionHasErrors(['project' => 'Siz baxarkən bu hesablama dəyişib. Yoxlayın və yenidən basın.']);
        $this->button($show, $confirm)->assertSessionHasNoErrors();
        $this->assertSame('1000.00', $this->owed($gate)[0]);
        // It counts once.
        $this->terms($gate, 'director')->assertDontSee('Hesabla</a>', false);
        $this->get($url)->assertRedirect(route('deals.show', $gate->id))->assertSessionHas('warning', "Bütün iş artıq hesablanıb: {$accrual->title()}.");
    }

    /** The foreman says that a stage is finished, the manager confirms it or sends it back with a reason. */
    public function test_a_stage_is_finished(): void
    {
        $deal = $this->deal('Beton Servis', 'fixed', '900', more: ['title' => 'Hasar', 'starts_on' => '2026-12-01', 'lines' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        [$posts, $gate] = $deal->stages()->get()->all();
        $url = route('deals.show', $deal->id);
        $press = fn ($stage) => $this->button($url, route('deals.stage', [$deal->id, $stage->id]));
        // Whoever only reads finds no button.
        $this->terms($deal, 'estimator')->assertDontSee('Bitib</button>', false);
        $this->switchTo('foreman')->get(route('accruals.create', $deal->id))->assertForbidden();
        $this->assertSaidIn('merheleler', '“Dirəklər” mərhələsi bitdi. Layihə rəhbəri təsdiqləyəndən sonra haqqı sayılacaq.', $press($posts));
        $first = Accrual::sole();
        $show = route('accruals.show', $first->id);
        $this->assertStringContainsString("Dirəklər Təsdiq gözləyir {$first->title()} Qapı Bitməyib Bitib", $this->said($this->get($url)->assertSee($show)));
        $page = $this->said($this->get($show)->assertOk());
        $this->assertStringContainsString('Layihə rəhbərinin qərarı gözlənilir.', $page);
        $this->assertStringNotContainsString('400', $page);
        // He has pressed it by mistake.
        $this->button($show, route('accruals.withdraw', $first->id))->assertRedirect($show)->assertSessionHas('success', 'Hesablama geri götürüldü.');
        $this->assertStringContainsString('Geri götürülüb', $this->said($this->get($show)->assertDontSee('Geri götür</summary>', false)));
        $press($posts)->assertSessionHasNoErrors();
        $second = Accrual::latest('id')->first();
        $show = route('accruals.show', $second->id);
        $this->switchTo('manager')->from($show)->post(route('accruals.refuse', $second->id), ['reason' => ''])->assertRedirect("{$show}#imtina");
        $this->assertSame('waiting', $second->refresh()->status);
        $this->button($show, route('accruals.refuse', $second->id), ['reason' => 'İki dirək çatmır'])->assertSessionHas('success', 'Hesablama rədd edildi.');
        $this->assertStringContainsString('Rədd edilib. Səbəb: İki dirək çatmır', $this->said($this->switchTo('foreman')->get($show)));
        // The reason stands beside the stage too, and there it can be finished again.
        $this->assertStringContainsString('Səbəb: İki dirək çatmır', $this->said($this->get($url)));
        $press($posts)->assertSessionHasNoErrors();
        $third = Accrual::latest('id')->first();
        $this->switchTo('manager');
        $this->button($show = route('accruals.show', $third->id), route('accruals.confirm', $third->id))->assertSessionHasNoErrors();
        // A stage of his own waits for the director, and an old page finds it finished.
        $form = $this->formOn($this->get($url), $action = route('deals.stage', [$deal->id, $gate->id]));
        $this->assertSaidIn('merheleler', '“Qapı” mərhələsi bitdi. Şirkət rəhbəri təsdiqləyəndən sonra haqqı sayılacaq.', $this->post($action, $form));
        $this->post($action, $form)->assertSessionHas('warning', 'Bu mərhələ artıq yazılıb, təkrar yazılmadı.');
        $own = Accrual::latest('id')->first();
        $this->post(route('accruals.confirm', $own->id), ['version' => 'x'])->assertForbidden();
        $this->switchTo('director');
        $this->button(route('accruals.show', $own->id), route('accruals.confirm', $own->id))->assertSessionHasNoErrors();
        $this->assertSame(['900.00', 4], [$this->owed($deal)[0], Accrual::count()]);
        // The stages were written anew since the page was opened.
        $this->post(route('deals.stage', [$deal->id, 999999]), ['form_key' => $this->key()])->assertSessionHasErrors(['project' => 'Razılaşma dəyişdirilib, bu mərhələ artıq yoxdur. Aşağıda yenidən baxın.']);
    }

    /** 1 440 were paid for work that somebody else did. The pay is cancelled with a reason, the volume waits again, and the money is an advance. */
    public function test_what_was_confirmed_is_cancelled(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $report = $this->accepted($this->plaster, '180', [$deal->id => '180']);
        $accrual = Accrual::sole();
        $show = route('accruals.show', $accrual->id);
        $this->payPerformer($deal, $this->account(), '1000');
        // Finance sees the sums, but no daily report; the foreman sees the report, but no sum.
        $page = $this->switchTo('finance')->get($show)->assertOk()->assertSee(azn('1440'))->assertDontSee(route('reports.show', $report->id))->assertDontSee('Hesablamanı ləğv et');
        $this->assertStringContainsString('Gündəlik hesabat təsdiqlənəndə yazılıb', $this->said($page));
        // Neither does the manager who has approved the report, and with it the pay.
        foreach (['foreman' => false, 'manager' => true] as $who => $cancels) {
            $page = $this->said($this->switchTo($who)->get($show)->assertOk()->assertSee(route('reports.show', $report->id))->assertDontSee('440')->assertDontSee('8,00'));
            $this->assertSame([true, $cancels], [str_contains($page, 'Həcm 180 m²'), str_contains($page, 'Hesablamanı ləğv et')]);
        }
        $this->switchTo('manager')->from($show)->post($cancel = route('accruals.cancel', $accrual->id), ['reason' => ' '])->assertRedirect("{$show}#legv");
        $this->button($show, $cancel, ['reason' => 'İşi Rauf görüb'])->assertRedirect($show)->assertSessionHas('success', 'Hesablama ləğv edildi.');
        $this->assertSame([['0.00', '1000.00', '0.00', '1000.00'], '180'], [$this->owed($deal), box($this->wages()->jobs[$deal->id]->left)]);
        $page = $this->said($this->get($show)->assertDontSee('Hesablamanı ləğv et'));
        $this->assertStringContainsString('Ləğv edilib. Səbəb: İşi Rauf görüb', $page);
        $this->assertStringContainsString('Ləğv etdi Manager', $page);
        $this->post($cancel, ['reason' => 'Yenə'])->assertRedirect($show)->assertSessionHas('warning', "{$accrual->title()} artıq “Ləğv edilib” vəziyyətindədir.");
        $this->assertStringContainsString('İş haqqı hesablanmayıb: 180 m²', $this->said($this->terms($deal)));
        $this->assertStringNotContainsString('440', LogEntry::pluck('text')->implode(' '));
    }

    /** 80 was typed instead of 8, see DealsTest: the old pay says why it does not count any more, the new one stands beside it, and nobody else learns the price. */
    public function test_a_pay_with_a_wrong_price(): void
    {
        $deal = $this->deal('Elşən', 'volume', '80', $this->plaster);
        $report = $this->accepted($this->plaster, '180', [$deal->id => '180']);
        $this->price($deal, '8', '2026-12-20', ['reason' => '80 yox, 8 olmalı idi'])->assertSessionHasNoErrors();
        [$old, $new] = Accrual::orderBy('id')->get()->map(fn (Accrual $accrual) => route('accruals.show', $accrual->id))->all();
        $page = $this->said($this->switchTo('director')->get($old)->assertOk());
        $this->assertStringContainsString('Ləğv edilib. Səbəb: Qiymət düzəldilib', $page);
        $this->assertStringContainsString('Qiymət 1 m² üçün 80,00 AZN Məbləğ 14 400,00 AZN', $page);
        $page = $this->said($this->get($new)->assertOk()->assertSee(route('reports.show', $report->id)));
        $this->assertStringContainsString('Həcm 180 m² Qiymət 1 m² üçün 8,00 AZN Məbləğ 1 440,00 AZN', $page);
        $this->switchTo('foreman');
        foreach ([$old, $new] as $url) {
            $this->get($url)->assertOk()->assertDontSee('AZN')->assertDontSee('440')->assertDontSee('14 400')->assertDontSee('olmalı idi');
        }
        $this->assertStringContainsString('Səbəb: Qiymət düzəldilib', $this->said($this->get($old)));
    }

    /** The report was corrected to 150 after 180 were written by hand. Nothing changes by itself, and nothing more is written until somebody has put it right. */
    public function test_more_than_was_accepted(): void
    {
        $report = $this->accepted($this->plaster, '180');
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->switchTo('manager');
        $this->press(route('accruals.create', $deal->id))->assertSessionHasNoErrors();
        $this->assertSame('1440.00', $this->owed($deal)[0]);
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Həcm səhvdir'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->sole();
        $this->fill($copy, [[$this->plaster, '150']]);
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy->refresh())->assertSessionHasNoErrors();
        $this->assertSame('1440.00', $this->owed($deal)[0]);
        $page = $this->said($this->terms($deal)->assertDontSee('Hesabla</a>', false));
        $this->assertStringContainsString('Qəbul ediləndən çox hesablanıb: 30 m².', $page);
        $this->assertStringContainsString('30 m² çox hesablanıb. Səhv hesablamanı açıb ləğv edin. Ondan sonra bu iş üzrə yeni hesablama yazmaq olar.', $page);
        $this->assertStringContainsString('Bunu layihə rəhbəri düzəldir.', $this->said($this->terms($deal, 'foreman')));
        // Where something was settled before the system, that number may be the wrong one as well.
        $deal->update(['settled_quantity' => '10']);
        $this->assertStringContainsString('40 m² çox hesablanıb. Səhv hesablamanı açıb ləğv edin və ya razılaşmanın düzəlişində “Əvvəl hesablaşılan həcm” rəqəmini azaldın.', $this->said($this->terms($deal)));
        $deal->update(['settled_quantity' => '0']);
        $this->switchTo('manager')->get(route('accruals.create', $deal->id))->assertRedirect(route('deals.show', $deal->id))->assertSessionHas('warning');
        $this->button(route('accruals.show', Accrual::sole()->id), route('accruals.cancel', Accrual::sole()->id), ['reason' => 'Hesabat düzəldilib'])->assertSessionHasNoErrors();
        $url = route('accruals.create', $deal->id);
        $this->assertSame('150', $this->formOn($this->get($url), $url)['quantity']);
    }

    /** 1 500 of a salary: 900 to one work and 400 to another, 200 are not divided. 900 and 601 are too much. */
    public function test_a_pay_is_divided(): void
    {
        $this->travelTo('2026-12-31 18:00');
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $paint = $this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work']);
        $roof = $this->project->sites()->create(['code' => 'B02', 'name' => 'Bina B02']);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $accrual = Accrual::sole();
        [$show, $url] = [route('accruals.show', $accrual->id), route('accruals.divide', $accrual->id)];
        $page = $this->switchTo('finance')->get($show)->assertOk()->assertSee($url);
        $this->assertStringContainsString('Vaqif', $this->said($page));
        $this->assertStringContainsString('Dekabr 2026', $this->said($page));
        // One question at a time: which work, and then how much of it.
        $this->assertStringContainsString('Hansı işlərə və binalara aiddir?', $this->said($this->get($url)->assertOk()));
        $pick = $this->press($url, ['add' => 'is'])->assertRedirect("{$url}?sec=is")->headers->get('Location');
        $this->get($pick)->assertOk()->assertSee('Suvaq')->assertSee($chosen = "{$url}?movqe={$this->plaster->ref()}");
        $this->get("{$url}?sec=is&q=boya")->assertSee('Boya')->assertDontSee('Suvaq');
        $form = $this->formOn($this->get($chosen)->assertOk()->assertSee('B01-001 Suvaq'), $url);
        $this->assertSame(["is{$this->plaster->id}" => ''], $form['rows']);
        // What was typed stays when the next one is chosen.
        $this->from($chosen)->post($url, array_replace_recursive($form, ['rows' => ["is{$this->plaster->id}" => '900'], 'add' => 'is']))->assertRedirect("{$url}?sec=is");
        $next = "{$url}?movqe={$paint->ref()}";
        $form = $this->formOn($this->get($next), $url);
        $this->assertSame(["is{$this->plaster->id}" => '900', "is{$paint->id}" => ''], $form['rows']);
        $form['rows']["is{$paint->id}"] = '601';
        $this->from($next)->post($url, $form)->assertRedirect($next)->assertSessionHasErrors(['rows' => 'Cəmi '.azn('1501').' AZN bölünüb, hesablama isə '.azn('1500').' AZN-dir. 1,00 AZN azaldın.']);
        $this->assertSame('601', $this->formOn($this->get($next), $url)['rows']["is{$paint->id}"]);
        $this->assertStringContainsString('1,00 AZN azaldın.', $this->said($this->from($next)->followingRedirects()->post($url, $form)));
        $form['rows']["is{$paint->id}"] = '400';
        $this->from($next)->post($url, $form)->assertRedirect($show)->assertSessionHas('success', 'Yadda saxlanıldı.');
        $this->assertStringContainsString('B01-001 Suvaq 900,00 AZN B01-002 Boya 400,00 AZN Bölünməyib 200,00 AZN', $this->said($this->get($show)));
        // A building is chosen in the same way, and an empty box takes a row away.
        $this->press($url, ['add' => 'bina'])->assertRedirect("{$url}?sec=bina");
        $this->get("{$url}?sec=bina")->assertOk()->assertSee('B02')->assertDontSee('<span class="code">'.Site::GENERAL.'</span>', false);
        $form = $this->formOn($this->get("{$url}?bina=B02"), $url);
        $form['rows']["bina{$roof->id}"] = '600';
        $form['rows']["is{$paint->id}"] = '';
        $this->post($url, $form)->assertRedirect($show);
        $this->assertSame([["{$this->plaster->id}", '900.00'], ["b{$roof->id}", '600.00']], $accrual->shares()->get()->map(fn (AccrualShare $share) => [$share->estimate_line_id === null ? "b{$share->site_id}" : "{$share->estimate_line_id}", $share->amount])->all());
        $this->assertStringNotContainsString('Bölünməyib', $this->said($this->get($show)));
        // The second press of an old page: a colleague has divided it anew since.
        $old = $form;
        $old['rows']["bina{$roof->id}"] = '1';
        $this->from($url)->post($url, $old)->assertSessionHasErrors(['project' => 'Siz yazarkən başqa əməkdaş bu hesablamanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.']);
        // Whoever has no prices sees that there is a pay, but not how it is divided.
        $page = $this->said($this->switchTo('manager')->get($show)->assertOk()->assertDontSee($url));
        foreach (['900', 'Bölünməyib', 'AZN'] as $text) {
            $this->assertStringNotContainsString($text, $page);
        }

        // The next month finds the same works in its boxes, and nothing of it is written yet.
        $this->travelTo('2027-01-31 18:00');
        $this->confirmSalaries('2027-01-01', unmarkedWorked: true);
        $january = Accrual::latest('id')->first();
        $form = $this->formOn($this->switchTo('finance')->get($next = route('accruals.divide', $january->id))->assertSee('Keçən dəfəki bölgü yazılıb. Yoxlayın və yadda saxlayın.'), $next);
        $this->assertSame(["is{$this->plaster->id}" => '900', "bina{$roof->id}" => '600'], $form['rows']);
        $this->assertSame(0, $january->shares()->count());
        // What belongs to one line is not divided.
        $volume = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2027-01-01']);
        $this->accepted($this->plaster, '10', [$volume->id => '10']);
        $whole = Accrual::latest('id')->first();
        $this->switchTo('finance')->get(route('accruals.show', $whole->id))->assertDontSee(route('accruals.divide', $whole->id))->assertDontSee('Bölünməyib');
        $this->get(route('accruals.divide', $whole->id))->assertRedirect(route('accruals.show', $whole->id))->assertSessionHas('warning', 'Bu hesablama bütövlükdə bir işə aiddir: Suvaq (B01-001).');
    }

    /** A project of others and a closed one. */
    public function test_nothing_changes_where_it_must_not(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '180', [$deal->id => '100']);
        $accrual = Accrual::sole();
        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('director');
        $this->get(route('accruals.show', $accrual->id))->assertOk()->assertDontSee('Hesablamanı ləğv et');
        $this->terms($deal, 'director')->assertDontSee('Hesabla</a>', false);
        foreach ([route('accruals.create', $deal->id), route('deals.settle', $deal->id)] as $url) {
            $this->get($url)->assertRedirect()->assertSessionHas('warning');
            $this->post($url, ['quantity' => '1', 'day' => '2026-12-20', 'form_key' => $this->key()]);
        }
        $this->post(route('accruals.cancel', $accrual->id), ['reason' => 'Səhv']);
        $this->assertSame([1, 'confirmed', '0.0000'], [Accrual::count(), $accrual->refresh()->status, $deal->refresh()->settled_quantity]);
        $this->project->members()->detach($this->people['manager']);
        $this->switchTo('manager');
        foreach ([route('accruals.show', $accrual->id), route('accruals.create', $deal->id), route('deals.settle', $deal->id)] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->post(route('accruals.cancel', $accrual->id), ['reason' => 'Səhv'])->assertNotFound();
    }

    /** 1 500 waits, divided 900 + 400, and the price becomes 1 000: the parts would be more than the whole, so it is divided anew. A higher price leaves them alone. */
    public function test_the_parts_are_never_more_than_a_new_price(): void
    {
        $roof = $this->line('2', '10', more: ['name' => 'Dam', 'kind' => 'work']);
        $deal = $this->deal('Elşən', 'fixed', '1500', more: ['title' => 'Evin təmiri', 'starts_on' => '2026-12-01']);
        $accrual = $this->accrue($deal);
        $director = $this->people['director'];
        app(Accruing::class)->divide($accrual, $director, [['estimate_line_id' => $this->plaster->id, 'amount' => '900'], ['estimate_line_id' => $roof->id, 'amount' => '400']], Accruing::version($accrual));
        $parts = fn () => [$accrual->refresh()->amount, $accrual->shares()->pluck('amount')->all()];
        $this->switchTo('director')->button(route('deals.show', $deal->id), route('deals.price', $deal->id), ['price' => '1300'])->assertSessionHasNoErrors();
        $this->assertSame(['1300.00', ['900.00', '400.00']], $parts());
        $this->button(route('deals.show', $deal->id), route('deals.price', $deal->id), ['price' => '1000'])->assertSessionHasNoErrors();
        $this->assertSame(['1000.00', []], $parts());
        $this->get(route('accruals.show', $accrual->id))->assertOk()->assertDontSee(azn('900').' AZN');
    }
}
