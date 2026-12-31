<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\ReceiptLine;
use App\Models\Supplier;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 2a: suppliers and requests for material. */
class RequestsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    public function test_supplier_is_saved_and_found(): void
    {
        $this->switchTo('buyer')->post(route('suppliers.store'), ['name' => '', 'payment_days' => 'otuz'])->assertSessionHasErrors(['name', 'payment_days']);
        $this->post(route('suppliers.store'), ['name' => 'Örtük MMC', 'voen' => '1234567891', 'categories' => 'dam örtüyü', 'payment_days' => '30', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $supplier = Supplier::where('name', 'Örtük MMC')->sole();
        $this->get(route('suppliers.show', $supplier->id))->assertOk()->assertSee('30 gün')->assertSee('1234567891');
        $this->assertSame(['Örtük MMC'], $this->get(route('suppliers', ['q' => 'ORTUK']))->viewData('suppliers')->pluck('name')->all());
        $this->assertDatabaseHas('log_entries', ['text' => 'Təchizatçı saxlanıldı: Örtük MMC']);
    }

    public function test_simultaneous_change_of_a_supplier_is_noticed(): void
    {
        $this->switchTo('buyer');
        $seen = $this->version(route('suppliers.edit', $this->supplier->id));
        $this->switchTo('director')->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal MMC', 'phone' => '050', 'version' => $seen])->assertSessionHasNoErrors();
        $url = route('suppliers.edit', $this->supplier->id);
        $this->switchTo('buyer')->from($url)->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal ASC', 'version' => $seen])->assertSessionHasErrors('project');
        $this->assertSame(['Metal MMC', '050'], [$this->supplier->fresh()->name, $this->supplier->fresh()->phone]);
        // What was typed is still in the form, and the second attempt is a conscious one.
        $page = $this->from($url)->followingRedirects()->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal ASC', 'version' => $seen])
            ->assertSee('başqa əməkdaş')->assertSee('value="Metal ASC"', false)->getContent();
        $this->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal ASC', 'version' => $this->versionIn($page)])->assertSessionHasNoErrors();
        $this->assertSame('Metal ASC', $this->supplier->fresh()->name);
    }

    private function version(string $url): string
    {
        return $this->versionIn($this->get($url)->assertOk()->getContent());
    }

    private function versionIn(string $html): string
    {
        $this->assertSame(1, preg_match('/name="version" value="([0-9a-f]+)"/', $html, $found));

        return $found[1];
    }

    public function test_need_example_from_the_specification(): void
    {
        // Plan 500, used 150, on hand 50, on the way 200: 350 are left to provide for, buy 100.
        $item = $this->line('14', '500');
        $this->bring($item, '200');
        $this->move($item, 'ver', '150')->assertSessionHasNoErrors();
        $this->useOnSite($item, '150');
        $this->ordered($item, '200');
        $need = $this->need($item);
        $this->assertNumbers(['500', '150', '350', '50', '200', '100'], [$need->plan, $need->used, $need->left(), $need->onHand, $need->onWay, $need->toBuy()]);
        foreach (['foreman' => route('requests.create', [$this->project->id, 'movqe' => $item->ref()]), 'buyer' => route('stock.item', [$this->project->id, $item->ref()])] as $role => $url) {
            $this->switchTo($role)->get($url)->assertOk()
                ->assertSeeInOrder(['Smeta üzrə', '500 m²', 'İstifadə olunub', '150 m²', 'Qalan ehtiyac', '350 m²', 'Mövcuddur', '50 m²', 'Yoldadır', '200 m²', 'Artıq sifarişlərdə', '0 m²', 'Alınmalıdır', '100 m²']);
        }
    }

    public function test_remaining_need_is_never_below_zero(): void
    {
        $item = $this->line('14', '100');
        $this->bring($item, '130');
        $this->move($item, 'ver', '120')->assertSessionHasNoErrors();
        $this->useOnSite($item, '120');
        $this->assertStringContainsString('İstifadə olunub 120 m² Qalan ehtiyac 0 m² Mövcuddur 10 m²', $this->said($this->get(route('stock.item', [$this->project->id, $item->ref()]))));
        // Of a material outside the estimate nobody has said how much is needed.
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $item->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Bərkitmə', 'user_id' => $this->people['pricer']->id]);
        $this->bring($extra, '10');
        $this->assertNull($this->need($extra)->left());
        $this->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertOk()->assertDontSee('Qalan ehtiyac');
    }

    public function test_surplus_is_called_a_surplus(): void
    {
        $item = $this->line('14', '100');
        $this->bring($item, '130');
        $this->assertNumbers(['-30'], [$this->need($item)->toBuy()]);
        $this->switchTo('foreman')->get(route('requests.create', [$this->project->id, 'movqe' => $item->ref()]))->assertSeeInOrder(['Artıqdır', '30 m²'])->assertDontSee('Alınmalıdır');
    }

    /** Whoever needs more of a material has to know when the rest comes. From whom it comes is said to those who deal with suppliers. */
    public function test_what_is_on_its_way_says_when_it_comes_and_from_whom(): void
    {
        $this->travelTo('2027-02-24 10:00');
        [$item, $other] = [$this->line('14', '500'), $this->line('15', '500')];
        $order = $this->buy([[$this->decided($item, '200'), '200', '12']], ['expected_on' => '2027-03-05']);
        $this->buy([[$this->decided($other, '70'), '70', '12']], ['expected_on' => '2027-03-04']);
        $form = route('requests.create', [$this->project->id, 'movqe' => $item->ref()]);
        [$receipt, $draft] = array_map(fn (string $who) => route('receipts.line', [$this->startReceipt(null, who: $who)->id, 'movqe' => $item->ref()]), ['storekeeper', 'estimator']);
        $page = route('stock.item', [$this->project->id, $item->ref()]);
        foreach ([['manager', $form], ['buyer', $form], ['storekeeper', $receipt], ['finance', $page], ['director', $page]] as [$who, $url]) {
            $answer = $this->switchTo($who)->get($url)->assertOk()->assertSee(route('orders.show', $order->id))->assertDontSee('04.03.2027')->assertDontSee('gecikir');
            $this->assertStringContainsString('05.03.2027: 200 m², Metal MMC', $this->said($answer), "{$who}, {$url}");
        }
        foreach ([['foreman', $form], ['foreman', $page], ['estimator', $draft], ['estimator', $page]] as [$who, $url]) {
            $answer = $this->switchTo($who)->get($url)->assertOk()->assertDontSee('Metal MMC')->assertDontSee(route('orders.show', $order->id));
            $this->assertStringContainsString('05.03.2027: 200 m²', $this->said($answer), "{$who}, {$url}");
        }
        // The drawings need more, and somebody has decided that the company provides it. Then the need is counted together with all that this material is there for, and the day stays.
        $this->volume($this->drawing(), $item, '600');
        $this->decideGap($this->gap($item), 'included', ['cost' => '1200'], 'director')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Cizgi üzrə əlavə 100 m²', $told = $this->said($this->switchTo('manager')->get($form)));
        $this->assertStringContainsString('05.03.2027: 200 m², Metal MMC', $told);
        // What has come is not on its way any more, and then nothing is said about it.
        $this->receive($order, '150');
        $this->assertStringContainsString('05.03.2027: 50 m², Metal MMC', $this->said($this->switchTo('manager')->get($form)));
        $this->receive($order, '50');
        $this->switchTo('manager')->get($form)->assertOk()->assertDontSee('05.03.2027');
    }

    public function test_orders_on_their_way_stand_by_the_day_and_the_late_ones_are_named(): void
    {
        $this->travelTo('2027-02-24 10:00');
        $item = $this->line('14', '1000');
        $other = Supplier::create(['name' => 'Örtük MMC']);
        $form = route('requests.create', [$this->project->id, 'movqe' => $item->ref()]);
        $order = fn (string $quantity, ?string $day, array $more = []) => $this->buy([[$this->decided($item, $quantity, ['excess_reason' => 'Bir də lazımdır']), $quantity, '12']], ['expected_on' => $day, ...$more]);
        $order('30', null);
        $this->assertStringContainsString('Günü yazılmayıb: 30 m², Metal MMC', $this->said($this->switchTo('manager')->get($form)));
        $order('20', '2027-03-12', ['supplier_id' => $other->id]);
        $order('10', '2027-02-23');
        $page = $this->said($this->switchTo('manager')->get($form)->assertSeeInOrder(['23.02.2027: 10 m², Metal MMC</a><span class="loss">, gecikir</span>', '12.03.2027: 20 m², Örtük MMC', 'Günü yazılmayıb: 30 m²'], false)->assertDontSee('və daha'));
        $this->assertSame(1, substr_count($page, 'gecikir'));
        // One lorry brings all that an order has of it, whoever has asked for it. The day that is today is not over yet.
        $this->buy(array_map(fn (string $quantity) => [$this->decided($item, $quantity, ['excess_reason' => 'Bir də lazımdır']), $quantity, '12'], ['40', '5']), ['expected_on' => '2027-02-24']);
        $order('50', '2027-05-01');
        $page = $this->said($this->switchTo('manager')->get($form)->assertSeeInOrder(['23.02.2027: 10 m²', 'gecikir', '24.02.2027: 45 m², Metal MMC', '12.03.2027: 20 m², Örtük MMC', 'və daha 2 sifariş'])->assertDontSee('01.05.2027')->assertDontSee('Günü yazılmayıb'));
        $this->assertSame([1, true], [substr_count($page, 'gecikir'), str_contains($page, 'Yoldadır 155 m²')]);
    }

    public function test_request_over_the_need_wants_a_reason(): void
    {
        $item = $this->line('14', '100');
        $url = route('requests.create', [$this->project->id, 'movqe' => $item->ref()]);
        $this->switchTo('foreman')->get($url)->assertDontSee('excess_reason', false);
        $this->from($url)->followingRedirects()->post(route('requests.create', $this->project->id), $this->requestForm($item, '120'))->assertOk()
            ->assertSee('Alınmalıdır: 100 m², siz 120 m² yazmısınız')->assertSee('value="120"', false)->assertSee('name="excess_reason"', false);
        $this->assertDatabaseCount('material_requests', 0);
        $this->ask($item, '120', ['excess_reason' => 'Kəsik itkisi'], send: false);
        $this->ask($this->line('15', '100'), '100');
    }

    public function test_repeated_request_wants_a_reason(): void
    {
        $item = $this->line('14', '100');
        $first = $this->ask($item, '30');
        $this->assertNumbers(['30'], [$this->need($item)->requested]);
        $this->get(route('requests.create', [$this->project->id, 'movqe' => $item->ref()]))->assertSee('Bu material artıq sifarişdə var');
        $this->post(route('requests.create', $this->project->id), $this->requestForm($item, '10'))->assertSessionHasErrors('excess_reason');
        $second = $this->ask($item, '10', ['excess_reason' => 'İkinci mərtəbə üçün'], send: false);
        // The same material twice in one request is a repetition too.
        $other = $this->line('15', '100');
        $this->post(route('requests.line', $second->request_id), $this->requestForm($other, '10'))->assertSessionHasNoErrors();
        $this->post(route('requests.line', $second->request_id), $this->requestForm($other, '10'))->assertSessionHasErrors('excess_reason');
        $this->assertSame([1, 2], [$first->request->number, $second->request->number]);
    }

    public function test_request_is_checked_again_when_it_is_sent(): void
    {
        [$item, $other] = [$this->line('14', '100'), $this->line('15', '100')];
        // Two people write the same down at the same time: neither draft knows of the other.
        $first = $this->ask($item, '100', send: false);
        $this->switchTo('manager')->post(route('requests.create', $this->project->id), $this->requestForm($item, '100'))->assertSessionHasNoErrors();
        $second = MaterialRequestLine::latest('id')->first();
        $this->post(route('requests.line', $second->request_id), $this->requestForm($other, '100'))->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('requests.send', $first->request_id))->assertSessionHasNoErrors();

        [$page, $send, $box] = [route('requests.show', $second->request_id), route('requests.send', $second->request_id), "reasons[{$second->id}]"];
        $this->switchTo('manager')->get($page)->assertDontSee($box, false);
        $this->from($page)->post($send)->assertRedirect($page)->assertSessionHasErrors(["reasons.{$second->id}" => 'Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.']);
        $this->assertCount(1, session('errors')->all());
        $this->from($page)->followingRedirects()->post($send)->assertSee($box, false)->assertSee('Bu material artıq sifarişdə var');
        $this->assertSame(['draft', null], [$second->request->fresh()->status, $second->fresh()->excess_reason]);
        $this->post($send, ['reasons' => [$second->id => 'İkinci mərtəbə üçün']])->assertSessionHasNoErrors();
        $this->assertSame(['sent', 'İkinci mərtəbə üçün'], [$second->request->fresh()->status, $second->fresh()->excess_reason]);
    }

    public function test_draft_belongs_to_its_author(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '30', send: false);
        $this->assertNumbers(['0'], [$this->need($item)->requested]);
        $this->get(route('requests.show', $line->request_id))->assertOk()->assertSee('Qaralama')->assertSee('Sifarişi göndər');
        foreach (['director', 'manager', 'buyer', 'storekeeper'] as $role) {
            $this->switchTo($role)->get(route('requests.show', $line->request_id))->assertNotFound();
            $this->get(route('requests', $this->project->id))->assertDontSee('Sifariş № 1');
        }
        $this->switchTo('director')->post(route('requests.send', $line->request_id))->assertNotFound();
        $this->switchTo('foreman')->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        $this->assertSame('sent', $line->request->fresh()->status);
        $this->switchTo('buyer')->get(route('requests.show', $line->request_id))->assertOk();
        $this->get(route('purchases'))->assertSee('B01-014')->assertSee('30 m²');
        $this->assertDatabaseHas('log_entries', ['text' => 'Material sifarişi № 1 göndərildi', 'project_id' => $this->project->id]);
    }

    public function test_empty_request_is_not_sent(): void
    {
        $line = $this->ask($this->line('14', '100'), '30', send: false);
        $this->delete(route('requests.remove', [$line->request_id, $line->id]))->assertSessionHasNoErrors();
        $this->post(route('requests.send', $line->request_id))->assertSessionHasErrors('project');
        $this->assertSame('draft', MaterialRequest::sole()->status);
    }

    public function test_position_brings_its_own_name_and_unit(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '30', ['name' => 'Başqa ad', 'unit' => 'kq', 'site_id' => $this->line('1', '5', 'B02')->site_id]);
        $this->assertSame(['Dam örtüyü', 'm²', $item->site_id], [$line->item()->name, $line->item()->unit, $line->site_id]);
        $this->assertDatabaseCount('extra_materials', 0);
    }

    public function test_material_is_found_without_azerbaijani_letters(): void
    {
        $this->line('14', '100');
        $this->line('14', '100', 'B02');
        $this->line('15', '100', 'B01', ['name' => 'Sement', 'kind' => 'material']);
        $this->line('16', '100', 'B01', ['name' => 'Dam sökülməsi', 'kind' => 'work']);
        $codes = fn (array $query) => $this->get(route('requests.create', [$this->project->id, ...$query]))->assertOk()->viewData('items')->map->code()->all();
        $this->switchTo('foreman');
        $this->assertSame(['B01-014', 'B02-014', 'B01-015'], $codes([]));
        $this->assertSame(['B01-014', 'B02-014'], $codes(['q' => 'dam ortuyu']));
        $this->assertSame(['B02-014'], $codes(['q' => 'DAM ÖRTÜYÜ', 'bina' => 'B02']));
        $this->assertSame([], $codes(['q' => 'yoxdur']));
    }

    public function test_work_is_not_a_material(): void
    {
        $work = $this->line('16', '100', 'B01', ['kind' => 'work']);
        $this->switchTo('foreman')->get(route('requests.create', [$this->project->id, 'movqe' => $work->ref()]))->assertNotFound();
        $this->post(route('requests.create', $this->project->id), $this->requestForm($work, '1'))->assertNotFound();
    }

    public function test_material_outside_the_estimate_is_asked_about(): void
    {
        $main = $this->line('14', '100');
        $url = route('requests.create', $this->project->id);
        $this->switchTo('foreman')->get("{$url}?elave=1")->assertOk()->assertSee('Bu əlavə detaldır?');
        $this->get("{$url}?elave=1&esas=sec")->assertOk()->assertSee('Əsas materialı seçin')->assertSee('B01-014');
        $this->get("{$url}?elave=1&esas={$main->ref()}")->assertOk()->assertSee('Əsas material: B01-014 Dam örtüyü');
        $this->get("{$url}?elave=1&esas=yox")->assertOk()->assertSee('Ayrıca material');

        $form = ['name' => 'Bolt M8', 'unit' => 'ədəd', 'site_id' => $main->site_id, 'extra_reason' => 'Örtüyü bərkitmək üçün', 'quantity' => '200', 'needed_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->post($url, $form)->assertSessionHasErrors('esas');
        $this->post($url, ['esas' => 'yox', 'quantity' => '1', 'needed_on' => today()->format('Y-m-d'), 'form_key' => $this->key()])->assertSessionHasErrors(['name', 'unit', 'site_id', 'extra_reason']);
        $foreign = $this->line('1', '1', 'B01', [], $this->makeProject('Bağça'));
        $this->post($url, [...$form, 'esas' => 'yox', 'site_id' => $foreign->site_id])->assertSessionHasErrors('site_id');
        $this->post($url, [...$form, 'esas' => $foreign->ref()])->assertNotFound();
        $this->assertDatabaseCount('extra_materials', 0);

        $this->post($url, [...$form, 'esas' => $main->ref()])->assertSessionHasNoErrors();
        $extra = ExtraMaterial::sole();
        $this->assertSame([$main->id, 'Bolt M8', 'ədəd', null], [$extra->parent_line_id, $extra->name, $extra->unit, $extra->approved_at]);
        $this->assertSame("B01-ƏM{$extra->id}", MaterialRequestLine::sole()->item()->code());
        $this->post($url, [...$form, 'esas' => 'yox', 'name' => 'Lampa', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertNull(ExtraMaterial::latest('id')->first()->parent_line_id);
    }

    /** Under two codes one material is counted twice, bought twice and lies in two places, so every form that can describe a new one asks the same. */
    public function test_material_of_the_estimate_is_not_written_as_a_new_one(): void
    {
        $cable = $this->line('14', '500', more: ['name' => 'Kabel', 'spec' => 'VVG 3x2.5', 'unit' => 'm', 'kind' => 'material']);
        $this->line('15', '500', more: ['name' => 'Kabelin çəkilməsi', 'unit' => 'm', 'kind' => 'work']);
        $elsewhere = $this->line('14', '500', 'B02')->site_id;
        $doors = $this->doorsOfNewMaterial();
        foreach ($doors as $role => $url) {
            foreach (['KABEL', 'kabel vvg 3x2.5'] as $name) {
                $this->switchTo($role)->post($url, $this->newMaterial($name, 'm', $cable->site_id))->assertSessionHasErrors(['name' => 'Smetada belə material var: B01-014 Kabel VVG 3x2.5. Onu siyahıdan seçin. Bu başqa markadırsa, markasını da adında yazın.']);
            }
        }
        $this->assertSame(0, ExtraMaterial::count());
        // Another mark, another unit, another building and the name of a work are something else.
        foreach ([['Kabel VVG 3x6', 'm', $cable->site_id], ['Kabel', 'kq', $cable->site_id], ['Kabel', 'm', $elsewhere], ['Kabelin çəkilməsi', 'm', $cable->site_id]] as $new) {
            $this->switchTo('storekeeper')->post($doors['storekeeper'], $this->newMaterial(...$new))->assertSessionHas('success');
        }
        $this->assertSame(4, ExtraMaterial::count());
    }

    public function test_material_that_somebody_has_written_already_is_not_written_again(): void
    {
        $site = $this->line('14', '500')->site_id;
        $doors = $this->doorsOfNewMaterial();
        $this->switchTo('foreman')->post($doors['foreman'], $form = $this->newMaterial('Taxta', 'm³', $site))->assertSessionHas('success');
        $request = MaterialRequest::sole();
        $code = ExtraMaterial::sole()->code();
        // The second press is no second material, and says so.
        $this->post($doors['foreman'], $form)->assertSessionHas('success', 'Bu material artıq əlavə edilib, təkrar yazılmadı.');
        $this->post($doors['foreman'], $this->newMaterial('taxta', 'm3', $site))->assertSessionHasErrors(['name' => "Bu material siyahıda artıq var: {$code} Taxta, m³. Onu siyahıdan seçin."]);
        $this->post(route('requests.send', $request->id))->assertSessionHas('success');
        foreach ($doors as $role => $url) {
            $this->switchTo($role)->post($url, $this->newMaterial('TAXTA', 'm³', $site))->assertSessionHasErrors(['name' => "Bu material siyahıda artıq var: {$code} Taxta, m³. Onu siyahıdan seçin."]);
        }
        $this->assertSame(1, ExtraMaterial::count());
        $this->switchTo('buyer')->post($doors['foreman'], $this->newMaterial('Taxta', 'ədəd', $site))->assertSessionHas('success');
        // What was taken back is over.
        $this->switchTo('foreman')->post(route('requests.cancel', $request->id), ['reason' => 'Səhv yazmışam'])->assertSessionHas('success');
        $this->switchTo('storekeeper')->post($doors['storekeeper'], $this->newMaterial('Taxta', 'm³', $site))->assertSessionHas('success');
        // A draft counts for its author, and nobody else hears of it.
        $this->post($doors['storekeeper'], $this->newMaterial('Taxta', 'm³', $site))->assertSessionHasErrors('name');
        $this->switchTo('foreman')->post($doors['foreman'], $this->newMaterial('Taxta', 'm³', $site))->assertSessionHas('success');
        $this->assertSame(4, ExtraMaterial::count());
    }

    /** @return array<string, string> by role, where it can describe a material that the estimate does not have */
    private function doorsOfNewMaterial(): array
    {
        return [
            'foreman' => route('requests.create', $this->project->id), 'storekeeper' => route('receipts.line', $this->startReceipt(null)->id),
            'finance' => route('invoices.line', [$this->invoice([], ['total' => '50'], post: false)->id, $this->project->id]), 'buyer' => route('approvals.create', $this->project->id),
        ];
    }

    private function newMaterial(string $name, string $unit, int $site): array
    {
        return ['esas' => 'yox', 'name' => $name, 'unit' => $unit, 'site_id' => $site, 'extra_reason' => 'Nasos üçün', 'quantity' => '40', 'price' => '1', 'needed_on' => today()->format('Y-m-d'), 'decide_by' => today()->addDays(7)->format('Y-m-d'), 'form_key' => $this->key()];
    }

    /** Whoever has to decide about it reads first why it is needed and what it belongs to, and the answer stays there after the estimator has confirmed it. */
    public function test_reason_of_a_material_outside_the_estimate_stays_in_sight(): void
    {
        $main = $this->line('14', '100');
        $form = ['unit' => 'ədəd', 'site_id' => $main->site_id, 'quantity' => '20', 'needed_on' => today()->addDay()->format('Y-m-d')];
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), [...$form, 'esas' => $main->ref(), 'name' => 'Vint', 'extra_reason' => 'Örtüyü bərkitmək üçün', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $request = MaterialRequest::sole();
        $this->post(route('requests.line', $request->id), [...$form, 'esas' => 'yox', 'name' => 'Generator', 'extra_reason' => 'İşıq kəsilir', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->post(route('requests.send', $request->id))->assertSessionHas('success');
        $said = ['Səbəb: Örtüyü bərkitmək üçün Əsas material: B01-014 Dam örtüyü. Yazdı: Foreman', 'Səbəb: İşıq kəsilir Ayrıca material. Yazdı: Foreman'];
        $page = fn (string $role, string $name, mixed $of = []) => $this->said($this->switchTo($role)->get(route($name, $of))->assertOk());
        foreach ([false, true] as $isConfirmed) {
            foreach (ExtraMaterial::orderBy('id')->get() as $index => $extra) {
                $this->assertStringContainsString($said[$index], $page('buyer', 'purchases'));
                if ($isConfirmed) {
                    $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHas('success');
                }
                foreach (['director', 'manager', 'foreman', 'buyer', 'estimator', 'storekeeper'] as $role) {
                    $this->assertStringContainsString($said[$index], $page($role, 'stock.item', [$this->project->id, $extra->ref()]), $role);
                }
            }
        }
        // In a list a part is told from a material of its own.
        $list = $page('manager', 'requests.show', $request->id);
        $this->assertStringContainsString('Vint Smetadan kənar material, əlavə detal 20 ədəd', $list);
        $this->assertStringContainsString('Generator Smetadan kənar material 20 ədəd', $list);
    }

    /** Asked for on the site, ordered and brought in parts: the estimator confirms a figure and not a name, and the budget has nothing for it. */
    public function test_record_of_a_material_outside_the_estimate_says_how_much_it_is_and_what_it_costs(): void
    {
        $site = $this->line('14', '500')->site_id;
        $this->project->members()->attach($this->person('rauf', [Role::Estimator]));
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), [...$this->newMaterial('Kabel', 'm', $site), 'quantity' => '300'])->assertSessionHas('success');
        [$cable, $request] = [ExtraMaterial::with('site')->sole(), MaterialRequest::sole()];
        $record = function (string $who, string $page = 'stock') use ($cable): string {
            $said = $this->said($this->switchTo($who)->get($page === 'purchases' ? route($page) : route($page, [$this->project->id, ...$page === 'stock.item' ? [$cable->ref()] : []]))->assertOk());
            $this->assertStringContainsString('Səbəb: Nasos üçün Ayrıca material. Yazdı: Foreman', $said);

            return explode('Yazdı: Foreman', $said, 2)[1];
        };
        // A draft is nobody's business yet: its author reads the reason and nothing that others would have to do.
        $this->assertStringNotContainsString('İstənilib', $record('foreman', 'stock.item'));

        $this->post(route('requests.send', $request->id))->assertSessionHas('success');
        $this->assertStringStartsWith(' İstənilib: 300 m Büdcədə yoxdur, qiyməti məlum deyil Məsul: Estimator, Rauf', $record('director'));
        $this->assertStringStartsWith(' İstənilib: 300 m Məsul: Estimator, Rauf', $record('buyer', 'purchases'));
        $this->assertStringStartsWith(' İstənilib: 300 m Büdcədə yoxdur, qiyməti məlum deyil Məsul:', $record('director', 'purchases'));
        // What somebody has taken back nobody asks for any more.
        $this->ask($cable, '40', ['excess_reason' => 'Bir də lazımdır']);
        $this->assertStringStartsWith(' İstənilib: 340 m ', $record('foreman'));
        $this->post(route('requests.cancel', MaterialRequest::latest('id')->value('id')), ['reason' => 'Səhv yazmışam'])->assertSessionHas('success');

        $asked = $request->lines()->sole();
        $this->decide($asked, '0')->assertSessionHasNoErrors();
        $order = $this->buy([[$asked, '200', '1.5']]);
        // 200 × 1,50, and what nobody has ordered yet has no price.
        $this->assertStringStartsWith(' İstənilib: 300 m, yoldadır: 200 m Büdcədə yoxdur, əlavə xərc: 300,00 AZN natamam: bəzi qiymətlər məlum deyil Məsul:', $record('director'));
        $this->receive($order, '150');
        $this->buy([[$asked, '100', '2']]);
        // 150 × 1,50 are here, 50 × 1,50 and 100 × 2,00 on their way.
        $all = ' İstənilib: 300 m, yoldadır: 150 m, gəlib: 150 m';
        foreach (['stock', 'stock.item'] as $page) {
            $this->assertStringStartsWith("{$all} Büdcədə yoxdur, əlavə xərc: 500,00 AZN Məsul: Estimator, Rauf", $record('director', $page), $page);
            // What it costs is for those who see purchase prices: the buyer and finance see them in the orders alone, and the estimator only with the tick.
            foreach (['estimator', 'foreman', 'buyer', 'storekeeper', 'finance'] as $who) {
                $this->assertStringStartsWith("{$all} Məsul: Estimator, Rauf", $record($who, $page), "{$who}, {$page}");
            }
        }
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->assertStringStartsWith("{$all} Büdcədə yoxdur, əlavə xərc: 500,00 AZN", $record('estimator'));

        // What goes back to the supplier is neither here nor paid for.
        $this->move($cable, 'techizatciya', '10', ['receipt_line_id' => ReceiptLine::sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->assertStringStartsWith(' İstənilib: 300 m, yoldadır: 150 m, gəlib: 140 m Büdcədə yoxdur, əlavə xərc: 485,00 AZN Məsul:', $record('director'));

        // Once somebody has confirmed it, that person answers for it.
        $this->switchTo('estimator')->post(route('extras.approve', $cable->id))->assertSessionHas('success');
        $this->assertStringContainsString('əlavə xərc: 485,00 AZN Təsdiqlədi: Estimator ', $record('director', 'stock.item'));
    }

    /** The price may stand in an invoice alone, and what the customer brings costs nothing. */
    public function test_unknown_price_of_a_material_outside_the_estimate_is_not_called_zero(): void
    {
        $site = $this->line('14', '500')->site_id;
        $new = fn (string $name) => ExtraMaterial::with('site')->findOrFail(ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $site, 'name' => $name, 'unit' => 'm', 'reason' => 'Bərkitmə', 'user_id' => $this->people['pricer']->id])->id);
        [$cable, $pipe] = [$new('Kabel'), $new('Boru')];
        $record = fn (ExtraMaterial $extra) => preg_split('/Yazdı: \\w+/', $this->said($this->switchTo('director')->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertOk()), 2)[1];
        $this->bring($cable, '200');
        $this->assertStringStartsWith(' Gəlib: 200 m Büdcədə yoxdur, qiyməti məlum deyil Məsul: Estimator', $record($cable));
        $this->bring($cable, '100', '2');
        // 100 × 2,00
        $this->assertStringStartsWith(' Gəlib: 300 m Büdcədə yoxdur, əlavə xərc: 200,00 AZN natamam: bəzi qiymətlər məlum deyil', $record($cable));
        $this->invoice([[$cable, '200', '1.50']], ['number' => 'INV-17']);
        $this->assertStringStartsWith(' Gəlib: 300 m Büdcədə yoxdur, əlavə xərc: 500,00 AZN Məsul:', $record($cable));

        $this->bring($pipe, '40', source: 'customer');
        $this->assertStringStartsWith(' Gəlib: 40 m Məsul: Estimator', $record($pipe));

        // The invoice of what is still on its way is about the same goods: 30 × 2,50 are paid once.
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), [...$this->newMaterial('Sement', 'kisə', $site), 'quantity' => '30'])->assertSessionHas('success');
        $asked = MaterialRequestLine::with('extraMaterial.site')->sole();
        $this->post(route('requests.send', $asked->request_id))->assertSessionHas('success');
        $this->decide($asked, '0')->assertSessionHasNoErrors();
        $this->buy([[$asked, '30', '2.5']]);
        $this->invoice([[$asked->extraMaterial, '30', '2.50']], ['number' => 'INV-19']);
        $this->assertStringStartsWith(' İstənilib: 30 kisə, invoysda: 30 kisə, yoldadır: 30 kisə Büdcədə yoxdur, əlavə xərc: 75,00 AZN Məsul:', $record($asked->extraMaterial));

        // Finance is the first to write about it: no request, order or receipt speaks of it yet.
        $invoice = $this->invoice([], ['total' => '136.50', 'number' => 'INV-18'], post: false);
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), [...$this->newMaterial('Qapı', 'ədəd', $site), 'quantity' => '3', 'price' => '45.5'])->assertSessionHasNoErrors();
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertStringStartsWith(' İnvoysda: 3 ədəd Büdcədə yoxdur, əlavə xərc: 136,50 AZN Məsul: Estimator', $record(ExtraMaterial::with('site')->latest('id')->first()));
    }

    /** Written down without a form. As long as no document names it, only its author knows of it. */
    private function outside(string $name, string $author = 'foreman'): ExtraMaterial
    {
        $site = $this->project->sites()->first()->id ?? $this->line('14', '500')->site_id;

        return ExtraMaterial::with('site')->findOrFail(ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $site, 'name' => $name, 'unit' => 'm', 'reason' => 'Bərkitmə', 'user_id' => $this->people[$author]->id])->id);
    }

    /** What the director reads of it between its author and whoever answers for it. */
    private function saysOfIt(string $said, ExtraMaterial $extra): void
    {
        $page = $this->said($this->switchTo('director')->get(route('stock.item', [$extra->project_id, $extra->ref()]))->assertOk());
        $this->assertMatchesRegularExpression('/Yazdı: \w+ '.preg_quote(ltrim("{$said} "), '/').'Məsul: Estimator/u', $page);
    }

    /** What has come, what was invoiced beyond that and what is on its way beyond that: every metre is paid once, whichever paper speaks of it first. */
    public function test_what_a_material_outside_the_estimate_costs_is_counted_once_and_nothing_of_it_disappears(): void
    {
        // 100 × 2,00 are owed, however much of it has come.
        $this->invoice([[$cable = $this->outside('Kabel', 'finance'), '100', '2']], ['number' => 'A-1']);
        $this->saysOfIt('İnvoysda: 100 m Büdcədə yoxdur, əlavə xərc: 200,00 AZN', $cable);
        $this->bring($cable, '40');
        $this->saysOfIt('İnvoysda: 100 m, gəlib: 40 m Büdcədə yoxdur, əlavə xərc: 200,00 AZN', $cable);
        $this->bring($cable, '60');
        $this->saysOfIt('Gəlib: 100 m Büdcədə yoxdur, əlavə xərc: 200,00 AZN', $cable);

        // The order has no price, and the invoice of the same supplier says it.
        $order = $this->ordered($pipe = $this->outside('Boru'), '100', '');
        $this->saysOfIt('İstənilib: 100 m, yoldadır: 100 m Büdcədə yoxdur, qiyməti məlum deyil', $pipe);
        $this->invoice([[$pipe, '60', '2']], ['number' => 'A-2']);
        $this->saysOfIt('İstənilib: 100 m, invoysda: 60 m, yoldadır: 100 m Büdcədə yoxdur, əlavə xərc: 120,00 AZN natamam: bəzi qiymətlər məlum deyil', $pipe);
        $this->invoice([[$pipe, '40', '2.5']], ['number' => 'A-3']);
        $this->saysOfIt('İstənilib: 100 m, invoysda: 100 m, yoldadır: 100 m Büdcədə yoxdur, əlavə xərc: 220,00 AZN', $pipe);
        // Half of it comes: 60 × 2,00 and 40 × 2,50 are still the same money.
        $this->receive($order, '50');
        $this->saysOfIt('İstənilib: 100 m, invoysda: 100 m, yoldadır: 50 m, gəlib: 50 m Büdcədə yoxdur, əlavə xərc: 220,00 AZN', $pipe);

        // An invoice for a part of the order: 30 × 3,00 of the invoice and 70 × 2,00 of the order.
        $this->ordered($rope = $this->outside('Kanat'), '100', '2');
        $this->invoice([[$rope, '30', '3']], ['number' => 'A-4']);
        $this->saysOfIt('İstənilib: 100 m, invoysda: 30 m, yoldadır: 100 m Büdcədə yoxdur, əlavə xərc: 230,00 AZN', $rope);
        // Another supplier has not written about these goods but about his own.
        $this->invoice([[$rope, '10', '5']], ['number' => 'A-5', 'supplier_id' => Supplier::create(['name' => 'Kanat MMC'])->id]);
        $this->saysOfIt('İstənilib: 100 m, invoysda: 40 m, yoldadır: 100 m Büdcədə yoxdur, əlavə xərc: 280,00 AZN', $rope);

        // What was received by mistake and turned back has never come.
        $receipt = $this->bring($wire = $this->outside('Məftil', 'pricer'), '100');
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->saysOfIt('', $wire);
        $this->invoice([[$wire, '100', '2']], ['number' => 'A-6']);
        $this->saysOfIt('İnvoysda: 100 m Büdcədə yoxdur, əlavə xərc: 200,00 AZN', $wire);
    }

    /** A request stays open when its goods come without an order, but nothing is missing that somebody still has to put a price on. */
    public function test_material_outside_the_estimate_that_has_come_without_an_order_is_not_missing(): void
    {
        $this->ask($cable = $this->outside('Kabel'), '100');
        $this->bring($cable, '70', '2');
        // 30 m are still to be bought, and nobody knows for how much.
        $this->saysOfIt('İstənilib: 100 m, gəlib: 70 m Büdcədə yoxdur, əlavə xərc: 140,00 AZN natamam: bəzi qiymətlər məlum deyil', $cable);
        $this->bring($cable, '30', '2');
        $this->saysOfIt('İstənilib: 100 m, gəlib: 100 m Büdcədə yoxdur, əlavə xərc: 200,00 AZN', $cable);

        // The customer has given all of it, so the company pays nothing.
        $this->ask($pipe = $this->outside('Boru'), '100');
        $this->bring($pipe, '40', source: 'customer');
        $this->saysOfIt('İstənilib: 100 m, gəlib: 40 m Büdcədə yoxdur, qiyməti məlum deyil', $pipe);
        $this->bring($pipe, '60', source: 'customer');
        $this->saysOfIt('İstənilib: 100 m, gəlib: 100 m', $pipe);
    }

    /** There may be many of them, in all the projects of a buyer. */
    public function test_many_materials_outside_the_estimate_are_read_in_one_go(): void
    {
        $second = $this->makeProject('Körpü');
        $second->members()->attach(array_column($this->people, 'id'));
        [$first, $sites] = [$this->project, [$this->project->id => $this->line('14', '500')->site_id, $second->id => $this->line('14', '500', project: $second)->site_id]];
        $ask = function (string $name) use ($sites): void {
            $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $this->newMaterial($name, 'm', $sites[$this->project->id]))->assertSessionHas('success');
            $this->post(route('requests.send', MaterialRequest::latest('id')->value('id')))->assertSessionHas('success');
        };
        $count = function (string $who, string $page): int {
            $url = route($page, $page === 'stock' ? [$this->project->id] : []);
            // The first visit marks the notices as read.
            $this->switchTo($who)->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        };
        foreach ([$first, $second] as $this->project) {
            array_map($ask, ['Kabel', 'Boru']);
        }
        $this->project = $first;
        $few = ['stock' => $count('director', 'stock'), 'purchases' => $count('director', 'purchases')];
        foreach ([$first, $second] as $this->project) {
            array_map($ask, ['Lampa', 'Rozetka', 'Generator']);
        }
        $this->project = $first;
        $this->assertSame($few, ['stock' => $count('director', 'stock'), 'purchases' => $count('director', 'purchases')]);
        // Where nobody confirms such a material, those answer for it who can find somebody.
        $second->members()->detach($this->people['estimator']);
        $page = $this->said($this->switchTo('buyer')->get(route('purchases'))->assertOk());
        $this->assertSame([5, 5], [substr_count($page, 'Məsul: Estimator'), substr_count($page, 'Məsul: Director')]);
    }

    /** A buyer has all projects on one page, and in each of them such a material may have come already, with a price or without, or be on its way. */
    public function test_materials_outside_the_estimate_of_twenty_projects_are_read_as_quickly_as_those_of_two(): void
    {
        $add = function (int $number): void {
            $this->project = $this->makeProject("Körpü {$number}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $this->ask($cable = $this->outside("Kabel {$number}"), '50');
            $this->bring($cable, '10', $number % 2 ? '2' : null);
            if ($number % 3 === 0) {
                $this->invoice([[$cable, '20', '3']], ['number' => "K-{$number}"]);
            }
        };
        $count = function (string $who): int {
            $this->switchTo($who)->get(route('purchases'))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('purchases'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        // One with a price and one without, and an invoice for one of them.
        array_map($add, [2, 3]);
        $few = [$count('director'), $count('buyer')];
        array_map($add, range(4, 21));
        $this->assertSame($few, [$count('director'), $count('buyer')]);
        $page = $this->said($this->switchTo('director')->get(route('purchases')));
        // 10 × 2,00 have come and 40 m are to be bought. Of the third one 20 are in the invoice at 3,00, and that is the price of the 10 that have come too.
        $this->assertStringContainsString('İstənilib: 50 m, gəlib: 10 m Büdcədə yoxdur, əlavə xərc: 20,00 AZN natamam: bəzi qiymətlər məlum deyil', $page);
        $this->assertStringContainsString('İstənilib: 50 m, invoysda: 20 m, gəlib: 10 m Büdcədə yoxdur, əlavə xərc: 60,00 AZN natamam: bəzi qiymətlər məlum deyil', $page);
    }

    /** Whoever has looked for a material in vain has typed its name already. */
    public function test_word_that_was_looked_for_is_the_name_of_the_new_material(): void
    {
        $this->line('14', '100');
        $follow = function (string $url, string $text): string {
            $this->assertSame(1, preg_match('/href="([^"]+)"[^>]*>(?:<[^>]+>)*'.$text.'/u', $this->get($url)->assertOk()->getContent(), $link), $text);

            return html_entity_decode($link[1]);
        };
        [$receipt, $typed] = [$this->startReceipt(null), ['id="name"', 'value="Taxta 50x150 &quot;A&quot;"', 'Ölçü vahidi']];
        foreach (['foreman' => route('requests.create', $this->project->id), 'storekeeper' => route('receipts.line', $receipt->id)] as $role => $url) {
            $this->switchTo($role);
            $question = $follow("{$url}?".http_build_query(['q' => 'Taxta 50x150 "A"']), 'Smetada yoxdur, yeni material');
            $this->get($follow($question, 'Xeyr, ayrıca materialdır'))->assertOk()->assertSeeInOrder($typed, false);
            // The main material has another name. This one goes along while it is looked for.
            $list = $follow($question, 'Bəli, əsas materialı seçim');
            $this->get($list)->assertSee('name="q" value=""', false)->assertSee('name="ad" value="Taxta 50x150 &quot;A&quot;"', false);
            $this->get($follow($list, 'B01-014'))->assertOk()->assertSee('Əsas material: B01-014 Dam örtüyü')->assertSeeInOrder($typed, false);
            $this->assertSame("{$url}?elave=1", $follow($url, 'Smetada yoxdur, yeni material'));
        }
    }

    public function test_new_material_shows_every_mistake_at_once(): void
    {
        $url = route('requests.create', $this->project->id);
        $this->line('14', '100');
        $page = "{$url}?elave=1&esas=yox";
        $this->switchTo('foreman')->from($page)->post($url, ['esas' => 'yox', 'name' => ' ', 'quantity' => 'abc', 'form_key' => $this->key()])->assertRedirect($page)
            ->assertSessionHasErrors(['name', 'unit', 'site_id', 'extra_reason', 'quantity', 'needed_on']);
        // The cursor goes to the first of them, as they stand on the page.
        $this->assertSame('name', session('errors')->keys()[0]);
    }

    public function test_line_leaves_only_a_draft(): void
    {
        $url = route('requests.create', $this->project->id);
        $form = ['esas' => 'yox', 'name' => 'Lampa', 'unit' => 'ədəd', 'site_id' => $this->line('14', '100')->site_id, 'extra_reason' => 'x', 'quantity' => '2', 'needed_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), 'photo' => $this->picture()];
        $this->switchTo('foreman')->post($url, $form)->assertSessionHasNoErrors();
        $line = MaterialRequestLine::sole();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->delete(route('requests.remove', [$line->request_id, $line->id]))->assertSessionHasNoErrors();
        // Nothing of it stays behind: neither the photo nor the material it introduced.
        $this->assertSame([0, 0, 0, []], [MaterialRequestLine::count(), Attachment::count(), ExtraMaterial::count(), Storage::disk('local')->allFiles()]);

        $sent = $this->ask($this->line('15', '100'), '10');
        $this->delete(route('requests.remove', [$sent->request_id, $sent->id]))->assertSessionHasErrors('project');
        $this->post(route('requests.line', $sent->request_id), $this->requestForm($this->line('17', '100'), '10'))->assertSessionHasErrors('quantity');
        $this->get(route('requests.line', $sent->request_id))->assertRedirect(route('requests.show', $sent->request_id));
        $this->assertSame(1, MaterialRequestLine::count());
    }

    /** Until it is sent, nobody but its author knows of it. Empty or not, it does not stand in the list for ever. */
    public function test_draft_is_thrown_away_as_a_whole(): void
    {
        $item = $this->line('14', '100');
        $line = $this->ask($item, '10', ['photo' => $this->picture()], send: false);
        [$page, $list] = [route('requests.show', $line->request_id), route('requests', $this->project->id)];
        $lamp = ['esas' => 'yox', 'name' => 'Lampa', 'unit' => 'ədəd', 'site_id' => $item->site_id, 'extra_reason' => 'x'];
        $this->post(route('requests.line', $line->request_id), [...$this->requestForm($item, '2'), 'movqe' => null, ...$lamp])->assertSessionHasNoErrors();
        $this->assertSame([2, 1, 1], [MaterialRequestLine::count(), ExtraMaterial::count(), Attachment::count()]);
        $drop = fn (MaterialRequestLine $line) => $this->delete(route('requests.drop', [$this->project->id, $line->request_id]));
        $this->switchTo('manager');
        $drop($line)->assertNotFound();
        $this->switchTo('foreman')->get($page)->assertSee('Qaralamanı sil')->assertSee('Bəli, sil');
        // A second press finds nothing, and that is just what was asked for.
        foreach (range(1, 2) as $press) {
            $drop($line)->assertRedirect($list)->assertSessionHas('success', 'Qaralama silindi.');
            $this->assertSame([0, 0, 0, 0, []], [MaterialRequest::count(), MaterialRequestLine::count(), ExtraMaterial::count(), Attachment::count(), Storage::disk('local')->allFiles()]);
        }
        // Without its last line a draft can still go away.
        $line = $this->ask($item, '10', send: false);
        $this->delete(route('requests.remove', [$line->request_id, $line->id]));
        $this->get(route('requests.show', $line->request_id))->assertSee('Sifariş boşdur.')->assertSee('Qaralamanı sil');
        $drop($line)->assertSessionHas('success');
        // What others have read is cancelled with a reason.
        $sent = $this->ask($item, '10');
        $this->get(route('requests.show', $sent->request_id))->assertDontSee('Qaralamanı sil');
        $drop($sent)->assertSessionHasErrors(['project' => 'Bu sifariş artıq göndərilib. Onu səbəb yazaraq ləğv edin.']);
        $this->assertSame([1, 1], [MaterialRequest::count(), MaterialRequestLine::count()]);
    }

    /** Nothing can be written in a closed project, so no button offers it. */
    public function test_the_draft_of_a_closed_project_has_no_buttons(): void
    {
        $line = $this->ask($this->line('14', '100'), '10', send: false);
        [$page, $remove] = [route('requests.show', $line->request_id), route('requests.remove', [$line->request_id, $line->id])];
        $this->get($page)->assertSee($remove)->assertSee('Qaralamanı sil');
        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('foreman')->get($page)->assertOk()->assertSee('Dam örtüyü')->assertDontSee($remove)->assertDontSee('Qaralamanı sil');
    }

    public function test_photo_is_judged_by_its_content(): void
    {
        $item = $this->line('14', '100');
        $url = route('requests.create', $this->project->id);
        $this->switchTo('foreman')->post($url, $this->requestForm($item, '1', ['photo' => $this->upload('foto.jpg', '<?php echo 1;')]))->assertSessionHasErrors('photo');
        $this->post($url, $this->requestForm($item, '1', ['photo' => $this->upload('foto.jpg', str_repeat('x', 10 * 1024 * 1024 + 1024))]))->assertSessionHasErrors('photo');
        $this->assertDatabaseCount('material_request_lines', 0);

        $line = $this->ask($item, '1', ['photo' => $this->picture('dam <b>.php.jpg')], send: false);
        $photo = $line->attachments->sole();
        $this->assertMatchesRegularExpression('#^attachments/L-001/request_line/\d{4}-\d{2}/[A-Za-z0-9]{40}\.jpg$#', $photo->path);
        $this->assertFalse($photo->fresh()->visible_to_customer);
        $answer = $this->get(route('files.show', $photo->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('sandbox', $answer->headers->get('Content-Security-Policy'));
        $this->get(route('requests.show', $line->request_id))->assertSee('dam &lt;b&gt;.php.jpg', false);
        // While the request is a draft, its photo is as private as the request.
        $this->switchTo('director')->get(route('files.show', $photo->id))->assertNotFound();
        $this->switchTo('foreman')->post(route('requests.send', $line->request_id));
        $this->switchTo('director')->get(route('files.show', $photo->id))->assertOk();
        foreach (['finance', 'customer', 'admin'] as $role) {
            $this->switchTo($role)->get(route('files.show', $photo->id))->assertNotFound();
        }
    }

    public function test_request_is_cancelled_with_a_reason(): void
    {
        $line = $this->ask($this->line('14', '100'), '10');
        $url = route('requests.cancel', $line->request_id);
        $this->post($url, ['reason' => ''])->assertSessionHasErrorsIn('cancel', ['reason']);
        $this->switchTo('storekeeper')->post($url, ['reason' => 'x'])->assertForbidden();
        $this->switchTo('manager')->post($url, ['reason' => 'Layihə dəyişib'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'cancelled', 'Layihə dəyişib'], [$line->request->fresh()->status, $line->fresh()->status, $line->fresh()->cancel_reason]);
        $this->assertNumbers(['0'], [$this->need($line->item())->requested]);
        $this->switchTo('buyer')->get(route('purchases'))->assertDontSee('B01-014');
        $this->post($url, ['reason' => 'x'])->assertSessionHasErrors('project');
        $this->assertTrue(LogEntry::where('text', 'like', 'Material sifarişi № 1 ləğv edildi: Layihə dəyişib')->exists());
    }

    /** The browser never fills a file box again, so the page has to ask for the photo once more. */
    public function test_photo_is_asked_for_again_when_the_form_comes_back(): void
    {
        $item = $this->line('14', '100');
        $page = route('requests.create', [$this->project->id, 'movqe' => $item->ref()]);
        $form = $this->requestForm($item, '120');
        $this->switchTo('foreman')->get($page)->assertDontSee('yenidən seçin');
        $this->from($page)->followingRedirects()->post(route('requests.create', $this->project->id), [...$form, 'photo' => $this->picture()])
            ->assertSee('Alınmalıdır: 100 m²')->assertSee('Fayl seçmişdinizsə, onu yenidən seçin.');
        $this->post(route('requests.create', $this->project->id), [...$form, 'excess_reason' => 'Kəsik üçün', 'photo' => $this->picture()])->assertSessionHasNoErrors();
        $this->assertSame(1, MaterialRequestLine::sole()->attachments()->count());
    }

    public function test_foreman_cancels_only_own_requests(): void
    {
        $line = $this->ask($this->line('14', '100'), '10');
        $other = $this->person('ikinci', [\App\Support\Role::Foreman]);
        $this->project->members()->attach($other);
        $this->switchTo($other)->get(route('requests.show', $line->request_id))->assertOk()->assertDontSee('Sifarişi ləğv et');
        $this->post(route('requests.cancel', $line->request_id), ['reason' => 'x'])->assertForbidden();
        $this->switchTo('foreman')->post(route('requests.cancel', $line->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
    }

    public function test_every_line_has_its_own_status(): void
    {
        $first = $this->ask($this->line('14', '100'), '10', send: false);
        $this->post(route('requests.line', $first->request_id), $this->requestForm($this->line('15', '100'), '20'))->assertSessionHasNoErrors();
        $this->post(route('requests.send', $first->request_id));
        $second = MaterialRequestLine::latest('id')->first();
        $this->switchTo('buyer')->post(route('requests.cancel', [$first->request_id, $first->id]), ['reason' => 'Anbarda var'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'waiting', 'sent'], [$first->fresh()->status, $second->fresh()->status, $first->request->fresh()->status]);
        $this->bring($second->item(), '20');
        $this->decide($second, '20')->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'done', 'done'], [$first->fresh()->status, $second->fresh()->status, $first->request->fresh()->status]);
    }

    public function test_second_press_makes_no_second_request(): void
    {
        $form = $this->requestForm($this->line('14', '100'), '30');
        $this->switchTo('foreman');
        foreach (range(1, 2) as $_) {
            $this->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors()->assertRedirect(route('requests.show', MaterialRequest::sole()->id));
        }
        $this->assertSame([1, 1], [MaterialRequest::count(), MaterialRequestLine::count()]);
        foreach (range(1, 2) as $_) {
            $this->post(route('requests.send', MaterialRequest::sole()->id))->assertSessionHasNoErrors();
        }
        $this->assertSame(1, LogEntry::where('text', 'Material sifarişi № 1 göndərildi')->count());
    }

    public function test_typed_numbers_are_checked(): void
    {
        $item = $this->line('14', '5000');
        $this->switchTo('foreman');
        foreach (['', '0', '-5', 'on', '1,23456', '1e3', '999999999999'] as $wrong) {
            $this->post(route('requests.create', $this->project->id), [...$this->requestForm($item, '1'), 'quantity' => $wrong])->assertSessionHasErrors('quantity');
        }
        $this->post(route('requests.create', $this->project->id), $this->requestForm($item, '1', ['needed_on' => today()->subDay()->format('Y-m-d')]))->assertSessionHasErrors('needed_on');
        $this->assertSame('1200.5000', $this->ask($item, "1\u{00A0}200,5", send: false)->quantity);
    }
}
