<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Change;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\Notice;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Labour\Mounting;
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

    /** @return array<string, string> what one person has not read of that kind yet, by what it is about and in that order: the database has none of its own */
    private function told(string $type, string $who): array
    {
        return Notice::where('type', $type)->where('notifiable_id', $this->people[$who]->id)->whereNull('read_at')->get()->mapWithKeys(fn (Notice $notice) => [$notice->subject => str_replace("\u{00A0}", ' ', $notice->data['text'])])->sortKeys()->all();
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

    /** A part of the line is done and the rest gets another price, or the line itself goes: the 100 that were bought outside are there for all that the estimate has of it, whatever code the storekeeper opens. */
    public function test_what_was_bought_outside_is_there_for_all_that_becomes_of_its_line(): void
    {
        $this->signed();
        $become = function (string $name): array {
            $extra = $this->extra($name, '100');
            $row = $this->changeNew($change = $this->changeAsked(), $name, '100', '20', ['extra_material_id' => $extra->id, 'purchase_price' => '8', 'labor_price' => '4']);
            $this->changeApproved($change);

            return [EstimateLine::with(['site', 'estimate'])->findOrFail($row->refresh()->estimate_line_id), $extra];
        };
        [$line, $extra] = $become('Membran');
        $this->approve($this->reported([[$line, '30']]))->assertSessionHasNoErrors();
        $this->changeInForce($line, null, '25');
        $part = $this->goesOn($line);
        $this->assertSame([['30', '70'], ['0', '0', '0']], [[qty($line->fresh()->plan()), qty($part->plan())], $this->toBuy($line, $part, $extra)]);

        [$line, $extra] = $become('Folqa');
        $this->changeInForce($line, '40', '25');
        $part = $this->goesOn($line);
        $this->assertSame(['40', '40', '40'], $this->toBuy($line, $part, $extra));
        $change = $this->changeInForce($line, isOut: true);
        $this->assertSame(['-60', '-60', '-60'], $this->toBuy($line, $part, $extra));
        $this->assertSame(['60'], array_map(fn (object $one) => qty($one->quantity), (new ChangeCheck($change->fresh()))->surplus()));
    }

    /** 100 m² for 3 000, their installation of 500 among them. The change makes a line of it, and Vaqif lays it for 5 a metre: that may be the same work, and he is paid for it only if it is not. */
    public function test_the_installation_of_what_was_bought_outside_is_that_of_its_line(): void
    {
        $this->signed();
        $extra = $this->extra('Membran', '100');
        $row = $this->invoice([[$extra, '100', '30']])->lines()->sole();
        $this->divide($row, '500', '100')->assertSessionHasNoErrors();
        $split = route('invoices.split', [$row->invoice_id, $row->id]);
        $this->get($split)->assertSee('Smetada yoxdur.')->assertSee('tutuşdurulmayacaq');
        $change = $this->changeAsked();
        $asked = $this->changeNew($change, 'Membran', '100', '40', ['extra_material_id' => $extra->id, 'purchase_price' => '20', 'labor_price' => '6']);
        $this->changeApproved($change);
        $line = EstimateLine::findOrFail($asked->refresh()->estimate_line_id);
        $deal = $this->deal('Vaqif', 'volume', '5', $line);
        $this->accepted($line, '100', [$deal->id => '100']);
        $this->assertSame([["{$deal->id}.{$row->id}"], '500.00', [$deal->id]], [array_keys($this->wages()->asked), (string) $this->wages()->of($this->project->id)->twice, Mounting::unanswered()->pluck('id')->all()]);
        $this->sameWork($deal, $row, 'same')->assertSessionHasNoErrors();
        $this->assertSame(['500.00', '0.00', '0.00', '0.00'], $this->owed($deal));
        // The page of the price names the line, and saved without a change it writes nothing.
        $this->switchTo('finance')->get($split)->assertSee($line->code())->assertDontSee('tutuşdurulmayacaq');
        $this->divide($row, '500', '100', ['movqe' => $line->ref()])->assertSessionHasNoErrors();
        $this->assertSame(1, $row->labours()->count());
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

    /** The two lines look the same, and the paper of the supplier has no codes. Whoever takes the wrong one reads under which code the goods have come, and no price gets lost. */
    public function test_an_invoice_under_the_other_code_says_where_the_goods_are(): void
    {
        $this->signed();
        $line = $this->line('2', '100', more: ['name' => 'Kafel']);
        $this->bring($line, '100');
        $this->move($line, 'ver', '30')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$line, '30']], [[$line, '30']]))->assertSessionHasNoErrors();
        $this->changeInForce($line, null, '27');
        $rest = $this->goesOn($line);
        $draft = $this->invoice([[$rest, '100', '12']], post: false);
        $page = fn (Invoice $invoice, string $who = 'finance') => $this->said($this->switchTo($who)->get(route('invoices.show', $invoice->id))->assertOk());
        $told = 'gəlib 0 m² 100 m² qəbul edilməyib Eyni material başqa kodla gəlib və hələ invoysu yoxdur: B01-002, 100 m².';
        $this->assertStringContainsString("{$told} İnvoys onun üçündürsə, bu sətri silin və həmin kodu seçin.", $page($draft));
        // Posted all the same. The manager reads it as well, and is not told to do what only others may.
        $this->postInvoice($draft)->assertSessionHasNoErrors();
        $this->assertStringContainsString("{$told} İnvoys onun üçündürsə, onu ləğv edin və həmin kodla yenidən yazın.", $page($draft));
        $this->assertStringContainsString($told, $said = $page($draft, 'manager'));
        $this->assertStringNotContainsString('İnvoys onun üçündürsə', $said);
        $this->switchTo('finance')->post(route('invoices.cancel', $draft->id), ['reason' => 'Səhv kod'])->assertSessionHasNoErrors();
        // Under the right one there is nothing to say, and nothing either as soon as the goods have their invoice.
        $right = $this->invoice([[$line, '100', '12']]);
        $this->assertStringContainsString('gəlib 100 m²', $said = $page($right));
        $this->assertStringNotContainsString('başqa kodla', $said);
        $this->assertStringNotContainsString('başqa kodla', $page($this->invoice([[$rest, '10', '12']], post: false)));
    }

    /** The drawings need 120 where the estimate has 100, and it was decided that the company provides them. Of 60 less everybody reads before the decision what the page of the material says after it. */
    public function test_what_is_left_over_is_named_also_where_the_drawings_need_more(): void
    {
        $this->signed();
        $line = $this->line('2', '100', more: ['name' => 'Kafel']);
        $this->volume($this->drawing(), $line, '120');
        $this->decideGap($this->gap($line), 'included')->assertSessionHasNoErrors();
        $this->bring($line, '120');
        $this->assertSame(['0'], $this->toBuy($line));
        $change = $this->changeRow($this->changeAsked(), $line, '-60');
        $left = fn () => array_map(fn (object $one) => $one->item->code().' '.qty($one->quantity), (new ChangeCheck($change->fresh()))->surplus());
        $this->assertSame([['B01-002 80'], ['Artıq qalan material nə olacaq? Cavabı yazın.']], [$left(), $this->problemsOf($change)]);
        app(Changes::class)->setSurplus($change, $this->people['manager'], 'Anbarda qalacaq');
        $this->changeApproved($change);
        $this->assertSame([['B01-002 80'], ['-80']], [$left(), $this->toBuy($line)]);
    }

    // ---- who is told

    /** The buyer has to know how much is needed now, and the storekeeper what lies there for nobody. */
    public function test_the_buyer_and_the_storekeeper_are_told_what_concerns_them(): void
    {
        $this->signed();
        $line = $this->line('2', '500', more: ['name' => 'Kafel']);
        $this->changeInForce($line, '40');
        $page = "stock:{$this->project->id}/{$line->id}/";
        $this->assertSame([[$page.Change::sole()->id => 'Dəyişiklik № 1: Kafel +40 m²'], []], [$this->told('change_stock', 'buyer'), $this->told('change_stock', 'storekeeper')]);
        $this->switchTo('buyer')->get(Notice::where('type', 'change_stock')->first()->url())->assertOk();
        $this->assertSame([], $this->told('change_stock', 'buyer'));

        $this->bring($line, '300');
        $order = $this->ordered($line, '240');
        $work = $this->line('3', '10', more: ['name' => 'Rəngləmə', 'kind' => 'work', 'purchase_price' => null]);
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $line, '-340'), $work, '5');
        app(Changes::class)->setSurplus($change, $this->people['manager'], 'Başqa obyektə veriləcək');
        $this->changeApproved($change);
        $text = 'Dəyişiklik № 2: Kafel -340 m². Artıq qalır: Kafel 340 m²';
        $this->assertSame([[$page.$change->id => $text], [$page.$change->id => $text]], [$this->told('change_stock', 'buyer'), $this->told('change_stock', 'storekeeper')]);
        // The order that brings too much has a notice of its own.
        $this->assertSame(["order:{$order->id}" => 'Sifariş № 1, Metal MMC. Kafel (B01-002): 240 m² artıqdır, indi cəmi 200 m² lazımdır'], $this->told('surplus', 'buyer'));

        // Several materials lead to the whole list.
        $both = $this->changeRow($this->changeAsked(), $line, '10');
        $this->changeNew($both, 'Lampa', '4', '10', ['unit' => 'ədəd', 'kind' => 'material']);
        $this->changeApproved($both);
        // The buyer has not read about the second one yet: it is still there beside the third.
        $all = "stock:{$this->project->id}//{$both->id}";
        $this->assertSame([$all => 'Dəyişiklik № 3: Kafel +10 m², Lampa +4 ədəd', $page.$change->id => $text], $this->told('change_stock', 'buyer'));
        $this->assertSame(route('stock', $this->project->id), Notice::where('subject', $all)->first()->url());
        $this->switchTo('buyer')->get(route('stock', $this->project->id))->assertOk();
        $this->assertSame([$page.$change->id], array_keys($this->told('change_stock', 'buyer')));
        $this->get(Notice::where('subject', $page.$change->id)->first()->url())->assertOk();
        $this->assertSame([], $this->told('change_stock', 'buyer'));
    }

    /** 300 of 500 m² are done, 200 lie there, and the rest gets another price: it is the same material under another code. Nobody buys it a second time only because the store has none of the new code. */
    public function test_the_buyer_reads_that_the_material_lies_there_under_the_former_code(): void
    {
        $this->signed();
        $line = $this->line('2', '500', more: ['name' => 'Kafel']);
        $this->bring($line, '500');
        $this->move($line, 'ver', '300')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$line, '300']], [[$line, '300']]))->assertSessionHasNoErrors();
        $this->changeInForce($line, null, '27');
        $rest = $this->goesOn($line);
        $ask = $this->ask($rest, '50', ['excess_reason' => 'Yenə lazımdır']);
        $page = fn () => $this->said($this->switchTo('buyer')->get(route('purchases', $this->project->id))->assertOk());
        $this->assertStringContainsString('Anbarda bu kodla yoxdur, amma eyni material başqa kodla var: B01-002, 200 m². Yenisini almayın: sifarişi göndərən əməkdaş materialı həmin kodla yazsın.', $page());
        // What is there under its own code is offered as before, and what is nowhere is bought.
        $this->decide($ask, '0')->assertSessionHasNoErrors();
        $this->ask($line, '50', ['excess_reason' => 'Yenə lazımdır']);
        $this->ask($this->line('9', '10', more: ['name' => 'Lampa', 'unit' => 'ədəd']), '4');
        $said = $page();
        $this->assertStringNotContainsString('başqa kodla var', $said);
        $this->assertStringContainsString('Anbardan götür, m²', $said);
        $this->assertStringContainsString('Anbarda yoxdur.', $said);
        // More is asked for than what lies there: the rest has to be bought in any case.
        $this->ask($rest, '250', ['excess_reason' => 'Ehtiyat']);
        $said = $page();
        $this->assertStringContainsString('Anbarda bu kodla yoxdur. Eyni material başqa kodla var, amma bu sifarişə çatmır: B01-002, 200 m².', $said);
        $this->assertStringNotContainsString('Yenisini almayın', $said);
    }

    /** What lies there under the former code is needed itself. Whoever asks for no more than has to be bought gets it bought. */
    public function test_the_buyer_buys_what_is_needed_on_top_of_what_lies_there(): void
    {
        $this->signed();
        [$tiles, $paint] = [$this->line('2', '100', more: ['name' => 'Kafel']), $this->line('3', '100', more: ['name' => 'Boya'])];
        // All of the tiles are there and nothing is done. The customer orders 20 m² more at another price.
        $this->bring($tiles, '100');
        $this->changeInForce($tiles, '20', '27');
        // A tenth of the painting is done, 20 m² of the paint are left, and the other 90 m² of the work get another price.
        $this->bring($paint, '30');
        $this->move($paint, 'ver', '10')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$paint, '10']], [[$paint, '10']]))->assertSessionHasNoErrors();
        $this->changeInForce($paint, null, '27');
        foreach ([[$tiles, '20'], [$paint, '70']] as [$line, $quantity]) {
            $rest = $this->goesOn($line);
            $this->assertSame($quantity, qty($this->need($rest)->toBuy()));
            $this->ask($rest, $quantity);
        }
        $page = $this->switchTo('buyer')->get(route('purchases', $this->project->id))->assertOk();
        $this->assertStringNotContainsString('başqa kodla var', $said = $this->said($page));
        $this->assertSame(2, substr_count($said, 'Anbarda yoxdur. Satın al'));
        $this->assertSame(2, substr_count($page->getContent(), '<button class="btn wide">Satın al</button>'));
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
