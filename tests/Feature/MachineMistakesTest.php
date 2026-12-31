<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Machines, when something was written wrong, late or on an old page: whoever puts it right finds a way, and nothing is paid twice in silence. */
class MachineMistakesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 18:00');
        $this->buildProject();
        $this->line('002', '100');
        $this->line('003', '100', 'B02');
    }

    /** It has stood there for ten days. */
    private function digger(?string $price = '50', string $way = 'hour', array $more = [], ?string $owner = 'Elçin Quliyev', string $number = '10-AB-123', ?Project $project = null): Deal
    {
        $deal = $this->came(owner: $owner, more: ['came_on' => '2026-12-10', 'number' => $number, ...$more], project: $project);
        if ($way !== 'hour') {
            $this->rewriteMachine($deal, ['way' => $way], 'director')->assertSessionHasNoErrors();
        }
        if ($price !== null) {
            $this->price($deal, $price, '2026-12-10')->assertSessionHasNoErrors();
        }

        return $deal->refresh();
    }

    private function seen(string $url, string $who): string
    {
        return $this->said($this->switchTo($who)->get($url)->assertOk());
    }

    /** "Sil" on the page of the machine. */
    private function erase(Deal $deal): TestResponse
    {
        $page = route('deals.show', $deal->id);

        return $this->switchTo('manager')->from($page)->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => $this->versionOf($page)]);
    }

    private function errors(): array
    {
        return array_merge(...array_values($this->messages()) ?: [[]]);
    }

    /** @return array<string, list<string>> by the field */
    private function messages(): array
    {
        $errors = session('errors');

        return $errors instanceof ViewErrorBag ? $errors->getBag('default')->messages() : ($errors['default']['messages'] ?? []);
    }

    /** The correction of an approved report, written, sent and approved. */
    private function corrected(DailyReport $report, array $times, array $works = []): DailyReport
    {
        $this->switchTo(User::findOrFail($report->user_id))->post(route('reports.correct', $report->id), ['reason' => 'Vaxt səhvdir'])->assertSessionHasNoErrors();
        $copy = $report->corrections()->latest('id')->firstOrFail();
        if ($works) {
            $this->fill($copy, $works);
        }
        $this->machineTime($copy, $times)->assertSessionHasNoErrors();
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy)->assertSessionHasNoErrors()->assertSessionHas('success');

        return $copy->refresh();
    }

    /** The wrong hours were cancelled with a reason, and the right ones are written by hand. */
    public function test_after_a_cancelled_pay_the_right_time_can_be_written(): void
    {
        $deal = $this->digger('200', 'shift');
        $this->worked([$deal->id => '1'], 1);
        $this->switchTo('manager')->post(route('accruals.cancel', Accrual::sole()->id), ['reason' => 'Yarım gün işləyib'])->assertSessionHasNoErrors();
        $url = route('accruals.create', $deal->id);
        $this->from($url)->post($url, ['quantity' => '0,5', 'day' => '2026-12-19', 'form_key' => $this->key()]);
        // "Bu gün artıq yazılıb: 1 gün, B01. Birlikdə 1,5 gün olur." The day that was cancelled still counts, and nothing says that the report has to be corrected.
        $this->assertSame([], $this->errors());
    }

    /** 6 hours were cancelled, 4 were written instead of them: he is paid for 4, and the machine has worked 4. */
    public function test_cancelled_hours_are_not_worked_hours(): void
    {
        $deal = $this->digger('50');
        $this->worked([$deal->id => '6'], 1);
        $this->switchTo('manager')->post(route('accruals.cancel', Accrual::sole()->id), ['reason' => '4 saat işləyib'])->assertSessionHasNoErrors();
        $this->accrue($deal, '4', ['day' => '2026-12-19'], 'director');
        $this->assertSame('200.00', $this->owed($deal)[0]);
        $this->assertStringContainsString('İşləyib 4 saat', $this->seen(route('deals.show', $deal->id), 'director'));
        $this->assertStringContainsString('Cəmi işləyib 4 saat', $this->seen(route('machines.show', $deal->machine_id), 'director'));
    }

    /** At the gate the wrong owner was chosen, and the first report is approved already. It is corrected, the arrival goes, and is written once more as it was. The old papers stay as they are. */
    public function test_a_machine_whose_time_was_taken_back_can_be_written_anew(): void
    {
        $deal = $this->digger(null);
        $this->accrue($deal, '3', ['day' => '2026-12-18']);
        $this->post(route('accruals.withdraw', Accrual::sole()->id))->assertSessionHasNoErrors();
        $report = $this->worked([$deal->id => '8'], 1);
        $this->assertStringContainsString('ona görə kimin olduğu və haqqın necə hesablandığı dəyişmir', $this->seen(route('deals.edit', $deal->id), 'manager'));
        $this->assertStringNotContainsString('Bəli, sil', $this->seen(route('deals.show', $deal->id), 'manager'));
        $this->corrected($report, [$deal->id => ''], [[$this->line('9', '100'), '5']]);

        $this->assertStringContainsString('“Sil” düyməsini basın və “Texnika gəldi” ilə yenidən yazın', $this->seen(route('deals.edit', $deal->id), 'manager'));
        $page = route('deals.show', $deal->id);
        $this->assertStringContainsString('Onun vaxtı və haqqı geri götürülüb, köhnə sənədlər qalır.', $this->seen($page, 'manager'));
        $this->erase($deal)->assertSessionHasNoErrors()->assertSessionHas('success');

        $rauf = $this->performer('Rauf', 'company');
        $again = $this->came($deal->machine, $rauf, ['came_on' => '2026-12-10'], who: 'manager');
        $this->rewriteMachine($again, ['way' => 'trip'])->assertSessionHasNoErrors();
        $this->accrue($again, '4', ['day' => '2026-12-19'], 'director');
        $this->assertSame(['8 saat', 'hour', true], [qty($report->labours()->sole()->quantity)." {$deal->refresh()->unit}", $deal->kind, $deal->isNever()]);
        $list = $this->seen(route('deals', $this->project->id), 'manager');
        $this->assertStringContainsString('Rauf', $list);
        $this->assertStringNotContainsString('Elçin Quliyev', $list);
        $card = $this->seen(route('machines.show', $deal->machine_id), 'manager');
        $this->assertStringContainsString('Cəmi işləyib 4 reys', $card);
        $this->assertStringNotContainsString('Elçin Quliyev', $card);
        $this->assertStringContainsString('Gəlişi səhvən yazılmışdı.', $this->seen($page, 'manager'));
        $this->assertStringContainsString('səhvən yazılmışdı, silinib', $this->seen(route('performers.show', $deal->performer_id), 'manager'));
        $this->get(route('deals.edit', $deal->id))->assertRedirect($page);
        $this->from($page)->post(route('deals.leave', $deal->id), ['gone_on' => '2026-12-20', 'gone_at' => '18:00']);
        $this->assertTrue($deal->refresh()->isNever());
        $this->assertFalse($this->wages()->of($this->project->id)->isPart && str_contains($this->seen(route('deals', $this->project->id), 'director'), 'Elçin Quliyev'));
    }

    /** An old page of the terms brings nothing back that was deleted. */
    public function test_an_old_page_does_not_bring_a_deleted_machine_back(): void
    {
        $deal = $this->digger(null);
        $report = $this->worked([$deal->id => '8'], 1);
        $this->corrected($report, [$deal->id => ''], [[$this->line('9', '100'), '5']]);
        $url = route('deals.edit', $deal->id);
        $form = $this->formOn($this->switchTo('manager')->get($url), $url);
        $this->erase($deal)->assertSessionHasNoErrors();
        $this->from($url)->put($url, $form);
        $this->assertStringContainsString('səhvən yazılmışdı və silinib', implode(' ', $this->errors()));
        $this->assertTrue($deal->refresh()->isNever());
    }

    /** At the gate the foreman has chosen the wrong name out of the list, that of a master who has got money here for his own work. */
    public function test_the_wrong_owner_can_be_put_right_though_he_was_paid_for_his_own_work(): void
    {
        $right = $this->performer('Vüqar', 'company');
        $master = $this->deal('Elşən', 'fixed', '1000');
        $this->payPerformer($master, $this->account(), '100', isConfirmed: true);
        $deal = $this->came(owner: 'Elşən');
        // "Bu layihədə Elşən üçün ödəniş yazılıb … Səhvdirsə, əvvəlcə ödənişi geri alın": the payment is right, and it is not about the machine.
        $this->rewriteMachine($deal, ['whose' => (string) $right->id])->assertSessionHasNoErrors();
        $this->assertSame('Vüqar', $deal->refresh()->performer->name);
    }

    /** The first evening it was written by the hour, and the agreement is by the trip. The manager does what the page tells him: "Getdi", and "Texnika gəldi" once more. The hours are cancelled, and everything that has a price is counted. */
    public function test_terms_that_are_over_and_owe_nothing_leave_the_cost_complete(): void
    {
        $deal = $this->digger(null);
        $this->worked([$deal->id => '8'], 1);
        $this->left($deal, '2026-12-20', '08:00', 'manager')->assertSessionHasNoErrors();
        $again = $this->came($deal->machine, 'Elçin Quliyev', ['came_on' => '2026-12-20', 'came_at' => '08:00'], who: 'manager');
        $this->rewriteMachine($again, ['way' => 'trip'])->assertSessionHasNoErrors();
        $this->price($again, '40', '2026-12-20', who: 'finance')->assertSessionHasNoErrors();
        $this->worked([$again->id => '3']);
        $this->switchTo('manager')->post(route('accruals.cancel', Accrual::where('deal_id', $deal->id)->sole()->id), ['reason' => 'Reyslə razılaşmışıq'])->assertSessionHasNoErrors();
        $this->assertSame('120.00', $this->owed($again)[0]);
        // "Natamam hesab, çünki: Qiymət yazılmayıb: Elçin Quliyev, Ekskavator, 10-AB-123", for an hour that has no price and never will have one.
        $this->assertFalse($this->wages()->of($this->project->id)->isPart);
        $this->assertStringNotContainsString('Qiymət yazılmayıb', $this->seen(route('deals', $this->project->id), 'director'));
    }

    /** What was agreed as one sum is still owed after it has left, whether its hours were written or not. */
    public function test_a_whole_sum_is_still_asked_for_after_the_machine_has_left(): void
    {
        $deal = $this->digger(null, 'fixed');
        $this->left($deal, '2026-12-19', '18:00')->assertSessionHasNoErrors();
        $this->assertTrue($this->wages()->of($this->project->id)->isPart);
    }

    /** The manager has chosen the trip, as he was asked to. */
    public function test_the_manager_is_not_asked_for_what_he_has_answered(): void
    {
        $deal = $this->digger(null);
        $question = 'Haqqı saatla hesablanmırsa, bunu texnikanın səhifəsində dəyişin.';
        $this->assertStringContainsString($question, $this->seen(route('deals', $this->project->id), 'manager'));
        $this->rewriteMachine($deal, ['way' => 'trip'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString($question, $this->seen(route('deals', $this->project->id), 'manager'));
    }

    /** The same when it cannot be changed any more. */
    public function test_the_manager_is_not_sent_to_change_what_does_not_change(): void
    {
        $deal = $this->digger(null);
        $this->worked([$deal->id => '8'], 1);
        $this->assertStringContainsString('haqqın necə hesablandığı dəyişmir', $this->seen(route('deals.edit', $deal->id), 'manager'));
        $this->assertStringNotContainsString('Haqqı saatla hesablanmırsa, bunu texnikanın səhifəsində dəyişin.', $this->seen(route('deals', $this->project->id), 'manager'));
    }

    /** It stands in B02 and has worked in B01 for an hour. The report about B01 sends the foreman to a button that refuses. */
    public function test_the_report_does_not_deny_a_machine_that_stands_in_another_building(): void
    {
        $this->digger('50', 'hour', ['site_id' => $this->project->sites()->where('code', 'B02')->value('id')]);
        $report = $this->report('foreman', 'B01');
        $url = route('deals.machine', [$this->project->id, 'hesabat' => $report->id]);
        $this->switchTo('foreman')->from($url)->post($url, $this->machineForm());
        $this->assertStringContainsString('bu vaxt artıq bu layihədədir', implode(' ', $this->errors()));
        $told = 'Bu binada texnika yazılmayıb. Başqa binada var: Ekskavator, 10-AB-123 (B02). Vaxtı həmin binanın hesabatında yazılır. Bu binaya keçibsə, binasını layihə rəhbəri dəyişir.';
        $this->assertStringContainsString($told, $this->seen(route('reports.show', $report->id), 'foreman'));
        $this->assertStringContainsString($told, $this->seen(route('reports.machines', $report->id), 'foreman'));
    }

    /** It left and came back, and the report gets a day of the second stay. */
    public function test_a_report_that_moves_to_the_other_stay_says_the_truth(): void
    {
        $first = $this->digger('50');
        $this->left($first, '2026-12-15', '18:00')->assertSessionHasNoErrors();
        $this->came($first->machine, 'Elçin Quliyev', ['came_on' => '2026-12-18']);
        $report = $this->report('foreman', 'B01', ['work_date' => '2026-12-14']);
        $this->machineTime($report, [$first->id => '6'])->assertSessionHasNoErrors();
        $url = route('reports.edit', $report->id);
        $this->put($url, [...$this->formOn($this->get($url), $url), 'work_date' => '2026-12-19'])->assertSessionHasNoErrors();
        // On the 19th it stands there by the other stay, and its hours go over to that one.
        $this->assertNull(session('warning'));
        $second = Deal::orderByDesc('id')->first();
        $this->assertSame([[$second->id, '6']], $report->labours()->get()->map(fn ($row) => [$row->deal_id, qty($row->quantity)])->all());

        // Now it is paid by the trip there, so nobody knows how many there were.
        $this->rewriteMachine($first, [])->assertSessionHasNoErrors();
        $this->switchTo('foreman')->put($url, [...$this->formOn($this->get($url), $url), 'work_date' => '2026-12-14'])->assertSessionHasNoErrors();
        $this->rewriteMachine($second, ['way' => 'trip'])->assertSessionHasNoErrors();
        $this->switchTo('foreman')->put($url, [...$this->formOn($this->get($url), $url), 'work_date' => '2026-12-19'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Bu tarixdə başqa cür hesablanan texnikanın vaxtını yenidən yazın: Ekskavator, 10-AB-123.', (string) session('warning'));
        $this->assertSame(0, $report->labours()->count());
    }

    /** The hours stand in a report that the foreman has not sent, so the manager finds them nowhere. */
    public function test_a_refusal_because_of_a_draft_says_whose_it_is(): void
    {
        $deal = $this->digger('50');
        $draft = $this->report('foreman', 'B01', ['work_date' => '2026-12-19']);
        $this->machineTime($draft, [$deal->id => '6'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->get(route('reports.show', $draft->id))->assertNotFound();
        $this->assertStringContainsString('İşləyib hələ yazılmayıb', $this->seen(route('deals.show', $deal->id), 'manager'));
        $this->left($deal, '2026-12-18', '18:00', 'manager');
        $refusal = json_encode(session('errors'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('19.12.2026 tarixində işlədiyi yazılıb', $refusal);
        $this->assertStringContainsString('Bu vaxt hələ göndərilməyən hesabatdadır, onu müəllifi düzəldir: '.$this->people['foreman']->full_name.'.', $refusal);
        // Once it is approved everybody finds it.
        $this->switchTo('foreman')->post(route('reports.send', $draft->id))->assertSessionHasNoErrors();
        $this->approve($draft)->assertSessionHasNoErrors();
        $this->left($deal, '2026-12-18', '18:00', 'manager');
        $this->assertStringNotContainsString('göndərilməyən', json_encode(session('errors'), JSON_UNESCAPED_UNICODE));
    }

    /** 6 hours came out of the approved report. The manager thinks that they were forgotten and writes them once more, and the director confirms them. */
    public function test_whoever_confirms_hours_reads_what_the_report_says_already(): void
    {
        $deal = $this->digger('50');
        $this->worked([$deal->id => '6'], 1);
        $this->accrue($deal, '6', ['day' => '2026-12-19']);
        $this->assertStringContainsString('6 saat, B01', $this->seen(route('accruals.show', Accrual::where('status', 'waiting')->sole()->id), 'director'));
    }

    /** And the other way round: they were written by hand, and then the foreman sends his report. */
    public function test_whoever_approves_a_report_reads_what_was_written_by_hand_already(): void
    {
        $deal = $this->digger('50');
        $this->accrue($deal, '6', ['day' => '2026-12-19'], 'director');
        $report = $this->report('foreman', 'B01', ['work_date' => '2026-12-19']);
        $this->assertStringContainsString('Bu gün artıq yazılıb: 6 saat, hesabatsız', $this->seen(route('reports.machines', $report->id), 'foreman'));
        $this->machineTime($report, [$deal->id => '6'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertStringContainsString('6 saat, hesabatsız', $this->seen(route('reports.show', $report->id), 'manager'));
    }

    /** Two days were forgotten. After the first one the manager goes back in the browser, types the other day into the same form and presses the button. */
    public function test_going_back_to_write_another_forgotten_day_writes_it(): void
    {
        $deal = $this->digger('50');
        $url = route('accruals.create', $deal->id);
        $form = $this->formOn($this->switchTo('manager')->get($url), $url);
        $this->from($url)->post($url, [...$form, 'quantity' => '6', 'day' => '2026-12-19'])->assertSessionHas('success');
        $this->from($url)->post($url, [...$form, 'quantity' => '5', 'day' => '2026-12-18']);
        $this->assertSame(['18.12.2026 5', '19.12.2026 6'], Accrual::orderBy('from_on')->get()->map(fn (Accrual $accrual) => $accrual->from_on->format('d.m.Y').' '.qty($accrual->quantity))->all());
        // Whoever only corrects the number of the same day does not want both.
        $this->from($url)->post($url, [...$form, 'quantity' => '7', 'day' => '2026-12-19'])->assertSessionHas('warning');
        $this->assertSame(2, Accrual::count());
    }

    /** Whoever writes what may stand in a report already is told so at once, and so is whoever writes it for himself. */
    public function test_whoever_writes_hours_by_hand_is_told_what_stands_there(): void
    {
        $deal = $this->digger('50');
        $this->worked([$deal->id => '6'], 1);
        $url = route('accruals.create', $deal->id);
        $this->switchTo('manager')->post($url, ['quantity' => '2', 'day' => '2026-12-19', 'form_key' => $this->key()])->assertSessionHas('success', 'Hesablama yazıldı. Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq. Bu texnika üçün həmin gün başqa vaxt da yazılıb: 6 saat, B01. Eyni vaxtdırsa, bu hesablamanı geri götürün.');
        $this->switchTo('director')->post($url, ['quantity' => '2', 'day' => '2026-12-18', 'form_key' => $this->key()])->assertSessionHas('success', 'Hesablandı: 2 saat.');
    }

    /** "Yaddan çıxan vaxt" was open while the way of paying changed: eight hours are neither eight trips nor the whole sum. */
    public function test_forgotten_hours_from_an_old_page_do_not_become_something_else(): void
    {
        $deal = $this->digger('40');
        $url = route('accruals.create', $deal->id);
        $form = $this->formOn($this->switchTo('manager')->get($url), $url);
        foreach (['trip', 'fixed'] as $way) {
            $this->rewriteMachine($deal, ['way' => $way])->assertSessionHasNoErrors();
            $this->from($url)->post($url, [...$form, 'quantity' => '8', 'day' => '2026-12-19']);
            $this->assertSame(['Siz yazarkən haqqın necə hesablandığı dəyişib. Aşağıda yoxlayın və yenidən yazın.'], $this->errors(), $way);
        }
        $this->assertSame(0, Accrual::count());
    }

    /** The same with the terms of a master: the page was opened before he had got anything, and since then only a part of it can be changed. */
    public function test_an_old_page_of_a_master_does_not_say_saved_either(): void
    {
        $deal = $this->deal('Elşən', 'fixed', '1000');
        $url = route('deals.edit', $deal->id);
        $form = $this->formOn($this->switchTo('manager')->get($url), $url);
        $this->payPerformer($deal, $this->account(), '100', isConfirmed: true);
        $this->switchTo('manager')->from($url)->put($url, [...$form, 'title' => 'Başqa iş']);
        $this->assertSame(['Siz yazarkən başqa əməkdaş bu razılaşmanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.'], $this->errors());
        $this->assertNull(session('success'));
    }

    /** The manager has opened "Düzəliş et" to write that it is paid by trips and that it belongs to Rauf. While he reads, the foreman writes its first hours. */
    public function test_an_old_page_does_not_say_saved_about_what_it_has_not_saved(): void
    {
        $deal = $this->digger(null);
        $rauf = $this->performer('Rauf', 'company');
        $url = route('deals.edit', $deal->id);
        $form = $this->formOn($this->switchTo('manager')->get($url), $url);
        $this->machineTime($this->report('foreman'), [$deal->id => '6'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->from($url)->put($url, [...$form, 'way' => 'trip', 'whose' => $rauf->id]);
        $this->assertSame(['hour', 'Elçin Quliyev'], [$deal->refresh()->kind, $deal->performer->name]);
        $this->assertNull(session('success'));
        $this->assertNotSame([], $this->errors());
        // What the page of now asks for is saved, and an old one that wants nothing else is no trouble.
        $this->put($url, [...$this->formOn($this->get($url), $url), 'operator' => 'Kamran'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Kamran', $deal->refresh()->operator);
    }

    /** The foreman has the page "Texnika" open and types 8 into "Ekskavator, saat". Meanwhile the manager has written that it is paid by trips. */
    public function test_hours_from_an_old_page_do_not_become_trips(): void
    {
        $deal = $this->digger('40');
        $report = $this->report('foreman');
        $url = route('reports.machines', $report->id);
        $page = $this->switchTo('foreman')->get($url)->assertSee('Ekskavator, 10-AB-123, saat');
        $form = $this->formOn($page, $url);
        $this->rewriteMachine($deal, ['way' => 'trip'])->assertSessionHasNoErrors();
        $this->price($deal, '40', '2026-12-10')->assertSessionHasNoErrors();
        $this->switchTo('foreman')->from($url)->post($url, [...$form, 'rows' => [$deal->id => '8']]);
        // "Texnikanın vaxtı yazıldı.", and in the report stands "8 reys".
        $this->assertSame(['rows.'.$deal->id => ['Siz yazarkən razılaşma dəyişib: indi burada “reys” yazılır. Rəqəmi yoxlayın.']], $this->messages());
        $this->assertSame(0, $report->labours()->count());
    }
}
