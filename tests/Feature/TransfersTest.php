<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Support\Approval\Clearance;
use App\Support\Estimate\Estimates;
use App\Support\Role;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Supply\Transfers;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** One building gives its material to another. */
class TransfersTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private EstimateLine $here;

    private EstimateLine $there;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        [$this->here, $this->there] = [$this->line('1', '400'), $this->line('1', '400', 'B02')];
    }

    /** What the page of a position asks for in the given building. */
    private function form(EstimateLine|ExtraMaterial $item, array $query = []): TestResponse
    {
        return $this->get(route('transfers.create', [$this->project->id, $item->ref(), ...$query]));
    }

    private function decideAs(string $who, Transfer $transfer, string $action, array $more = []): TestResponse
    {
        return $this->switchTo($who)->post("/kocurme/{$transfer->id}/{$action}", $more);
    }

    private function lies(EstimateLine|ExtraMaterial ...$items): array
    {
        return array_map(fn (EstimateLine|ExtraMaterial $item) => $this->stock($item)->at('stock'), $items);
    }

    /** What the whole project has bought. */
    private function bought(): BigDecimal
    {
        return array_reduce(Supply::stock($this->project->id), fn (BigDecimal $sum, ItemStock $item) => $sum->plus($item->boughtValue()), BigDecimal::zero());
    }

    /** @return list<string> what this person has not read yet */
    private function news(string $who, string ...$types): array
    {
        return Notice::where('notifiable_id', $this->people[$who]->id)->whereIn('type', $types ?: ['transfer_ask', 'transfer_answer'])->whereNull('read_at')->orderBy('type')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
    }

    public function test_the_examples_with_money(): void
    {
        $this->bring($this->here, '100', '12');
        $this->give($this->here, $this->there, '50');
        $this->move($this->there, 'ver', '30')->assertSessionHasNoErrors();
        $this->useOnSite($this->there, '30');
        $this->assertNumbers(['1200', '1200', '0', '360'], [$this->bought(), $this->stock($this->here)->boughtValue(), $this->stock($this->there)->boughtValue(), $this->stock($this->there)->usedValue()]);
        $this->assertNumbers(['600', '240'], [$this->stock($this->here)->value(), $this->stock($this->there)->value()]);

        // What was used up before it came does not become dearer.
        [$dear, $cheap] = [$this->line('2', '400', 'B01', ['name' => 'Kərpic']), $this->line('2', '400', 'B02', ['name' => 'Kərpic'])];
        $this->bring($cheap, '100', '10');
        $this->move($cheap, 'ver', '100')->assertSessionHasNoErrors();
        $this->useOnSite($cheap, '100');
        $this->bring($dear, '100', '20');
        $this->give($dear, $cheap, '100');
        $this->assertNumbers(['4200', '1500', '1500'], [$this->bought(), $this->stock($cheap)->usedValue(), $this->stock($cheap)->value()]);

        [$from, $to] = [$this->line('3', '99999', 'B01', ['name' => 'Mismar']), $this->line('3', '99999', 'B02', ['name' => 'Mismar'])];
        $this->bring($from, '10000', '0,05');
        $this->bring($from, '20000', '0,0501');
        $this->give($from, $to, '30000');
        $this->assertNumbers(['0', '1502'], [$this->stock($from)->value(), $this->stock($to)->value()]);
    }

    public function test_who_decides_gives_it_at_once_and_everybody_else_asks_first(): void
    {
        $this->bring($this->here, '100');
        foreach (['director', 'manager'] as $who) {
            $transfer = $this->give($this->here, $this->there, '10', who: $who);
            $this->assertSame(['confirmed', $this->people[$who]->id], [$transfer->status, $transfer->decided_by]);
        }
        $this->assertNumbers(['80', '20'], $this->lies($this->here, $this->there));
        $this->assertSame([], $this->news('manager'));

        foreach (['storekeeper', 'estimator'] as $index => $who) {
            $transfer = $this->give($this->here, $this->there, '10', who: $who);
            $this->assertSame(['waiting', null, null], [$transfer->status, $transfer->decided_by, $transfer->decided_at]);
            $this->assertCount($index + 1, $this->news('manager'));
            // Whoever answers for the project decides, and the director hears of it only if nobody does.
            $this->assertSame([], $this->news('director'));
        }
        $this->assertNumbers(['80', '20'], $this->lies($this->here, $this->there));
        $this->assertSame('Material köçürməsi № 3: Dam örtüyü, 10 m², Bina B01 → Bina B02. Yazdı: Storekeeper', $this->news('manager')[0]);

        // Both movements stand for one document, and neither of them has a price.
        $rows = StockMovement::where('kind', 'transfer')->orderBy('id')->get();
        $this->assertCount(4, $rows);
        $this->assertSame([[$this->here->id, 'stock', null], [$this->there->id, null, 'stock']], $rows->take(2)->map(fn (StockMovement $movement) => [$movement->estimate_line_id, $movement->from_place, $movement->to_place])->all());
        $this->assertSame([null], $rows->pluck('unit_price')->unique()->all());
    }

    public function test_without_a_manager_the_director_is_asked(): void
    {
        $this->bring($this->here, '100');
        $this->project->members()->detach($this->people['manager']);
        $this->give($this->here, $this->there, '10', who: 'storekeeper');
        $this->assertCount(1, $this->news('director'));
    }

    public function test_a_decision_is_made_once_and_the_author_hears_of_it(): void
    {
        $this->bring($this->here, '100');
        $transfer = $this->give($this->here, $this->there, '50', who: 'storekeeper');
        $page = $this->switchTo('manager')->get("/kocurme/{$transfer->id}")->assertOk()->assertSee('Təsdiqlə və köçür');
        $this->assertStringContainsString('Vermək olar 100 m² Smeta üzrə Bina B01 üçün hələ lazımdır 400 m²', $this->said($page));
        // Opening the page is not deciding, but it is read.
        $this->assertSame([], $this->news('manager'));
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNumbers(['50', '50'], $this->lies($this->here, $this->there));
        $this->assertSame(['Material köçürməsi № 1 təsdiqləndi. Dam örtüyü, 50 m², Bina B01 → Bina B02'], $this->news('storekeeper'));

        // The button once more, and the other button on a page that is old by now.
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasNoErrors()->assertSessionHas('warning');
        $now = 'Bu səhifə açıq ikən köçürmənin vəziyyəti dəyişib. Material köçürməsi № 1 indi belədir: təsdiqlənib.';
        $this->decideAs('director', $transfer, 'imtina', ['reason' => 'Lazım deyil'])->assertSessionHasErrors(['project' => $now]);
        $this->decideAs('storekeeper', $transfer, 'geri')->assertSessionHasErrors(['project' => $now]);
        $this->assertNumbers(['50', '50'], $this->lies($this->here, $this->there));
        $this->assertSame('confirmed', $transfer->refresh()->status);
    }

    public function test_a_refusal_needs_a_reason(): void
    {
        $this->bring($this->here, '100');
        $transfer = $this->give($this->here, $this->there, '50', who: 'storekeeper');
        $this->decideAs('manager', $transfer, 'imtina', ['reason' => ' '])->assertSessionHasErrorsIn('imtina', ['reason']);
        $this->assertSame('waiting', $transfer->refresh()->status);
        $this->decideAs('manager', $transfer, 'imtina', ['reason' => 'Bina 01-də iş başlayır'])->assertSessionHas('success');
        $this->assertSame(['refused', 'Bina 01-də iş başlayır', $this->people['manager']->id], [$transfer->refresh()->status, $transfer->decide_reason, $transfer->decided_by]);
        $this->assertSame([], $this->news('manager'));
        $this->assertSame(['Material köçürməsi № 1 rədd edildi. Səbəb: Bina 01-də iş başlayır. Dam örtüyü, 50 m², Bina B01 → Bina B02'], $this->news('storekeeper'));
        $this->assertSame(0, StockMovement::where('kind', 'transfer')->count());
        $this->get("/kocurme/{$transfer->id}")->assertOk()->assertSee('Rədd edilib, material yerində qalıb')->assertDontSee('Təsdiqlə və köçür');
        $this->decideAs('manager', $transfer, 'imtina', ['reason' => 'Yenə'])->assertSessionHas('warning');
        $this->assertSame('Bina 01-də iş başlayır', $transfer->refresh()->decide_reason);
    }

    public function test_only_whoever_has_asked_may_withdraw_it(): void
    {
        $this->bring($this->here, '100');
        $transfer = $this->give($this->here, $this->there, '50', who: 'storekeeper');
        foreach (['estimator', 'manager', 'pricer'] as $who) {
            $this->decideAs($who, $transfer, 'geri')->assertForbidden();
            $this->assertStringNotContainsString('Geri götür', $this->get("/kocurme/{$transfer->id}")->assertOk()->getContent());
        }
        $this->switchTo('storekeeper')->get("/kocurme/{$transfer->id}")->assertSee('Geri götür');
        $this->decideAs('storekeeper', $transfer, 'geri')->assertSessionHas('success');
        $this->assertSame(['withdrawn', []], [$transfer->refresh()->status, $this->news('manager')]);
        $this->decideAs('storekeeper', $transfer, 'geri')->assertSessionHas('warning');
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasErrors(['project' => 'Bu səhifə açıq ikən köçürmənin vəziyyəti dəyişib. Material köçürməsi № 1 indi belədir: geri götürülüb.']);
        $this->assertNumbers(['100', '0'], $this->lies($this->here, $this->there));
    }

    public function test_what_waits_keeps_nothing_back_and_the_store_is_asked_again(): void
    {
        $this->bring($this->here, '100');
        [$one, $two] = [$this->give($this->here, $this->there, '60', who: 'storekeeper'), $this->give($this->here, $this->there, '60', who: 'storekeeper')];
        $this->decideAs('manager', $one, 'tesdiq')->assertSessionHasNoErrors();
        $this->decideAs('manager', $two, 'tesdiq')->assertSessionHasErrors(['quantity' => 'Anbardan ən çox 40 m² vermək olar.']);
        $this->assertSame('waiting', $two->refresh()->status);
        $this->assertNumbers(['40', '60'], $this->lies($this->here, $this->there));
    }

    public function test_it_is_cancelled_whole_while_the_goods_are_still_there(): void
    {
        $this->bring($this->here, '100', '12');
        $transfer = $this->give($this->here, $this->there, '50', who: 'storekeeper');
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasNoErrors();
        foreach (['storekeeper', 'estimator', 'foreman', 'buyer', 'finance'] as $who) {
            $this->decideAs($who, $transfer, 'legv', ['reason' => 'Səhv'])->assertForbidden();
        }
        $this->move($this->there, 'ver', '20')->assertSessionHasNoErrors();
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Səhv'])->assertSessionHasErrorsIn('legv', ['reason' => "Köçürülən 50 m² bütöv qayıtmalıdır, amma {$this->there->code()} üzrə anbarda cəmi 30 m² var. Sahədə olanı əvvəlcə anbara qaytarın və ya qalanı yeni köçürmə ilə geri verin."]);
        $this->move($this->there, 'qaytar', '20')->assertSessionHasNoErrors();
        $this->decideAs('manager', $transfer, 'legv')->assertSessionHasErrorsIn('legv', ['reason']);
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Səhv bina'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNumbers(['100', '0', '1200'], [...$this->lies($this->here, $this->there), $this->stock($this->here)->value()]);
        $this->assertSame(['cancelled', 'Səhv bina', $this->people['manager']->id], [$transfer->refresh()->status, $transfer->cancel_reason, $transfer->cancelled_by]);
        $this->assertSame(4, StockMovement::where('transfer_id', $transfer->id)->count());
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Yenə'])->assertSessionHas('warning');
        $this->assertSame(4, StockMovement::where('transfer_id', $transfer->id)->count());
    }

    public function test_one_half_of_it_is_never_taken_back_alone(): void
    {
        $this->bring($this->here, '100');
        $transfer = $this->give($this->here, $this->there, '50');
        foreach ([$this->here, $this->there] as $item) {
            $movement = StockMovement::where('transfer_id', $transfer->id)->where('estimate_line_id', $item->id)->sole();
            $page = $this->switchTo('storekeeper')->get("/layihe/{$this->project->id}/anbar/{$item->id}")->assertOk();
            $this->assertStringContainsString("/kocurme/{$transfer->id}\">Bina B01 → Bina B02</a>", $page->getContent());
            $this->assertStringNotContainsString("back{$movement->id}", $page->getContent());
            $this->post("/anbar/hereket/{$movement->id}/geri", ['reason' => 'Səhv'])->assertSessionHasErrorsIn("back{$movement->id}", ['reason']);
        }
        $this->assertNumbers(['50', '50'], $this->lies($this->here, $this->there));
    }

    public function test_pressed_twice_it_is_written_once(): void
    {
        $this->bring($this->here, '100');
        $form = $this->transferForm($this->there, '50');
        $this->switchTo('manager')->post($url = "/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme", $form)->assertSessionHas('success');
        $this->post($url, $form)->assertSessionHas('warning')->assertRedirect('/kocurme/'.Transfer::sole()->id);
        $this->assertNumbers(['50', '50'], $this->lies($this->here, $this->there));
    }

    public function test_the_position_there_is_found_by_its_name_its_mark_and_its_unit(): void
    {
        $this->bring($this->here, '100');
        $marked = $this->line('2', '400', 'B02', ['spec' => 'Rockwool']);
        $counted = $this->line('3', '400', 'B02', ['unit' => 'ədəd']);
        $this->line('4', '400', 'B02', ['kind' => 'work']);
        $page = $this->switchTo('manager')->form($this->here)->assertOk()->assertSeeInOrder(['?hara=B02', '?hara=B01'], false);
        $this->assertStringContainsString('Material haraya verilir?', $this->said($page));
        // One such position: nobody has to choose.
        $this->form($this->here, ['hara' => 'B02'])->assertOk()->assertSee("name=\"movqe\" value=\"{$this->there->id}\"", false)->assertSee('siyahi=1');
        // All that is counted in the same unit is offered to whoever looks further, the likeliest first.
        $this->form($this->here, ['hara' => 'B02', 'siyahi' => 1])->assertOk()->assertSeeInOrder(["movqe={$this->there->id}\"", "movqe={$marked->id}\""], false)->assertDontSee("movqe={$counted->id}\"", false)->assertDontSee('B02-004');
        $this->form($this->here, ['hara' => 'B02', 'siyahi' => 1, 'q' => 'rockwool'])->assertSee("movqe={$marked->id}\"", false)->assertDontSee("movqe={$this->there->id}\"", false);
        $this->form($this->here, ['hara' => 'B02', 'movqe' => $marked->id])->assertOk()->assertSee("name=\"movqe\" value=\"{$marked->id}\"", false);

        // Two of them, and somebody has to say which one it is.
        $twin = $this->line('5', '400', 'B02');
        $page = $this->form($this->here, ['hara' => 'B02'])->assertOk()->assertSee('Bu adda bir neçə mövqe var')->assertDontSee('name="movqe"', false);
        $page->assertSeeInOrder(["movqe={$this->there->id}\"", "movqe={$twin->id}\"", "movqe={$marked->id}\""], false);
        $this->form($this->here, ['hara' => 'B77'])->assertOk()->assertSee('Material haraya verilir?');
    }

    public function test_what_the_other_building_does_not_have_is_written_down_as_a_new_material(): void
    {
        $this->bring($this->here, '100', '12');
        [$brick, $sheet] = [$this->line('1', '400', 'B03', ['name' => 'Kərpic']), $this->line('2', '400', 'B03', ['name' => 'Dam plitəsi'])];
        $page = $this->switchTo('storekeeper')->form($this->here, ['hara' => 'B03'])->assertOk()->assertSeeInOrder(["movqe={$sheet->id}\"", "movqe={$brick->id}\""], false);
        $this->assertStringContainsString('Orada “Dam örtüyü” adlı mövqe yoxdur', $this->said($page));
        $this->form($this->here, ['hara' => 'B03', 'elave' => 1])->assertOk()->assertSee('Bu əlavə detaldır?')->assertSee('hara=B03&amp;elave=1&amp;esas=yox', false);
        $this->form($this->here, ['hara' => 'B03', 'elave' => 1, 'esas' => 'sec'])->assertOk()->assertSee('Əsas materialı seçin')->assertSee("esas={$sheet->id}\"", false);
        $this->form($this->here, ['hara' => 'B03', 'elave' => 1, 'esas' => (string) $sheet->id])->assertOk()->assertSee('Əsas material: B03-002 Dam plitəsi');
        $page = $this->form($this->here, ['hara' => 'B03', 'elave' => 1, 'esas' => 'yox'])->assertOk()->assertSee('name="name"', false)->assertSee('value="Dam örtüyü"', false);
        // Its unit, its building and why it is needed there follow from the transfer.
        $page->assertDontSee('name="unit"', false)->assertDontSee('name="site_id"', false)->assertDontSee('name="extra_reason"', false);

        $form = ['movqe' => null, 'hara' => 'B03', 'esas' => 'yox', 'name' => 'Kərpic'];
        $this->post($url = "/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme", $this->transferForm($this->there, '40', $form))->assertSessionHasErrors('name');
        $this->assertSame([0, 0], [ExtraMaterial::count(), Transfer::count()]);
        $this->post($url, $this->transferForm($this->there, '40', ['name' => 'Dam örtüyü'] + $form))->assertSessionHasNoErrors();
        $extra = ExtraMaterial::sole();
        $this->assertSame(['Dam örtüyü', 'm²', 'B03', 'Orada iş gözləyir', null, null], [$extra->name, $extra->unit, $extra->site->code, $extra->reason, $extra->parent_line_id, $extra->approved_at]);
        $this->assertSame([$extra->id, 'waiting'], [Transfer::sole()->to_extra_id, Transfer::sole()->status]);
        // The estimator is asked about it as about every other one, and nobody else can write it down again.
        $this->assertSame(['Dam örtüyü'], $this->news('estimator', 'extra'));
        $this->post($url, $this->transferForm($this->there, '10', ['name' => 'Dam örtüyü'] + $form))->assertSessionHasErrors(['name' => "Bu material siyahıda artıq var: {$extra->code()} Dam örtüyü, m². Onu siyahıdan seçin."]);
        $this->form($this->here, ['hara' => 'B03'])->assertSee("name=\"movqe\" value=\"e{$extra->id}\"", false);

        $this->decideAs('manager', Transfer::sole(), 'tesdiq')->assertSessionHasNoErrors();
        $this->assertNumbers(['60', '40', '480'], [...$this->lies($this->here, $extra), $this->stock($extra)->value()]);
        // Until he has confirmed it, it is neither handed out nor given on.
        $this->move($extra, 'ver', '10')->assertSessionHasErrors();
        $this->switchTo('manager')->form($extra)->assertRedirect("/layihe/{$this->project->id}/anbar/e{$extra->id}");
        $this->post("/layihe/{$this->project->id}/anbar/e{$extra->id}/kocurme", $this->transferForm($this->there, '10'))->assertSessionHasErrors('project');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id));
        $this->assertNotNull($extra->refresh()->approved_at);
        $this->give($extra, $this->there, '10');
        $this->assertNumbers(['30', '10'], $this->lies($extra, $this->there));
    }

    public function test_a_new_material_that_nobody_wants_there_any_more_waits_for_nobody(): void
    {
        $this->bring($this->here, '100');
        $this->line('1', '400', 'B03', ['name' => 'Kərpic']);
        foreach (['imtina' => ['manager', ['reason' => 'Lazım deyil']], 'geri' => ['storekeeper', []]] as $action => [$who, $more]) {
            $this->switchTo('storekeeper')->post("/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme", $this->transferForm($this->there, '40', ['movqe' => null, 'hara' => 'B03', 'esas' => 'yox', 'name' => 'Dam örtüyü']))->assertSessionHasNoErrors();
            $extra = ExtraMaterial::latest('id')->first();
            $this->assertSame(['Dam örtüyü'], $this->news('estimator', 'extra'));
            $this->get($page = '/kocurme/'.Transfer::max('id'))->assertSee('Smeta mühəndisi bu materialı yoxlayacaq.');
            $this->decideAs($who, Transfer::latest('id')->first(), $action, $more)->assertSessionHas('success');
            $this->assertSame([[], 0], [$this->news('estimator', 'extra'), ExtraMaterial::waiting()->count()]);
            $this->get($page)->assertOk()->assertDontSee('Smeta mühəndisi bu materialı yoxlayacaq.');
            // The paper still names it, so it stays.
            $extra->dropIfUnused();
            $this->assertTrue($extra->fresh()->exists());
        }
    }

    public function test_only_what_is_in_the_estimate_or_was_in_it_is_given(): void
    {
        $this->bring($this->here, '100');
        // A new version of the estimate has no such line any more, and something of it still lies in the store.
        $this->here->forceFill(['removed_in' => 2])->save();
        $this->give($this->here, $this->there, '40');
        $this->assertNumbers(['60', '40'], $this->lies($this->here, $this->there));

        // Nothing goes to such a line, not even what was asked for before that.
        $back = $this->give($this->there, $twin = $this->line('9', '400'), '10', who: 'storekeeper');
        $twin->forceFill(['removed_in' => 2])->save();
        $this->switchTo('manager')->form($this->there, ['hara' => 'B01', 'siyahi' => 1])->assertDontSee("movqe={$twin->id}\"", false);
        $this->decideAs('manager', $back, 'tesdiq')->assertSessionHasErrors(['project' => "{$twin->code()} Dam örtüyü smetadan çıxarılıb, ora material köçürülmür. Başqa mövqe üçün yeni köçürmə yazın."]);
        $this->switchTo('manager')->post("/layihe/{$this->project->id}/anbar/{$this->there->id}/kocurme", $this->transferForm($twin, '10'))->assertSessionHasErrors('project');
        // Another unit, and the same place.
        $pieces = $this->line('3', '400', 'B02', ['unit' => 'ədəd']);
        $this->post("/layihe/{$this->project->id}/anbar/{$this->there->id}/kocurme", $this->transferForm($pieces, '10'))->assertSessionHasErrors('project');
        $this->post("/layihe/{$this->project->id}/anbar/{$this->there->id}/kocurme", $this->transferForm($this->there, '10'))->assertSessionHasErrors('project');
        $this->assertNumbers(['60', '40'], $this->lies($this->here, $this->there));
    }

    /** Somebody has kept such an address, or typed it. */
    public function test_a_strange_address_of_the_form_breaks_nothing(): void
    {
        $this->bring($this->here, '100');
        $this->switchTo('manager');
        $this->form($this->here, ['hara' => 'B02', 'elave' => '1', 'movqe' => $this->there->ref()])->assertOk()->assertViewIs('transfers.form');
        $this->form($this->here, ['hara' => 'B02', 'esas' => 'sec', 'movqe' => $this->there->ref()])->assertOk()->assertViewIs('transfers.form');
        foreach ([['esas' => 'sec'], ['elave' => '1'], ['elave' => '1', 'esas' => 'sec'], ['elave' => '1', 'esas' => 'yox'], ['siyahi' => '1'], ['q' => 'x']] as $query) {
            $this->form($this->here, ['hara' => 'B02', ...$query])->assertOk();
        }
        $this->form($this->here, ['hara' => 'B99'])->assertOk()->assertViewIs('transfers.site');
        $this->form($this->here, ['hara' => 'B02', 'movqe' => '999999'])->assertNotFound();
    }

    public function test_an_empty_store_gives_nothing(): void
    {
        $this->switchTo('manager')->form($this->here)->assertRedirect("/layihe/{$this->project->id}/anbar/{$this->here->id}")->assertSessionHas('warning', 'Anbarda bu material yoxdur. Sahədədirsə, əvvəlcə onu anbara qaytarın.');
        $this->bring($this->here, '100');
        $url = "/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme";
        foreach (['101' => 'Anbardan ən çox 100 m² vermək olar.', '0' => null, 'çox' => null, '' => 'Nə qədər verildiyini yazın.'] as $quantity => $text) {
            $answer = $this->switchTo('manager')->post($url, $this->transferForm($this->there, (string) $quantity));
            $text ? $answer->assertSessionHasErrors(['quantity' => $text]) : $answer->assertSessionHasErrors('quantity');
        }
        $this->post($url, $this->transferForm($this->there, '10', ['reason' => '']))->assertSessionHasErrors(['reason' => 'Səbəbi yazın.']);
        $this->post($url, $this->transferForm($this->there, '10', ['happened_on' => today()->addDay()->format('Y-m-d')]))->assertSessionHasErrors('happened_on');
        $this->post($url, $this->transferForm($this->there, '10', ['owner' => 'customer']))->assertSessionHasErrors(['quantity' => 'Anbarda sifarişçinin verilə bilən materialı yoxdur.']);
        $this->assertSame(0, Transfer::count());
    }

    public function test_of_general_material_only_what_is_free_is_given_and_what_comes_there_is_free(): void
    {
        [$cement, $own] = [$this->line('7', '1000', 'UM', ['name' => 'Sement']), $this->line('7', '1000', 'B02', ['name' => 'Sement'])];
        $this->bring($cement, '100');
        $this->ask($cement, '80', ['for_site_id' => $this->here->site_id]);
        $line = MaterialRequestLine::sole();
        $this->decide($line, '80')->assertSessionHasNoErrors();
        $page = $this->said($this->switchTo('manager')->form($cement, ['hara' => 'B02'])->assertOk());
        $this->assertStringContainsString('Vermək olar 20 m² Sərbəst: 20. Ayrılıb: Bina B01 üçün 80.', $page);
        $this->assertStringContainsString('Smeta üzrə ümumi hissə üçün hələ lazımdır 1 000 m²', $page);
        $url = "/layihe/{$this->project->id}/anbar/{$cement->id}/kocurme";
        $this->post($url, $this->transferForm($own, '30'))->assertSessionHasErrors(['quantity' => 'Anbardan ən çox 20 m² vermək olar. Sərbəst: 20. Ayrılıb: Bina B01 üçün 80.']);
        $transfer = $this->give($cement, $own, '20');
        $this->assertNumbers(['80', '20', '80'], [...$this->lies($cement, $own), Kept::ofItem($cement, $this->project->id)->total()]);
        // All of it is kept for somebody now, and the page of the material says so.
        $this->form($cement)->assertRedirect()->assertSessionHas('warning', 'Anbarda sərbəst material yoxdur: hamısı binalara ayrılıb. Əvvəlcə rezervi azaldın.');

        // Back again it belongs to no building, and once somebody has a right to it there, it does not go away from under him.
        $back = $this->give($own, $cement, '20');
        $this->assertNumbers(['20'], [Kept::ofItem($cement, $this->project->id)->free()]);
        $this->ask($cement, '15', ['for_site_id' => $this->there->site_id]);
        $this->decide(MaterialRequestLine::latest('id')->first(), '15')->assertSessionHasNoErrors();
        $this->decideAs('manager', $back, 'legv', ['reason' => 'Səhv'])->assertSessionHasErrorsIn('legv', ['reason' => "Köçürülən 20 m² bütöv qayıtmalıdır, amma {$cement->code()} üzrə anbardan ən çox 5 m² götürmək olar. Sərbəst: 5. Ayrılıb: Bina B01 üçün 80, Bina B02 üçün 15. Əvvəlcə rezervi azaldın və ya qalanı yeni köçürmə ilə geri verin."]);
        $this->assertSame(['confirmed', 'confirmed'], [$transfer->refresh()->status, $back->refresh()->status]);
        $this->assertNumbers(['100', '0'], $this->lies($cement, $own));
    }

    public function test_what_was_kept_for_requests_of_the_building_gives_way_and_the_buyer_is_told(): void
    {
        $this->bring($this->here, '100');
        [$first, $second] = [$this->ask($this->here, '60'), $this->ask($this->here, '40', ['excess_reason' => 'Bir də lazımdır'])];
        $this->decide($first, '60')->assertSessionHasNoErrors();
        $this->decide($second, '40')->assertSessionHasNoErrors();
        Notice::query()->delete();
        $page = $this->said($this->switchTo('manager')->form($this->here, ['hara' => 'B02'])->assertOk());
        $this->assertStringContainsString('Vermək olar 100 m² Bunun 100 m² miqdarı sifarişlər üçün ayrılıb. Onu da versəniz, yenidən alınmalı olacaq.', $page);
        $this->give($this->here, $this->there, '50');
        // The newest gives way first.
        $kept = Kept::ofItem($this->here, $this->project->id);
        $this->assertNumbers(['50', '50'], [$kept->total(), $kept->claims()[$first->id]]);
        $this->assertArrayNotHasKey($second->id, $kept->claims());
        $this->assertNumbers(['10', '40'], [$first->refresh()->toBuy(), $second->refresh()->toBuy()]);
        $this->assertCount(2, $this->news('buyer', 'request'));
    }

    public function test_what_was_bought_for_a_request_is_kept_for_it_again_as_soon_as_it_is_home(): void
    {
        $this->receive($this->ordered($this->here, '100'), '100');
        $line = MaterialRequestLine::sole();
        $kept = fn (): array => array_map(qty(...), Kept::ofItem($this->here, $this->project->id)->claims());
        $this->assertSame([$line->id => '100'], $kept());
        $transfer = $this->give($this->here, $this->there, '40');
        $this->assertSame([$line->id => '60'], $kept());
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame([$line->id => '100'], $kept());
        $this->assertSame('done', $line->refresh()->status);
    }

    /** @return array<string, string> what the buyer takes from the store for these lines, and how much of that is kept there. "?": he has to decide */
    private function decisions(array $lines): array
    {
        return array_map(function (MaterialRequestLine $line): string {
            $line->refresh();
            $claims = Kept::ofItem($line->item(), $this->project->id)->claims();

            return $line->stock_quantity === null ? '?' : qty($line->stock_quantity).'/'.qty($claims[$line->id] ?? 0);
        }, $lines);
    }

    public function test_the_buyer_decides_anew_about_what_he_has_not_ordered_yet(): void
    {
        $this->bring($this->here, '200');
        $this->bring($this->there, '70');
        $lines = array_map(fn (string $quantity) => $this->ask($this->there, $quantity, ['excess_reason' => 'Bir də lazımdır']), ['handed' => '40', 'whole' => '10', 'part' => '30', 'ordered' => '50', 'drafted' => '60', 'open' => '20']);
        foreach (['handed' => '15', 'whole' => '10', 'part' => '20', 'ordered' => '0', 'drafted' => '0'] as $name => $fromStock) {
            $this->decide($lines[$name], $fromStock)->assertSessionHasNoErrors();
        }
        $this->move($this->there, 'ver', '5')->assertSessionHasNoErrors();
        $this->buy([[$lines['ordered'], '50', '10']]);
        $this->buy([[$lines['drafted'], '60', '10']], ['action' => 'draft']);
        $before = ['handed' => '15/10', 'whole' => '10/10', 'part' => '20/20', 'ordered' => '0/0', 'drafted' => '0/0', 'open' => '?'];
        $this->assertSame($before, $this->decisions($lines));
        Notice::query()->delete();

        $transfer = $this->give($this->here, $this->there, '100');
        // For the second one nothing is bought anyway, so nobody is asked about it again.
        $this->assertSame(['part' => '?'] + $before, ['part' => $this->decisions($lines)['part']] + $this->decisions($lines));
        $this->assertSame(["{$lines['part']->request->title()}: binalar arası köçürmədən sonra anbarda qalıq dəyişib, qərarı yenidən verin. Dam örtüyü"], $this->news('buyer', 'request'));
        $told = fn (): array => LogEntry::where('text', 'like', '% üzrə qərar geri götürüldü, çünki material binalar arasında köçürüldü')->orderBy('id')->pluck('text')->map(fn (string $text) => explode(' üzrə ', $text)[0])->all();
        $this->assertSame(["{$lines['part']->request->title()}: {$this->there->code()}"], $told());
        $this->assertStringContainsString('30', $this->said($this->switchTo('buyer')->get(route('purchases'))));
        $this->decide($lines['part'], '30')->assertSessionHasNoErrors();
        $this->assertSame('30/30', $this->decisions($lines)['part']);

        // The goods go home, and nobody may count on them any more. There they are to be had again.
        $waits = $this->decided($this->here, '150', ['excess_reason' => 'Bir də lazımdır']);
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame(['whole' => '?', 'part' => '?'] + $before, array_merge(['whole' => '', 'part' => ''], $this->decisions($lines)));
        $this->assertSame(['?'], $this->decisions([$waits]));
        $this->assertSame(["{$lines['whole']->request->title()}, {$lines['part']->request->title()}: {$this->there->code()}", "{$waits->request->title()}: {$this->here->code()}"], array_slice($told(), 1));
        $this->assertNumbers(['200', '65', '10'], [...$this->lies($this->here, $this->there), Kept::ofItem($this->there, $this->project->id)->total()]);
    }

    public function test_a_line_in_an_order_that_was_cancelled_is_asked_about_again(): void
    {
        $this->bring($this->here, '100');
        $order = $this->ordered($this->there, '50');
        $this->switchTo('buyer')->post(route('orders.cancel', $order->id), ['reason' => 'Qiymət bahadır'])->assertSessionHasNoErrors();
        $line = MaterialRequestLine::sole();
        $this->give($this->here, $this->there, '50');
        $this->assertSame(['?'], $this->decisions([$line]));
    }

    public function test_agreed_for_two_buildings_and_bought_for_one_each_may_order_the_other_half(): void
    {
        $this->demandApproval();
        [$one, $two] = [$this->agreed($this->here), $this->agreed($this->there)];
        $receipt = $this->startReceipt($this->ordered($this->here, '100'));
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => [$receipt->lines()->sole()->id => ['quantity' => '100', 'fits' => '1']]])->assertSessionHasNoErrors();
        $left = function () use ($one, $two): array {
            $left = Clearance::in($this->project, [$this->here, $this->there])->left($this->project);

            return [qty($left[$one->id]), qty($left[$two->id])];
        };
        $this->assertSame(['0', '100'], $left());
        // The same product stands in both answers, so there is nothing to look at.
        $this->give($this->here, $this->there, '50');
        $this->assertSame(['50', '50'], $left());
        foreach ([$this->here, $this->there] as $item) {
            $line = $this->decided($item, '51', ['excess_reason' => 'Bir də lazımdır']);
            $this->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '51', '10']]))
                ->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Sifarişçi cəmi 100 m² təsdiqləyib, ondan 50 m² qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.']);
            // What was typed is kept as a draft. One less, and it is placed.
            $draft = PurchaseOrder::latest('id')->first();
            $this->put(route('orders.update', $draft->id), $this->orderForm([[$line, '50', '10']], ['version' => $this->versionOf(route('orders.show', $draft->id))]))->assertSessionHasNoErrors();
            $this->assertSame('ordered', $draft->refresh()->status);
        }
        $this->assertSame(['0', '0'], $left());
    }

    public function test_another_product_or_none_at_all_has_to_be_confirmed(): void
    {
        $this->bring($this->here, '100');
        $url = "/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme";
        $mark = function (string $page): ?string {
            return preg_match('/name="sure" value="(\w+)"/', $this->get($page)->assertOk()->getContent(), $found) ? $found[1] : null;
        };
        $this->switchTo('manager');
        $this->assertNull($mark("{$url}?hara=B02"), 'nobody has to ask the customer');

        $this->demandApproval();
        $page = $this->said($this->get("{$url}?hara=B02"));
        $this->assertStringContainsString('Sifarişçi yeni yer üçün bu materialı hələ təsdiqləməyib. Bina B01 təsdiq yoxdur Bina B02 təsdiq yoxdur', $page);
        $this->post($url, $this->transferForm($this->there, '10'))->assertSessionHasErrors(['sure' => 'Hər iki məhsula baxın və təsdiq edin.']);

        // While that page is open, the customer answers, and the person has said yes to something else.
        $old = $mark("{$url}?hara=B02");
        $this->agreed($this->there, more: ['product' => 'Mineral yun', 'brand' => 'Rockwool']);
        $this->switchTo('manager')->post($url, $this->transferForm($this->there, '10', ['sure' => $old]))->assertSessionHasErrors(['sure' => 'Bu səhifə açıq ikən sifarişçinin cavabı dəyişib. Məhsullara yenidən baxın və təsdiq edin.']);
        $page = $this->said($this->get("{$url}?hara=B02"));
        $this->assertStringContainsString('Sifarişçi yeni yer üçün məhsul təsdiqləyib, köçürülən material üçün isə təsdiq yoxdur. Bina B01 təsdiq yoxdur Bina B02 Mineral yun', $page);

        $this->agreed($this->here, more: ['product' => 'Şüşə yun', 'brand' => 'Isover']);
        $this->switchTo('manager');
        $page = $this->said($this->get("{$url}?hara=B02"));
        $this->assertMatchesRegularExpression('/Sifarişçi yeni yer üçün başqa məhsul təsdiqləyib\. Bina B01 Şüşə yun[^.]* Bina B02 Mineral yun/u', $page);
        $this->give($this->here, $this->there, '10', ['sure' => $mark("{$url}?hara=B02")]);
        $this->assertNumbers(['90', '10'], $this->lies($this->here, $this->there));

        // A storekeeper has seen both of them, and whoever decides looks at them as well.
        $sure = $this->switchTo('storekeeper') ? $mark("{$url}?hara=B02") : null;
        $transfer = $this->give($this->here, $this->there, '10', ['sure' => $sure], 'storekeeper');
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasErrors('sure');
        $this->assertSame('waiting', $transfer->refresh()->status);
        $this->decideAs('manager', $transfer, 'tesdiq', ['sure' => $mark("/kocurme/{$transfer->id}")])->assertSessionHasNoErrors();
        $this->assertNumbers(['80', '20'], $this->lies($this->here, $this->there));

        // What the customer has given is his own affair.
        $this->bring($this->here, '30', source: 'customer');
        $this->give($this->here, $this->there, '30', ['owner' => 'customer'], 'storekeeper');
        $this->assertNull($this->switchTo('manager') ? $mark('/kocurme/'.Transfer::latest('id')->first()->id) : 'x');
    }

    public function test_a_supplier_gets_it_back_only_from_where_it_was_bought(): void
    {
        $receipt = $this->bring($this->here, '100', '12');
        $this->give($this->here, $this->there, '50');
        $told = 'Bina B01-dən köçürülüb. Onu qaytarmaq üçün əvvəlcə Bina B01-ə geri köçürün .';
        $url = "/layihe/{$this->project->id}/anbar/{$this->there->id}/techizatciya";
        $page = $this->switchTo('storekeeper')->get($url)->assertOk()->assertSee("/layihe/{$this->project->id}/anbar/{$this->there->id}/kocurme?hara=B01", false)->assertDontSee('name="receipt_line_id"', false);
        $this->assertStringContainsString("50 m² {$told} Burada təchizatçıdan alınmış material yoxdur.", $this->said($page));
        $this->move($this->there, 'techizatciya', '10', ['receipt_line_id' => $receipt->lines->sole()->id, 'reason' => 'Zay'])->assertSessionHasErrors('quantity');

        // What was bought here goes back from here.
        $own = $this->bring($this->there, '30', '10');
        $page = $this->switchTo('storekeeper')->get($url)->assertOk()->assertSee("value=\"{$own->lines->sole()->id}\"", false);
        $this->assertStringContainsString("50 m² {$told}", $this->said($page));
        $this->move($this->there, 'techizatciya', '30', ['receipt_line_id' => $own->lines->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();

        // There and back is one difference, and at home it can be returned.
        $this->give($this->there, $this->here, '20');
        $this->assertStringContainsString("30 m² {$told}", $this->said($this->switchTo('storekeeper')->get($url)));
        $this->give($this->there, $this->here, '30');
        $this->switchTo('storekeeper')->get("/layihe/{$this->project->id}/anbar/{$this->here->id}/techizatciya")->assertOk()->assertDontSee('köçürülüb');
        $this->move($this->here, 'techizatciya', '100', ['receipt_line_id' => $receipt->lines->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '0'], $this->lies($this->here, $this->there));
    }

    public function test_the_page_of_a_material_says_what_was_bought_what_came_and_what_was_given(): void
    {
        $this->bring($this->here, '100', '12');
        $this->give($this->here, $this->there, '50');
        $this->give($this->there, $this->here, '20');
        $cancelled = $this->give($this->here, $this->there, '5');
        $this->decideAs('manager', $cancelled, 'legv', ['reason' => 'Səhv']);
        $page = fn (EstimateLine $item, string $who = 'director'): string => $this->said($this->switchTo($who)->get("/layihe/{$this->project->id}/anbar/{$item->id}")->assertOk());
        $this->assertStringContainsString('Anbarda 70 m² Sahədə 0 m² Köçürmə ilə gəlib 20 m² Köçürmə ilə verilib 50 m² Qalığın dəyəri 840,00 AZN Alınıb 1 200,00 AZN', $page($this->here));
        $this->assertStringContainsString('Anbarda 30 m² Sahədə 0 m² Köçürmə ilə gəlib 50 m² Köçürmə ilə verilib 20 m² Qalığın dəyəri 360,00 AZN Alınıb 0,00 AZN', $page($this->there));

        // What waits is named on both pages, and leads to where it is decided.
        $transfer = $this->give($this->here, $this->there, '50', who: 'storekeeper');
        $inside = $this->give($this->here, $twin = $this->line('9', '400'), '7', who: 'storekeeper');
        foreach ([[$this->here, $transfer, '50 m² B02'], [$this->there, $transfer, '50 m² B02'], [$this->here, $inside, "7 m² {$twin->code()}"], [$twin, $inside, "7 m² {$twin->code()}"]] as [$item, $of, $text]) {
            $this->switchTo('foreman')->get("/layihe/{$this->project->id}/anbar/{$item->id}")->assertOk()->assertSee("/kocurme/{$of->id}\">{$text} üçün təsdiq gözləyir</a>", false);
        }
        $this->decideAs('manager', $transfer, 'imtina', ['reason' => 'Yox'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('50 m² B02 üçün təsdiq gözləyir', $page($this->there));
    }

    public function test_inside_one_building_it_goes_from_one_line_to_another(): void
    {
        [$other, $third] = [$this->line('9', '400', more: ['spec' => 'Rockwool']), $this->line('10', '400', more: ['unit' => 'ədəd'])];
        $this->bring($this->here, '100', '12');
        // It is not offered to itself, and in its own building it does not become a new material.
        $page = $this->switchTo('manager')->form($this->here, ['hara' => 'B01'])->assertOk()->assertSee("movqe={$other->id}\"", false)
            ->assertDontSee("movqe={$this->here->id}\"", false)->assertDontSee("movqe={$third->id}\"", false)->assertDontSee('elave=1', false);
        $this->assertStringContainsString('Burada “Dam örtüyü” adlı başqa mövqe yoxdur. Eyni materialdırsa, aşağıdan seçin.', $this->said($page));
        $this->form($this->here, ['hara' => 'B01', 'movqe' => $other->ref()])->assertOk()->assertSee('<h1>Başqa mövqeyə keçir</h1>', false);
        $transfer = $this->give($this->here, $other, '30');
        $this->assertSame(['B01-001 → B01-009', 'B01-009'], [$transfer->way(), $transfer->goal()]);
        $this->assertNumbers(['70', '30', '360'], [...$this->lies($this->here, $other), $this->stock($other)->value()]);
        $page = $this->switchTo('storekeeper')->get("/layihe/{$this->project->id}/anbar/{$other->id}/techizatciya")->assertOk()->assertSee('/kocurme?hara=B01', false);
        $this->assertStringContainsString('30 m² B01-001 mövqeyindən köçürülüb. Onu qaytarmaq üçün əvvəlcə həmin mövqeyə geri köçürün', $this->said($page));
        // Alone in its unit it has nowhere to go here.
        $this->bring($third, '5');
        $page = $this->switchTo('manager')->form($third, ['hara' => 'B01'])->assertOk()->assertDontSee('name="siyahi"', false);
        $this->assertStringContainsString('adlı başqa mövqe yoxdur. Burada ədəd ilə ölçülən başqa material yoxdur. Başqa bina seçin', $this->said($page));
    }

    public function test_every_role_does_what_is_its_own(): void
    {
        $this->bring($this->here, '100');
        [$waits, $done] = [$this->give($this->here, $this->there, '10', who: 'storekeeper'), $this->give($this->here, $this->there, '10')];
        [$id, $item] = [$this->project->id, $this->here->id];
        $sees = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];
        $writes = ['director', 'manager', 'estimator', 'storekeeper'];
        $decides = ['director', 'manager'];
        foreach (['admin', 'customer', 'foreman', 'buyer', 'finance', 'storekeeper', 'estimator', 'manager', 'director'] as $role) {
            $this->switchTo($role);
            foreach ([["/layihe/{$id}/kocurmeler", $sees], ["/kocurme/{$waits->id}", $sees], ["/kocurme/{$done->id}", $sees], ["/layihe/{$id}/anbar/{$item}/kocurme", $writes], ["/layihe/{$id}/anbar/{$item}/kocurme?hara=B02", $writes]] as [$url, $allowed]) {
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $this->get($url)->getStatusCode(), "{$url} for {$role}");
            }
            // Nothing is typed, so nothing happens. Only 403 says that the button is not theirs.
            foreach (["/layihe/{$id}/anbar/{$item}/kocurme" => $writes, "/kocurme/{$waits->id}/imtina" => $decides, "/kocurme/{$done->id}/legv" => $decides, "/kocurme/{$waits->id}/geri" => ['storekeeper'], "/kocurme/{$done->id}/tesdiq" => $decides] as $url => $allowed) {
                if ($role !== 'storekeeper' || ! str_ends_with($url, 'geri')) {
                    $this->assertSame(in_array($role, $allowed, true) ? 302 : 403, $this->post($url, ['hara' => 'B02'])->getStatusCode(), "{$url} for {$role}");
                }
            }
            // Nobody is shown what is not for them.
            if (in_array($role, $sees, true)) {
                $may = fn (string $text, string $url, array $allowed) => $this->assertSame(in_array($role, $allowed, true), str_contains($this->get($url)->getContent(), $text), "{$text} for {$role}");
                $may('Başqa binaya ver', "/layihe/{$id}/anbar/{$item}", $writes);
                $may('/kocurmeler"', "/layihe/{$id}", $sees);
                foreach (['Təsdiqlə və köçür' => $decides, 'Rədd et' => $decides, 'Vermək olar' => $decides, 'Geri götür' => ['storekeeper']] as $text => $allowed) {
                    $may(">{$text}</", "/kocurme/{$waits->id}", $allowed);
                }
                $may('>Köçürməni ləğv et</', "/kocurme/{$done->id}", $decides);
            }
        }
        $this->assertSame(['waiting', 'confirmed', 2], [$waits->refresh()->status, $done->refresh()->status, Transfer::count()]);
        // Nobody who is not signed in gets further than the first page.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get("/kocurme/{$done->id}")->assertRedirect(route('login'));
    }

    public function test_another_project_does_not_exist(): void
    {
        $this->bring($this->here, '100');
        $transfer = $this->give($this->here, $this->there, '10', who: 'storekeeper');
        $stranger = $this->person('stranger', [Role::Manager, Role::Storekeeper, Role::Estimator]);
        $id = $this->project->id;
        $this->switchTo($stranger);
        foreach (["/layihe/{$id}/kocurmeler", "/kocurme/{$transfer->id}", "/layihe/{$id}/anbar/{$this->here->id}/kocurme", '/kocurme/999999', '/kocurme/abc'] as $url) {
            $this->get($url)->assertNotFound();
        }
        foreach (["/layihe/{$id}/anbar/{$this->here->id}/kocurme", ...array_map(fn (string $action) => "/kocurme/{$transfer->id}/{$action}", ['tesdiq', 'imtina', 'legv', 'geri'])] as $url) {
            $this->post($url, $this->transferForm($this->there, '10'))->assertNotFound();
        }

        // Neither its positions nor its buildings can be named from here.
        $far = $this->line('1', '400', 'B07', project: $other = $this->makeProject('Bağça'));
        $this->switchTo('manager');
        $this->form($far)->assertNotFound();
        $this->form($this->here, ['hara' => 'B02', 'movqe' => $far->id])->assertNotFound();
        $this->form($this->here, ['hara' => 'B07'])->assertOk()->assertSee('Material haraya verilir?')->assertDontSee('B07');
        $url = "/layihe/{$id}/anbar/{$this->here->id}/kocurme";
        $this->post($url, $this->transferForm($far, '10'))->assertNotFound();
        $this->post($url, $this->transferForm($far, '10', ['movqe' => null, 'hara' => 'B07', 'esas' => 'yox', 'name' => 'Dam örtüyü']))->assertNotFound();
        $this->post($url, $this->transferForm($this->there, '10', ['movqe' => null, 'esas' => (string) $far->id, 'name' => 'Vint']))->assertNotFound();
        $this->assertSame([1, 0, 'waiting'], [Transfer::count(), ExtraMaterial::count(), $transfer->refresh()->status]);
        // A tender has no store.
        $other->forceFill(['status' => 'tender'])->save();
        $other->members()->attach($this->people['manager']);
        $this->get("/layihe/{$other->id}/kocurmeler")->assertNotFound();
    }

    public function test_a_closed_project_is_only_read(): void
    {
        $this->bring($this->here, '100');
        [$waits, $done] = [$this->give($this->here, $this->there, '10', who: 'storekeeper'), $this->give($this->here, $this->there, '20')];
        $home = "/layihe/{$this->project->id}";
        $this->assertStringContainsString('Təsdiq gözləyir: 1 material köçürməsi', $this->said($this->switchTo('director')->get("{$home}?bagla=1")));
        $this->closeProject()->assertSessionHasNoErrors();
        foreach (['manager', 'storekeeper'] as $who) {
            $this->switchTo($who)->get("{$home}/kocurmeler")->assertOk()->assertSee('Dam örtüyü, 10 m²');
            foreach ([$waits, $done] as $transfer) {
                $this->assertStringNotContainsString('<form', explode('<main>', $this->get("/kocurme/{$transfer->id}")->assertOk()->getContent())[1]);
            }
            $this->get("{$home}/anbar/{$this->here->id}")->assertOk()->assertDontSee('Başqa binaya ver');
            $this->form($this->here)->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
            $this->post("{$home}/anbar/{$this->here->id}/kocurme", $this->transferForm($this->there, '10'))->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
        }
        foreach (['tesdiq' => 'manager', 'imtina' => 'manager', 'legv' => 'manager', 'geri' => 'storekeeper'] as $action => $who) {
            $this->decideAs($who, $action === 'legv' ? $done : $waits, $action, ['reason' => 'x'])->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
        }
        $this->assertSame(['waiting', 'confirmed', 2], [$waits->refresh()->status, $done->refresh()->status, Transfer::count()]);
        $this->assertSame([], $this->news('manager'));
        $this->assertNumbers(['80', '20'], $this->lies($this->here, $this->there));

        // Opened again, what waited can still be decided.
        $this->reopenProject()->assertSessionHasNoErrors();
        $this->decideAs('manager', $waits, 'tesdiq')->assertSessionHas('success');
        $this->assertNumbers(['70', '30'], $this->lies($this->here, $this->there));
    }

    public function test_its_page_says_what_has_become_of_it_and_offers_only_what_is_still_possible(): void
    {
        $this->bring($this->here, '100');
        $all = array_map(fn (string $status) => $this->give($this->here, $this->there, '10', who: 'storekeeper'), $names = array_combine(array_keys(Transfer::STATUSES), array_keys(Transfer::STATUSES)));
        $this->decideAs('manager', $all['confirmed'], 'tesdiq')->assertSessionHasNoErrors();
        $this->decideAs('manager', $all['refused'], 'imtina', ['reason' => 'Burada da lazımdır'])->assertSessionHasNoErrors();
        $this->decideAs('storekeeper', $all['withdrawn'], 'geri')->assertSessionHasNoErrors();
        $this->decideAs('manager', $all['cancelled'], 'tesdiq')->assertSessionHasNoErrors();
        $this->decideAs('director', $all['cancelled'], 'legv', ['reason' => 'Səhv bina'])->assertSessionHasNoErrors();
        $this->assertSame($names, array_map(fn (Transfer $transfer) => $transfer->refresh()->status, $all));

        $buttons = ['Təsdiqlə və köçür', 'Rədd et', 'Köçürməni ləğv et', 'Geri götür'];
        foreach (['manager' => ['waiting' => [$buttons[0], $buttons[1]], 'confirmed' => [$buttons[2]]], 'storekeeper' => ['waiting' => [$buttons[3]]], 'foreman' => []] as $who => $allowed) {
            foreach ($all as $status => $transfer) {
                $answer = $this->switchTo($who)->get("/kocurme/{$transfer->id}")->assertOk();
                $this->assertStringStartsWith("Binalar arası köçürmə Material köçürməsi № {$transfer->number} L-001 Məktəb ".Transfer::STATUSES[$status], $page = $this->said($answer));
                $this->assertSame($allowed[$status] ?? [], array_values(array_filter($buttons, fn (string $button) => str_contains($answer->getContent(), ">{$button}</"))), "{$status} for {$who}");
                foreach (['withdrawn' => 'Geri götürülüb, material yerində qalıb.', 'refused' => 'Rədd edilib, material yerində qalıb. Səbəb: Burada da lazımdır', 'cancelled' => 'Ləğv edilib, material əvvəlki yerinə qayıdıb. Səbəb: Səhv bina'] as $of => $text) {
                    $this->assertSame($status === $of, str_contains($page, $text));
                }
                $this->assertSame($status === 'waiting' && $who !== 'manager', str_contains($page, 'Layihə rəhbərinin qərarı gözlənilir. Material hələ yerindədir.'));
            }
        }
        // What waits stands first, then the newest.
        $page = $this->said($this->get("/layihe/{$this->project->id}/kocurmeler")->assertOk());
        preg_match_all('/№ (\d+)/u', $page, $found);
        $this->assertSame([1, 5, 4, 3, 2], array_map(intval(...), $found[1]));
    }

    public function test_an_empty_list_says_what_to_do_first(): void
    {
        $url = "/layihe/{$this->project->id}/kocurmeler";
        $this->assertStringEndsWith('Hələ köçürmə yoxdur. Bir binanın materialını başqasına vermək üçün onu anbarda açın və “Başqa binaya ver” düyməsini basın.', $this->said(strstr($this->switchTo('storekeeper')->get($url)->assertOk()->getContent(), '</main>', true)));
        $this->assertStringEndsWith('Hələ köçürmə yoxdur.', $this->said(strstr($this->switchTo('foreman')->get($url)->assertOk()->getContent(), '</main>', true)));
    }

    public function test_an_old_form_is_refused_and_nothing_typed_is_lost(): void
    {
        $this->bring($this->here, '100');
        $page = "/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme?hara=B02";
        $this->switchTo('manager')->get($page)->assertOk();
        // While it was being typed, a colleague has handed most of it out.
        $this->move($this->here, 'ver', '70')->assertSessionHasNoErrors();
        $answer = $this->switchTo('manager')->from($page)->followingRedirects()->post("/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme", $this->transferForm($this->there, '50', ['reason' => 'Orada iş dayanıb', 'happened_on' => $day = today()->subDays(2)->format('Y-m-d')]))->assertOk();
        $answer->assertSee('Anbardan ən çox 30 m² vermək olar.')->assertSee('value="50"', false)->assertSee('value="Orada iş dayanıb"', false)->assertSee("value=\"{$day}\"", false);
        $this->assertStringContainsString('Vermək olar 30 m²', $this->said($answer));
        $this->assertSame(0, Transfer::count());

        // The same with whoever decides: the page says what there is now.
        $transfer = $this->give($this->here, $this->there, '30', who: 'storekeeper');
        $this->move($this->here, 'ver', '10')->assertSessionHasNoErrors();
        $answer = $this->switchTo('manager')->from("/kocurme/{$transfer->id}")->followingRedirects()->post("/kocurme/{$transfer->id}/tesdiq")->assertOk()->assertSee('Anbardan ən çox 20 m² vermək olar.')->assertSee('Rədd et');
        $this->assertStringContainsString('Vermək olar 20 m²', $this->said($answer));
        $this->assertSame('waiting', $transfer->refresh()->status);
    }

    /** A notification has room for 250 characters. With names like these its end is cut off, and what has been decided must not stand there. */
    public function test_long_names_do_not_hide_what_was_decided(): void
    {
        $name = 'Xarici divarların 100 mm qalınlığında mineral yun lövhələrlə istiləşdirilməsi üçün yanğına davamlı yüksək sıxlıqlı lövhə (sıxlığı 135 kq/m³, bərkidici dübellərlə birlikdə)';
        [$here, $there] = [$this->line('20', '400', more: ['name' => $name]), $this->line('20', '400', 'B02', ['name' => $name])];
        [$this->bring($here, '100'), $this->bring($there, '20')];
        $this->decide($this->ask($there, '60'), '20')->assertSessionHasNoErrors();
        $this->decideAs('manager', $this->give($here, $there, '10', who: 'storekeeper'), 'imtina', ['reason' => 'Əsas binada lazımdır'])->assertSessionHasNoErrors();
        $this->assertStringStartsWith('Material köçürməsi № 1 rədd edildi. Səbəb: Əsas binada lazımdır. Xarici divarların', $this->news('storekeeper')[0]);
        $this->give($here, $there, '30');
        $this->assertStringStartsWith('Material sifarişi № 1: binalar arası köçürmədən sonra anbarda qalıq dəyişib, qərarı yenidən verin. Xarici', $this->news('buyer', 'request')[0]);
    }

    /** The store has only what the customer has given, and whoever gives it to another building has to see that. In a closed project nobody waits for a decision any more. */
    public function test_the_pages_say_whose_material_it_is_and_what_can_still_happen(): void
    {
        [$here, $there] = [$this->line('20', '400'), $this->line('20', '400', 'B02')];
        $this->bring($here, '60', source: 'customer');
        $form = $this->switchTo('storekeeper')->get(route('transfers.create', [$this->project->id, $here->ref(), 'hara' => 'B02', 'movqe' => $there->ref()]))->assertOk();
        $this->assertStringContainsString('Vermək olar sifarişçinin 60 m²', $this->said($form));
        $this->decide($this->ask($here, '30'), '30')->assertSessionHasNoErrors();
        $transfer = $this->give($here, $there, '10', ['owner' => 'customer'], 'storekeeper');
        [$list, $page] = [route('stock', $this->project->id), "/kocurme/{$transfer->id}"];
        $this->switchTo('storekeeper')->get($list)->assertSee('Sahəyə verilməlidir');
        $this->get($page)->assertSee('Layihə rəhbərinin qərarı gözlənilir.');
        $this->project->update(['status' => 'closed']);
        $this->get($list)->assertOk()->assertDontSee('Sahəyə verilməlidir');
        $this->get($page)->assertOk()->assertDontSee('gözlənilir')->assertSee('Layihə bağlanıb, bu köçürmə təsdiqlənməyib. Material yerindədir.');
    }

    public function test_nobody_reads_a_price_there(): void
    {
        [$price, $sale, $plan, $labour] = ['17,35', '29,31', '18,47', '6,53'];
        [$item, $target, $other] = [$this->line('20', '400', more: ['name' => 'Kərpic', 'sale_price' => '29.31', 'purchase_price' => '18.47', 'labor_price' => '6.53']), $this->line('20', '400', 'B02', ['name' => 'Kərpic', 'sale_price' => '29.31', 'purchase_price' => '18.47', 'labor_price' => '6.53']), $this->line('21', '400', 'B02', ['name' => 'Kərpic blok'])];
        $this->bring($item, '100', $price);
        [$waits, $done] = [$this->give($item, $target, '10', who: 'storekeeper'), $this->give($item, $target, '20')];
        $gone = $this->give($item, $target, '5');
        $this->decideAs('manager', $gone, 'legv', ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $id = $this->project->id;
        // Not even whoever may see them elsewhere.
        foreach (['director', 'pricer', 'manager', 'storekeeper'] as $who) {
            $this->switchTo($who);
            foreach (["/layihe/{$id}/kocurmeler", ...array_map(fn (Transfer $transfer) => "/kocurme/{$transfer->id}", [$waits, $done, $gone]), ...array_map(fn (string $query) => "/layihe/{$id}/anbar/{$item->id}/kocurme{$query}", ['', '?hara=B02', '?hara=B02&siyahi=1', "?hara=B02&movqe={$other->id}", '?hara=B02&elave=1&esas=yox'])] as $url) {
                $page = $this->get($url)->assertOk()->getContent();
                foreach ([$price, $sale, $plan, $labour, '17.35', '29.31', '18.47', '6.53', 'AZN', '347,00', '347.00', '520,50', '520.50'] as $number) {
                    $this->assertStringNotContainsString($number, $page, "{$url} for {$who}");
                }
            }
        }
        $told = LogEntry::where('text', 'like', '%köçürməsi%')->pluck('text')->merge(Notice::pluck('data')->map(fn (array $data) => $data['text']))->implode("\n");
        $this->assertStringContainsString('Material köçürməsi № 1: Kərpic, 10 m², Bina B01 → Bina B02, təsdiq gözləyir. Səbəb: Orada iş gözləyir', $told);
        $this->assertStringContainsString('Material köçürməsi № 3: Kərpic, 5 m², Bina B01 → Bina B02 ləğv edildi. Səbəb: Səhv', $told);
        $this->assertDoesNotMatchRegularExpression('/17[.,]35|29[.,]31|18[.,]47|6[.,]53|AZN/', $told);
    }

    public function test_the_schedule_counts_with_it_where_it_lies_now(): void
    {
        $this->travelTo('2026-12-23 10:00');
        $this->bring($this->here, '100');
        $this->inForce($this->there, '100', '2026-12-28', '2027-01-09');
        $missing = fn (): array => Notice::where('type', 'purchase')->where('notifiable_id', $this->people['buyer']->id)->whereNull('read_at')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
        $this->assertCount(1, $before = $missing());
        $this->assertStringContainsString('100 m²', $before[0]);

        // As long as it waits, it has not come.
        $transfer = $this->give($this->here, $this->there, '100', who: 'storekeeper');
        $this->assertSame($before, $missing());
        $this->assertWarningsAreTrue();
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasNoErrors();
        $this->assertSame([], $missing());
        $this->assertWarningsAreTrue();
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame($before, $missing());
        $this->assertWarningsAreTrue();
    }

    public function test_what_a_transfer_names_stays_known(): void
    {
        $this->bring($this->here, '100');
        $done = fn (EstimateLine ...$lines): array => array_map(fn (EstimateLine $line) => Estimates::operations([$this->here->id, $this->there->id])[$line->id] ?? [], $lines);
        $transfer = $this->give($this->here, $this->there, '10', who: 'storekeeper');
        $this->assertSame([['qəbul', 'material köçürməsi'], ['material köçürməsi']], $done($this->here, $this->there));
        $this->decideAs('manager', $transfer, 'tesdiq')->assertSessionHasNoErrors();
        $this->assertSame([['qəbul', 'material köçürməsi'], ['material köçürməsi']], $done($this->here, $this->there));
        // Its invoice comes for the position that it was bought for, wherever it lies now.
        EstimateLine::whereKey([$this->here->id, $this->there->id])->update(['removed_in' => 2]);
        $this->assertSame([$this->here->id], Items::leftBehind($this->project));
        EstimateLine::whereKey([$this->here->id, $this->there->id])->update(['removed_in' => null]);
        // Even if it went back: it has lain there. Only what nobody has allowed has moved nothing.
        $this->decideAs('manager', $transfer, 'legv', ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame([['qəbul', 'material köçürməsi'], ['material köçürməsi']], $done($this->here, $this->there));
        $this->decideAs('manager', $this->give($this->here, $third = $this->line('1', '400', 'B03'), '10', who: 'storekeeper'), 'imtina', ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->assertSame([], Estimates::operations([$third->id])[$third->id] ?? []);

        // A new material that goes on to the next building is named by both papers.
        $this->switchTo('storekeeper')->post("/layihe/{$this->project->id}/anbar/{$this->here->id}/kocurme", $this->transferForm($this->there, '40', ['movqe' => null, 'esas' => 'yox', 'name' => 'Dam plitəsi']))->assertSessionHasNoErrors();
        $extra = ExtraMaterial::sole();
        // Everybody knows of it from now on, not only whoever has written it down.
        foreach ($this->people as $who => $person) {
            $this->assertSame($person->seesStock(), $this->switchTo($who)->get("/layihe/{$this->project->id}/anbar/{$extra->ref()}")->getStatusCode() === 200, $who);
        }
        $this->switchTo('estimator')->get("/layihe/{$this->project->id}/anbar")->assertOk()->assertSee('Yoxlama gözləyən materiallar')->assertSee("{$extra->code()}");
        $this->decideAs('manager', Transfer::latest('id')->first(), 'tesdiq')->assertSessionHasNoErrors();
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        $onward = $this->give($extra->refresh(), $this->here, '5');
        $this->decideAs('manager', $onward, 'legv', ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $extra->dropIfUnused();
        $this->assertNotNull($extra->fresh());
    }

    public function test_the_store_and_the_search_find_it_in_the_new_place(): void
    {
        $this->bring($this->here, '100');
        $this->give($this->here, $this->there, '30');
        $store = $this->said($this->switchTo('storekeeper')->get("/layihe/{$this->project->id}/anbar")->assertOk());
        foreach (['B01-001 Dam örtüyü Smeta S-1, Dam işləri 70 m² 0 m² 70 m²', 'B02-001 Dam örtüyü Smeta S-1, Dam işləri 30 m² 0 m² 30 m²'] as $row) {
            $this->assertStringContainsString($row, $store);
        }
        $found = $this->said($this->get('/axtaris?q='.urlencode('qalıq dam örtüyü'))->assertOk());
        $this->assertStringContainsString('70 m²', $found);
        $this->assertStringContainsString('30 m²', $found);
        // Nothing of it was ever here, but it is offered to come.
        $this->give($this->here, $this->line('1', '400', 'B03'), '7', who: 'storekeeper');
        $this->assertStringNotContainsString('B03-001', $this->said($this->switchTo('storekeeper')->get("/layihe/{$this->project->id}/anbar")));
    }
}
