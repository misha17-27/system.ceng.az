<?php

namespace Tests\Feature;

use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Role;
use App\Support\Supply\Kept;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SharesMaterial;
use Tests\TestCase;

/** What people are told about material that is kept, handed out, lost or on its way to another building: what they read has to be true, and whoever can do something has to hear of it. */
class KeptNewsTest extends TestCase
{
    use RefreshDatabase, SharesMaterial;

    /** 70 were written off by mistake, and that was taken back. Another line of the same request still waits for a decision, and so the buyer still reads that something is missing and has to be bought. */
    public function test_after_a_mistaken_loss_the_buyer_does_not_read_that_something_is_missing(): void
    {
        $roof = $this->line('14', '1000');
        $this->bring($roof, '100');
        $form = $this->requestForm($roof, '60');
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->post(route('requests.line', $line->request_id), $this->requestForm($this->cement, '10', $this->forSite('B01')))->assertSessionHasNoErrors();
        $this->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        $this->decide($line, '60')->assertSessionHasNoErrors();
        $this->move($roof, 'silinme', '70', ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();
        $told = fn () => Notice::for($this->people['buyer'])->where('type', 'request')->whereNull('read_at')->sole()->data['text'];
        $this->assertStringContainsString('çatışmayan hissə alınmalıdır', $told());
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'write_off')->sole()->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame(['60.0000', 'done'], [$line->refresh()->stock_quantity, $line->status]);
        $this->assertStringNotContainsString('çatışmayan hissə alınmalıdır', $told());
    }

