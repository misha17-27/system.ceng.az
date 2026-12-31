<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Notice;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Supply\Supply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksChanges;
use Tests\ChecksDrawings;
use Tests\TestCase;

/** Step 21: one material that a change of the contract has put under several codes is needed, bought, drawn and called too much only once. */
class ChangeMaterialTest extends TestCase
{
    use ChecksChanges, ChecksDrawings, RefreshDatabase;

    /** Bought outside the estimate, and it has come. */
    private function extra(string $name, string $quantity, string $unit = 'm²'): ExtraMaterial
    {
        $this->ask($this->plaster, $quantity, ['movqe' => null, 'esas' => 'yox', 'name' => $name, 'unit' => $unit, 'site_id' => $this->plaster->site_id, 'extra_reason' => 'Sifarişçi istəyib']);
        $extra = ExtraMaterial::where('name', $name)->sole();
        $this->bring($extra, $quantity);

        return $extra;
    }

    /** @return list<string> how much is still to be bought of each of them */
    private function toBuy(EstimateLine|ExtraMaterial ...$items): array
    {
        return array_map(fn (EstimateLine|ExtraMaterial $item) => qty($this->need($item->fresh())->toBuy() ?? '-999'), $items);
    }

    /** @return array<string, string> what one person has not read of that kind yet, by what it is about */
    private function told(string $type, string $who): array
    {
        return Notice::where('type', $type)->where('notifiable_id', $this->people[$who]->id)->whereNull('read_at')->get()->mapWithKeys(fn (Notice $notice) => [$notice->subject => str_replace("\u{00A0}", ' ', $notice->data['text'])])->all();
    }

    // ---- bought outside the estimate

    /** 100 were bought outside. A line of 100 needs nothing more, and one of 130 needs 30. */
    public function test_what_was_bought_outside_is_there_for_the_line_that_it_becomes(): void
    {
        $this->signed();
        foreach (['100' => '0', '130' => '30'] as $quantity => $left) {
            $extra = $this->extra("Membran {$quantity}", '100');
            $record = fn () => $this->said($this->switchTo('director')->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertOk());
            $this->assertStringContainsString('gəlib: 100 m² Büdcədə yoxdur, qiyməti məlum deyil Məsul: Estimator', $record());
            $this->assertNull($this->need($extra)->toBuy());
            $change = $this->changeAsked();
            $row = $this->changeNew($change, $extra->name, (string) $quantity, '30', ['extra_material_id' => $extra->id, 'purchase_price' => '20', 'labor_price' => '4']);
            $this->changeApproved($change);
            $line = EstimateLine::findOrFail($row->refresh()->estimate_line_id);
            $this->assertSame([$left, $left], $this->toBuy($line, $extra));
            // The estimator need not confirm any more what the customer pays for.
            $this->assertSame([$line->id, true, 'director'], [$extra->refresh()->line_id, $extra->isApproved(), User::findOrFail($extra->approved_by)->username]);
            $this->assertStringContainsString('gəlib: 100 m² Müqavilə dəyişikliyi ilə smetaya əlavə olunub, qiyməti məlum deyil Təsdiqlədi: Director', $record());
        }
        $this->assertSame([], $this->told('extra', 'estimator'));
        $this->move($extra, 'ver', '100')->assertSessionHasNoErrors();

        // What has become a line does not become one once more.
        $change = $this->changeAsked();
        $this->changeNew($change, $extra->name, '5', '30', ['extra_material_id' => $extra->id]);
        $this->assertSame(["B01, yeni: {$extra->name}: bu material artıq smetadadır"], array_column((new ChangeCheck($change->refresh()))->touched(), 'text'));
    }

