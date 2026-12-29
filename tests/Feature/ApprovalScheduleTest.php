<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\PurchaseOrder;
use App\Support\Approval\Clearance;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Step 16 with a schedule and with a new estimate: how long an answer may take, and what becomes of rules and questions when the estimate changes. */
class ApprovalScheduleTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    /** @return list<array{string, string, ?int}> of every need of the schedule how far the customer's agreement has come, the last day to buy it, and the question */
    private function needs(): array
    {
        return (new Schedule($this->project->fresh()))->materials()->map(fn (WorkMaterial $need) => [$need->approval, $need->buyBy()->format('d.m.Y'), $need->question])->all();
    }

    private function state(EstimateLine|ExtraMaterial $item): string
    {
        return Clearance::in($this->project->fresh(), [$item])->state($item);
    }

    /** Presses "order" on a new order. @param array<array{MaterialRequestLine, string, ?string}> $lines */
    private function place(array $lines, array $more = []): TestResponse
    {
        return $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $this->orderForm($lines, $more));
    }

    /** A corrected file. The estimator sees purchase prices here, or the file is not taken. */
    private function correct(array ...$rows): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->renewEstimate($rows);
    }

    // ---- the days of the schedule

    /** The customer has agreed to 40 of the 100 that a work needs. The other 60 are not bought before the next answer, so the days that it takes are counted until it has come: otherwise the material is late. */
    public function test_the_days_for_an_answer_count_while_more_is_missing_than_was_agreed_to(): void
    {
        $item = $this->line('1', '100');
        $this->demandApproval();
        $this->putMaterial($this->inForce($item, '100', '2027-03-15', '2027-03-20'), $item, ['delivery_days' => '3', 'approval_days' => '10'])->assertSessionHasNoErrors();
        $this->assertSame([['none', '27.02.2027', null]], $this->needs());
        $approval = $this->agreed($item, '40');
        $this->assertSame([['used', '27.02.2027', $approval->id]], $this->needs());
        $this->assertSays(['Sifarişçinin təsdiqi: Təsdiqlənən miqdar çatmır, yeni versiya lazımdır cavab ən gec 11.03.2027 tarixində lazımdır'], $this->schedule('materiallar'));
        $this->ordered($item, '40');
        $this->assertSame([['used', '27.02.2027', $approval->id]], $this->needs());
        $next = $this->askAgain($approval, ['quantity' => '100']);
        $this->assertSame([['draft', '27.02.2027', $next->id]], $this->needs());
        $this->customerSays($this->sendToCustomer($next))->assertSessionHasNoErrors();
        $this->assertSame([['approved', '11.03.2027', $next->id]], $this->needs());
        // All of it is on its way, and nothing has to be said about the customer any more.
        $this->ordered($item, '60');
        $this->assertStringNotContainsString('Sifarişçinin təsdiqi', $this->schedule('materiallar'));
    }

    /** Two works need 100 each and the customer has agreed to 150. The first work may buy, and the one that comes later waits for another answer: what is left is not enough for it. */
    public function test_what_was_agreed_to_goes_to_the_works_by_their_days(): void
    {
        $item = $this->line('1', '200');
        $this->demandApproval();
        foreach (['Birinci mərtəbə' => ['2027-03-15', '2027-03-20'], 'İkinci mərtəbə' => ['2027-04-05', '2027-04-10']] as $title => [$from, $to]) {
            $this->putMaterial($this->inForce($item, '100', $from, $to, ['title' => $title]), $item, ['delivery_days' => '3', 'approval_days' => '10'])->assertSessionHasNoErrors();
        }
        $approval = $this->agreed($item, '150');
        $this->assertSame([['approved', '11.03.2027', $approval->id], ['used', '20.03.2027', $approval->id]], $this->needs());
    }

    // ---- a new estimate

    /** The new estimate calls a section otherwise. Its rule stops nobody there any more, and the page says that the name is missing. It does not say that nothing is asked for: the site still needs a line that has left the estimate, and that waits for the customer as before. */
    public function test_a_section_with_another_name_stops_nobody_and_is_told_of(): void
    {
        [$roof, $gone] = [$this->line('1', '100'), $this->line('2', '100', more: ['name' => 'Boru'])];
        $this->demandApproval('Dam işləri');
        $lines = [$this->decided($roof, '10'), $this->decided($gone, '10')];
        $this->correct($this->row('1', 'Dam örtüyü', '100', ['section' => 'Örtük']));
        $page = $this->page('approvals', $this->project->id);
        $this->assertSays(['“Dam işləri”: smetada bu bölmə üzrə material yoxdur. Adı dəyişibsə, yeni adı ilə seçilməlidir.'], $page);
        $this->assertStringNotContainsString('tələb olunmur', $page);
        $this->place([[$lines[0], '10', '10'], [$lines[1], '10', '10']], ['lines' => [$lines[1]->id => ['excess_reason' => 'Sahəyə lazımdır']]])->assertSessionHasErrors("lines.{$lines[1]->id}.approval")->assertSessionDoesntHaveErrors("lines.{$lines[0]->id}.approval");
    }

    /** Some sections of an estimate have only works, and what is bought for them stands outside of it. Such a section can be chosen too, or the customer is never asked about that material. */
    public function test_a_section_of_works_can_be_chosen_when_something_is_bought_for_them(): void
    {
        [$cables, $walls] = [$this->line('1', '100', more: ['name' => 'Kabel çəkilişi', 'section' => 'Elektrik']), $this->line('2', '100', more: ['name' => 'Hörgü', 'section' => 'Divar işləri'])];
        $form = $this->requestForm($cables, '200', ['movqe' => null, 'name' => 'Kabel', 'unit' => 'm', 'site_id' => $cables->site_id, 'extra_reason' => 'Kabel çəkilişi üçün', 'esas' => $cables->ref()]);
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $this->correct(...array_map(fn (EstimateLine $line) => $this->row($line->seq, $line->name, '100', ['section' => $line->section, 'kind' => 'İş', 'purchase_price' => null]), [$cables, $walls]));
        $page = $this->page('approvals.rules', $this->project->id);
        $this->assertSays(['Elektrik 1 mövqe'], $page);
        $this->assertStringNotContainsString('Divar işləri', $page);
        $this->demandApproval('Elektrik');
        $this->assertSame('none', $this->state(ExtraMaterial::sole()));
    }

    /** The customer wants another colour, and meanwhile the line has left the estimate. The site still waits for that very material, so the question goes on, or it could never be bought. */
    public function test_a_removed_line_that_is_still_needed_is_asked_about_again(): void
    {
        $item = $this->line('1', '100');
        $this->line('2', '100', more: ['name' => 'Boru']);
        $this->demandApproval();
        $this->represent('customer');
        $line = $this->decided($item, '50');
        $approval = $this->sendToCustomer($this->askCustomer($item));
        $this->correct($this->row('2', 'Boru', '100'));
        $this->assertTrue($item->refresh()->isRemoved());
        $this->customerSays($approval, 'changes', ['comment' => 'Daha açıq rəng olsun'])->assertSessionHasNoErrors();
        $next = $this->askAgain($approval, ['colour' => 'Bej']);
        $this->assertSame([2, [$item->id]], [$next->version, $next->items->pluck('estimate_line_id')->all()]);
        $this->customerSays($this->sendToCustomer($next))->assertSessionHasNoErrors();
        // The estimate does not need it any more, so the buyer says why it is bought.
        $this->place([[$line, '50', '10']], ['lines' => [$line->id => ['excess_reason' => 'Sahəyə lazımdır']]])->assertSessionHasNoErrors();
        $this->assertSame(['ordered', $next->id], [PurchaseOrder::sole()->status, PurchaseOrder::sole()->lines->sole()->approval_id]);
    }

    /** The customer has refused a product for two buildings. One of them is asked about elsewhere by now, and the other has left the estimate and still needs the material: the question goes on with that one, or it could never be bought. */
    public function test_a_question_goes_on_with_a_removed_line_when_the_rest_is_asked_about_elsewhere(): void
    {
        [$gone, $present] = [$this->line('1', '100'), $this->line('1', '100', 'B02')];
        $this->represent('customer');
        $this->decided($gone, '50');
        $approval = $this->sendToCustomer($this->askCustomer($gone, '100', ['lines' => [$present->ref() => ['on' => '1', 'quantity' => '100']]]));
        $this->customerSays($approval, 'refused', ['comment' => 'Rəngi uyğun deyil'])->assertSessionHasNoErrors();
        $draft = $this->askAgain($approval, ['lines' => []]);
        $this->askCustomer($present, '100', ['model' => 'X-300']);
        $this->dropQuestion($draft)->assertSessionHasNoErrors();
        $this->correct($this->row('1', 'Dam örtüyü', '100', ['site' => 'B02']));
        $next = $this->askAgain($approval, ['model' => 'X-400']);
        $this->assertSame([2, [$gone->id]], [$next->version, $next->items->pluck('estimate_line_id')->all()]);
    }

    /** The questions were taken back, and then the new estimate has made mere works of two lines and has left another one out. Nothing is bought for them any more: a new version asks about the rest, and if there is none the page says why. */
    public function test_a_new_version_leaves_out_what_is_no_material_any_more(): void
    {
        [$roof, $gone, $work, $other] = [$this->line('1', '100'), $this->line('2', '50'), $this->line('3', '50'), $this->line('4', '50')];
        $many = $this->askCustomer($roof, '100', ['lines' => [$gone->ref() => ['on' => '1', 'quantity' => '50'], $work->ref() => ['on' => '1', 'quantity' => '50']]]);
        $alone = $this->askCustomer($other, '50');
        foreach ([$many, $alone] as $approval) {
            $this->sendToCustomer($approval);
            $this->post(route('approvals.cancel', $approval->id), ['reason' => 'Smeta dəyişir'])->assertSessionHasNoErrors();
        }
        $isWork = ['kind' => 'İş', 'purchase_price' => null];
        $this->correct($this->row('1', 'Dam örtüyü', '100'), $this->row('3', 'Dam örtüyü', '50', $isWork), $this->row('4', 'Dam örtüyü', '50', $isWork));
        $this->assertSame([$roof->id], $this->askAgain($many)->items->pluck('estimate_line_id')->all());
        $this->from(route('approvals.show', $alone->id))->followingRedirects()->post(route('approvals.renew', $alone->id))->assertOk()->assertSee('Smetada bu mövqe indi materialsız işdir, ona görə sifarişçidən soruşulmur.');
        $this->assertSame(1, $alone->versions()->count());
    }

    /** The plan, the reminders and the requests say which of the equal works it is, and so has the question to the customer to. */
    public function test_a_question_to_the_customer_says_for_which_of_the_equal_works_it_is(): void
    {
        $concrete = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        foreach (['B01' => ['2027-03-15', '2027-03-20'], 'B02' => ['2027-03-08', '2027-03-13']] as $site => $days) {
            $this->putMaterial($this->inForce($this->work('2', '100', $site, ['name' => 'Bünövrə']), '100', ...$days), $concrete, ['quantity' => '40', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        }
        $this->assertSays(['Bünövrə (B02-002)', 'Bünövrə (B01-002)'], $this->schedule('materiallar'));
        // What the customer will read is written there already.
        $this->assertStringContainsString('“Bünövrə (B02-002)” işi', $this->switchTo('buyer')->get(route('approvals.create', [$this->project->id, 'movqe' => $concrete->ref()]))->assertOk()->getContent());
        // The page says it as well, when the answer is awaited too late for the plan.
        $question = $this->askCustomer($concrete, '80', ['decide_by' => '2027-03-10']);
        $this->assertStringContainsString('“Bünövrə (B02-002)” işi üçün material 08.03.2027 tarixinə', $this->page('approvals.show', $question->id));
    }
}
