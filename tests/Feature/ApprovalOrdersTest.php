<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\PurchaseOrder;
use App\Models\ReceiptLine;
use App\Models\Supplier;
use App\Support\Approval\Clearance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 16: only what the customer has agreed to is ordered, no more of it and no dearer, and what comes is compared with it. */
class ApprovalOrdersTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['foreman']->update(['full_name' => 'Foreman']);
    }

    /** Presses "order" on a new order. @param array<array{MaterialRequestLine, string, ?string}> $lines */
    private function place(array $lines, array $more = []): TestResponse
    {
        return $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $this->orderForm($lines, $more));
    }

    /** Presses "order" on the draft that is there. */
    private function placeDraft(PurchaseOrder $order, array $lines, array $more = []): TestResponse
    {
        $version = $this->switchTo('buyer')->versionOf(route('orders.show', $order->id));

        return $this->put(route('orders.update', $order->id), $this->orderForm($lines, ['version' => $version, ...$more]));
    }

    private function state(EstimateLine|ExtraMaterial $item): string
    {
        return Clearance::in($this->project, [$item])->state($item);
    }

    // ---- nothing without an agreement

    /** Q20 of the customer's document: without a question, and while the answer is waited for, the order is not placed. */
    public function test_nothing_is_ordered_before_the_customer_has_agreed(): void
    {
        $item = $this->line('14', '100');
        $this->assertSame('free', $this->state($item));
        $this->demandApproval('Dam işləri');
        $this->assertSame('none', $this->state($item));
        $line = $this->decided($item, '80');

        // What was typed is kept as a draft, and the draft says what it waits for.
        $answer = $this->place([[$line, '80', '12.5']], ['terms' => 'Yarısı əvvəlcədən']);
        $order = PurchaseOrder::sole();
        $page = route('orders.show', $order->id);
        $answer->assertRedirect($page)->assertSessionHasErrors(["lines.{$line->id}.approval" => 'Bunu almaq üçün əvvəlcə sifarişçinin təsdiqi lazımdır.'])->assertSessionHas('warning');
        $this->assertSame(['draft', 'Yarısı əvvəlcədən', '80.0000', '12.5000', null], [$order->status, $order->terms, $order->lines->sole()->quantity, $order->lines->sole()->price, $order->lines->sole()->approval_id]);
        $again = $this->orderForm([[$line, '80', '12.5']], ['version' => $this->versionOf($page)]);
        $this->followingRedirects()->put(route('orders.update', $order->id), $again)->assertOk()->assertSee('Sifariş hələ verilməyib, qaralama kimi saxlanıldı')->assertSee('Bunu almaq üçün əvvəlcə sifarişçinin təsdiqi lazımdır.')->assertSee('value="80"', false)->assertSee('Sorğu hazırla');

        $approval = $this->askCustomer($item, '100');
        $this->placeDraft($order, [[$line, '80', '12.5']])->assertSessionHasErrors(["lines.{$line->id}.approval" => 'Təsdiq sorğusu hələ sifarişçiyə göndərilməyib.']);
        $this->represent('customer');
        $this->sendToCustomer($approval);
        $this->placeDraft($order, [[$line, '80', '12.5']])->assertSessionHasErrors(["lines.{$line->id}.approval" => 'Sifarişçi hələ cavab verməyib.']);
        $this->customerSays($approval, 'refused', ['comment' => 'Rəngi uyğun deyil'])->assertSessionHasNoErrors();
        $this->assertSame('refused', $this->state($item));
        $this->placeDraft($order, [[$line, '80', '12.5']])->assertSessionHasErrors(["lines.{$line->id}.approval" => 'Sifarişçi bu məhsulu rədd edib. Başqa məhsulla yeni versiya hazırlayın.']);
        $this->assertSame('draft', $order->refresh()->status);

        // Another product, another question.
        $next = $this->sendToCustomer($this->askAgain($approval, ['model' => 'X-300']));
        $this->customerSays($next, 'changes', ['comment' => 'Ölçüsü 30 × 30 olsun'])->assertSessionHasNoErrors();
        $this->placeDraft($order, [[$line, '80', '12.5']])->assertSessionHasErrors(["lines.{$line->id}.approval" => 'Sifarişçi düzəliş istəyib. Yeni versiya hazırlayın.']);
        $last = $this->sendToCustomer($this->askAgain($next, ['size' => '30 × 30']));
        $this->customerSays($last)->assertSessionHasNoErrors();
        $this->placeDraft($order, [[$line, '80', '12.5']])->assertSessionHasNoErrors()->assertSessionHas('success', 'Təchizatçıya sifariş verildi.');
        $this->assertSame(['ordered', $last->id], [$order->refresh()->status, $order->lines->sole()->approval_id]);
        $this->get($page)->assertSee('Sifarişçi təsdiqləyib')->assertSee('Kafel, Marazzi X-300');
    }

    public function test_offers_may_be_collected_before_the_answer(): void
    {
        $this->demandApproval();
        $line = $this->decided($this->line('14', '100'), '80');
        $this->place([[$line, '80', '10']], ['action' => 'draft'])->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $this->assertSame('draft', PurchaseOrder::sole()->status);
    }

    /** All other mistakes are said as before: nothing is saved until they are put right. */
    public function test_other_mistakes_come_first(): void
    {
        $this->demandApproval();
        $line = $this->decided($this->line('14', '100'), '80');
        $this->place([[$line, '90', '10']])->assertSessionHasErrors("lines.{$line->id}.excess_reason");
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_a_question_that_was_sent_is_waited_for_without_any_rule(): void
    {
        [$item, $free] = [$this->line('14', '100'), $this->line('15', '100')];
        $approval = $this->askCustomer($item);
        $this->assertSame('free', $this->state($item), 'a draft that nobody has seen asks for nothing');
        $this->sendToCustomer($approval);
        $this->assertSame(['sent', 'free'], [$this->state($item), $this->state($free)]);
        $lines = [$this->decided($item, '10'), $this->decided($free, '10')];
        $this->place([[$lines[0], '10', '1'], [$lines[1], '10', '1']])->assertSessionHasErrors("lines.{$lines[0]->id}.approval")->assertSessionDoesntHaveErrors("lines.{$lines[1]->id}.approval");
        // Taken back before the answer, it asks for nothing any more.
        $this->switchTo('manager')->post(route('approvals.cancel', $approval->id), ['reason' => 'Səhv material'])->assertSessionHasNoErrors();
        $this->assertSame('free', $this->state($item));
        $this->placeDraft(PurchaseOrder::sole(), [[$lines[0], '10', '1'], [$lines[1], '10', '1']])->assertSessionHasNoErrors();
    }

    // ---- how much

    public function test_agreed_100_ordered_80_then_20_more_and_not_21(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $this->ordered($item, '80');
        $line = $this->decided($item, '21');
        $this->place([[$line, '21', '10']])->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Sifarişçi cəmi 100 m² təsdiqləyib, ondan 20 m² qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.']);
        $order = PurchaseOrder::latest('id')->first();
        $this->assertSame('draft', $order->status);
        $this->placeDraft($order, [[$line, '20', '10']])->assertSessionHasNoErrors();
        $this->assertSame('ordered', $order->refresh()->status);
        $use = Clearance::usage($this->project, collect([$approval]))[$approval->id];
        $this->assertNumbers(['100', '0', '100', '0'], [$use->agreed, $use->bought, $use->coming, $use->left]);

        // For the rest there is a new version with another quantity, and what was bought before counts in it.
        $next = $this->sendToCustomer($this->askAgain($approval, ['quantity' => '121']));
        $this->customerSays($next)->assertSessionHasNoErrors();
        $more = $this->decided($item, '21', ['excess_reason' => 'İkinci mərtəbə üçün']);
        $this->place([[$more, '21', '10']])->assertSessionHasNoErrors();
        $this->assertNumbers(['0'], [Clearance::usage($this->project, collect([$next]))[$next->id]->left]);
    }

    public function test_what_goes_back_to_the_supplier_may_be_bought_again(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $order = $this->ordered($item, '100');
        $this->receiveFitting($order, '100')->assertSessionHasNoErrors();
        $line = $this->decided($item, '10');
        $this->place([[$line, '10', '10']])->assertSessionHasErrors("lines.{$line->id}.quantity");
        $this->move($item, 'techizatciya', '10', ['receipt_line_id' => ReceiptLine::sole()->id, 'reason' => 'Sınıq'])->assertSessionHasNoErrors();
        $this->placeDraft(PurchaseOrder::latest('id')->first(), [[$line, '10', '10']])->assertSessionHasNoErrors();
        $use = Clearance::usage($this->project, collect([$approval]))[$approval->id];
        $this->assertNumbers(['100', '90', '10', '0'], [$use->agreed, $use->bought, $use->coming, $use->left]);
        $this->assertStringContainsString('Təsdiqlənib 100 m² Alınıb 90 m² Yoldadır 10 m² Almaq olar 0 m²', $this->said($this->switchTo('manager')->get(route('approvals.show', $approval->id))));
    }

    /** The whole order is looked at, not every line by itself. */
    public function test_two_buildings_share_what_was_agreed_to(): void
    {
        [$first, $second] = [$this->line('14', '60'), $this->line('3', '60', 'B02')];
        $this->agreed($first, '60', ['lines' => [$second->ref() => ['on' => '1', 'quantity' => '40']]]);
        [$one, $two] = [$this->decided($first, '60'), $this->decided($second, '41')];
        $this->place([[$one, '60', '10'], [$two, '41', '10']])->assertSessionHasErrors(["lines.{$one->id}.quantity", "lines.{$two->id}.quantity"]);
        // The buildings may take from each other: the customer has agreed to one product and to 100 of it.
        $this->placeDraft(PurchaseOrder::sole(), [[$one, '59', '10'], [$two, '41', '10']])->assertSessionHasNoErrors();
    }

    /** What was agreed to later for one building does not touch the other one. */
    public function test_a_newer_agreement_about_one_building_leaves_the_other_as_it_was(): void
    {
        [$first, $second] = [$this->line('14', '60'), $this->line('3', '60', 'B02')];
        $approval = $this->agreed($first, '60', ['lines' => [$second->ref() => ['on' => '1', 'quantity' => '40']]]);
        $next = $this->askAgain($approval, ['model' => 'X-300', 'lines' => []]);
        $this->assertSame([$first->id], $next->items->pluck('estimate_line_id')->all());
        $this->customerSays($this->sendToCustomer($next))->assertSessionHasNoErrors();
        $clearance = Clearance::in($this->project, [$first, $second]);
        $this->assertSame([$next->id, $approval->id], [$clearance->inForce($first)->id, $clearance->inForce($second)->id]);
        $this->assertNumbers(['40'], [Clearance::usage($this->project, collect([$approval]))[$approval->id]->agreed]);
        $line = $this->decided($second, '41');
        $this->place([[$line, '41', '10']])->assertSessionHasErrors("lines.{$line->id}.quantity");
        $this->placeDraft(PurchaseOrder::sole(), [[$line, '40', '10']])->assertSessionHasNoErrors();
    }

    // ---- which product, and for how much

    /** Q21: the model that was agreed to may be bought, another one needs another agreement, and the old decision is kept. */
    public function test_another_model_needs_another_agreement(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $line = $this->decided($item, '50');
        $next = $this->askAgain($approval, ['model' => 'X-300']);
        // While the next version is written, the former agreement goes on.
        $this->place([[$line, '10', '10']])->assertSessionHasNoErrors();

        // Once the customer has been asked about X-300, it must be said which one is bought.
        $this->sendToCustomer($next);
        $this->place([[$line, '10', '10']])->assertSessionHasErrors(["lines.{$line->id}.former" => 'Sifarişçiyə yeni versiya göndərilib, cavab hələ yoxdur. Əvvəl təsdiqlənmiş məhsulu alırsınızsa, bunu qeyd edin.']);
        $draft = PurchaseOrder::latest('id')->first();
        $again = $this->orderForm([[$line, '10', '10']], ['version' => $this->versionOf(route('orders.show', $draft->id))]);
        $this->followingRedirects()->put(route('orders.update', $draft->id), $again)->assertSee('Əvvəl təsdiqlənmiş məhsulu alıram: Kafel, Marazzi X-200');
        $this->placeDraft($draft, [[$line, '10', '10']], ['lines' => [$line->id => ['former' => '1']]])->assertSessionHasNoErrors();
        $this->assertSame($approval->id, $draft->refresh()->lines->sole()->approval_id);

        $this->customerSays($next)->assertSessionHasNoErrors();
        $this->place([[$line, '10', '10']])->assertSessionHasNoErrors();
        $this->assertSame($next->id, PurchaseOrder::latest('id')->first()->lines->sole()->approval_id);
        foreach ([[$approval, 'X-200'], [$next, 'X-300']] as [$version, $model]) {
            $this->switchTo('manager')->get(route('approvals.show', $version->id))->assertOk()->assertSee("Təsdiqlənib: Kafel, Marazzi {$model}");
            $this->switchTo('customer')->get(route('cabinet.approval', [$this->project->id, $version->id]))->assertOk()->assertSee("Təsdiqlənib: Kafel, Marazzi {$model}");
        }
        // The order of the former product says that the customer has decided otherwise since then.
        $this->switchTo('buyer')->get(route('orders.show', $draft->id))->assertSee('Sonra sifarişçi başqa versiyanı təsdiqləyib: Kafel, Marazzi X-300.');
    }

    public function test_a_refused_new_version_leaves_the_former_agreement(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $next = $this->sendToCustomer($this->askAgain($approval, ['model' => 'X-300']));
        $this->customerSays($next, 'refused', ['comment' => 'X-200 qalsın'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->state($item));
        $this->assertSame($approval->id, $this->ordered($item, '10')->lines->sole()->approval_id);
    }

    public function test_a_cancelled_agreement_brings_nothing_back(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $order = $this->ordered($item, '10');
        $next = $this->sendToCustomer($this->askAgain($approval, ['model' => 'X-300']));
        $this->customerSays($next)->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('approvals.cancel', $next->id), ['reason' => 'İstehsaldan çıxıb'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $this->state($item));
        $line = $this->decided($item, '10');
        $this->place([[$line, '10', '10']])->assertSessionHasErrors(["lines.{$line->id}.approval" => 'Təsdiq sorğusu ləğv edilib. Bunu almaq üçün yeni sorğu lazımdır.']);
        // What was ordered before stays, and its page tells.
        $this->assertSame('ordered', $order->refresh()->status);
        $this->get(route('orders.show', $order->id))->assertSee('Bu təsdiq daha qüvvədə deyil.');
    }

    public function test_agreed_for_25_is_bought_for_25_and_no_dearer(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->askCustomer($item, '100', ['agreed_price' => '25'], who: 'manager');
        $this->represent('customer');
        $this->customerSays($this->sendToCustomer($approval))->assertSessionHasNoErrors();
        $line = $this->decided($item, '30');
        $this->place([[$line, '10', '25.01']])->assertSessionHasErrors(["lines.{$line->id}.price" => 'Bu qiymət sifarişçi ilə razılaşdırılandan bahadır. Layihə rəhbəri ilə danışın: təsdiqin yeni versiyası lazımdır.']);
        $draft = PurchaseOrder::sole();
        $this->placeDraft($draft, [[$line, '10', '']])->assertSessionHasErrors(["lines.{$line->id}.price" => 'Bu materialın qiyməti sifarişçi ilə razılaşdırılıb. Alış qiymətini yazın.']);
        $this->placeDraft($draft, [[$line, '10', '25']])->assertSessionHasNoErrors();
        $this->place([[$line, '10', '24.99']])->assertSessionHasNoErrors();
        // Whoever sees the sale is told the number.
        $this->switchTo('director')->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '10', '25.01']]))->assertSessionHasErrors(["lines.{$line->id}.price" => 'Sifarişçi ilə 1 m² üçün 25,00 AZN razılaşdırılıb. Daha baha almaq üçün təsdiqin yeni versiyası lazımdır.']);
    }

    // ---- material outside the estimate, and the customer's own

    public function test_material_outside_the_estimate_follows_the_line_it_belongs_to(): void
    {
        [$main, $wall] = [$this->line('14', '100'), $this->line('20', '100', more: ['section' => 'Divar işləri'])];
        $this->demandApproval('Dam işləri');
        $about = ['name' => 'Bolt M8', 'unit' => 'ədəd', 'site_id' => $main->site_id, 'extra_reason' => 'Örtüyü bərkitmək üçün', 'quantity' => '200', 'needed_on' => '2026-12-26'];
        foreach ([[$main->ref(), 'none'], [$wall->ref(), 'free'], ['yox', 'free']] as [$of, $state]) {
            $form = [...$about, 'name' => "Bolt {$of}", 'esas' => $of, 'form_key' => $this->key()];
            $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
            $this->assertSame($state, $this->state(ExtraMaterial::where('name', "Bolt {$of}")->sole()), $of);
        }
        // The question may introduce it, and be about it.
        $this->switchTo('buyer')->post(route('approvals.create', $this->project->id), [...$this->approvalForm($main, '50'), 'movqe' => '', 'esas' => $main->ref(), 'name' => 'Vint M6', 'unit' => 'ədəd', 'site_id' => $main->site_id, 'extra_reason' => 'Bərkitmə', 'product' => ''])->assertSessionHasNoErrors();
        $extra = ExtraMaterial::where('name', 'Vint M6')->sole();
        $this->assertSame(['Vint M6, Marazzi X-200', 'draft'], [Approval::sole()->name(), $this->state($extra)]);
        $this->dropQuestion(Approval::sole())->assertSessionHasNoErrors();
        $this->assertNull($extra->fresh(), 'nobody else has asked for it');
        $this->assertSame(0, Approval::count());
    }

    /** A rule about a work is about what is bought for it. */
    public function test_a_rule_about_a_work_is_about_its_materials(): void
    {
        [$work, $tiles, $other] = [$this->line('30', '100', more: ['kind' => 'work', 'purchase_price' => null, 'name' => 'Kafel vurulması']), $this->line('31', '100', more: ['name' => 'Kafel', 'kind' => 'material']), $this->line('32', '100', more: ['name' => 'Boya', 'kind' => 'material'])];
        $this->switchTo('manager')->post(route('approvals.rule', $this->project->id), ['movqe' => $work->ref()])->assertSessionHasNoErrors();
        $task = $this->inForce($work, '100', '2027-02-01', '2027-02-20');
        $version = $this->versionOf(route('schedule.material', [$task->id, 'movqe' => $tiles->ref()]));
        $this->post(route('schedule.material', $task->id), ['movqe' => $tiles->ref(), 'version' => $version, 'quantity' => '100'])->assertSessionHasNoErrors();
        $this->assertSame(['none', 'free'], [$this->state($tiles), $this->state($other)]);
    }

    public function test_the_customers_own_material_needs_no_agreement(): void
    {
        $this->demandApproval();
        $item = $this->line('14', '100');
        $this->bring($item, '40', source: 'customer');
        $this->assertNull(ReceiptLine::sole()->approval_id);
        $this->assertSame(0, Notice::where('type', 'misfit')->count());
    }

    // ---- what comes

    /** Receives it, and says that it is the product that was agreed to. */
    private function receiveFitting(PurchaseOrder $order, string $quantity, array $more = ['fits' => '1']): TestResponse
    {
        $receipt = $this->startReceipt($order);

        return $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => [$receipt->lines()->sole()->id => ['quantity' => $quantity, ...$more]]]);
    }

    public function test_what_comes_is_compared_with_what_was_agreed_to(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $order = $this->ordered($item, '100');
        $receipt = $this->startReceipt($order);
        $line = $receipt->lines()->sole();
        $page = $this->get(route('receipts.show', $receipt->id))->assertOk()->assertSee('Sifarişçinin təsdiqlədiyi: Kafel, Marazzi X-200')->assertSee('Gələn material budur')->assertSee('Başqa materialdır');
        $this->assertStringNotContainsString('checked', explode('</fieldset>', explode('<fieldset class="field fits', $page->getContent())[1])[0], 'nothing is chosen for them');
        $save = fn (array $more, string $action = 'post') => $this->switchTo('storekeeper')->post(route('receipts.save', $receipt->id), ['action' => $action, 'lines' => [$line->id => ['quantity' => '60', ...$more]]]);
        $save([])->assertSessionHasErrors(["lines.{$line->id}.fits" => 'Gələn materialı təsdiqlənmiş məhsulla müqayisə edin və cavabı seçin.']);
        // A draft may be kept without the answer, and with it.
        $save([], 'keep')->assertSessionHasNoErrors();
        $save(['fits' => '0'], 'keep')->assertSessionHasNoErrors();
        $this->assertFalse($line->refresh()->fits);
        $save(['fits' => '0'])->assertSessionHasErrors(["lines.{$line->id}.misfit" => 'Nə ilə fərqlənir? Yazın.']);
        $this->assertSame('0', $this->stockOf($item));
        $save(['fits' => '0', 'misfit' => 'Marka Vitra, rəng tünd'])->assertSessionHasNoErrors();

        // It is received all the same, and those who have to do something about it know.
        $this->assertSame('60', $this->stockOf($item));
        $this->assertSame([$approval->id, false, 'Marka Vitra, rəng tünd'], [$line->refresh()->approval_id, $line->fits, $line->misfit]);
        $told = Notice::where('type', 'misfit')->get();
        $this->assertEqualsCanonicalizing([$this->people['buyer']->id, $this->people['manager']->id], $told->pluck('notifiable_id')->all());
        $this->assertStringContainsString('Dam örtüyü: təsdiqlənmiş məhsuldan fərqlənir (Marka Vitra, rəng tünd)', $told->first()->data['text']);
        $this->switchTo('manager')->get(route('receipts.show', $receipt->id))->assertSee('Sifarişçinin təsdiqlədiyi məhsuldan (Kafel, Marazzi X-200) fərqlənir: Marka Vitra, rəng tünd');
        // What was a mistake does not stay in the bell.
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Geri göndərildi'])->assertSessionHasNoErrors();
        $this->assertSame(0, Notice::where('type', 'misfit')->whereNull('read_at')->count());

        $this->receiveFitting($order, '100')->assertSessionHasNoErrors();
        $this->assertSame('100', $this->stockOf($item));
        $this->switchTo('manager')->get(route('receipts.show', ReceiptLine::latest('id')->first()->receipt_id))->assertSee('Sifarişçinin təsdiqlədiyi məhsula uyğundur: Kafel, Marazzi X-200');
    }

    private function stockOf(EstimateLine $item): string
    {
        return (string) $this->stock($item)->at('stock')->toScale(0);
    }

    /** What was ordered as X-200 is compared with X-200, whatever has been agreed to since then. */
    public function test_goods_are_compared_with_the_agreement_of_their_order(): void
    {
        $item = $this->line('14', '200');
        $approval = $this->agreed($item, '100');
        $order = $this->ordered($item, '50');
        $this->customerSays($this->sendToCustomer($this->askAgain($approval, ['model' => 'X-300'])))->assertSessionHasNoErrors();
        $receipt = $this->startReceipt($order);
        $this->get(route('receipts.show', $receipt->id))->assertSee('Marazzi X-200')->assertDontSee('X-300');
        $alone = function () use ($item) {
            $receipt = $this->startReceipt(null);
            $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();

            return $this->get(route('receipts.show', $receipt->id));
        };
        // Nobody has named the order, but this supplier has one that waits for just this.
        $alone()->assertSee('Marazzi X-200')->assertDontSee('X-300');
        // From somebody else, without any order, it is what may be bought now.
        $this->supplier = Supplier::create(['name' => 'Başqa MMC']);
        $alone()->assertSee('Marazzi X-300')->assertDontSee('X-200');
    }

    /** Too much of X-200 fills the other order of X-200. The one of X-300 waits for something else. */
    public function test_a_surplus_does_not_fill_the_order_of_another_product(): void
    {
        $item = $this->line('14', '500');
        $approval = $this->agreed($item, '100');
        [$first, $second] = [$this->ordered($item, '50'), $this->ordered($item, '50')];
        $this->customerSays($this->sendToCustomer($this->askAgain($approval, ['model' => 'X-300', 'quantity' => '200'])))->assertSessionHasNoErrors();
        $third = $this->ordered($item, '40');
        $receipt = $this->startReceipt($first);
        $line = $receipt->lines()->sole();
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'confirm_over' => 1, 'lines' => [$line->id => ['quantity' => '120', 'fits' => '0', 'misfit' => 'Rəng tünd']]])->assertSessionHas('success');
        $this->assertSame(['received', 'received', 'ordered'], array_map(fn (PurchaseOrder $order) => $order->fresh()->status, [$first, $second, $third]));
        $this->assertSame([['70.0000', $approval->id, 'Rəng tünd'], ['50.0000', $approval->id, 'Rəng tünd']], $receipt->lines()->get()->map(fn (ReceiptLine $line) => [$line->quantity, $line->approval_id, $line->misfit])->all());
        // It is one thing that has come, so it is told of once.
        $this->assertSame(1, substr_count(Notice::where('type', 'misfit')->first()->data['text'], 'Dam örtüyü'));
    }

    public function test_goods_without_an_order_and_without_an_agreement_are_received_and_told_of(): void
    {
        $this->demandApproval();
        $item = $this->line('14', '100');
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->get(route('receipts.show', $receipt->id))->assertSee('Sifarişçi bu materialı təsdiqləməyib. Qəbul etmək olar, amma layihə rəhbərinə xəbər gedəcək.');
        $this->postReceipt($receipt, ['5'])->assertSessionHasErrors('unagreed');
        $this->postReceipt($receipt, ['5'], ['confirm_unagreed' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('5', $this->stockOf($item));
        $this->assertStringContainsString('Dam örtüyü: sifarişçinin təsdiqi yoxdur', Notice::where('type', 'misfit')->first()->data['text']);
    }

    /** The customer has begun to ask for agreements after this was ordered. */
    public function test_nobody_is_asked_about_what_was_ordered_before_the_rule(): void
    {
        $item = $this->line('14', '100');
        $order = $this->ordered($item, '50');
        $this->demandApproval();
        $this->receive($order, '50');
        $this->assertNull(ReceiptLine::sole()->fits);
        $this->assertSame(0, Notice::where('type', 'misfit')->count());
    }

    // ---- where it is seen

    public function test_the_state_stands_wherever_the_material_is_bought(): void
    {
        $item = $this->line('14', '100');
        $this->demandApproval('Dam işləri');
        $line = $this->decided($item, '80');
        $pages = fn () => array_map(fn (string $url) => $this->switchTo('buyer')->get($url)->assertOk(), [
            route('requests.show', $line->request_id), route('purchases'), route('orders.create', $this->project->id), route('stock.item', [$this->project->id, $item->ref()]),
        ]);
        foreach ($pages() as $page) {
            $page->assertSee('Sifarişçinin təsdiqi:')->assertSee('Sorğu göndərilməyib');
        }
        $this->get(route('approvals', $this->project->id))->assertSee('Sorğu hazırlanmalıdır')->assertSee('B01-014');
        $this->get(route('projects.show', $this->project->id))->assertSee('1 sorğu hazırlanmalıdır');
        $approval = $this->sendToCustomer($this->askCustomer($item, '100', ['decide_by' => '2027-01-12']));
        foreach ($pages() as $page) {
            $page->assertSee('Cavab gözlənilir, son tarix 12.01.2027');
        }
        $this->get(route('approvals', $this->project->id))->assertDontSee('Sorğu hazırlanmalıdır');
        $this->get(route('projects.show', $this->project->id))->assertSee('1 sorğu cavab gözləyir');
        $this->represent('customer');
        $this->customerSays($approval)->assertSessionHasNoErrors();
        foreach ($pages() as $page) {
            $page->assertSee('Təsdiqlənib: Kafel, Marazzi X-200');
        }
        $this->get(route('orders.create', $this->project->id))->assertSee('Təsdiqlənən miqdardan qalıb: 100 m²');
    }
}