    /** The storekeeper and the foreman go on writing it under the code that it was bought under. */
    public function test_a_line_whose_outside_material_is_used_cannot_be_taken_out(): void
    {
        $this->signed();
        $extra = $this->extra('Membran', '100');
        $row = $this->changeNew($change = $this->changeAsked(), 'Membran', '100', '30', ['extra_material_id' => $extra->id]);
        $this->changeApproved($change);
        $line = EstimateLine::findOrFail($row->refresh()->estimate_line_id);
        $this->move($extra, 'ver', '40')->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $line, isOut: true);
        $this->useOnSite($extra, '10');
        $this->assertSame("{$line->load('site')->code()} Membran. ".ChangeCheck::WORKED, $this->problemsOf($change)[0]);
        $this->assertSame(['out' => ChangeCheck::WORKED], $this->refusal(fn () => $this->changeRow($this->changeAsked(), $line, isOut: true)));
    }

    // ---- a part at another price

    /** 500 are ordered, and then 200 of them get another price: nothing is missing and nothing is too much. */
    public function test_what_was_ordered_covers_the_part_at_another_price(): void
    {
        $this->signed();
        $line = $this->line('2', '500', more: ['name' => 'Kafel', 'sale_price' => '25']);
        $this->ordered($line, '500');
        $this->approve($this->reported([[$line, '300']]))->assertSessionHasNoErrors();
        $this->changeInForce($line, null, '27');
        $part = EstimateLine::where('name', 'Kafel')->where('id', '!=', $line->id)->sole();
        $this->assertSame(['300.0000', '200.0000'], [$line->refresh()->quantity, $part->quantity]);
        $this->assertSame(['0', '0'], $this->toBuy($line, $part));
        $this->assertSame([[], [], []], [$this->told('surplus', 'buyer'), $this->told('change_stock', 'buyer'), (new ChangeCheck($this->changeAsked()))->surplus()]);

        // The part itself gets less, and what is too much of the order is said once.
        $order = PurchaseOrder::sole();
        $this->changeInForce($part, '-50');
        $this->assertSame(['-50', '-50'], $this->toBuy($line, $part));
        $this->assertSame(["order:{$order->id}" => 'Sifariş № 1, Metal MMC. Kafel (B01-002): 50 m² artıqdır, indi cəmi 450 m² lazımdır'], $this->told('surplus', 'buyer'));
        // And if it goes altogether, the first line stays, and what is done of it.
        $this->changeInForce($part->refresh(), isOut: true);
        $this->assertSame(['-200', '-200'], $this->toBuy($line, $part));
        $change = $this->changeAsked();
        $this->assertSame(['quantity' => 'Artıq 300 m² (davamı ilə birlikdə) görülüb, bundan az ola bilməz.'], $this->refusal(fn () => $this->changeRow($change, $line, '-10')));
    }

    /** What is done of one of them is compared with both together. */
    public function test_what_is_done_is_compared_with_the_line_and_what_goes_on_with_it(): void
    {
        $this->signed();
        $line = $this->line('2', '500', more: ['name' => 'Kafel', 'sale_price' => '25']);
        $this->approve($this->reported([[$line, '300']], daysAgo: 1))->assertSessionHasNoErrors();
        $this->changeInForce($line, null, '27');
        $part = EstimateLine::where('name', 'Kafel')->where('id', '!=', $line->id)->sole();
        // The foreman goes on writing under the first line.
        $this->approve($this->reported([[$line, '120']]))->assertSessionHasNoErrors();
        $change = $this->changeAsked();
        $this->assertSame(['quantity' => 'Artıq 420 m² (davamı ilə birlikdə) görülüb, bundan az ola bilməz.'], $this->refusal(fn () => $this->changeRow($change, $part, '-81')));
        $this->changeRow($change, $part, '-80');
        $this->assertSame([], $this->problemsOf($change));
        // Of the part itself nothing is done yet, but without it there would be less than what is done.
        $this->assertSame(['quantity' => 'Artıq 420 m² (davamı ilə birlikdə) görülüb, bundan az ola bilməz.'], $this->refusal(fn () => $this->changeRow($change, $part, isOut: true)));
    }

    /** The drawing has 140, the estimate 100, and 40 more come at another price. */
    public function test_the_drawings_know_nothing_of_prices(): void
    {
        $this->signed();
        $line = $this->line('2', '100', more: ['name' => 'Kafel']);
        $volume = $this->volume($this->drawing(), $line, '140');
        $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
        $this->assertSame(['140'], $this->toBuy($line));
        $this->changeInForce($line, '40', '30');
        $part = EstimateLine::where('name', 'Kafel')->where('id', '!=', $line->id)->sole();
        // Both of them together are what the drawing has. Alone, 140 and 40 more would be needed.
        $this->assertSame(['Kafel: none none'], $this->questions());
        $this->assertSame(['140', '140'], $this->toBuy($line, $part));
        $this->ordered($part, '140');
        $this->assertSame(['0', '0'], $this->toBuy($line, $part));
        $this->assertSame(0, $this->check()->silent()->whereIn('id', [$line->id, $part->id])->count());

        // Another sheet, and the question counts what both of them have.
        $this->correctVolume($volume, ['quantity' => '150'])->assertSessionHasNoErrors();
        $gap = $this->gap($line);
        $this->assertSame(['quantity', '140', '10', true], [$gap->kind, qty($gap->inEstimate()), qty($gap->more()), $gap->isOpen()]);
        $this->assertStringContainsString('Smetada 140 m² Cizgidə 150 m² Fərq +10 m²', $this->gapPage($line));
        // A volume that is written down now is still found by its name, although two lines are called so.
        $this->assertSame($line->id, $this->volume($this->drawing('AR-13'), 'Kafel', '5')->refresh()->estimate_line_id);
    }

    /** What the estimate has lost is nobody's part any more: the one that is left stands for it. */
    public function test_when_the_first_line_goes_its_part_stays_what_it_was(): void
    {
        $this->signed();
        $line = $this->line('2', '100', more: ['name' => 'Kafel']);
        $this->volume($this->drawing(), $line, '140');
        $this->changeInForce($line, '40', '30');
        $part = EstimateLine::where('name', 'Kafel')->where('id', '!=', $line->id)->sole();
        $this->bring($line, '60');
        $this->changeInForce($line, isOut: true);
        // 60 m² lie here under the code of the line that is gone, and 40 are needed.
        $this->assertSame(['-20', '-20'], $this->toBuy($line, $part));
        $gap = $this->gap($part);
        $this->assertSame(['quantity', '40', '100'], [$gap->kind, qty($gap->inEstimate()), qty($gap->more())]);
    }

    // ---- the customer's agreement about the material

    /** The customer has agreed to a product for 100 m². With 140 in the estimate the next version of that question proposes 140, and until it is answered no more than 100 can be ordered. */
    public function test_the_agreement_about_the_material_is_still_for_the_former_volume(): void
    {
        $this->signed();
        $line = $this->line('2', '100', more: ['name' => 'Kafel']);
        $this->demandApproval();
        $approval = $this->agreed($line, '100');
        $this->changeInForce($line, '40');
        $asked = $this->decided($line, '140');
        $form = fn (Approval $approval, array $more = []) => $this->orderForm([[$asked, '140', '10']], ['lines' => [$asked->id => ['agreed' => (string) $approval->id]], ...$more]);
        $refused = $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $form($approval))->assertSessionHasErrors("lines.{$asked->id}.quantity");
        $this->assertStringContainsString('100 m²', str_replace("\u{00A0}", ' ', implode(' ', $refused->getSession()->get('errors')->all())));
        $order = PurchaseOrder::sole();
        $this->assertSame('draft', $order->status);
        $this->post(route('approvals.renew', $approval->id))->assertSessionHasNoErrors();
        $next = Approval::latest('id')->first();
        $this->assertSame([2, '140.0000'], [$next->version, $next->items()->sole()->quantity]);
        $this->sendToCustomer($next);
        $this->customerSays($next)->assertSessionHasNoErrors();
        $version = $this->switchTo('buyer')->versionOf(route('orders.show', $order->id));
        $this->put(route('orders.update', $order->id), $form($next, ['version' => $version]))->assertSessionHasNoErrors();
        $this->assertSame(['ordered', ['0']], [$order->refresh()->status, $this->toBuy($line)]);
    }

    // ---- who is told

    /** The buyer has to know how much is needed now, and the storekeeper what lies there for nobody. */
    public function test_the_buyer_and_the_storekeeper_are_told_what_concerns_them(): void
    {
        $this->signed();
        $line = $this->line('2', '500', more: ['name' => 'Kafel']);
        $this->changeInForce($line, '40');
        $page = "stock:{$this->project->id}/{$line->id}";
        $this->assertSame([[$page => 'Dəyişiklik № 1: Kafel +40 m²'], []], [$this->told('change_stock', 'buyer'), $this->told('change_stock', 'storekeeper')]);
        $this->switchTo('buyer')->get(Notice::where('type', 'change_stock')->first()->url())->assertOk();
        $this->assertSame([], $this->told('change_stock', 'buyer'));

        $this->bring($line, '300');
        $order = $this->ordered($line, '240');
        $work = $this->line('3', '10', more: ['name' => 'Rəngləmə', 'kind' => 'work', 'purchase_price' => null]);
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $line, '-340'), $work, '5');
        app(Changes::class)->setSurplus($change, $this->people['manager'], 'Başqa obyektə veriləcək');
        $this->changeApproved($change);
        $text = 'Dəyişiklik № 2: Kafel -340 m². Artıq qalır: Kafel 340 m²';
        $this->assertSame([[$page => $text], [$page => $text]], [$this->told('change_stock', 'buyer'), $this->told('change_stock', 'storekeeper')]);
        // The order that brings too much has a notice of its own.
        $this->assertSame(["order:{$order->id}" => 'Sifariş № 1, Metal MMC. Kafel (B01-002): 240 m² artıqdır, indi cəmi 200 m² lazımdır'], $this->told('surplus', 'buyer'));

        // Several materials lead to the whole list.
        $both = $this->changeRow($this->changeAsked(), $line, '10');
        $this->changeNew($both, 'Lampa', '4', '10', ['unit' => 'ədəd', 'kind' => 'material']);
        $this->changeApproved($both);
        $this->assertSame('Dəyişiklik № 3: Kafel +10 m², Lampa +4 ədəd', $this->told('change_stock', 'buyer')["stock:{$this->project->id}"]);
        $this->switchTo('buyer')->get(route('stock', $this->project->id))->assertOk();
        $this->assertArrayNotHasKey("stock:{$this->project->id}", $this->told('change_stock', 'buyer'));
    }

    /** No work of the schedule changes by it, and still the reminders are counted again: the customer wants to agree to the material of a section, and the estimate has no such section any more. */
    public function test_a_rule_of_the_customer_whose_section_goes_is_told_to_the_manager(): void
    {
        $this->signed();
        $lamp = $this->line('2', '10', more: ['name' => 'Lampa', 'section' => 'İşıqlandırma']);
        $this->demandApproval('İşıqlandırma');
        $this->assertSame([], $this->told('approval_rule', 'manager'));
        $this->changeInForce($lamp, isOut: true);
        $this->assertSame(["approval_rules:{$this->project->id}" => '“İşıqlandırma”: smetada bu bölmə üzrə material yoxdur. Adı dəyişibsə, sifarişçinin təsdiqi üçün yeni adı ilə seçilməlidir'], $this->told('approval_rule', 'manager'));
    }

    public function test_a_line_that_was_ordered_under_the_code_of_an_outside_material_is_too_much_once(): void
    {
        $this->signed();
        $line = $this->ask($this->plaster, '100', ['movqe' => null, 'esas' => 'yox', 'name' => 'Membran', 'unit' => 'm²', 'site_id' => $this->plaster->site_id, 'extra_reason' => 'Sifarişçi istəyib']);
        $this->decide($line, '0')->assertSessionHasNoErrors();
        $order = $this->buy([[$line, '100', '20']]);
        $extra = ExtraMaterial::where('name', 'Membran')->sole();
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Membran', '100', '30', ['extra_material_id' => $extra->id]);
        $this->changeApproved($change);
        $this->assertSame([], $this->told('surplus', 'buyer'));
        $membrane = EstimateLine::findOrFail($row->refresh()->estimate_line_id);
        $this->assertNumbers(['100', '0'], [Supply::onWay($this->project->id, [$extra->ref()])[$extra->ref()], $this->need($membrane)->toBuy()]);
        $this->changeInForce($membrane->load(['site', 'estimate']), '-30');
        $this->assertSame(["order:{$order->id}" => "Sifariş № 1, Metal MMC. Membran ({$membrane->code()}): 30 m² artıqdır, indi cəmi 70 m² lazımdır"], $this->told('surplus', 'buyer'));
    }
}
