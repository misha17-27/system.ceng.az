<?php

namespace Tests\Feature;

use App\Http\Controllers\ApprovalController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** What the pages say about an agreement of the customer that was cancelled, replaced or given for several places: the same everywhere. */
class ApprovalStatesTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    public function test_an_agreement_that_was_cancelled_is_called_so_everywhere(): void
    {
        $item = $this->line('14', '100');
        $work = $this->inForce($item, '100', '2027-03-08', '2027-03-19');
        $this->putMaterial($work, $item, ['delivery_days' => '5', 'approval_days' => '3'])->assertSessionHasNoErrors();
        $request = $this->decided($item, '100');
        $approval = $this->agreed($item, '100');
        $this->switchTo('manager')->post(route('approvals.cancel', $approval->id), ['reason' => 'Fikrimizi dəyişdik'])->assertRedirect();

        $pages = [
            'the material' => $this->page('stock.item', [$this->project->id, $item->ref()], 'buyer'),
            'the request' => $this->page('requests.show', $request->request_id, 'buyer'),
            'the form of an order' => $this->page('orders.create', $this->project->id, 'buyer'),
            'what is to be bought' => $this->page('purchases', [], 'buyer'),
            'the material of all works' => $this->schedule('materiallar', 'buyer'),
            'the work' => $this->page('schedule.show', $work->id, 'buyer'),
        ];
        foreach ($pages as $name => $page) {
            $this->assertStringContainsString('Sifarişçinin təsdiqi: Sorğu ləğv edilib', $page, $name);
        }
        $list = $this->page('approvals', $this->project->id, 'buyer');
        $this->assertSays(['Sorğu hazırlanmalıdır Bu materiallar sahədən istənilib, amma sifarişçinin təsdiqi yoxdur.', 'B01-014 Dam örtüyü', 'Sorğu ləğv edilib'], $list);
        $this->assertStringNotContainsString('hələ soruşulmayıb', $list);

        $this->travelTo('2027-02-24 09:00');
        $told = implode("\n", $this->told('buyer'));
        $this->assertStringContainsString('Sifarişçinin təsdiqi yoxdur: sorğu ləğv edilib.', $told);
        $this->assertStringNotContainsString('göndərilməyib', $told);
    }

    /** Agreed to 60 and 60, and each building needs 100: nobody has too much, so the later building waits for another answer as well. */
    public function test_what_was_agreed_to_for_two_buildings_is_shared_out_the_same_way_on_every_page(): void
    {
        [$first, $second] = [$this->line('14', '100', 'B01'), $this->line('15', '100', 'B02')];
        $works = [$this->inForce($first, '100', '2027-03-15', '2027-03-26'), $this->inForce($second, '100', '2027-04-12', '2027-04-23')];
        foreach ([$first, $second] as $number => $line) {
            $this->putMaterial($works[$number], $line, ['delivery_days' => '5', 'approval_days' => '3'])->assertSessionHasNoErrors();
        }
        $this->agreed($first, '60', ['lines' => [$second->ref() => ['on' => '1', 'quantity' => '60']]]);
        $this->decided($second, '100');

        foreach (['the material of all works' => $this->schedule('materiallar'), 'the work' => $this->page('schedule.show', $works[1]->id), 'what is to be bought' => $this->page('purchases', [], 'buyer')] as $name => $page) {
            // Five days of delivery and three for the answer before 12.04.2027. If the answer were there, it would be 06.04.2027.
            $this->assertSame(1, preg_match('/B02-015.*?(02\.04\.2027|06\.04\.2027)/su', $page, $found), $name);
            $this->assertSame('02.04.2027', $found[1], $name);
        }
    }

    public function test_an_answer_that_was_replaced_says_so_on_paper_and_to_the_customer(): void
    {
        $first = $this->agreed($this->line('14', '100'), '100');
        $says = fn (int $id) => [str_contains($this->page('approvals.print', $id, 'manager'), 'Bu təsdiq artıq qüvvədə deyil: sifarişçi sonra başqasını təsdiqləyib.'), str_contains($this->page('cabinet.approval', [$this->project->id, $id], 'customer'), 'Bu qərar daha qüvvədə deyil: sonra başqası təsdiqlənib.')];
        $second = $this->sendToCustomer($this->askAgain($first, ['model' => 'X-400']));
        // The new question alone replaces nothing.
        $this->assertSame([false, false], $says($first->id));
        $this->customerSays($second)->assertSessionHasNoErrors();
        $this->assertSame([[true, true], [false, false]], [$says($first->id), $says($second->id)]);
    }

    /** Somebody has asked about the last material of the second page, and a colleague still has that page open. */
    public function test_the_list_of_what_has_to_be_asked_about_never_ends_in_an_empty_page(): void
    {
        $size = (new \ReflectionClassConstant(ApprovalController::class, 'LACKING'))->getValue();
        $this->demandApproval();
        foreach (range(1, $size + 1) as $number) {
            $this->ask($last = $this->line((string) $number, '100', more: ['name' => "Material {$number}"]), '10');
        }
        $second = fn () => $this->page('approvals', ['id' => $this->project->id, 'sorgusuz' => 2], 'buyer');
        $this->assertSays(["Material {$number}"], $second());
        $this->askCustomer($last, '100');
        $this->assertSays(['Sorğu hazırlanmalıdır', 'Material 1 '], $second());
    }
}
