<?php

namespace Tests\Feature;

use App\Http\Controllers\ApprovalController;
use App\Models\EstimateLine;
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

    /** The project is closed and a question was never answered: nobody waits for it any more, and no page says so. */
    public function test_nobody_waits_for_an_answer_in_a_closed_project(): void
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $this->sendToCustomer($this->askCustomer($this->line('15', '100')));
        $this->travelTo($approval->decide_by->addWeek());
        $pages = fn (): array => [
            $this->page('cabinet.approval', [$this->project->id, $approval->id], 'customer'), $this->page('cabinet.approvals', $this->project->id, 'customer'), $this->page('approvals', $this->project->id, 'manager'),
            $this->page('approvals.show', $approval->id, 'manager'), $this->page('approvals.print', $approval->id, 'manager'),
        ];
        $waits = '/gözlənilir|tarixinə qədər lazımdır|hələ açmayıb|vaxtında gəlməyib|Cavab verə bilər|İmza/u';
        foreach ($pages() as $at => $page) {
            $this->assertMatchesRegularExpression($waits, $page, "page {$at}");
        }
        $this->project->update(['status' => 'closed']);
        foreach ($pages() as $at => $page) {
            $this->assertDoesNotMatchRegularExpression($waits, $page, "page {$at}");
            $this->assertMatchesRegularExpression('/ayihə bağlanıb/u', $page, "page {$at}");
        }
    }

    /** On the pages of the material and of the request it stands how far the question had come, and not that somebody is still at work on it. */
    public function test_the_material_of_a_closed_project_does_not_wait_for_an_answer(): void
    {
        [$sent, $draft, $agreed] = [$this->line('14', '100'), $this->line('15', '100'), $this->line('16', '100')];
        $this->demandApproval();
        $this->represent('customer');
        $this->sendToCustomer($this->askCustomer($sent));
        $this->askCustomer($draft);
        $this->agreed($agreed, '60');
        $asked = $this->ask($sent, '5')->request;
        $says = fn (): array => [
            ...array_map(fn (EstimateLine $line) => $this->page('stock.item', [$this->project->id, $line->id], 'manager'), [$sent, $draft, $agreed]), $this->page('requests.show', $asked->id, 'manager'),
        ];
        $stands = function (array $words) use ($says): void {
            foreach ($says() as $at => $page) {
                $this->assertStringContainsString("Sifarişçinin təsdiqi: {$words[$at]}", $page, "page {$at}");
            }
        };
        $stands(['Cavab gözlənilir, son tarix', 'Sorğu hazırlanır', 'Təsdiqlənib', 'Cavab gözlənilir, son tarix']);
        $this->project->update(['status' => 'closed']);
        $stands(['Cavab verilməyib', 'Sorğu göndərilməyib', 'Təsdiqlənib', 'Cavab verilməyib']);
    }

    /** Agreed to 60, and 100 are needed: that is too little, but it is not nothing. */
    public function test_the_reminder_tells_too_little_from_none(): void
    {
        $item = $this->line('14', '100');
        $this->putMaterial($this->inForce($item, '100', '2027-03-08', '2027-03-19'), $item, ['delivery_days' => '5', 'approval_days' => '3'])->assertSessionHasNoErrors();
        $this->agreed($item, '60');
        $this->travelTo('2027-02-24 09:00');
        $told = implode("\n", $this->told('buyer'));
        $this->assertStringContainsString('Sifarişçinin təsdiqi: təsdiqlənən miqdar çatmır, yeni versiya lazımdır.', $told);
        $this->assertStringNotContainsString('təsdiqi yoxdur', $told);
    }

    /** The colour and the size already stand in the name of the product, beside what has come. */
    public function test_the_receipt_names_the_agreed_product_once(): void
    {
        $item = $this->line('14', '100');
        $this->agreed($item, '100', ['colour' => 'Bej', 'size' => '60 × 60 sm', 'spec' => 'Sürüşmür']);
        $receipt = $this->startReceipt($this->ordered($item, '100'));
        $page = $this->page('receipts.show', $receipt->id, 'storekeeper');
        $this->assertSays(['Sifarişçinin təsdiqlədiyi: Kafel, Marazzi X-200, Bej, 60 × 60 sm', 'Texniki göstəricilər: Sürüşmür'], $page);
        $this->assertSame([1, 1], [substr_count($page, 'Bej'), substr_count($page, '60 × 60 sm')]);
    }

    /** The buyer has the page open while the manager writes the second product anew. "Delete" pressed there tells of it first, and deletes when it is pressed again. */
    public function test_a_product_is_not_deleted_from_an_old_page(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $this->post(route('approvals.option', $approval->id), ['product' => 'Kafel', 'brand' => 'Vitra', 'form_key' => $this->key()])->assertSessionHas('success');
        [$page, $edit] = [route('approvals.show', $approval->id), route('approvals.option.edit', [$approval->id, $approval->options()->get()->last()->id])];
        $press = fn (?string $seen) => $this->switchTo('buyer')->from($page)->followingRedirects()->delete($edit, ['version' => $seen]);
        $seen = $this->switchTo('buyer')->versionOf($page);
        $this->switchTo('manager')->put($edit, ['version' => $this->versionOf($edit), 'product' => 'Kafel', 'brand' => 'Vitra', 'model' => 'V-2'])->assertSessionHas('success');
        $press($seen)->assertSee('Bu arada başqa əməkdaş sorğunu dəyişib. Yoxlayın, sonra silin.')->assertSee('V-2');
        $this->assertSame(2, $approval->options()->count());
        // Every form of the page has the mark in it, that of the variant too.
        $html = $this->switchTo('buyer')->get($page)->getContent();
        $this->assertSame(1, preg_match('~action="'.preg_quote($edit, '~').'".*?name="version" value="(\w+)"~s', $html, $mark));
        $press($mark[1])->assertSee('Variant silindi.');
        $press($mark[1])->assertSee('Variant silindi.');
        $this->assertSame(1, $approval->options()->count());
    }

    /** The button that takes a question back is pressed twice. By then the page has no such form, so the text stands at its top. */
    public function test_a_question_that_was_taken_back_already_says_so(): void
    {
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $press = fn () => $this->switchTo('manager')->from(route('approvals.show', $approval->id))->followingRedirects()->post(route('approvals.cancel', $approval->id), ['version' => 'sent', 'reason' => 'Cavab gəlmir']);
        $press()->assertSee('Sorğu ləğv edildi. O, tarixçədə qalır.');
        $press()->assertSee('Bunu ləğv etmək olmur, vəziyyəti: Ləğv edilib.');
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

    /** The only question of the last page was deleted. The page before it has others, so nobody is told that there are none. */
    public function test_an_empty_page_of_questions_does_not_say_that_there_are_none(): void
    {
        $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        foreach (['approvals' => 'buyer', 'cabinet.approvals' => 'customer'] as $list => $who) {
            $this->switchTo($who)->get(route($list, [$this->project->id, 'sehife' => 2]))->assertRedirect(route($list, $this->project->id));
        }
    }
}
