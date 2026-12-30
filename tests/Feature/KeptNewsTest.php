<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\StockMovement;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\Kept;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** What people are told about material that is kept, handed out, lost or on its way to another building: what they read has to be true, and whoever can do something has to hear of it. */
class KeptNewsTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase {
        ChecksSchedule::setUp as prepareSchedule;
    }

    private EstimateLine $cement;

    protected function setUp(): void
    {
        $this->prepareSchedule();
        $this->cement = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə']);
    }

    private function site(string $code): Site
    {
        return $this->project->sites()->where('code', $code)->sole();
    }

    /** A work of this building, six days long, that needs so much of the cement by its first day. */
    private function needing(string $site, string $cement, string $from, string $seq = '2'): ScheduleTask
    {
        $task = $this->inForce($this->work($seq, '100', $site, ['name' => "Bünövrə {$site}"]), '100', $from, date('Y-m-d', strtotime("{$from} +5 days")));
        $this->putMaterial($task, $this->cement, ['quantity' => $cement, 'delivery_days' => '3'])->assertSessionHasNoErrors();

        return $task;
    }

    /** What this work still lacks, whatever of it is on the way. */
    private function missing(ScheduleTask $task): string
    {
        return qty((new Schedule($this->project->fresh()))->materials()->sole(fn (WorkMaterial $need) => $need->work->task->id === $task->id)->missing);
    }

    /** 70 were written off by mistake, and that was taken back. Another line of the same request still waits for a decision, and so the buyer still reads that something is missing and has to be bought. */
    public function test_after_a_mistaken_loss_the_buyer_does_not_read_that_something_is_missing(): void
    {
        $roof = $this->line('14', '1000');
        $this->bring($roof, '100');
        $form = $this->requestForm($roof, '60');
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->post(route('requests.line', $line->request_id), $this->requestForm($this->cement, '10'))->assertSessionHasNoErrors();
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
        $this->post(route('receipts.line', $receipt->id), ['esas' => 'yox', 'name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $this->site('UM')->id, 'extra_reason' => 'Bərkitmək üçün', 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();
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
        $this->decide($this->ask($this->cement, '40'), '40')->assertSessionHasNoErrors();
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
        $this->line('3', '10', 'B01');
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
        $this->post(route('requests.line', $line->request_id), $this->requestForm($this->cement, '10'))->assertSessionHasNoErrors();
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
        $this->receive($this->ordered($this->cement, '100', more: ['for_site_id' => $this->site('B01')->id]), '100');
        $this->travelTo('2027-02-24 18:00');
        $this->approve($this->reported([[$first->line()->sole(), '60']]))->assertSessionHasNoErrors();
        $this->closeWork($first)->assertSessionHasNoErrors();
        $this->assertSame('0', $this->missing($second));
        $this->assertStringContainsString('08.03.2027 tarixinə 80 kisə 80 kisə 0 kisə 0 kisə 04.03.2027 Yerindədir', $this->schedule('materiallar'));
        $told = fn (string $who) => Notice::for($this->people[$who])->where('type', 'reserve')->whereNull('read_at')->pluck('data')->pluck('text')->all();
        $news = ['Sement (UM-001): Bina B01 üçün sifarişlər üzrə 100 kisə ayrılıb, qrafikə görə artıq lazım deyil. Materialın səhifəsində onu sərbəst buraxın'];
        $this->assertSame([$news, $news, []], [$told('manager'), $told('storekeeper'), $told('buyer')]);
        // The notification leads to the page of the reserve, and that one to the requests.
        $page = $this->switchTo('storekeeper')->followingRedirects()->get(route('notices.open', Notice::for($this->people['storekeeper'])->where('type', 'reserve')->sole()->id))->assertOk();
        $page->assertSee('Bina B01 üçün sifarişlər üzrə 100 kisə ayrılıb')->assertSee(route('stock.item', [$this->project->id, $this->cement->ref()]).'#rezerv', false);
        $line = $this->ask($this->cement, '80', ['for_site_id' => $this->site('B02')->id, 'excess_reason' => 'İş başlayır']);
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
}
