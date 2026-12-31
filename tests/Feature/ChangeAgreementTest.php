<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** What the customer has agreed to is a material and how much of it. When a change gives a part of it a line of its own, because of another price, it is still the same material. */
class ChangeAgreementTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->signed();
    }

    /** Asked for by the site and ordered by the buyer. @return list<string> what the buyer is told instead */
    private function order(EstimateLine|ExtraMaterial $item, string $quantity): array
    {
        return $this->place($this->decided($item, $quantity, ['excess_reason' => 'Yenə lazımdır']), $quantity);
    }

    /** @return list<string> */
    private function place(MaterialRequestLine $line, string $quantity): array
    {
        $answer = $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $this->orderForm([[$line, $quantity, '10']]))->assertRedirect();
        if (PurchaseOrder::latest('id')->first()->status === 'ordered') {
            $answer->assertSessionHasNoErrors();

            return [];
        }

        return array_map(fn (string $text) => str_replace("\u{00A0}", ' ', $text), $answer->assertSessionHasErrors()->getSession()->get('errors')->all());
    }

    /** What "Yoxlayın" says about the customer's agreement. @return list<string> */
    private function toCheck(Change $change): array
    {
        $page = $this->said($this->switchTo('manager')->get(route('changes.show', $change->id))->assertOk());
        preg_match_all('/(?:Sifarişçi cəmi|Sorğuda cəmi|Yeni mövqedir)[^.]*\.[^.]*\./u', $page, $found);

        return $found[0];
    }

    /** The example of the customer with the other price: agreed to 100 m², and 40 more are needed. Whether they cost the same or not, nobody has asked the customer about them. */
    public function test_more_of_it_at_another_price_is_not_bought_without_the_customer(): void
    {
        [$same, $other] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '100', more: ['name' => 'Mərmər'])];
        [$first, $second] = [$this->agreed($same, '100'), $this->agreed($other, '100')];
        $said = ['Sifarişçi cəmi 100 m² təsdiq edib, indi 140 m² lazımdır. Yeni versiya lazımdır.'];
        $refused = ['Sifarişçi cəmi 100 m² təsdiqləyib, ondan 0 m² qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.'];
        $this->assertSame($said, $this->toCheck($this->changeInForce($same, '40')));
        $this->assertSame([[], $refused], [$this->order($same, '100'), $this->order($same, '40')]);

        $change = $this->changeInForce($other, '40', '25');
        $part = $this->goesOn($other);
        $this->assertSame(['100', '40'], [qty($other->fresh()->plan()), qty($part->plan())]);
        $this->assertSame($said, $this->toCheck($change));
        $this->assertSame([], $this->order($other, '100'));
        $line = $this->decided($part, '40');
        $this->assertSame($refused, $this->place($line, '40'));
        // The page of the part shows the same agreement, and how little of it is left.
        $page = $this->switchTo('buyer')->get(route('stock.item', [$this->project->id, $part->ref()]))->assertSee(route('approvals.show', $second->id), false);
        $this->assertStringContainsString('Sifarişçinin təsdiqi: Təsdiqlənib', $this->said($page));
        $this->assertStringContainsString('Təsdiqlənən miqdardan qalıb: 0 m²', $this->said($page));

        // The next version asks about both of them, 140 together.
        $next = $this->askAgain($second);
        $this->assertSame([[$other->ref(), '100.0000'], [$part->ref(), '40.0000']], $next->items->map(fn ($row) => [$row->ref(), $row->quantity])->all());
        $this->assertSame(['Sifarişçi cəmi 100 m² təsdiq edib, indi 140 m² lazımdır. Yeni versiya: sorğu hazırlanır.'], $this->toCheck($change));
        $this->sendToCustomer($next);
        $this->customerSays($next)->assertSessionHasNoErrors();
        $this->assertSame([], $this->toCheck($change));
        // The order has waited as a draft, and now it can be given to the supplier.
        $order = PurchaseOrder::latest('id')->first();
        $version = $this->switchTo('buyer')->versionOf(route('orders.show', $order->id));
        $this->put(route('orders.update', $order->id), $this->orderForm([[$line, '40', '10']], ['version' => $version]))->assertSessionHasNoErrors();
        $this->assertSame(['ordered', $next->id, 'approved'], [$order->refresh()->status, $order->lines()->sole()->approval_id, $first->fresh()->status]);
    }

    /** The customer wants to agree to everything. 30 of the 100 m² that they have agreed to are done, and the other 70 get another price: that is no new material. */
    public function test_the_rest_at_another_price_is_bought_by_the_same_agreement(): void
    {
        $line = $this->line('1', '100');
        $this->demandApproval();
        $approval = $this->agreed($line, '100');
        $this->assertSame([], $this->order($line, '30'));
        $this->approve($this->reported([[$line, '30']]))->assertSessionHasNoErrors();
        $change = $this->changeInForce($line, null, '25');
        $part = $this->goesOn($line);
        $this->assertSame(['30', '70'], [qty($line->fresh()->plan()), qty($part->plan())]);
        $this->assertSame([[], []], [$this->toCheck($change), $this->order($part, '70')]);
        $this->assertSame($approval->id, PurchaseOrder::latest('id')->first()->lines()->sole()->approval_id);
        $this->assertSame(['Sifarişçi cəmi 100 m² təsdiqləyib, ondan 0 m² qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.'], $this->order($part, '1'));
        // Another product is asked for: 30 and 70 are the same 100, and nothing is counted twice.
        $next = $this->askAgain($approval);
        $this->assertSame([[$line->ref(), '30.0000'], [$part->ref(), '70.0000']], $next->items->map(fn ($row) => [$row->ref(), $row->quantity])->all());
    }

    /** The customer wants to see one position before it is bought, or all that is bought for one work. */
    public function test_a_rule_goes_on_with_the_rest(): void
    {
        [$tiles, $work, $bricks] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '100', more: ['name' => 'Divarların hörülməsi', 'kind' => 'work']), $this->line('3', '900', more: ['name' => 'Kərpic', 'unit' => 'ədəd'])];
        foreach ([$tiles, $work] as $line) {
            $this->switchTo('manager')->post(route('approvals.rule', $this->project->id), ['movqe' => $line->ref()])->assertSessionHasNoErrors();
        }
        $this->approve($this->reported([[$tiles, '30'], [$work, '40']]))->assertSessionHasNoErrors();
        $this->changeInForce($tiles, null, '25');
        $this->changeInForce($work, null, '25');
        [$rest, $later] = [$this->goesOn($tiles), $this->goesOn($work)];
        $refused = ['Bunu almaq üçün əvvəlcə sifarişçinin təsdiqi lazımdır.'];
        $this->assertSame([$refused, $refused], [$this->order($tiles, '30'), $this->order($rest, '70')]);
        // The bricks are free, until the schedule names them for the rest of the work.
        $this->assertSame([], $this->order($bricks, '300'));
        $task = $this->planned($later, '60', '2027-01-11', '2027-01-15');
        $version = $this->versionOf(route('schedule.material', [$task->id, 'movqe' => $bricks->ref()]));
        $this->post(route('schedule.material', $task->id), ['movqe' => $bricks->ref(), 'version' => $version, 'quantity' => '600'])->assertSessionHasNoErrors();
        $this->approveSchedule('Yeni iş')->assertSessionHasNoErrors();
        $this->assertSame($refused, $this->order($bricks, '600'));
    }

    /** The company offers something else for the part at another price, and the customer agrees to it. From then on each of them has its own agreement. */
    public function test_the_rest_may_have_an_agreement_of_its_own(): void
    {
        $line = $this->line('1', '100', more: ['name' => 'Kafel']);
        $first = $this->agreed($line, '100');
        $change = $this->changeInForce($line, '40', '25');
        $part = $this->goesOn($line);
        $second = $this->agreed($part, '40', ['product' => 'Marazzi']);
        $this->assertSame([], $this->toCheck($change));
        $this->assertSame([[], []], [$this->order($part, '40'), $this->order($line, '100')]);
        $this->assertSame([$second->id, $first->id], PurchaseOrder::orderBy('id')->get()->map(fn (PurchaseOrder $order) => $order->lines()->sole()->approval_id)->all());
        // What was said about the part does not belong to the line, and the next version of its question leaves the part alone.
        $this->assertSame([[$line->ref(), '100.0000']], $this->askAgain($first)->items->map(fn ($row) => [$row->ref(), $row->quantity])->all());
        // That agreement is cancelled: the part cannot go back to the former one by itself.
        $this->switchTo('manager')->post(route('approvals.cancel', $second->id), ['reason' => 'Məhsul yoxdur'])->assertSessionHasNoErrors();
        $this->assertSame(['Təsdiq sorğusu ləğv edilib. Bunu almaq üçün yeni sorğu lazımdır.'], $this->order($part, '1'));
    }

    /** Agreed to and bought outside the estimate, and then it becomes a line of the contract. */
    public function test_what_was_agreed_to_outside_the_estimate_is_agreed_to_as_a_line(): void
    {
        $this->line('1', '100', more: ['name' => 'Başqa']);
        $this->demandApproval();
        $first = $this->project->estimates()->first()->lines()->first()->load(['site', 'estimate']);
        $this->ask($first, '100', ['movqe' => null, 'esas' => 'yox', 'name' => 'Membran', 'unit' => 'm²', 'site_id' => $first->site_id, 'extra_reason' => 'Sifarişçi istəyib']);
        $extra = ExtraMaterial::where('name', 'Membran')->sole();
        $approval = $this->agreed($extra, '100');
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Membran', '120', '20', ['extra_material_id' => $extra->id, 'purchase_price' => '8', 'labor_price' => '4']);
        $this->changeApproved($change);
        $line = EstimateLine::with(['site', 'estimate'])->findOrFail($row->refresh()->estimate_line_id);
        $this->assertSame(['Sifarişçi cəmi 100 m² təsdiq edib, indi 120 m² lazımdır. Yeni versiya lazımdır.'], $this->toCheck($change));
        $this->assertSame([[], ['Sifarişçi cəmi 100 m² təsdiqləyib, ondan 0 m² qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.']], [$this->order($line, '100'), $this->order($line, '20')]);
        // The estimate says how much is needed now, and the outside material has nothing of its own left to ask about.
        $this->assertSame([[$line->ref(), '120.0000']], $this->askAgain($approval)->items->map(fn ($row) => [$row->ref(), $row->quantity])->all());
    }

    /** One answer for two buildings. One of them has a part at another price now: all three share what was agreed to. */
    public function test_places_of_one_answer_and_what_goes_on_with_them_share_it(): void
    {
        [$here, $there] = [$this->line('2', '100', more: ['name' => 'Kafel']), $this->line('2', '60', 'B02', ['name' => 'Kafel'])];
        $approval = $this->agreed($here, '100', ['lines' => [$there->ref() => ['on' => '1', 'quantity' => '60']]]);
        $report = $this->report(more: ['site_id' => $there->site_id]);
        $this->fill($report, [[$there, '20']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
        $this->changeInForce($there, null, '25');
        $part = $this->goesOn($there);
        [, $rest] = [$this->planned($here, '100', '2027-01-11', '2027-01-15'), $this->planned($part, '40', '2027-01-18', '2027-01-20')];
        $this->approveSchedule();
        $this->assertSame([[], []], [$this->order($here, '130'), $this->order($there, '20')]);
        // 10 of the 160 are left. The part needs 40, and 20 are on their way for it already.
        $this->assertSame(['Sifarişçi cəmi 160 m² təsdiqləyib, ondan 10 m² qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.'], $this->order($part, '40'));
        $page = $this->said($this->switchTo('manager')->get(route('schedule.show', $rest->id))->assertOk());
        $this->assertStringContainsString('Təsdiqlənən miqdar çatmır', $page);
        $this->assertStringNotContainsString('Sorğu göndərilməyib', $page);
    }
}
