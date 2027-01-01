<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\StockMovement;
use App\Models\StockReserve;
use App\Support\Role;
use App\Support\Supply\Kept;
use App\Support\Supply\Purchasing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 17: what of the material in the store is kept for a building or for a request, and what is free. */
class ReservesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private Site $one;

    private Site $two;

    /** General material, for both buildings. */
    private EstimateLine $cement;

    /** Material of the first building alone. */
    private EstimateLine $roof;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $this->roof = $this->line('14', '1000');
        [$this->one, $this->two] = [$this->roof->site, $this->line('14', '1000', 'B02')->site];
        $this->cement = $this->line('7', '1000', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material']);
    }

    private function reservePage(EstimateLine|ExtraMaterial|null $item = null): string
    {
        return route('stock.reserve', [$this->project->id, ($item ?? $this->cement)->ref()]);
    }

    /**
     * Opens the page first, as a person does.
     *
     * @param  array<int, string>  $kept  by building
     */
    private function setAside(array $kept, array $more = [], string $who = 'manager', string $owner = 'company'): TestResponse
    {
        $version = $this->switchTo($who)->versionOf($page = $this->reservePage());

        return $this->from($page)->post($page, ['kept' => [$owner => $kept], 'version' => $version, 'form_key' => $this->key(), ...$more]);
    }

    /** General material, asked for by one building. */
    private function askFor(?Site $site, string $quantity, array $more = []): MaterialRequestLine
    {
        return $this->ask($this->cement, $quantity, ['for_site_id' => $site->id ?? 'none', ...$more]);
    }

    /**
     * Posts a draft of which something is used up at once.
     *
     * @param  array<int, string>  $uses  by building
     */
    private function used(Receipt $receipt, string $quantity, array $uses): void
    {
        $line = $receipt->lines()->sole();
        $this->post(route('receipts.save', $receipt->id), ['action' => "uses-{$line->id}", 'lines' => [$line->id => ['quantity' => $quantity]]]);
        $this->post(route('receipts.uses', [$receipt->id, $line->id]), ['rows' => $uses])->assertSessionHasNoErrors();
        $form = ['quantity' => $quantity, 'uses' => $line->refresh()->usesMark()];
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'confirm_over' => '1', 'lines' => [$line->id => $form]])->assertSessionHas('success');
    }

    /** The first building asks for it, and the buyer takes nothing from the store. */
    private function toBuy(string $quantity): MaterialRequestLine
    {
        $this->decide($line = $this->askFor($this->one, $quantity, ['excess_reason' => 'Bir də lazımdır']), '0')->assertSessionHasNoErrors();

        return $line;
    }

    /** The buyer takes the decision back. */
    private function undecide(MaterialRequestLine $line): TestResponse
    {
        return $this->switchTo('buyer')->post(route('purchases.decide', $line->id), ['undo' => '1']);
    }

    private function letGo(MaterialRequestLine $line, string $reason = 'Daha lazım deyil', string $who = 'storekeeper'): TestResponse
    {
        return $this->switchTo($who)->post(route('stock.release', $line->id), ['reason' => $reason]);
    }

    /** The last movement was a mistake. */
    private function turnBack(?StockMovement $movement = null): TestResponse
    {
        $movement ??= StockMovement::whereNull('reverses_id')->latest('id')->first();

        return $this->switchTo('storekeeper')->post(route('stock.reverse', $movement->id), ['reason' => 'Səhv yazılıb']);
    }

    /** A work in this building that needs cement. It waits to be approved. */
    private function works(Site $site, string $from, string $to, string $cement): ScheduleTask
    {
        $task = $this->planned($this->line('30', '400', $site->code, ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]), '400', $from, $to);
        $page = route('schedule.material', $task->id);
        $version = $this->versionOf("{$page}?movqe={$this->cement->ref()}");
        $this->post($page, ['movqe' => $this->cement->ref(), 'quantity' => $cement, 'delivery_days' => '3', 'version' => $version, 'form_key' => $this->key()])->assertSessionHasNoErrors();

        return $task;
    }

    /** @return array<string, string> what stands in the boxes of the page, by owner and building, in the order of the page */
    private function boxes(string $url): array
    {
        preg_match_all('/name="kept\[(\w+)\]\[(\d+)\]" value="([^"]*)"/', $this->switchTo('manager')->get($url)->assertOk()->getContent(), $found, PREG_SET_ORDER);
        $codes = $this->project->sites()->pluck('code', 'id');
        $boxes = [];
        foreach ($found as [, $owner, $site, $quantity]) {
            $boxes["{$owner} {$codes[$site]}"] = $quantity;
        }

        return $boxes;
    }

    /** @param array{string, string, string, string} $expected what lies in the store, what of it is kept for the first building and for the second, and what is free */
    private function assertKept(array $expected, ?string $owner = null): void
    {
        $kept = Kept::ofItem($this->cement, $this->project->id);
        $this->assertNumbers($expected, [$kept->stock->at('stock', $owner), $kept->forSite($this->one->id, $owner), $kept->forSite($this->two->id, $owner), $kept->free($owner)]);
    }

    /** How much is kept for this line of a request. */
    private function claimOf(MaterialRequestLine $line): string
    {
        return qty(Kept::ofItem($line->item(), $this->project->id)->claims()[$line->id] ?? 0);
    }

    public function test_what_is_put_aside_for_one_building_is_not_given_to_another(): void
    {
        $this->bring($this->cement, '30');
        $this->setAside([$this->one->id => '30', $this->two->id => ''])->assertRedirect(route('stock.item', [$this->project->id, $this->cement->ref()]))->assertSessionHas('success', 'Rezerv saxlanıldı.');
        $this->assertKept(['30', '30', '0', '0']);
        // It is neither put aside once more,
        $this->setAside([$this->one->id => '30', $this->two->id => '1'])->assertSessionHasErrors(['kept' => 'Anbarda 30 kisə var. Binalara cəmi 30 kisə ayırmaq olar, siz 31 yazmısınız.']);
        // nor handed out,
        $told = 'Sərbəst: 0. Ayrılıb: Bina B01 üçün 30.';
        $this->move($this->cement, 'ver', '1', ['for_site_id' => $this->two->id])->assertSessionHasErrors(['quantity' => "Bina B02 üçün ən çox 0 kisə vermək olar. {$told}"]);
        $this->move($this->cement, 'ver', '1', ['for_site_id' => 'none'])->assertSessionHasErrors(['quantity' => "Ən çox 0 kisə vermək olar. {$told}"]);
        // nor taken from the store by the buyer.
        $line = $this->askFor($this->two, '30');
        $page = $this->said($this->switchTo('buyer')->get(route('purchases')));
        $this->assertStringContainsString("Anbarda sərbəst material yoxdur. {$told}", $page);
        $this->assertStringNotContainsString('Anbardan götür', $page);
        $this->decide($line, '1')->assertSessionHasErrorsIn("line{$line->id}", ['stock' => "Bu sifariş üçün anbardan ən çox 0 kisə götürmək olar. {$told}"]);
        $this->assertSame([1, null], [StockReserve::count(), $line->refresh()->stock_quantity]);
        // The building itself gets it.
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertKept(['0', '0', '0', '0']);
    }

    public function test_a_building_takes_its_own_part_first_and_gets_back_exactly_that(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '30', $this->two->id => '40'])->assertSessionHasNoErrors();
        $this->assertKept(['100', '30', '40', '30']);
        $this->move($this->cement, 'ver', '61', ['for_site_id' => $this->one->id])->assertSessionHasErrors(['quantity' => 'Bina B01 üçün ən çox 60 kisə vermək olar. Sərbəst: 30. Ayrılıb: Bina B01 üçün 30, Bina B02 üçün 40.']);
        $this->move($this->cement, 'ver', '50', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertKept(['50', '0', '40', '10']);
        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertKept(['100', '30', '40', '30']);
    }

    public function test_a_request_is_served_out_of_the_part_of_its_building(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '60'])->assertSessionHasNoErrors();
        $line = $this->askFor($this->one, '40');
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->assertKept(['100', '60', '0', '40']);
        $kept = Kept::ofItem($this->cement, $this->project->id);
        $this->assertNumbers(['20', '40'], [$kept->aside($this->one->id), $kept->claimed($this->one->id)]);
        $this->undecide($line)->assertSessionHasNoErrors();
        $this->assertKept(['100', '60', '0', '40']);
        $this->assertNumbers(['60'], [Kept::ofItem($this->cement, $this->project->id)->aside($this->one->id)]);
        // The same when the request does not need it any more: it is not free for everybody, and that is said.
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->letGo($line)->assertSessionHas('success', 'Material sifarişi № 1 üçün ayrılmış material sərbəst buraxıldı. Sərbəst: 40. Ayrılıb: Bina B01 üçün 60.');
        $this->assertKept(['100', '60', '0', '40']);
    }

    /** What the buyer sees of the store is what there is for this building. */
    public function test_the_buyer_takes_only_what_is_free_or_put_aside_for_that_building(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '60'])->assertSessionHasNoErrors();
        $line = $this->askFor($this->two, '80');
        $this->switchTo('buyer')->get(route('purchases'))->assertSee('name="stock" inputmode="decimal" autocomplete="off" value="40"', false)->assertSee('Bu sifariş üçün anbardan ən çox 40 kisə götürmək olar. Sərbəst: 40. Ayrılıb: Bina B01 üçün 60.');
        $this->decide($line, '41')->assertSessionHasErrorsIn("line{$line->id}", ['stock']);
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->assertKept(['100', '60', '40', '0']);
        $this->assertNumbers(['40'], [$line->refresh()->toBuy()]);
        $this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertSee("name=\"lines[{$line->id}][quantity]\" value=\"40\"", false);
    }

    public function test_what_one_request_has_taken_the_next_one_does_not_see(): void
    {
        $this->bring($this->cement, '100');
        $this->bring($this->roof, '100');
        foreach ([$this->cement, $this->roof] as $item) {
            $shared = $item === $this->cement ? ['for_site_id' => $this->one->id] : [];
            $first = $this->ask($item, '60', $shared);
            $second = $this->ask($item, '60', ['excess_reason' => 'Bir də lazımdır', ...$shared]);
            // Both of them stand on the page that the buyer has open, each with 60.
            $page = $this->switchTo('buyer')->get(route('purchases'))->getContent();
            $this->assertSame(2, substr_count($page, 'autocomplete="off" value="60"'));
            $this->post(route('purchases.decide', $first->id), ['stock' => '60'])->assertSessionHasNoErrors();
            $this->post(route('purchases.decide', $second->id), ['stock' => '60'])->assertSessionHasErrorsIn("line{$second->id}", ['stock']);
            $this->assertNull($second->refresh()->stock_quantity);
            $this->assertSame(['60', '0'], [$this->claimOf($first), $this->claimOf($second)]);
            // The refusal has all the numbers, and so nothing else beside the box repeats them.
            $page = $this->post(route('purchases.decide', $second->id), ['stock' => '60'])->assertRedirect();
            $this->assertSame(1, substr_count($this->said($this->get($page->headers->get('Location'))), "Bu sifariş üçün anbardan ən çox 40 {$item->unit} götürmək olar."));
            $this->get(route('purchases'))->assertSee('autocomplete="off" value="40"', false)->assertSee("Bu sifariş üçün anbardan ən çox 40 {$item->unit} götürmək olar.");
            $this->post(route('purchases.decide', $second->id), ['stock' => '40'])->assertSessionHasNoErrors();
            $this->assertNumbers(['0'], [Kept::ofItem($item, $this->project->id)->free()]);
        }
    }

    public function test_what_is_left_for_a_request_is_let_go(): void
    {
        $order = $this->ordered($this->cement, '100', more: ['for_site_id' => $this->one->id]);
        $this->receive($order, '100');
        $line = MaterialRequestLine::sole();
        $this->move($this->cement, 'ver', '80', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertSame('20', $this->claimOf($line));
        $second = $this->askFor($this->two, '20', ['excess_reason' => 'Bir də lazımdır']);
        $this->decide($second, '20')->assertSessionHasErrorsIn("line{$second->id}", ['stock' => 'Bu sifariş üçün anbardan ən çox 0 kisə götürmək olar. Sərbəst: 0. Ayrılıb: Bina B01 üçün 20.']);
        $page = route('stock.item', [$this->project->id, $this->cement->ref()]);
        $this->assertStringContainsString('Material sifarişi № 1 20 kisə , Bina B01', $this->said($this->switchTo('storekeeper')->get($page)));
        $this->letGo($line, '')->assertSessionHasErrorsIn("free{$line->id}", ['reason' => 'Səbəbi yazın.']);
        $this->letGo($line)->assertRedirect($page);
        $this->assertKept(['20', '0', '0', '20']);
        $this->decide($second, '20')->assertSessionHasNoErrors();
        $this->assertKept(['20', '0', '20', '0']);
    }

    public function test_what_was_bought_for_one_building_is_kept_for_it(): void
    {
        $this->receive($this->ordered($this->cement, '50', more: ['for_site_id' => $this->two->id]), '50');
        $this->assertKept(['50', '0', '50', '0']);
        $this->move($this->cement, 'ver', '1', ['for_site_id' => $this->one->id])->assertSessionHasErrors(['quantity' => 'Bina B01 üçün ən çox 0 kisə vermək olar. Sərbəst: 0. Ayrılıb: Bina B02 üçün 50.']);
        $this->setAside([$this->one->id => '1'])->assertSessionHasErrors(['kept' => 'Anbarda 50 kisə var, sifarişlər üçün 50 ayrılıb. Binalara cəmi 0 kisə ayırmaq olar, siz 1 yazmısınız.']);
        $this->switchTo('manager')->get($this->reservePage())->assertSee('Sifarişlər üçün 50 kisə ayrılıb. Binalara cəmi 0 kisə ayırmaq olar.');
        $this->move($this->cement, 'ver', '50', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
    }

    public function test_a_decision_is_taken_back_until_something_of_it_is_handed_out(): void
    {
        $this->bring($this->roof, '100');
        $line = $this->ask($this->roof, '60');
        $this->decide($line, '60')->assertSessionHasNoErrors();
        $this->assertSame('60', $this->claimOf($line));
        $this->move($this->roof, 'ver', '10')->assertSessionHasNoErrors();
        // Only an old page still has the button. The buyer cannot release the rest himself.
        $this->switchTo('buyer')->get(route('requests.show', $line->request_id))->assertSee('Sahəyə verilib: 10 m²')->assertDontSee('Qərarı geri götür');
        $this->undecide($line)->assertSessionHasErrors(['project' => 'B01-014: bu qərara görə 10 m² artıq sahəyə verilib. Qalanı lazım deyilsə, onu anbardar və ya layihə rəhbəri material səhifəsində sərbəst buraxa bilər.']);
        $this->switchTo('director')->post(route('purchases.decide', $line->id), ['undo' => '1'])->assertSessionHasErrors(['project' => 'B01-014: bu qərara görə 10 m² artıq sahəyə verilib. Qalanı lazım deyilsə, onu material səhifəsində sərbəst buraxın.']);
        $this->assertSame(['50', '60.0000'], [$this->claimOf($line), $line->refresh()->stock_quantity]);
        $this->turnBack()->assertSessionHasNoErrors();
        $this->undecide($line)->assertRedirect(route('requests.show', $line->request_id));
        $this->assertSame(['0', null, 'waiting'], [$this->claimOf($line), $line->refresh()->stock_quantity, $line->status]);
        // A decision that is made again counts again.
        $this->decide($line, '25')->assertSessionHasNoErrors();
        $this->assertSame('25', $this->claimOf($line));
    }

    public function test_a_cancelled_request_lets_go_of_what_is_kept_for_it(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '30', $this->two->id => '50'])->assertSessionHasNoErrors();
        [$line, $other] = [$this->askFor($this->one, '90'), $this->askFor($this->two, '60', ['excess_reason' => 'Bir də lazımdır'])];
        $this->decide($line, '50')->assertSessionHasNoErrors();
        $this->decide($other, '10')->assertSessionHasNoErrors();
        $this->assertKept(['100', '50', '50', '0']);
        $this->move($this->cement, 'ver', '5', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('requests.cancel', $line->request_id), ['reason' => 'İş dayanıb'])->assertSessionHasNoErrors();
        // What was taken out of the part of the building goes back there, and the rest is free.
        $kept = Kept::ofItem($this->cement, $this->project->id);
        $this->assertNumbers(['30', '0', '15', '40', '10'], [$kept->aside($this->one->id), $kept->claimed($this->one->id), $kept->free(), $kept->aside($this->two->id), $kept->claimed($this->two->id)]);
        $this->assertDatabaseHas('stock_reserves', ['request_line_id' => $line->id, 'is_claim' => true, 'reason' => 'İş dayanıb']);
        // The five bags come back when nobody waits for them any more.
        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertKept(['100', '30', '50', '20']);
    }

    public function test_what_comes_on_top_of_a_request_is_free(): void
    {
        $order = $this->ordered($this->cement, '50', more: ['for_site_id' => $this->two->id]);
        $this->receive($order, '30');
        $this->assertKept(['30', '0', '30', '0']);
        $this->postReceipt($this->startReceipt($order), ['40'], ['confirm_over' => '1'])->assertSessionHasNoErrors();
        $this->assertKept(['70', '0', '50', '20']);
        // Of what has come later only what the store did not give is kept.
        $line = $this->askFor($this->one, '60', ['excess_reason' => 'Bir də lazımdır']);
        $this->decide($line, '20')->assertSessionHasNoErrors();
        $this->postReceipt($this->startReceipt($this->buy([[$line, '40', '10']])), ['45'], ['confirm_over' => '1'])->assertSessionHasNoErrors();
        $this->assertKept(['115', '60', '50', '5']);
    }

    public function test_a_cancelled_receipt_takes_back_first_what_was_kept_because_of_it(): void
    {
        $this->bring($this->cement, '100');
        $receipt = $this->receive($this->ordered($this->cement, '100', more: ['for_site_id' => $this->one->id]), '100');
        $this->move($this->cement, 'ver', '80', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertKept(['120', '20', '0', '100']);
        $cancel = fn () => $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə']);
        // The part of the other building is not touched.
        $this->setAside([$this->two->id => '30'])->assertSessionHasNoErrors();
        $cancel()->assertSessionHasErrorsIn('cancel', ['reason' => 'UM-007: anbardan ən çox 90 kisə götürmək olar. Sərbəst: 70. Ayrılıb: Bina B01 üçün 20, Bina B02 üçün 30. Əvvəlcə rezervi azaldın.']);
        $this->assertKept(['120', '20', '30', '70']);
        $this->setAside([$this->two->id => '20'], ['reason' => 'Azı bəsdir'])->assertSessionHasNoErrors();
        $cancel()->assertSessionHasNoErrors();
        $this->assertKept(['20', '0', '20', '0']);
    }

    public function test_a_cancelled_receipt_of_one_buildings_material_takes_what_other_requests_have_last(): void
    {
        $receipt = $this->receive($this->ordered($this->roof, '100'), '100');
        [$first] = MaterialRequestLine::all();
        $this->move($this->roof, 'ver', '100')->assertSessionHasNoErrors();
        $this->bring($this->roof, '100');
        [$second, $third] = [$this->ask($this->roof, '60', ['excess_reason' => 'Bir də lazımdır']), $this->ask($this->roof, '30', ['excess_reason' => 'Bir də lazımdır'])];
        $this->decide($second, '60')->assertSessionHasNoErrors();
        $this->decide($third, '30')->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        // Nothing is left in the store, and what the buyer wanted to take from there has to be bought.
        $this->assertSame(['0', '0', '0'], array_map($this->claimOf(...), [$first, $second, $third]));
        $this->assertNumbers(['60', '30'], [$second->refresh()->toBuy(), $third->refresh()->toBuy()]);
        $this->assertSame(['progress', 'progress'], [$second->status, $third->status]);
    }

    public function test_what_goes_back_to_the_supplier_was_kept_for_nobody_else(): void
    {
        $this->bring($this->cement, '50');
        $receipt = $this->receive($this->ordered($this->cement, '100', more: ['for_site_id' => $this->one->id]), '100');
        [$old, $new] = [StockMovement::where('kind', 'receipt')->orderBy('id')->value('receipt_line_id'), $receipt->lines()->sole()->id];
        $back = fn (int $line, string $quantity) => $this->move($this->cement, 'techizatciya', $quantity, ['receipt_line_id' => $line, 'reason' => 'Zay']);
        $back($new, '30')->assertSessionHasNoErrors();
        // As long as something is free, nobody loses good bags because others were bad.
        $this->assertKept(['120', '100', '0', '20']);
        $back($new, '25')->assertSessionHasNoErrors();
        $this->assertKept(['95', '95', '0', '0']);
        $this->turnBack()->assertSessionHasNoErrors();
        // When it turns out that they have stayed, all is as it was.
        $this->turnBack(StockMovement::where('kind', 'supplier_return')->where('quantity', '30')->sole())->assertSessionHasNoErrors();
        $this->assertKept(['150', '100', '0', '50']);
        $back($old, '50')->assertSessionHasNoErrors();
        $this->assertKept(['100', '100', '0', '0']);
        $this->turnBack()->assertSessionHasNoErrors();
        $this->setAside([$this->two->id => '45'])->assertSessionHasNoErrors();
        $back($old, '6')->assertSessionHasErrors(['quantity' => 'Ən çox 5 kisə yazmaq olar. Sərbəst: 5. Ayrılıb: Bina B01 üçün 100, Bina B02 üçün 45.']);
        $this->assertKept(['150', '100', '45', '5']);
    }

    public function test_a_write_off_asks_whose_it_was(): void
    {
        $this->bring($this->cement, '100');
        [$one, $nobody] = [$this->askFor($this->one, '40'), $this->askFor(null, '10', ['excess_reason' => 'Bir də lazımdır'])];
        $this->decide($one, '40')->assertSessionHasNoErrors();
        $this->decide($nobody, '10')->assertSessionHasNoErrors();
        $this->setAside([$this->one->id => '30'])->assertSessionHasNoErrors();
        $page = $this->said($this->switchTo('storekeeper')->get(route('stock.move', [$this->project->id, $this->cement->ref(), 'silinme'])));
        $this->assertStringContainsString('Anbardan, sərbəst: 20 kisə Anbardan, Bina B01 üçün ayrılmış: 70 kisə Anbardan, binası bilinməyən sifarişlər üçün ayrılmış: 10 kisə', $page);
        $lose = fn (string $whose, string $quantity) => $this->move($this->cement, 'silinme', $quantity, ['place' => "stock:{$whose}", 'reason' => 'Nəm çəkib', 'sure' => 1]);
        $lose('free', '21')->assertSessionHasErrors(['quantity' => 'Ən çox 20 kisə yazmaq olar. Sərbəst: 20. Ayrılıb: Bina B01 üçün 70, binası bilinməyən sifarişlər üçün 10.']);
        $lose('free', '20')->assertSessionHasNoErrors();
        $lose((string) $this->two->id, '1')->assertSessionHasErrors('quantity');
        // First what was put aside by hand is gone, then what was kept for the requests. What the buyer wanted to take from there has to be bought.
        $lose((string) $this->one->id, '50')->assertSessionHasNoErrors();
        $this->assertSame(['20', '10'], [$this->claimOf($one), $this->claimOf($nobody)]);
        $this->assertNumbers(['20'], [$one->refresh()->toBuy()]);
        $this->assertSame('partial', $one->status);
        $this->assertContains('Material sifarişi № 1: anbarda bu sifariş üçün ayrılmış material azalıb, çatışmayan hissə alınmalıdır', Notice::for($this->people['buyer'])->where('type', 'request')->get()->map(fn (Notice $notice) => $notice->data['text']));
        $lose('none', '4')->assertSessionHasNoErrors();
        $this->assertSame(['20', '6'], [$this->claimOf($one), $this->claimOf($nobody)]);
        // As if nothing had happened. The buyer has not ordered anything instead, so he takes it from the store after all.
        $this->turnBack(StockMovement::where('kind', 'write_off')->where('quantity', '50')->sole())->assertSessionHasNoErrors();
        $kept = Kept::ofItem($this->cement, $this->project->id);
        $this->assertNumbers(['30', '40', '0', '0'], [$kept->aside($this->one->id), $kept->claimed($this->one->id), $kept->free(), $one->refresh()->toBuy()]);
        $this->assertSame('done', $one->status);
    }

    public function test_a_return_from_the_site_names_the_building_and_is_free(): void
    {
        $this->bring($this->cement, '100');
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '10', ['for_site_id' => 'none'])->assertSessionHasNoErrors();
        $this->move($this->cement, 'qaytar', '1', ['for_site_id' => ''])->assertSessionHasErrors(['for_site_id' => 'Binanı seçin.']);
        $this->move($this->cement, 'qaytar', '21', ['for_site_id' => $this->two->id])->assertSessionHasErrors(['quantity' => 'Bina B02 üçün sahədə cəmi 20 kisə var. Bundan çox yazmaq olmaz.']);
        $this->move($this->cement, 'qaytar', '11', ['for_site_id' => 'none'])->assertSessionHasErrors(['quantity' => 'Sahədə binası bilinməyən cəmi 10 kisə var. Bundan çox yazmaq olmaz.']);
        $this->move($this->cement, 'qaytar', '15', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $this->assertKept(['55', '0', '0', '55']);
        $this->assertDatabaseHas('stock_movements', ['kind' => 'return', 'for_site_id' => $this->two->id]);
        // When something of it is put aside, the return is not simply undone.
        $this->setAside([$this->one->id => '50'])->assertSessionHasNoErrors();
        $this->turnBack()->assertSessionHasErrorsIn('back'.StockMovement::latest('id')->value('id'), ['reason' => 'UM-007: anbardan ən çox 5 kisə götürmək olar. Sərbəst: 5. Ayrılıb: Bina B01 üçün 50. Əvvəlcə rezervi azaldın.']);
    }

    /** With one building there is nothing to choose, and nobody is asked. */
    public function test_a_project_with_one_building_asks_nothing(): void
    {
        $this->project = $this->makeProject('Ev');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $only = $this->line('1', '10', 'B01', project: $this->project)->site;
        $item = $this->line('7', '1000', 'UM', ['name' => 'Sement', 'unit' => 'kisə'], $this->project);
        $this->bring($item, '100');
        $this->switchTo('foreman')->get(route('requests.create', [$this->project->id, 'movqe' => $item->ref()]))->assertOk()->assertDontSee('Hansı bina üçün?');
        $line = $this->ask($item, '60');
        // Nobody has asked, so nobody has said it either: the works of the general area may need it as well.
        $this->assertNull($line->for_site_id);
        $this->decide($line, '60')->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->get(route('stock.reserve', [$this->project->id, $item->ref()]))->assertNotFound();
        $this->get(route('stock.item', [$this->project->id, $item->ref()]))->assertOk()->assertDontSee('Binalara ayır')->assertSee('Sifarişlər üçün ayrılıb');
        foreach (['ver', 'silinme'] as $action) {
            $this->get(route('stock.move', [$this->project->id, $item->ref(), $action]))->assertOk()->assertDontSee('Hansı bina üçün?')->assertDontSee('for_site_id', false)->assertDontSee('stock:', false);
        }
        $this->move($item, 'ver', '100')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_movements', ['kind' => 'issue', 'for_site_id' => null]);
        $this->assertSame('0', $this->claimOf($line));
        // With the second building everybody is asked from now on. Whose the bags are that lie there already nobody has said.
        $second = $this->line('1', '10', 'B02', project: $this->project)->site;
        $this->move($item, 'qaytar', '1', ['for_site_id' => $second->id])->assertSessionHasErrors(['quantity' => 'Bina B02 üçün sahədə cəmi 0 kisə var. Bundan çox yazmaq olmaz.']);
        $this->move($item, 'qaytar', '1', ['for_site_id' => $only->id])->assertSessionHasErrors('quantity');
        $this->move($item, 'qaytar', '100', ['for_site_id' => 'none'])->assertSessionHasNoErrors();
    }

    /** The page always sends all the buildings, but whoever leaves one out must not get more than there is. */
    public function test_a_building_that_is_not_in_the_form_keeps_its_part(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '30', $this->two->id => '40'])->assertSessionHasNoErrors();
        $this->setAside([$this->one->id => '61'])->assertSessionHasErrors(['kept' => 'Anbarda 100 kisə var. Binalara cəmi 100 kisə ayırmaq olar, siz 101 yazmısınız.']);
        $this->assertKept(['100', '30', '40', '30']);
        $this->setAside([$this->one->id => '60'])->assertSessionHasNoErrors();
        $this->assertKept(['100', '60', '40', '0']);
        // It was added while the form was open. Nobody has touched the reserve.
        $old = $this->switchTo('manager')->versionOf($page = $this->reservePage());
        $this->switchTo('director')->post(route('sites.store', $this->project->id), ['code' => 'B03', 'name' => 'Bina 03'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->post($page, ['kept' => ['company' => [$this->one->id => '50', $this->two->id => '40']], 'reason' => 'Az lazımdır', 'version' => $old, 'form_key' => $this->key()])->assertSessionHas('success');
        $this->assertKept(['100', '50', '40', '10']);
    }

    public function test_of_two_people_with_the_same_page_the_second_sees_what_has_changed(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '10'])->assertSessionHasNoErrors();
        $old = $this->switchTo('storekeeper')->versionOf($page = $this->reservePage());
        $this->setAside([$this->one->id => '30', $this->two->id => '40'])->assertSessionHasNoErrors();
        $typed = ['kept' => ['company' => [$this->one->id => '25', $this->two->id => '']], 'reason' => 'Bina 02 gözləyir', 'version' => $old, 'form_key' => $this->key()];
        $answer = $this->switchTo('storekeeper')->from($page)->followingRedirects()->post($page, $typed)->assertOk()->assertSee('Siz yazarkən rezerv dəyişib.');
        $this->assertKept(['100', '30', '40', '30']);
        // What was typed is still there, and beside it stands what is put aside now.
        $answer->assertSee("name=\"kept[company][{$this->one->id}]\" value=\"25\"", false)->assertSee("name=\"kept[company][{$this->two->id}]\" value=\"\"", false)->assertSee('value="Bina 02 gözləyir"', false);
        $this->assertMatchesRegularExpression('/indi ayrılıb: 30 kisə .* indi ayrılıb: 40 kisə/u', $said = $this->said($answer));
        $this->assertSame(2, substr_count($said, 'indi ayrılıb'));
        // The second attempt is a conscious one.
        preg_match('/name="version" value="(\w+)"/', $answer->getContent(), $new);
        $this->post($page, [...$typed, 'version' => $new[1]])->assertSessionHasNoErrors();
        $this->assertKept(['100', '25', '0', '75']);
        $this->assertStringNotContainsString('indi ayrılıb', $this->said($this->get($page)));
    }

    public function test_less_is_put_aside_only_with_a_reason(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '30', $this->two->id => '40'])->assertSessionHasNoErrors();
        $page = $this->reservePage();
        $this->setAside([$this->one->id => '20', $this->two->id => '50'])->assertSessionHasErrors(['reason' => 'Rezervi azaldırsınız. Səbəbini yazın.']);
        $this->assertKept(['100', '30', '40', '30']);
        $this->setAside([$this->one->id => '20', $this->two->id => '50'], ['reason' => 'Bina 02 əvvəl başlayır'])->assertSessionHasNoErrors();
        $this->assertKept(['100', '20', '50', '30']);
        $this->assertDatabaseHas('log_entries', ['project_id' => $this->project->id, 'text' => 'Rezerv dəyişdi: UM-007 Sement, Bina B01 30 → 20, Bina B02 40 → 50. Səbəb: Bina 02 əvvəl başlayır']);
        // Nothing else was typed than what stands there already.
        $rows = StockReserve::count();
        $this->setAside([$this->one->id => '20', $this->two->id => '50'])->assertRedirect(route('stock.item', [$this->project->id, $this->cement->ref()]))->assertSessionHas('warning', 'Heç nə dəyişməyib.');
        $this->assertSame($rows, StockReserve::count());
    }

    public function test_a_mistyped_number_stands_at_its_building(): void
    {
        $this->bring($this->cement, '100');
        $box = fn (Site $site) => "kept.company.{$site->id}";
        foreach (['-1' => 'Rəqəm mənfi ola bilməz.', 'on' => 'Rəqəm yazın. Məsələn: 12,5', '1,23456' => 'Vergüldən sonra ən çox 4 rəqəm yazın.', '10000000000' => 'Rəqəm çox böyükdür.'] as $typed => $problem) {
            $this->setAside([$this->one->id => '5', $this->two->id => (string) $typed])->assertSessionHasErrors([$box($this->two) => $problem])->assertSessionDoesntHaveErrors($box($this->one));
        }
        $this->assertDatabaseCount('stock_reserves', 0);
        $this->setAside([$this->one->id => '99,5', $this->two->id => '0'])->assertSessionHasNoErrors();
        $this->assertKept(['100', '99.5', '0', '0.5']);
    }

    public function test_pressing_twice_changes_nothing_twice(): void
    {
        $this->bring($this->cement, '100');
        $page = $this->reservePage();
        $form = ['kept' => ['company' => [$this->one->id => '30', $this->two->id => '40']], 'version' => $this->switchTo('manager')->versionOf($page), 'form_key' => $this->key()];
        foreach ([1, 2] as $press) {
            $this->post($page, $form)->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertKept(['100', '30', '40', '30']);
        $this->assertSame(2, StockReserve::count());
        $line = $this->askFor($this->one, '20');
        foreach ([1, 2] as $press) {
            $this->decide($line, '20')->assertSessionHasNoErrors();
        }
        $this->assertSame('20', $this->claimOf($line));
        foreach ([1, 2] as $press) {
            $this->undecide($line)->assertSessionHasNoErrors()->assertSessionHas('success', 'Qərar geri götürüldü.');
        }
        $this->assertKept(['100', '30', '40', '30']);
        $this->decide($line, '20')->assertSessionHasNoErrors();
        // The journal says it once each time.
        $this->assertSame([2, 1], [LogEntry::where('text', 'like', '%UM-007 üzrə qərar verildi')->count(), LogEntry::where('text', 'like', '%UM-007 üzrə qərar geri götürüldü')->count()]);
        $this->letGo($line)->assertSessionHasNoErrors();
        $rows = StockReserve::count();
        // The page does not have this question any more, so a refusal would stand nowhere.
        foreach (['Daha lazım deyil', ''] as $reason) {
            $this->letGo($line, $reason)->assertRedirect(route('stock.item', [$this->project->id, $this->cement->ref()]))->assertSessionHasNoErrors()->assertSessionHas('warning', 'Material sifarişi № 1 üçün anbarda artıq heç nə ayrılmayıb.');
        }
        $this->assertSame($rows, StockReserve::count());
    }

    /** The browser goes back to the form as it was sent, with the same hidden fields. */
    public function test_after_going_back_another_number_is_never_only_said_to_be_saved(): void
    {
        $this->bring($this->cement, '100');
        $form = ['version' => $this->switchTo('manager')->versionOf($page = $this->reservePage()), 'form_key' => $this->key()];
        foreach ([1, 2] as $press) {
            $this->from($page)->post($page, [...$form, 'kept' => ['company' => [$this->one->id => '30']]])->assertSessionHasNoErrors()->assertSessionHas('success', 'Rezerv saxlanıldı.');
        }
        $this->assertKept(['100', '30', '0', '70']);
        $answer = $this->from($page)->followingRedirects()->post($page, [...$form, 'kept' => ['company' => [$this->one->id => '50']]])->assertSee('Siz yazarkən rezerv dəyişib.');
        $this->assertKept(['100', '30', '0', '70']);
        preg_match('/name="version" value="(\w+)"/', $answer->getContent(), $new);
        $this->post($page, [...$form, 'version' => $new[1], 'kept' => ['company' => [$this->one->id => '50']]])->assertSessionHasNoErrors()->assertSessionHas('success', 'Rezerv saxlanıldı.');
        $this->assertKept(['100', '50', '0', '50']);
    }

    /** The button stands at a request, so what lies for that one goes, and not what lies for an older one. */
    public function test_what_is_handed_out_for_a_request_lay_there_for_it(): void
    {
        $this->bring($this->cement, '100');
        [$old, $new, $unknown] = [$this->askFor($this->one, '10'), $this->askFor($this->one, '20', ['excess_reason' => 'x']), $this->askFor(null, '15', ['excess_reason' => 'x'])];
        foreach ([[$old, '10'], [$new, '20'], [$unknown, '15']] as [$line, $quantity]) {
            $this->decide($line, $quantity)->assertSessionHasNoErrors();
        }
        $page = fn (MaterialRequestLine $line) => route('stock.move', [$this->project->id, $this->cement->ref(), 'ver', 'sifaris' => $line->id]);
        $give = fn (MaterialRequestLine $line, string $quantity, array $more = []) => $this->switchTo('storekeeper')->from($page($line))->post($page($line), [
            'owner' => 'company', 'for_site_id' => $this->one->id, 'quantity' => $quantity, 'given_by' => 'A', 'taken_by' => 'B', 'happened_on' => today()->format('Y-m-d'), 'version' => $this->versionOf($page($line)), 'form_key' => $this->key(), ...$more,
        ])->assertSessionHasNoErrors();
        $left = fn () => array_map($this->claimOf(...), [$old, $new, $unknown]);
        $this->switchTo('storekeeper')->get(route('stock', $this->project->id))->assertSee(e($page($new)), false);
        $give($new, '5');
        $this->assertSame(['10', '15', '15'], $left());
        // Nobody knew the building when it was asked for. Now it is known.
        $give($unknown, '4');
        $this->assertSame(['10', '15', '11'], $left());
        // More than it needs is taken as always: the oldest request of the building first.
        $give($new, '18');
        $this->assertSame(['7', '0', '11'], $left());
        // For another building nothing goes that lies for this one.
        $give($old, '3', ['for_site_id' => $this->two->id]);
        $this->assertSame(['7', '0', '8'], $left());
        // Without a request, or with one of something else, the oldest goes first.
        $this->move($this->cement, 'ver', '2', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertSame(['5', '0', '8'], $left());
    }

    /** Two storekeepers have the same request open. The bags have left the store once, and nobody writes them down once more without being told. */
    public function test_nobody_hands_out_the_same_request_twice(): void
    {
        $this->bring($this->cement, '100');
        $this->decide($line = $this->askFor($this->one, '20'), '20')->assertSessionHasNoErrors();
        $page = route('stock.move', [$this->project->id, $this->cement->ref(), 'ver', 'sifaris' => $line->id]);
        $form = fn (): array => ['owner' => 'company', 'for_site_id' => $this->one->id, 'quantity' => '20', 'given_by' => 'A', 'taken_by' => 'Usta Əli', 'happened_on' => today()->format('Y-m-d'), 'version' => $this->versionOf($page), 'form_key' => $this->key()];
        $this->switchTo('storekeeper');
        [$mine, $other] = [$form(), $form()];
        $this->post($page, $other)->assertSessionHas('success');
        $answer = $this->from($page)->followingRedirects()->post($page, $mine)->assertOk();
        $answer->assertSee("Siz yazarkən {$line->request->title()} üçün anbarda ayrılmış miqdar dəyişib, indi 0 kisə. Material artıq verilibsə, ikinci dəfə yazmayın.")->assertSee('value="Usta Əli"', false);
        $this->assertNumbers(['20'], [$this->stock($this->cement)->at('site')]);
        // The page says it as well to whoever comes by the link of the morning. And 20 more may be needed after all.
        $this->get($page)->assertOk()->assertSee("{$line->request->title()} üçün anbarda artıq heç nə ayrılmayıb: material verilib və ya sərbəst buraxılıb.");
        $this->post($page, $form())->assertSessionHas('success');
        $this->assertNumbers(['40'], [$this->stock($this->cement)->at('site')]);
        // A request of something else has nothing to do with it.
        $foreign = $this->ask($this->roof, '5');
        $this->switchTo('storekeeper')->get(route('stock.move', [$this->project->id, $this->cement->ref(), 'ver', 'sifaris' => $foreign->id]))->assertOk()->assertDontSee('artıq heç nə ayrılmayıb')->assertDontSee('name="version"', false);
    }

    /** What the customer has given and what the company has bought are never mixed. */
    public function test_the_customers_material_has_a_reserve_of_its_own(): void
    {
        $this->bring($this->cement, '100');
        $this->bring($this->cement, '40', source: 'customer');
        $page = $this->reservePage();
        $this->switchTo('manager')->get($page)->assertSee('Şirkətin materialı')->assertSee('Sifarişçinin materialı');
        $this->setAside([$this->one->id => '41'], owner: 'customer')->assertSessionHasErrors(['kept' => 'Sifarişçinin materialı: anbarda 40 kisə var. Binalara cəmi 40 kisə ayırmaq olar, siz 41 yazmısınız.']);
        $this->post($page, ['kept' => ['company' => [$this->one->id => '60'], 'customer' => [$this->one->id => '10', $this->two->id => '20']], 'version' => $this->versionOf($page), 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertKept(['100', '60', '0', '40'], 'company');
        $this->assertKept(['40', '10', '20', '10'], 'customer');
        $this->assertStringContainsString('Bina B01 0 → 60, Bina B01 0 → 10 (sifarişçinin materialı), Bina B02 0 → 20 (sifarişçinin materialı)', LogEntry::latest('id')->first()->text);
        $receipt = StockMovement::where('owner', 'customer')->sole();
        $this->turnBack($receipt)->assertSessionHasErrorsIn("back{$receipt->id}", ['reason' => 'UM-007: sifarişçinin materialı, anbardan ən çox 10 kisə götürmək olar. Sərbəst: 10. Ayrılıb: Bina B01 üçün 10, Bina B02 üçün 20. Əvvəlcə rezervi azaldın.']);
        $this->move($this->cement, 'ver', '31', ['owner' => 'customer', 'for_site_id' => $this->two->id])->assertSessionHasErrors('quantity');
        // The buyer asks for so many bags, whoever they belong to: first those that wait for this building.
        $line = $this->askFor($this->one, '90');
        $this->decide($line, '90')->assertSessionHasNoErrors();
        $kept = Kept::ofItem($this->cement, $this->project->id);
        $this->assertNumbers(['80', '10', '0', '0'], [$kept->claimed('any', 'company'), $kept->claimed('any', 'customer'), $kept->aside($this->one->id, 'company'), $kept->aside($this->one->id, 'customer')]);
        // The list of what has to be handed out leads to a form about one of the two, with as much as there is of it.
        $filled = function (string $owner, string $quantity) use ($line): void {
            $form = $this->switchTo('storekeeper')->get(route('stock.move', [$this->project->id, $this->cement->ref(), 'ver', 'sifaris' => $line->id]))->assertOk()->assertSee("<option value=\"{$owner}\" selected>", false);
            $this->assertMatchesRegularExpression("/name=\"quantity\" type=\"text\"\s+value=\"{$quantity}\"/", $form->getContent());
        };
        $filled('company', '80');
        $this->move($this->cement, 'ver', '80', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $filled('customer', '10');
        $this->move($this->cement, 'ver', '10', ['owner' => 'customer', 'for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertSame('0', $this->claimOf($line));
        $this->assertKept(['20', '0', '0', '20'], 'company');
        $this->assertKept(['30', '0', '20', '10'], 'customer');
    }

    /** What the first building has used up is not taken back out of what the second one has. */
    public function test_a_handout_is_turned_back_only_out_of_the_part_of_its_building(): void
    {
        $this->bring($this->cement, '100');
        $this->move($this->cement, 'ver', '50', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $first = StockMovement::where('kind', 'issue')->sole();
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '20', ['for_site_id' => 'none'])->assertSessionHasNoErrors();
        $work = $this->line('2', '500', more: ['kind' => 'work']);
        $this->approve($report = $this->reported([[$work, '10']], [[$this->cement, '50']]))->assertSessionHasNoErrors();
        $this->turnBack($first)->assertSessionHasErrorsIn("back{$first->id}", ['reason' => 'UM-007: Bina B01 üçün sahədə cəmi 20 kisə qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.']);
        $this->assertNumbers(['0', '50'], [$this->stock($this->cement)->at('stock'), $this->stock($this->cement)->at('site')]);
        // Nobody knows which of the bags they were: 20 of them may have been those that nobody has named a building for.
        $this->move($this->cement, 'qaytar', '20', ['for_site_id' => 'none'])->assertSessionHasNoErrors();
        $this->turnBack($first)->assertSessionHasErrorsIn("back{$first->id}", ['reason' => 'UM-007: Bina B01 üçün sahədə cəmi 0 kisə qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.']);
        // The report was wrong, and nothing was used up at all.
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $new = DailyReport::latest('id')->first();
        $this->delete(route('reports.remove', [$new->id, 'material', $new->materials()->sole()->id]))->assertSessionHasNoErrors();
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new)->assertSessionHasNoErrors();
        $this->turnBack($first)->assertSessionHasNoErrors();
        $this->assertNumbers(['70', '30'], [$this->stock($this->cement)->at('stock'), $this->stock($this->cement)->at('site')]);
    }

    /** On the site nobody asks whose bags they are. A building that has used up those of another one can still give back what it got after that. */
    public function test_what_nobody_has_touched_yet_is_always_taken_back(): void
    {
        $this->bring($this->cement, '100');
        $this->move($this->cement, 'ver', '40', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $work = $this->line('2', '500', more: ['kind' => 'work']);
        $use = fn (string $quantity, int $daysAgo) => $this->approve($this->reported([[$work, '1']], [[$this->cement, $quantity]], $daysAgo))->assertSessionHasNoErrors();
        $use('30', 2);
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $second = StockMovement::where('kind', 'issue')->latest('id')->first();
        $this->turnBack($second)->assertSessionHasNoErrors();
        $this->assertNumbers(['60', '10'], [$this->stock($this->cement)->at('stock'), $this->stock($this->cement)->at('site')]);
        // Once more, and now 15 of the 30 that lie there are used up.
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $third = StockMovement::where('kind', 'issue')->whereNull('reverses_id')->latest('id')->first();
        $use('15', 1);
        $this->turnBack($third)->assertSessionHasErrorsIn("back{$third->id}", ['reason' => 'UM-007: Bina B01 üçün sahədə cəmi 0 kisə qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.']);
        $this->assertNumbers(['40', '15'], [$this->stock($this->cement)->at('stock'), $this->stock($this->cement)->at('site')]);
    }

    /** What had been bought for the request is there again, and the buyer takes from the store again what he wanted to. */
    public function test_a_mistaken_loss_gives_back_all_that_was_kept_for_a_request(): void
    {
        $line = $this->askFor($this->one, '100');
        $this->bring($this->cement, '30');
        $this->decide($line, '30')->assertSessionHasNoErrors();
        $this->receive($this->buy([[$line, '70', '10']]), '70');
        $this->assertSame('100', $this->claimOf($line));
        $this->move($this->cement, 'silinme', '50', ['place' => "stock:{$this->one->id}", 'reason' => 'Nəm çəkib', 'sure' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['50', '0.0000'], [$this->claimOf($line), $line->refresh()->stock_quantity]);
        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertKept(['100', '100', '0', '0']);
        $this->assertSame(['100', '30.0000', 'done'], [$this->claimOf($line), $line->refresh()->stock_quantity, $line->status]);
    }

    /** 55 were written off instead of 5. The mistake is taken back at once, and nobody has anything to buy. */
    public function test_a_mistaken_loss_leaves_nothing_to_buy(): void
    {
        $bricks = $this->line('8', '1000', 'B01', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $this->bring($bricks, '100');
        $this->decide($line = $this->ask($bricks, '100'), '100')->assertSessionHasNoErrors();
        $this->move($bricks, 'ver', '40')->assertSessionHasNoErrors();
        $told = fn () => Notice::for($this->people['buyer'])->whereNull('read_at')->where('type', 'request')->count();
        $toBuy = 'Satın alınmalıdır';
        $this->switchTo('buyer')->get(route('purchases'))->assertOk()->assertDontSee($toBuy);
        $this->move($bricks, 'silinme', '55', ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['5', '45.0000', 1], [$this->claimOf($line), $line->refresh()->stock_quantity, $told()]);
        $this->switchTo('buyer')->get(route('purchases'))->assertOk()->assertSee($toBuy);

        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertSame(['60', '100.0000', 'done', 0], [$this->claimOf($line), $line->refresh()->stock_quantity, $line->status, $told()]);
        $this->switchTo('buyer')->get(route('purchases'))->assertOk()->assertDontSee($toBuy);
    }

    /** What the buyer has ordered in the meantime comes all the same, so only the rest is taken from the store again. */
    public function test_a_loss_that_is_taken_back_late_does_not_undo_an_order(): void
    {
        $line = $this->askFor($this->one, '100');
        $this->bring($this->cement, '100');
        $this->decide($line, '100')->assertSessionHasNoErrors();
        $this->move($this->cement, 'silinme', '60', ['place' => "stock:{$this->one->id}", 'reason' => 'Nəm çəkib', 'sure' => 1])->assertSessionHasNoErrors();
        $order = $this->buy([[$line, '45', '10']]);
        $this->turnBack(StockMovement::where('kind', 'write_off')->sole())->assertSessionHasNoErrors();
        $this->assertKept(['100', '55', '0', '45']);
        $this->assertSame('55.0000', $line->refresh()->stock_quantity);
        $this->receive($order, '45');
        $this->assertKept(['145', '100', '0', '45']);
        $this->assertSame('done', $line->refresh()->status);
    }

    /** 80 came although the first building had bought only 50, and 30 of them went straight into the second one. The first one has had nothing yet. */
    public function test_what_another_building_uses_at_once_is_not_taken_from_the_one_that_has_bought_it(): void
    {
        $line = $this->toBuy('50');
        $this->used($this->startReceipt($this->buy([[$line, '50', '10']])), '80', [$this->two->id => '30']);
        $this->assertKept(['50', '50', '0', '0']);
        // What it uses at once itself it has had.
        $line = $this->toBuy('50');
        $this->used($this->startReceipt($this->buy([[$line, '50', '10']])), '50', [$this->one->id => '20', $this->two->id => '10']);
        $this->assertSame('20', $this->claimOf($line));
        // The other building has had 10 of these, so they are still to come.
        $this->assertKept(['70', '70', '0', '0']);
    }

    /** 60 have come and are on the site, 40 more lie in the store. Ten of the first ones are bad and go back to the supplier: the 40 still wait for their building. */
    public function test_bad_goods_from_the_site_do_not_take_away_what_came_later(): void
    {
        $order = $this->buy([[$this->toBuy('100'), '100', '10']]);
        $first = $this->receive($order, '60');
        $this->move($this->cement, 'ver', '60', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->receive($order, '40');
        $this->move($this->cement, 'qaytar', '10', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertKept(['50', '40', '0', '10']);
        $this->move($this->cement, 'techizatciya', '10', ['receipt_line_id' => $first->lines()->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->assertKept(['40', '40', '0', '0']);
        // And back again.
        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertKept(['50', '40', '0', '10']);
    }

    /** Ten of the first 60 were bad and went back. With the other 40 the supplier brings ten new ones, and all 50 are waited for. */
    public function test_new_goods_instead_of_bad_ones_are_kept_as_well(): void
    {
        $order = $this->buy([[$this->toBuy('100'), '100', '10']]);
        $first = $this->receive($order, '60');
        $this->move($this->cement, 'techizatciya', '10', ['receipt_line_id' => $first->lines()->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->assertKept(['50', '50', '0', '0']);
        $this->postReceipt($this->startReceipt($order), ['50'], ['confirm_over' => '1'])->assertSessionHasNoErrors();
        $this->assertKept(['100', '100', '0', '0']);
    }

    /** The paper of the first receipt was wrong. Its goods are on the site already, but as much of them lies in the store from the second one. */
    public function test_a_receipt_can_be_cancelled_as_long_as_there_is_enough_from_the_others(): void
    {
        $order = $this->buy([[$this->toBuy('100'), '100', '10']]);
        $first = $this->receive($order, '60');
        $this->receive($order, '40');
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $first->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertKept(['20', '20', '0', '0']);
    }

    /** The request is gone, but its building still has the part that was put aside for it. */
    public function test_a_handout_for_a_cancelled_request_comes_back_to_the_part_of_its_building(): void
    {
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '30'])->assertSessionHasNoErrors();
        $line = $this->askFor($this->one, '50');
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '35', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('requests.cancel', $line->request_id), ['reason' => 'İş dayanıb'])->assertSessionHasNoErrors();
        $this->assertKept(['65', '5', '0', '60']);
        // 30 of the 40 had been put aside by hand. Five of them are there again already.
        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertKept(['100', '30', '0', '70']);
        $this->assertSame('0', $this->claimOf($line));
    }

    /** The paper was wrong, but a part of the goods is on the site already. Whoever writes it anew does not want them kept once more. */
    public function test_a_receipt_that_is_written_anew_keeps_only_what_is_still_to_be_handed_out(): void
    {
        $this->bring($this->cement, '100');
        $order = $this->ordered($this->cement, '100', more: ['for_site_id' => $this->one->id]);
        $receipt = $this->receive($order, '100');
        $handOut = fn () => $this->move($this->cement, 'ver', '80', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $cancel = fn (Receipt $receipt) => $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $handOut();
        $handedOut = StockMovement::latest('id')->first();
        $this->assertKept(['120', '20', '0', '100']);
        $cancel($receipt);
        $this->assertKept(['20', '0', '0', '20']);
        // The building has had 80 already, so nothing of the first 50 is kept for it, and 20 of all 100.
        $first = $this->receive($order, '50');
        $this->assertKept(['70', '0', '0', '70']);
        $second = $this->receive($order, '50');
        $this->assertKept(['120', '20', '0', '100']);
        // Once the 80 are back in the store, all 100 are kept for it, and go with their receipts.
        $this->turnBack($handedOut)->assertSessionHasNoErrors();
        $this->assertKept(['200', '100', '0', '100']);
        $cancel($first);
        $this->assertKept(['150', '50', '0', '100']);
        $cancel($second);
        $this->assertKept(['100', '0', '0', '100']);
        // The other way round: what comes back from the site is kept for nobody if its receipt does not stand any more.
        $receipt = $this->receive($order, '100');
        $handOut();
        $cancel($receipt);
        $this->assertKept(['20', '0', '0', '20']);
        $this->turnBack()->assertSessionHasNoErrors();
        $this->assertKept(['100', '0', '0', '100']);
        // Nothing of it is on the site, so the buyer may decide once more.
        $this->switchTo('buyer')->post(route('orders.cancel', $order->id), ['reason' => 'Gətirmir'])->assertSessionHasNoErrors();
        $line = MaterialRequestLine::sole();
        $this->undecide($line)->assertSessionHasNoErrors();
        $this->decide($line, '100')->assertSessionHasNoErrors();
        $this->assertKept(['100', '100', '0', '0']);
    }

    /** One paper of the supplier may be about several orders, and each building gets what it has ordered. */
    public function test_one_waybill_for_several_orders_keeps_each_part_for_its_own_request(): void
    {
        [$first, $second] = [$this->decided($this->cement, '40', ['for_site_id' => $this->one->id]), $this->decided($this->cement, '30', ['for_site_id' => $this->two->id, 'excess_reason' => 'Bir də lazımdır'])];
        $this->buy([[$first, '40', '10']]);
        $this->buy([[$second, '30', '10']]);
        // The storekeeper only sees the goods: 80 bags, without a word about the orders.
        $receipt = $this->bring($this->cement, '80');
        $this->assertSame(['40', '40'], [$this->claimOf($first), qty(Kept::ofItem($this->cement, $this->project->id)->forSite($this->one->id))]);
        $this->assertSame('30', $this->claimOf($second));
        $this->assertKept(['80', '40', '30', '10']);
        $this->move($this->cement, 'ver', '51', ['for_site_id' => $this->one->id])->assertSessionHasErrors(['quantity' => 'Bina B01 üçün ən çox 50 kisə vermək olar. Sərbəst: 10. Ayrılıb: Bina B01 üçün 40, Bina B02 üçün 30.']);
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertKept(['0', '0', '0', '0']);
        $this->assertSame(['0', '0'], [$this->claimOf($first), $this->claimOf($second)]);
    }

    /** What the estimator has not checked may be another name for what the estimate has. */
    public function test_what_is_not_confirmed_is_not_put_aside(): void
    {
        $new = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $this->cement->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Bərkitmək üçün', 'user_id' => $this->people['pricer']->id]);
        $this->bring($new, '10');
        [$page, $form] = [$this->reservePage($new), ['kept' => ['company' => [$this->one->id => '5']], 'version' => 'x', 'form_key' => $this->key()]];
        $material = route('stock.item', [$this->project->id, $new->ref()]);
        $this->switchTo('storekeeper')->get($material)->assertOk()->assertDontSee('Binalara ayır')->assertSee('Smeta mühəndisi təsdiq edənə qədər sahəyə verilmir.');
        $this->get($page)->assertRedirect($material);
        $this->post($page, $form)->assertSessionHasErrors(['project' => 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər onu ayırmaq olmaz.']);
        $this->move($new, 'ver', '1', ['for_site_id' => $this->one->id])->assertSessionHasErrors(['quantity' => 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər verilmir.']);
        $this->assertSame([0, 1], [StockReserve::count(), StockMovement::count()]);
        $this->switchTo('estimator')->post(route('extras.approve', $new->id))->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->get($material)->assertSee('Binalara ayır');
        $this->post($page, [...$form, 'version' => $this->versionOf($page)])->assertSessionHasNoErrors();
        $this->assertNumbers(['5'], [Kept::ofItem($new, $this->project->id)->aside($this->one->id)]);
    }

    /** The page is open while the last bags go to the site. Then there is no such page any more, but whoever has pressed the button has to be told why nothing was saved. */
    public function test_whoever_finds_the_store_empty_is_told_so(): void
    {
        $this->bring($this->cement, '30');
        $page = $this->reservePage();
        $version = $this->switchTo('manager')->versionOf($page);
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $form = ['kept' => ['company' => [$this->two->id => '10']], 'version' => $version, 'form_key' => $this->key()];
        $this->switchTo('manager')->from($page)->followingRedirects()->post($page, $form)->assertOk()->assertSee('Anbarda bu material qalmayıb, ayırmağa heç nə yoxdur.');
        $this->assertDatabaseCount('stock_reserves', 0);
    }

    /** A request made from the schedule may have a hundred lines. */
    public function test_a_cancelled_request_lets_go_of_all_its_lines_at_once(): void
    {
        $asked = [];
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            if (str_contains($query->sql, 'stock_reserves')) {
                $asked[] = $query->sql;
            }
        });
        $ask = function (int $lines) use (&$asked): int {
            [$purchasing, $request] = [app(Purchasing::class), null];
            for ($number = 1; $number <= $lines; $number++) {
                $this->bring($item = $this->line("{$lines}.{$number}", '100', 'UM', ['unit' => 'kisə']), '50');
                $version = $this->switchTo('manager')->versionOf($page = $this->reservePage($item));
                $this->post($page, ['kept' => ['company' => [$this->one->id => '10']], 'version' => $version, 'form_key' => $this->key()])->assertSessionHasNoErrors();
                $request = $purchasing->addLine($this->project, $request, $this->people['foreman'], $item, ['quantity' => '50', 'needed_on' => today()->addWeek(), 'for_site_id' => $this->one->id, 'form_key' => $this->key()], null)->request;
            }
            $purchasing->send($request, []);
            $all = $request->lines()->with(MaterialRequestLine::ITEM)->get();
            $all->each(fn (MaterialRequestLine $line) => $this->decide($line, '40')->assertSessionHasNoErrors());
            $asked = [];
            $this->switchTo('foreman')->post(route('requests.cancel', $request->id), ['reason' => 'İş dayanıb'])->assertSessionHasNoErrors();
            $count = count($asked);
            foreach ($all as $line) {
                $kept = Kept::ofItem($line->item(), $this->project->id);
                $this->assertNumbers(['10', '0', '40'], [$kept->aside($this->one->id), $kept->claimed(), $kept->free()]);
            }

            return $count;
        };
        $this->assertSame($ask(2), $ask(5));
    }

    /** The schedule only proposes: what is free goes to the building that needs it first, nobody loses anything, and nothing is saved before somebody presses the button. */
    public function test_the_schedule_fills_in_only_what_is_free(): void
    {
        $this->travelTo('2027-02-22 09:00');
        $third = $this->line('14', '1000', 'B03')->site;
        $this->works($this->one, '2027-03-08', '2027-03-20', '80');
        $this->works($this->two, '2027-03-01', '2027-03-06', '60');
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->bring($this->cement, '120');
        $this->bring($this->cement, '10', source: 'customer');
        // The second building has 20 on the site, the first one 30 in the store, 10 of them for a request. The third one needs nothing by the schedule.
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $this->setAside([$this->one->id => '30', $third->id => '5'])->assertSessionHasNoErrors();
        $this->decide($this->askFor($this->one, '10'), '10')->assertSessionHasNoErrors();
        [$page, $rows] = [$this->reservePage(), StockReserve::count()];
        $now = ['company B02' => '0', 'customer B02' => '0', 'company B01' => '20', 'customer B01' => '0', 'company B03' => '5', 'customer B03' => '0', 'company UM' => '0', 'customer UM' => '0'];
        $this->assertSame($now, $this->boxes($page));
        $said = $this->said($this->get($page)->assertSee('Qrafikə görə doldur'));
        $this->assertStringContainsString('Bina B02 01.03.2027 tarixinə, Suvaq 60 kisə 20 kisə 0 kisə', $said);
        $this->assertStringContainsString('Bina B01 08.03.2027 tarixinə, Suvaq 80 kisə 0 kisə 10 kisə', $said);
        $this->assertStringContainsString('Bina B03 Qrafikdə bu material yoxdur 0 kisə 0 kisə', $said);
        // 65 are free: 40 for the second building, the other 25 and the ten of the customer for the first one.
        $filled = $this->boxes("{$page}?qrafik=1");
        $this->assertSame([...$now, 'company B02' => '40', 'company B01' => '45', 'customer B01' => '10'], $filled);
        $this->get("{$page}?qrafik=1")->assertSee('Yoxlayın və saxlayın.')->assertDontSee('Qrafikə görə doldur');
        $this->assertSame($rows, StockReserve::count());
        $kept = fn (string $owner) => [$this->one->id => $filled["{$owner} B01"], $this->two->id => $filled["{$owner} B02"], $third->id => $filled["{$owner} B03"]];
        $this->post($page, ['kept' => ['company' => $kept('company'), 'customer' => $kept('customer')], 'version' => $this->versionOf($page), 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertKept(['100', '55', '40', '0'], 'company');
        $this->assertKept(['10', '10', '0', '0'], 'customer');
        // There is nothing more to give, although the first building still lacks something.
        $this->get($page)->assertDontSee('Qrafikə görə doldur');
        // More than a building needs is not taken away from it either.
        $this->setAside([$this->one->id => '0', $this->two->id => '75'], ['reason' => 'Bina 02 tez bitməlidir'])->assertSessionHasNoErrors();
        $this->bring($this->cement, '10');
        $filled = $this->boxes("{$page}?qrafik=1");
        $this->assertSame(['75', '20'], [$filled['company B02'], $filled['company B01']]);
    }

    /** Whoever asks for it from the schedule has said already which building it is for. */
    public function test_a_request_from_the_schedule_knows_its_building(): void
    {
        $this->travelTo('2027-02-22 09:00');
        $task = $this->works($this->two, '2027-03-01', '2027-03-06', '60');
        $this->works($this->one, '2027-03-08', '2027-03-20', '80');
        $this->approveSchedule()->assertSessionHasNoErrors();
        $url = fn (array $more = []) => route('requests.create', [$this->project->id, 'movqe' => $this->cement->ref(), ...$more]);
        $chosen = fn (string $page) => preg_match('/<option value="(\d*)" selected>/', $this->switchTo('foreman')->get($page)->assertOk()->assertSee('Hansı bina üçün?')->getContent(), $found) ? $found[1] : null;
        $this->assertSame((string) $this->two->id, $chosen($url(['qrafik' => $task->materials()->value('id')])));
        // Otherwise the question is still to be answered, and "nobody knows yet" is an answer too.
        $this->assertSame('', $chosen($url()));
        $form = $this->requestForm($this->cement, '10');
        $this->post(route('requests.create', $this->project->id), $form)->assertSessionHasErrors(['for_site_id' => 'Binanı seçin.']);
        $this->post(route('requests.create', $this->project->id), [...$form, 'for_site_id' => (string) ($this->roof->site_id + 100)])->assertSessionHasErrors('for_site_id');
        $this->post(route('requests.create', $this->project->id), [...$form, 'for_site_id' => 'none'])->assertSessionHasNoErrors();
        $this->assertNull(MaterialRequestLine::sole()->for_site_id);
    }

    /** How much there is, how much of it is kept, and how much is free: wherever somebody decides about it. */
    public function test_the_three_numbers_stand_wherever_the_stock_of_general_material_is_shown(): void
    {
        $this->bring($this->cement, '100');
        $this->bring($this->roof, '25');
        $this->setAside([$this->one->id => '60'])->assertSessionHasNoErrors();
        $this->askFor($this->two, '80');
        $page = fn (string $who, string $url) => $this->said($this->switchTo($who)->get($url)->assertOk());
        [$id, $ref] = [$this->project->id, $this->cement->ref()];
        foreach (['director', 'foreman', 'finance'] as $who) {
            $this->assertStringContainsString('Anbarda 100 kisə Binalara ayrılıb 60 kisə Sərbəst 40 kisə', $page($who, route('stock.item', [$id, $ref])));
            $this->assertStringContainsString('100 kisə Binalara ayrılıb: 60 Sərbəst: 40', $page($who, route('stock', $id)));
        }
        $this->assertStringContainsString('Bina B01 60 kisə 0 kisə 0 kisə', $page('foreman', route('stock.item', [$id, $ref])));
        $this->assertStringContainsString('Anbarda 100 kisə. Sərbəst: 40. Ayrılıb: Bina B01 üçün 60.', $page('foreman', route('requests.create', [$id, 'movqe' => $ref])));
        $this->assertStringContainsString('Bu sifariş üçün anbardan ən çox 40 kisə götürmək olar. Sərbəst: 40. Ayrılıb: Bina B01 üçün 60.', $page('buyer', route('purchases')));
        $this->assertStringContainsString('Anbarda 100 kisə Binalara ayrılıb 60 kisə Sərbəst 40 kisə', $page('storekeeper', $this->reservePage()));
        // Of what belongs to one building everything is there for it, as long as no request has taken it.
        $this->assertStringNotContainsString('Sərbəst', $page('foreman', route('stock.item', [$id, $this->roof->ref()])));
        $this->decide($this->ask($this->roof, '20'), '20')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Anbarda 25 m² Sifarişlər üçün ayrılıb 20 m² Sərbəst 5 m²', $page('foreman', route('stock.item', [$id, $this->roof->ref()])));
    }

    /** The words of every page about the buildings, for a request, a handout and the general works. */
    public function test_the_pages_say_whom_the_material_is_for(): void
    {
        $general = $this->cement->site;
        $this->bring($this->cement, '100');
        $this->setAside([$this->one->id => '30', $general->id => '15'])->assertSessionHasNoErrors();
        [$first, $second] = [$this->askFor($this->one, '40'), $this->askFor($general, '20', ['excess_reason' => 'Bir də lazımdır'])];
        $this->switchTo('buyer');
        $this->assertStringContainsString('tarixinə, Bina B01 üçün', $page = $this->said($this->get(route('purchases'))));
        $this->assertStringContainsString('tarixinə, Ümumi işlər üçün', $page);
        $this->assertStringContainsString('Sərbəst: 55. Ayrılıb: Bina B01 üçün 30, Ümumi işlər üçün 15.', $page);
        $this->decide($first, '10')->assertSessionHasNoErrors();
        $this->decide($second, '20')->assertSessionHasNoErrors();
        $this->assertStringContainsString('tarixinə, Bina B01 üçün', $this->said($this->get(route('orders.create', $this->project->id))));
        $this->assertStringContainsString('Ümumi işlər üçün', $this->said($this->get(route('requests.show', $second->request_id))));
        $this->move($this->cement, 'ver', '5', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->switchTo('storekeeper');
        $page = $this->said($this->get(route('stock', $this->project->id)));
        $this->assertStringContainsString('tarixinə, Bina B01 üçün', $page);
        $this->assertStringContainsString('tarixinə, Ümumi işlər üçün', $page);
        $this->assertStringContainsString('Anbar → Sahə, Bina B01', $this->said($this->get(route('stock.item', [$this->project->id, $this->cement->ref()]))));
        $this->move($this->cement, 'ver', '80', ['for_site_id' => $general->id])->assertSessionHasErrors(['quantity' => 'Ümumi işlər üçün ən çox 70 kisə vermək olar. Sərbəst: 50. Ayrılıb: Bina B01 üçün 25, Ümumi işlər üçün 20.']);
        $this->move($this->cement, 'qaytar', '1', ['for_site_id' => $general->id])->assertSessionHasErrors(['quantity' => 'Ümumi işlər üçün sahədə cəmi 0 kisə var. Bundan çox yazmaq olmaz.']);
        $this->get(route('stock.move', [$this->project->id, $this->cement->ref(), 'silinme']))->assertSee('Anbardan, Ümumi işlər üçün ayrılmış: 20 kisə');
    }

    /** An answer that stands there from the start is no answer: somebody in a hurry would write it down for the wrong building. */
    public function test_which_building_it_was_is_never_chosen_by_the_page(): void
    {
        $this->bring($this->cement, '100');
        $page = fn (string $action) => $this->switchTo('storekeeper')->get(route('stock.move', [$this->project->id, $this->cement->ref(), $action]))->assertOk();
        // There is one answer only: it lies in the store and is kept for nobody.
        $page('silinme')->assertSee('<option value="stock:free"', false)->assertDontSee('Haradan silindiyini seçin');
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $page('ver')->assertSee('<option value="" selected>Binanı seçin</option>', false);
        $page('qaytar')->assertDontSee('Binanı seçin');
        $page('silinme')->assertSee('<option value="" selected>Haradan silindiyini seçin</option>', false);
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $page('qaytar')->assertSee('<option value="" selected>Binanı seçin</option>', false);
        // What goes back to the supplier leaves the store, whoever has some of it on the site.
        $page('techizatciya')->assertDontSee('binadan?')->assertDontSee('Binanı seçin');
        $this->switchTo('storekeeper')->post(route('stock.move', [$this->project->id, $this->cement->ref(), 'silinme']), ['owner' => 'company', 'place' => '', 'quantity' => '1', 'happened_on' => today()->format('Y-m-d'), 'reason' => 'Zay', 'sure' => 1, 'form_key' => $this->key()])
            ->assertSessionHasErrors(['place' => 'Haradan silindiyini seçin.']);
    }

    /** What has to be handed out is one notification for the whole project, with a number that is always true. */
    public function test_the_storekeeper_is_told_what_has_to_be_handed_out(): void
    {
        $told = fn (string $who = 'storekeeper') => Notice::for($this->people[$who])->where('type', 'handout')->whereNull('read_at')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
        [$this->bring($this->cement, '100'), $this->bring($this->roof, '50')];
        $this->assertSame([], $told());
        [$first, $second] = [$this->askFor($this->one, '40'), $this->ask($this->roof, '20')];
        // Nothing is taken from the store, so there is nothing to hand out.
        $this->decide($first, '0')->assertSessionHasNoErrors();
        $this->assertSame([], $told());
        $this->undecide($first)->assertSessionHasNoErrors();
        $this->decide($first, '40')->assertSessionHasNoErrors();
        $this->decide($second, '20')->assertSessionHasNoErrors();
        $this->assertSame([['2 material sifarişlər üçün anbarda ayrılıb'], [], []], [$told(), $told('buyer'), $told('director')]);
        // He looks at the list and opens the form from there.
        $list = $this->switchTo('storekeeper')->get(route('notices.open', Notice::for($this->people['storekeeper'])->where('type', 'handout')->sole()->id))->assertRedirect(route('stock', $this->project->id).'#verilecek')->headers->get('Location');
        $this->assertSame([], $told());
        $this->get($list)->assertSee('id="verilecek"', false)->assertSee(route('stock.move', [$this->project->id, $this->cement->ref(), 'ver', 'sifaris' => $first->id]));
        $this->undecide($second)->assertSessionHasNoErrors();
        $this->assertSame([], $told());
        $this->decide($second, '20')->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '15', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertSame(['2 material sifarişlər üçün anbarda ayrılıb'], $told());
        $this->move($this->cement, 'ver', '25', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->assertSame(['1 material sifarişlər üçün anbarda ayrılıb'], $told());
        // Two requests for one material are one material.
        $this->decide($third = $this->ask($this->roof, '5', ['excess_reason' => 'Bir də lazımdır']), '5')->assertSessionHasNoErrors();
        $this->assertSame(['1 material sifarişlər üçün anbarda ayrılıb'], $told());
        array_map(fn (MaterialRequestLine $line) => $this->letGo($line)->assertSessionHasNoErrors(), [$second, $third]);
        $this->assertSame([], $told());
        $this->get(route('stock', $this->project->id))->assertDontSee('id="verilecek"', false);
    }

    /** Where the team has no storekeeper, the estimator can hand it out. Where nobody can, the director answers for it. */
    public function test_without_a_storekeeper_somebody_else_sees_what_has_to_be_handed_out(): void
    {
        $this->bring($this->cement, '100');
        $this->project->members()->detach([$this->people['storekeeper']->id, $this->people['pricer']->id]);
        $this->decide($line = $this->askFor($this->one, '40'), '40')->assertSessionHasNoErrors();
        $this->assertSame($this->people['estimator']->id, Notice::where('type', 'handout')->sole()->notifiable_id);
        $this->switchTo('estimator')->get(route('stock', $this->project->id))->assertSee(route('stock.move', [$this->project->id, $this->cement->ref(), 'ver', 'sifaris' => $line->id]));
        $this->undecide($line)->assertSessionHasNoErrors();
        Notice::where('type', 'handout')->delete();
        $this->project->members()->detach($this->people['estimator']->id);
        $this->decide($line, '40')->assertSessionHasNoErrors();
        $page = $this->switchTo('director')->get(route('notices'))->assertOk()->assertSee('Material sahəyə verilməlidir');
        $page->assertSee('1 material sifarişlər üçün anbarda ayrılıb');
        $this->followingRedirects()->get(route('notices.open', Notice::where('type', 'handout')->sole()->id))->assertOk()->assertSee('id="verilecek"', false);
    }

    /** Whoever sees the store sees what is kept of it. Four roles change that. */
    /** More materials, requests, buildings and projects are more rows, not more questions. */
    public function test_more_in_the_reserve_does_not_ask_the_database_more_often(): void
    {
        [$school, $first, $asked] = [$this->project, $this->cement, []];
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            $asked[] = $query->sql;
        });
        $fill = function (string ...$codes): void {
            foreach ($codes as $code) {
                $site = $this->project->sites()->firstOrCreate(['code' => $code], ['name' => "Bina {$code}"]);
                $this->setAside([$site->id => '10'])->assertSessionHas('success');
                $this->decide($this->askFor($site, '5', ['excess_reason' => 'x']), '5')->assertSessionHasNoErrors();
                $this->askFor($site, '6', ['excess_reason' => 'x']);
            }
        };
        $open = function (string $about = '') use ($school, $first, &$asked): array {
            [$item, $counts] = [[$school->id, $first->ref()], []];
            $pages = [['storekeeper', route('stock', $school->id)], ['storekeeper', route('stock.item', $item)], ['storekeeper', route('stock.move', [...$item, 'ver'])], ['manager', route('stock.reserve', $item)], ['foreman', route('requests.create', [$school->id, 'movqe' => $first->ref()])], ['buyer', route('purchases')]];
            foreach ($pages as [$who, $url]) {
                $this->switchTo($who)->get($url)->assertOk();
                $asked = [];
                $this->get($url)->assertOk();
                $counts[$url] = count(array_filter($asked, fn (string $sql) => str_contains($sql, $about)));
            }

            return $counts;
        };
        $this->bring($this->cement, '100', '7');
        $fill('B01');
        $few = $open();
        $fill('B02', 'B03');
        foreach (['8', '9'] as $seq) {
            $this->cement = $this->line($seq, '1000', 'UM', ['name' => "Sement {$seq}", 'unit' => 'kisə', 'kind' => 'material']);
            $this->bring($this->cement, '100', '7');
            $fill('B01', 'B02', 'B03');
        }
        $this->assertSame($few, $open());
        // The buyer sees all projects on one page. Their schedules are read one after another, what lies in their stores is not.
        $few = $open('"stock_');
        foreach (['Körpü', 'Bağça'] as $name) {
            $this->project = $this->makeProject($name);
            $this->project->members()->attach(array_column($this->people, 'id'));
            $this->cement = $this->line('7', '1000', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material']);
            $this->bring($this->cement, '100', '7');
            $this->line('14', '10', 'B02');
            $fill('B01');
        }
        $this->assertSame($few, $open('"stock_'));
    }

    /** What no form sends is turned away, and every refusal is in the language of the page. */
    public function test_a_broken_form_puts_nothing_aside(): void
    {
        $this->bring($this->cement, '100');
        $form = ['version' => $this->switchTo('manager')->versionOf($page = $this->reservePage()), 'form_key' => $this->key()];
        foreach (['x', ['company' => 'x'], ['company' => [$this->one->id => ['1']]]] as $broken) {
            $this->post($page, [...$form, 'kept' => $broken])->assertStatus(400);
        }
        $this->decide($line = $this->askFor($this->one, '5'), '5')->assertSessionHasNoErrors();
        foreach ([[$page, []], [$page, ['kept' => ['company' => [$this->one->id => 'x']]]], [$page, ['kept' => ['company' => [$this->one->id => 'x']], 'reason' => str_repeat('x', 301), 'form_key' => 'x']], [$page, [...$form, 'kept' => ['company' => [$this->one->id => 'x']]]], [route('stock.release', $line->id), []], [route('stock.release', $line->id), ['reason' => str_repeat('x', 301)]]] as [$url, $junk]) {
            $this->switchTo('manager')->post($url, $junk)->assertStatus(302)->assertSessionHas('errors');
            foreach (array_merge(...array_map(fn ($bag) => $bag->all(), array_values(session('errors')->getBags()))) as $text) {
                $this->assertDoesNotMatchRegularExpression('/validation\.|\b(The|field|must|is|be|required|selected)\b/', $text);
            }
        }
        // Nobody has an owner or a building that does not exist.
        $foreign = $this->line('1', '10', project: $this->makeProject('Bağça'))->site_id;
        $this->switchTo('manager')->post($page, [...$form, 'kept' => ['nobody' => [$this->one->id => '5'], 'company' => [$foreign => '5', 999999999 => '5', 'x' => '5']]])->assertSessionHas('warning', 'Heç nə dəyişməyib.');
        $this->assertSame(0, StockReserve::where('is_claim', false)->count());
    }

    public function test_four_roles_change_the_reserve_and_the_others_only_see_it(): void
    {
        // A price that nobody would meet by chance.
        $this->bring($this->cement, '100', '13,57');
        $hasNoPrice = fn (TestResponse $page) => $page->assertDontSee('13,57')->assertDontSee('13.57')->assertDontSee(azn('1357'));
        [$page, $item] = [$this->reservePage(), route('stock.item', [$this->project->id, $this->cement->ref()])];
        $claimed = function (): MaterialRequestLine {
            $this->decide($line = $this->askFor($this->two, '5'), '5')->assertSessionHasNoErrors();

            return $line;
        };
        foreach (['director', 'manager', 'estimator', 'storekeeper'] as $number => $role) {
            $line = $claimed();
            $seen = $this->switchTo($role)->get($item)->assertOk()->assertSee('Binalara ayır')->assertSee('Sərbəst burax');
            $role === 'director' ? $seen->assertSee('13,57') : $hasNoPrice($seen);
            $hasNoPrice($this->get($page)->assertOk());
            $this->setAside([$this->one->id => (string) (10 + $number)], who: $role)->assertRedirect($item)->assertSessionHas('success', 'Rezerv saxlanıldı.');
            $this->letGo($line, who: $role)->assertRedirect($item)->assertSessionHas('success');
            $this->assertKept(['100', (string) (10 + $number), '0', (string) (90 - $number)]);
        }
        $line = $claimed();
        $form = ['kept' => ['company' => [$this->one->id => '20']], 'version' => $this->switchTo('manager')->versionOf($page), 'form_key' => $this->key()];
        $rows = StockReserve::count();
        foreach (['foreman' => true, 'buyer' => true, 'finance' => true, 'admin' => false, 'customer' => false] as $role => $sees) {
            $seen = $this->switchTo($role)->get($item)->assertStatus($sees ? 200 : 403);
            if ($sees) {
                $this->assertStringContainsString('Anbarda 100 kisə Binalara ayrılıb 18 kisə Sərbəst 82 kisə', $this->said($seen));
                $hasNoPrice($seen->assertDontSee('Binalara ayır')->assertDontSee('Sərbəst burax'));
            }
            $this->get($page)->assertForbidden();
            $this->post($page, $form)->assertForbidden();
            $this->letGo($line, who: $role)->assertForbidden();
        }
        $this->assertSame($rows, StockReserve::count());
        $this->switchTo('manager')->post($page, $form)->assertRedirect($item);
        $this->assertKept(['100', '20', '5', '75']);
    }

    /** What is somebody else's does not exist, a closed project is only read, and a tender has no store. */
    public function test_the_reserve_of_a_foreign_or_closed_project_is_not_changed(): void
    {
        $this->bring($this->cement, '100');
        $this->bring($this->roof, '100');
        $this->decide($line = $this->askFor($this->one, '40'), '40')->assertSessionHasNoErrors();
        $form = ['kept' => ['company' => [$this->one->id => '10']], 'version' => $this->switchTo('manager')->versionOf($page = $this->reservePage()), 'form_key' => $this->key()];
        $rows = StockReserve::count();
        $isMissing = function (string $url) use ($form) {
            $this->get($url)->assertNotFound();
            $this->post($url, $form)->assertNotFound();
        };
        $this->switchTo($stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director)));
        $isMissing($page);
        $this->post(route('stock.release', $line->id), ['reason' => 'x'])->assertNotFound();
        $own = $this->makeProject('Bağça');
        $own->members()->attach($stranger);
        $isMissing(route('stock.reserve', [$own->id, $this->cement->ref()]));
        // Nobody has to put aside for a building what is its own already.
        $this->switchTo('manager');
        $isMissing($this->reservePage($this->roof));
        $tender = $this->tender();
        $isMissing(route('stock.reserve', [$tender->id, $this->line('7', '10', 'UM', project: $tender)->ref()]));
        // Nothing is kept for a request before it is sent.
        $draft = $this->askFor($this->two, '5', ['excess_reason' => 'x']);
        $draft->request->update(['status' => 'draft']);
        $this->letGo($draft)->assertNotFound();

        Project::whereKey($this->project->id)->update(['status' => 'closed']);
        $home = route('projects.show', $this->project->id);
        $this->switchTo('storekeeper')->get($page)->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
        $this->post($page, $form)->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
        $this->letGo($line)->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
        $seen = $this->get(route('stock.item', [$this->project->id, $this->cement->ref()]))->assertOk()->assertDontSee('Binalara ayır')->assertDontSee('Sərbəst burax')->assertDontSee('Sahəyə ver');
        $this->assertStringContainsString('Anbarda 100 kisə Binalara ayrılıb 40 kisə Sərbəst 60 kisə', $this->said($seen));
        $this->assertSame($rows, StockReserve::count());
    }
}