    /** In a small company the director is the estimator as well. The manager has made the project, and the director sees every project without being in its team. Above his button "Təsdiqlə" he reads that nobody can confirm it. */
    public function test_nobody_is_said_to_be_missing_to_the_one_who_can_do_it(): void
    {
        $this->people['director']->setRoles([Role::Director->value, Role::Estimator->value]);
        $this->project->members()->detach([$this->people['estimator']->id, $this->people['director']->id]);
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['esas' => 'yox', 'name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $this->site('UM'), 'extra_reason' => 'Bərkitmək üçün', 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['5'])->assertSessionHasNoErrors();
        foreach ([route('stock', $this->project->id), route('stock.item', [$this->project->id, ExtraMaterial::sole()->ref()])] as $page) {
            $answer = $this->switchTo($this->people['director']->fresh())->get($page)->assertOk()->assertSee(route('extras.approve', ExtraMaterial::sole()->id));
            $this->assertStringNotContainsString('materialı təsdiq edən yoxdur', $this->said($answer), $page);
        }
    }

    /** Decided: in a closed project nobody waits for a decision about a transfer any more. The page of the transfer says so, and three other places say the opposite. */
    public function test_in_a_closed_project_no_transfer_waits_for_a_decision(): void
    {
        [$roof, $roof2] = [$this->line('14', '1000'), $this->line('14', '1000', 'B02')];
        $this->bring($roof, '100');
        $transfer = $this->give($roof, $roof2, '10', who: 'storekeeper');
        $this->closeProject()->assertSessionHasNoErrors();
        $says = [];
        foreach (['the transfer' => route('transfers.show', $transfer->id), 'the list' => route('transfers', $this->project->id), 'the material' => route('stock.item', [$this->project->id, $roof->ref()])] as $name => $page) {
            $says[$name] = (bool) preg_match('/təsdiq gözləyir/iu', $this->said($this->switchTo('storekeeper')->get($page)->assertOk()));
        }
        $this->assertSame(['the transfer' => false, 'the list' => false, 'the material' => false], $says);
    }

    /** Nobody in the team can hand anything out. The director is told to do it, has no button for it, and no page says what helps, as they do where the estimator is missing. */
    public function test_where_nobody_can_hand_out_the_pages_say_who_has_to_be_added(): void
    {
        $this->bring($this->cement, '100');
        $this->project->members()->detach([$this->people['storekeeper']->id, $this->people['pricer']->id, $this->people['estimator']->id]);
        $this->decide($this->ask($this->cement, '40', $this->forSite('B01')), '40')->assertSessionHasNoErrors();
        $notice = Notice::where('type', 'handout')->sole();
        $this->assertSame($this->people['director']->id, $notice->notifiable_id);
        $page = $this->said($this->switchTo('director')->followingRedirects()->get(route('notices.open', $notice->id))->assertOk()->assertSee('Sahəyə verilməlidir'));
        $this->assertFalse($this->people['director']->keepsStock());
        $this->assertMatchesRegularExpression('/anbardar/iu', $page);
    }

    /** The goods have gone while the transfer waited. On a phone the page opens at its top, and the refusal stands below everything else, see the picture. */
    public function test_a_refused_decision_about_a_transfer_is_brought_into_sight(): void
    {
        [$roof, $roof2] = [$this->line('14', '1000'), $this->line('14', '1000', 'B02')];
        $this->bring($roof, '20');
        $transfer = $this->give($roof, $roof2, '15', who: 'storekeeper');
        $this->move($roof, 'ver', '12')->assertSessionHasNoErrors();
        $url = route('transfers.show', $transfer->id);
        $page = $this->switchTo('manager')->from($url)->followingRedirects()->post(route('transfers.confirm', $transfer->id))->assertOk()->assertSee('Anbardan ən çox 8 m² vermək olar.')->getContent();
        $this->assertMatchesRegularExpression('/<p class="note error"[^>]* autofocus[^>]*>Anbardan ən çox/u', $page);
    }

    /** Twenty of sixty were written off by mistake. New goods came, and the buyer decided again: everything from the store. When the loss is taken back, he has ordered nothing that he could be asked to look at, and the request does not get more than it needs. */
    public function test_a_loss_that_is_taken_back_after_a_new_decision_changes_nothing(): void
    {
        $bricks = $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $this->bring($bricks, '60');
        $this->decide($line = $this->ask($bricks, '60'), '60')->assertSessionHasNoErrors();
        $this->move($bricks, 'silinme', '20', ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('40.0000', $line->refresh()->stock_quantity);
        $this->bring($bricks, '20');
        $this->switchTo('buyer')->post(route('purchases.decide', $line->id), ['undo' => '1'])->assertSessionHasNoErrors();
        $this->decide($line, '60')->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'write_off')->sole()->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $kept = Kept::ofItem($bricks, $this->project->id);
        $this->assertSame(['60.0000', '80', '20'], [$line->refresh()->stock_quantity, qty($kept->stock->at('stock')), qty($kept->free())]);
        $this->assertSame([], Notice::for($this->people['buyer'])->where('type', 'request')->whereNull('read_at')->get()->all());
    }

    /** A project with one building: nobody asks for whom a request is, and since the repair it names no building. So whoever releases one of two requests reads that the rest is kept "for requests whose building is not known". */
    public function test_with_one_building_no_building_is_said_to_be_unknown(): void
    {
        $this->withOneBuilding();
        $this->bring($this->cement, '100');
        [$one, $two] = [$this->ask($this->cement, '40'), $this->ask($this->cement, '30', ['excess_reason' => 'Bir də lazımdır'])];
        $this->decide($one, '40')->assertSessionHasNoErrors();
        $this->decide($two, '30')->assertSessionHasNoErrors();
        $answer = $this->said($this->switchTo('storekeeper')->followingRedirects()->post(route('stock.release', $one->id), ['reason' => 'Lazım deyil'])->assertOk());
        $this->assertStringContainsString('üçün ayrılmış material sərbəst buraxıldı. Sərbəst: 70.', $answer);
        $this->assertStringNotContainsString('binası bilinməyən', $answer);
    }

    /** A line was cancelled after 10 had been handed out for it, and then this handout was taken back as a mistake. Nothing lies on the site, and the page of the request still says that 10 were handed out. */
    public function test_a_handout_that_was_taken_back_is_not_said_to_have_happened(): void
    {
        $roof = $this->line('14', '1000');
        $this->bring($roof, '100');
        $form = $this->requestForm($roof, '60');
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->post(route('requests.line', $line->request_id), $this->requestForm($this->cement, '10', $this->forSite('B01')))->assertSessionHasNoErrors();
        $this->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        $this->decide($line, '30')->assertSessionHasNoErrors();
        $this->decide(MaterialRequestLine::whereKeyNot($line->id)->sole(), '0')->assertSessionHasNoErrors();
        $this->move($roof, 'ver', '10')->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('requests.cancel', [$line->request_id, $line->id]), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $row = function () use ($line): string {
            preg_match('/<tr id="line'.$line->id.'">.*?<\/tr>/s', $this->switchTo('foreman')->get(route('requests.show', $line->request_id))->assertOk()->getContent(), $found);

            return trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $found[0]))));
        };
        $this->assertStringContainsString('Sahəyə verilib: 10', $row());
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'issue')->sole()->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame('0', qty(Kept::ofItem($roof, $this->project->id)->stock->at('site')));
        $this->assertStringNotContainsString('Sahəyə verilib: 10', $row());
    }

    /** 30 bricks are broken, and the buyer has to buy 30. Ten more were written off by mistake, and that is taken back. The 30 are still to be bought, but the buyer, who has not read it yet, is not told any more. */
    public function test_a_mistake_that_is_taken_back_does_not_silence_a_loss_that_was_none(): void
    {
        $bricks = $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $this->bring($bricks, '100');
        $this->decide($line = $this->ask($bricks, '100'), '100')->assertSessionHasNoErrors();
        $told = fn (): array => Notice::for($this->people['buyer'])->where('type', 'request')->whereNull('read_at')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
        $lose = fn (string $quantity) => $this->move($bricks, 'silinme', $quantity, ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();
        $lose('30');
        $news = ['Material sifarişi № 1: anbarda bu sifariş üçün ayrılmış material azalıb, çatışmayan hissə alınmalıdır'];
        $this->assertSame($news, $told());
        $lose('10');
        $this->assertSame($news, $told());
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'write_off')->where('quantity', '10')->sole()->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame(['70.0000', 'partial', '30'], [$line->refresh()->stock_quantity, $line->status, qty($line->toBuy())]);
        $this->assertSame($news, $told());
    }

    /** Thirty of the bricks that were kept for a request are broken. On the next day the rest of the order comes, and the request is brought up to date. The thirty still have to be bought. */
    public function test_a_loss_is_not_silenced_by_other_goods_that_come(): void
    {
        $bricks = $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $this->bring($bricks, '60');
        $this->decide($line = $this->ask($bricks, '100'), '60')->assertSessionHasNoErrors();
        $order = $this->buy([[$line, '40', '1']]);
        $told = fn (): int => Notice::for($this->people['buyer'])->where('type', 'request')->whereNull('read_at')->count();
        $this->move($bricks, 'silinme', '30', ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(1, $told());
        $this->receive($order, '40');
        $this->assertSame(['30.0000', 'partial', '30'], [$line->refresh()->stock_quantity, $line->status, qty($line->toBuy()->minus('40'))]);
        $this->assertSame(1, $told());
    }

    /**
     * Bina 01 has got along with less than it had asked for, and its work is over. 100 bags still lie in the store for its request. The schedule gives them to the next building.
     * The store does not as long as they are kept for the old request, so somebody is told to let go of it.
     */
    public function test_whoever_keeps_what_another_building_needs_is_told_to_let_go_of_it(): void
    {
        [$first, $second] = [$this->needing('B01', '100', '2027-02-22'), $this->needing('B02', '80', '2027-03-08')];
        $this->receive($this->ordered($this->cement, '100', more: ['for_site_id' => $this->site('B01')]), '100');
        $this->travelTo('2027-02-24 18:00');
        $this->approve($this->reported([[$first->line()->sole(), '60']]))->assertSessionHasNoErrors();
        $this->closeWork($first)->assertSessionHasNoErrors();
        $this->assertSame('0', $this->given($second)[3]);
        $this->assertStringContainsString('08.03.2027 tarixinə 80 kisə 80 kisə 0 kisə 0 kisə 04.03.2027 Yerindədir', $this->schedule('materiallar'));
        $told = fn (string $who) => Notice::for($this->people[$who])->where('type', 'reserve')->whereNull('read_at')->pluck('data')->pluck('text')->all();
        $news = ['Sement (UM-001): Bina B01 üçün material sifarişi № 1 üzrə 100 kisə ayrılıb, qrafikə görə artıq lazım deyil. Materialın səhifəsində onu sərbəst buraxın'];
        $this->assertSame([$news, $news, []], [$told('manager'), $told('storekeeper'), $told('buyer')]);
        // The notification leads to the page of the reserve, and that one to the requests.
        $page = $this->switchTo('storekeeper')->followingRedirects()->get(route('notices.open', Notice::for($this->people['storekeeper'])->where('type', 'reserve')->sole()->id))->assertOk();
        $page->assertSee('Bina B01 üçün material sifarişi № 1 üzrə 100 kisə ayrılıb')->assertSee(route('stock.item', [$this->project->id, $this->cement->ref()]).'#rezerv', false);
        $line = $this->ask($this->cement, '80', ['for_site_id' => $this->site('B02'), 'excess_reason' => 'İş başlayır']);
        $this->decide($line, '80')->assertSessionHasErrors();
        $this->switchTo('storekeeper')->post(route('stock.release', MaterialRequestLine::whereKeyNot($line->id)->sole()->id), ['reason' => 'Bina 01 bitib'])->assertSessionHasNoErrors();
        $this->assertSame([], $told('manager'));
        $this->decide($line, '80')->assertSessionHasNoErrors();
    }

    /**
     * 60 were written off by mistake, and the buyer has begun an order for 60 new ones: only a draft, nothing is ordered yet. The mistake is taken back, and all 100 lie in the store again.
     * The decision stays cut because of the draft, so he is told to look at it.
     */
    public function test_whoever_buys_instead_of_a_loss_hears_that_there_was_none(): void
    {
        $roof = $this->line('14', '1000');
        $this->bring($roof, '100');
        $this->decide($line = $this->ask($roof, '100'), '100')->assertSessionHasNoErrors();
        $this->move($roof, 'silinme', '60', ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();
        // He reads of it and begins to look for a price.
        Notice::where('notifiable_id', $this->people['buyer']->id)->update(['read_at' => now()]);
        $draft = $this->buy([[$line, '60', '10']], ['action' => 'save']);
        $this->assertSame('draft', $draft->status);
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'write_off')->sole()->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame('100', qty(Kept::ofItem($roof, $this->project->id)->stock->at('stock')));
        $isTold = Notice::for($this->people['buyer'])->whereNull('read_at')->exists();
        // He opens his draft and places it.
        $form = ['supplier_id' => $draft->supplier_id, 'action' => 'place', 'form_key' => $this->key(), 'version' => $this->switchTo('buyer')->versionOf(route('orders.show', $draft->id)), 'lines' => [$line->id => ['on' => '1', 'quantity' => '60', 'price' => '10']]];
        $answer = $this->from(route('orders.show', $draft->id))->put(route('orders.update', $draft->id), $form);
        $isAsked = $answer->baseResponse->getSession()->has('errors');
        $this->assertSame($isAsked ? 'draft' : 'ordered', $draft->refresh()->status);
        $this->assertTrue($isTold || $isAsked, '100 lie in the store for a request of 100, and 60 more are ordered without a word');
    }

    /** 70 went back to the supplier by mistake: a wrong line was chosen. The buyer has ordered 30 instead, and then the return is taken back. He reads which order he can still call off, and the page of the order is where he has read it. */
    public function test_whoever_bought_instead_of_goods_that_have_come_back_is_told_which_order_to_look_at(): void
    {
        $roof = $this->line('14', '1000');
        $receipt = $this->bring($roof, '100');
        $this->decide($line = $this->ask($roof, '60'), '60')->assertSessionHasNoErrors();
        $this->move($roof, 'techizatciya', '70', ['receipt_line_id' => $receipt->lines()->first()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->assertSame('30.0000', $line->refresh()->stock_quantity);
        Notice::query()->update(['read_at' => now()]);
        $this->ask($this->cement, '5', $this->forSite('B01'));
        $order = $this->buy([[$line, '30', '10']]);
        $this->undo(StockMovement::where('kind', 'supplier_return')->sole())->assertSessionHasNoErrors();
        $this->assertSame(["Təchizatçıya sifariş № {$order->number}: {$roof->name} yenə anbardadır. Bu sifariş hələ lazımdırmı, yoxlayın"], $this->unread('buyer', 'order_check'));
        $this->switchTo('buyer')->get(route('notices.open', Notice::where('type', 'order_check')->sole()->id))->assertRedirect(route('orders.show', $order->id));
        $this->get(route('orders.show', $order->id))->assertOk();
        $this->assertSame([], $this->unread('buyer', 'order_check'));
    }

    /** The same with a transfer to another building that was cancelled. */
    public function test_a_transfer_that_is_cancelled_gives_the_request_its_goods_back(): void
    {
        [$roof, $roof2] = [$this->line('14', '1000'), $this->line('14', '1000', 'B02')];
        $this->bring($roof, '100');
        $this->decide($line = $this->ask($roof, '60'), '60')->assertSessionHasNoErrors();
        $transfer = $this->give($roof, $roof2, '70');
        $this->assertSame('30.0000', $line->refresh()->stock_quantity);
        $this->buy([[$line, '30', '10']]);
        $this->switchTo('manager')->post(route('transfers.cancel', $transfer->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->unread('buyer', 'order_check'));
    }

    /** The roof was written off by mistake, and the buyer has ordered it again. Then the bricks break, and he has not read that yet when the first loss is taken back. The bricks are still to be bought. */
    public function test_an_order_that_is_not_needed_does_not_hide_another_loss_of_the_same_request(): void
    {
        [$roof, $bricks] = [$this->line('14', '1000', 'B01', ['name' => 'Dam örtüyü']), $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd'])];
        $this->bring($roof, '60');
        $this->bring($bricks, '100');
        [$one, $two] = $this->asks([[$roof, '60'], [$bricks, '100']]);
        $this->decide($one, '60')->assertSessionHasNoErrors();
        $this->decide($two, '100')->assertSessionHasNoErrors();
        $mistake = $this->lose($roof, '20');
        $this->buy([[$one, '20', '10']]);
        Notice::where('notifiable_id', $this->people['buyer']->id)->update(['read_at' => now()]);
        $this->lose($bricks, '30');
        $this->undo($mistake)->assertSessionHasNoErrors();
        $this->assertSame('30', qty($two->refresh()->toBuy()));
        $this->assertStringContainsString('alınmalıdır', implode($this->unread('buyer', 'request')));
        $this->assertCount(1, $this->unread('buyer', 'order_check'));
    }

    /** He has not read yet that he has to look at his order. Other goods of the same request come, something else is lost, and he still reads it. When the order itself is there, it is too late to call it off. */
    public function test_the_news_of_an_order_that_is_not_needed_stays_until_somebody_can_do_nothing_about_it(): void
    {
        [$roof, $bricks] = [$this->line('14', '1000', 'B01', ['name' => 'Dam örtüyü']), $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd'])];
        $this->bring($roof, '60');
        [$one, $two] = $this->asks([[$roof, '60'], [$bricks, '100']]);
        $this->decide($one, '60')->assertSessionHasNoErrors();
        $this->decide($two, '0')->assertSessionHasNoErrors();
        $goods = $this->buy([[$two, '100', '1']]);
        $mistake = $this->lose($roof, '20');
        $order = $this->buy([[$one, '20', '10']]);
        $this->undo($mistake)->assertSessionHasNoErrors();
        $this->assertCount(1, $this->unread('buyer', 'order_check'));
        $this->receive($goods, '100');
        $this->lose($bricks, '30');
        $this->assertCount(1, $this->unread('buyer', 'order_check'));
        $this->receive($order, '20');
        $this->assertSame([], $this->unread('buyer', 'order_check'));
    }

    /** 60 come from the store and 50 are ordered, ten more than are missing. Then 20 are written off by mistake, and that is taken back. Nothing was ordered instead of them, and the request has its 60 again. */
    public function test_nobody_is_told_to_look_at_an_order_that_stood_before_the_loss(): void
    {
        $roof = $this->line('14', '1000');
        $this->bring($roof, '60');
        $this->decide($line = $this->ask($roof, '100'), '60')->assertSessionHasNoErrors();
        $form = $this->orderForm([[$line, '50', '10']], ['lines' => [$line->id => ['excess_reason' => 'Bütöv rulon']]]);
        $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $form)->assertSessionHasNoErrors();
        $mistake = $this->lose($roof, '20');
        $this->undo($mistake)->assertSessionHasNoErrors();
        $this->assertSame(['60.0000', []], [$line->refresh()->stock_quantity, $this->unread('buyer')]);
    }

    /** 40 from the store and 60 from the supplier, who brings ten more than that. 20 are written off by mistake and come back a minute later. The buyer has ordered nothing in between. */
    public function test_nobody_is_told_to_look_at_an_order_that_has_brought_too_much(): void
    {
        $this->bring($this->cement, '40');
        $this->decide($line = $this->ask($this->cement, '100', $this->forSite('B01')), '40')->assertSessionHasNoErrors();
        $order = $this->buy([[$line, '60', '10']]);
        $this->comes($order, '70');
        $this->assertSame(['110', '100', '0', '10'], $this->kept());
        $this->undo($this->lose($this->cement, '20', 'B01'))->assertSessionHasNoErrors();
        $this->assertSame(['110', '100', '0', '10'], $this->kept());
        $this->assertSame([], $this->unread('buyer'));
    }

    /** 20 of 60 were lost. The buyer takes his decision back, takes 30 from the store and orders the other 30. Nothing is missing any more. */
    public function test_whoever_has_ordered_all_that_is_missing_is_not_told_to_buy_it(): void
    {
        $roof = $this->line('14', '1000');
        $this->bring($roof, '60');
        $this->decide($line = $this->ask($roof, '60'), '60')->assertSessionHasNoErrors();
        $this->lose($roof, '20');
        $this->assertCount(1, $this->unread('buyer', 'request'));
        $this->switchTo('buyer')->post(route('purchases.decide', $line->id), ['undo' => '1'])->assertSessionHasNoErrors();
        $this->decide($line, '30')->assertSessionHasNoErrors();
        $this->buy([[$line, '30', '10']]);
        $this->assertSame([], $this->unread('buyer', 'request'));
    }

    /** 20 of 60 are lost, and the buyer orders 20 instead. Then ten more are lost. Both losses were mistakes, and whichever of them is taken back first: the request has its 60, and nothing beyond what he can still call off. */
    #[TestWith(['20', '10'])]
    #[TestWith(['10', '20'])]
    public function test_two_losses_that_were_none_do_not_bring_more_than_was_asked_for(string $first, string $second): void
    {
        $bricks = $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $this->bring($bricks, '60');
        $this->decide($line = $this->ask($bricks, '60'), '60')->assertSessionHasNoErrors();
        $lost = ['20' => $this->lose($bricks, '20')];
        $this->buy([[$line, '20', '10']]);
        $lost['10'] = $this->lose($bricks, '10');
        $this->undo($lost[$first])->assertSessionHasNoErrors();
        $this->undo($lost[$second])->assertSessionHasNoErrors();
        $this->assertSame(['40.0000', '40', 'partial'], [$line->refresh()->stock_quantity, $this->claim($line), $line->status]);
        $this->assertCount(1, $this->unread('buyer', 'order_check'));
    }

    /** The director is a storekeeper as well. He sees every project without being in its team, and the foreman reads on no page that nobody hands out the material. */
    public function test_no_page_says_that_nobody_hands_out_when_the_director_can_do_it(): void
    {
        $this->people['boss'] = $this->person('boss', [Role::Director, Role::Estimator, Role::Storekeeper]);
        $this->bring($this->cement, '100');
        $this->project->members()->detach([$this->people['estimator']->id, $this->people['pricer']->id, $this->people['storekeeper']->id]);
        User::whereKey($this->people['director']->id)->update(['is_active' => false]);
        $this->decide($this->ask($this->cement, '40', $this->forSite('B01')), '40')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('materialı sahəyə verən yoxdur', $this->said($this->switchTo('foreman')->get(route('stock', $this->project->id))->assertOk()));
    }

    /** 60 m³ came for Bina 01, and 25 of them went into Bina 02. The request has had 35, and the 25 are a part of what came. */
    public function test_what_another_building_has_used_is_not_told_as_if_it_were_more(): void
    {
        $concrete = $this->line('3', '500', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $this->decide($line = $this->ask($concrete, '60', ['for_site_id' => $this->site('B01')]), '0')->assertSessionHasNoErrors();
        $this->pour($this->startReceipt($this->buy([[$line, '60', '80']])), '60', ['B01' => '35', 'B02' => '25']);
        $row = strip_tags($this->switchTo('buyer')->get(route('requests.show', $line->request_id))->assertOk()->getContent());
        $this->assertStringContainsString('O cümlədən başqa binada dərhal istifadə olunub', $row);
    }

    /** Of 100 bags for Bina 02 it has used up 20 the moment they came, and 30 were handed out. 50 are there for it, and 40 that were put aside for Bina 01. The receipt cannot be cancelled, and the storekeeper reads what is in the store, not what would be there without the receipt. */
    public function test_a_receipt_that_cannot_be_cancelled_says_what_is_in_the_store(): void
    {
        $this->bring($this->cement, '40');
        $this->putAside(['B01' => '40'])->assertSessionHasNoErrors();
        $receipt = $this->pour($this->startReceipt($this->buy([[$this->toBuy('B02', '100'), '100', '10']])), '100', ['B02' => '20']);
        $this->issue('B02', '30');
        $this->assertSame(['90', '40', '50', '0'], $this->kept());
        $this->cancelReceipt($receipt)->assertSessionHasErrors(['reason' => 'UM-001: anbardan ən çox 50 kisə götürmək olar. Sərbəst: 0. Ayrılıb: Bina B01 üçün 40, Bina B02 üçün 50. Əvvəlcə rezervi azaldın.'], null, 'cancel');
        $this->assertSame(['90', '40', '50', '0'], $this->kept());
    }

    /** 20 bags are kept for a request of Bina 02, five were put aside for it by hand and 50 for Bina 01, whose work begins a week later. Bina 02 lacks 30 more. Whoever writes the numbers of the advice into the page of the reserve comes through. */
    public function test_the_advice_about_the_reserve_can_be_followed(): void
    {
        $this->needing('B01', '50', '2027-03-15');
        $this->needing('B02', '55', '2027-03-08');
        $this->bring($this->cement, '75');
        $this->decide($this->ask($this->cement, '20', $this->forSite('B02')), '20')->assertSessionHasNoErrors();
        $this->putAside(['B01' => '50', 'B02' => '5'])->assertSessionHasNoErrors();
        $this->assertSame(['75', '50', '25', '0'], $this->kept());
        [$told] = $this->unread('storekeeper', 'reserve');
        $this->assertStringContainsString('Bina B01 üçün 20, Bina B02 üçün 35 kisə ayırın', $told);
        $this->putAside(['B01' => '20', 'B02' => '35'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread('storekeeper', 'reserve'));
    }
}
