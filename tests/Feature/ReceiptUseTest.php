<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\ReceiptUse;
use App\Models\StockMovement;
use App\Models\StockReserve;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Supply\Handed;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Supply\Warehouse;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 17: concrete and the like never lie in the store. They are used up the moment they come, and the receipt says where. */
class ReceiptUseTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    /** General material: the whole project buys it together. */
    private EstimateLine $concrete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $this->buildings($this->project);
        $this->concrete = $this->line('1', '500', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
    }

    private function buildings(Project $project): void
    {
        $project->sites()->createMany([['code' => 'B01', 'name' => 'Bina 01'], ['code' => 'B02', 'name' => 'Bina 02']]);
    }

    private function site(string $code): int
    {
        return $this->project->sites()->where('code', $code)->value('id');
    }

    /** A draft without an order. @param array<array{EstimateLine|ExtraMaterial, string, 2?: string}> $goods position, quantity, price */
    private function waybill(array $goods, string $source = 'company'): Receipt
    {
        $receipt = $this->startReceipt(null, $source, 'pricer');
        foreach ($goods as $some) {
            $this->post(route('receipts.line', $receipt->id), ['movqe' => $some[0]->ref(), 'quantity' => $some[1], 'price' => $some[2] ?? null, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }

        return $receipt;
    }

    /** @return array<int, array<string, string>> what the browser would send from the draft as it stands on the page, by line */
    private function shown(Receipt $receipt): array
    {
        $page = new DOMDocument;
        $page->loadHTML('<?xml encoding="UTF-8">'.$this->get(route('receipts.show', $receipt->id))->assertOk()->getContent(), LIBXML_NOERROR);
        $boxes = [];
        foreach ((new DOMXPath($page))->query('//input[starts-with(@name, "lines[")]') as $box) {
            if (! in_array($box->getAttribute('type'), ['checkbox', 'radio'], true) || $box->hasAttribute('checked')) {
                preg_match('/^lines\[(\d+)\]\[(\w+)\]$/', $box->getAttribute('name'), $found);
                $boxes[(int) $found[1]][$found[2]] = $box->getAttribute('value');
            }
        }

        return $boxes;
    }

    /**
     * Opens the draft and presses one of its buttons, as a person does.
     *
     * @param  array<int, array<string, string>>  $typed  by line, what is typed anew
     * @param  bool  $looks  whether the answer is the page that comes up afterwards
     */
    private function press(Receipt $receipt, string $button = 'post', array $typed = [], array $more = [], bool $looks = false): TestResponse
    {
        $form = ['action' => $button, 'lines' => array_replace_recursive($this->shown($receipt), $typed), ...$more];
        $this->from(route('receipts.show', $receipt->id));

        return ($looks ? $this->followingRedirects() : $this)->post(route('receipts.save', $receipt->id), $form);
    }

    /** @param array<string, string> $typed by building */
    private function useUp(ReceiptLine $line, array $typed): TestResponse
    {
        return $this->post(route('receipts.uses', [$line->receipt_id, $line->id]), ['rows' => collect($typed)->mapWithKeys(fn (string $quantity, string $code) => [$this->site($code) => $quantity])->all()]);
    }

    /** From the goods to the posted receipt: 90 = 60 + 30. @param array<string, string> $typed by building */
    private function poured(array $typed, string $quantity = '90', ?PurchaseOrder $order = null, ?string $price = '80'): Receipt
    {
        $receipt = $order ? $this->startReceipt($order) : $this->waybill([[$this->concrete, $quantity, $price]]);
        $line = $receipt->lines()->sole();
        $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => $quantity]])->assertRedirect(route('receipts.uses', [$receipt->id, $line->id]));
        $this->useUp($line, $typed)->assertRedirect(route('receipts.show', $receipt->id))->assertSessionHasNoErrors();
        $this->press($receipt)->assertSessionHas('success');

        return $receipt->refresh();
    }

    /** All of it, in the building of its own position. */
    private function ticked(Receipt $receipt, array $more = []): TestResponse
    {
        return $this->press($receipt, 'post', array_fill_keys($receipt->lines()->pluck('id')->all(), ['used_up' => '1']), $more);
    }

    private function cancel(Receipt $receipt, string $reason = 'Səhv qaimə'): TestResponse
    {
        return $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => $reason]);
    }

    /** @return array<string, string> how much every building has used up, whatever of it came from a report */
    private function usedBy(EstimateLine|ExtraMaterial $item): array
    {
        $names = $this->project->sites()->pluck('code', 'id');

        return collect(Handed::ofItem($item, $this->project->id)->used())->mapWithKeys(fn ($quantity, int $site) => [$names[$site] => qty($quantity)])->sortKeys()->all();
    }

    /** What lies in the store, on the site and has been used up. */
    private function assertStock(string $stock, string $site, string $used, EstimateLine|ExtraMaterial $item): void
    {
        $now = $this->stock($item);
        $this->assertNumbers([$stock, $site, $used], [$now->at('stock'), $now->at('site'), $now->used()]);
    }

    /** The example of the customer: 100 m³ were ordered at 80, 90 have come and went into two buildings at once. */
    public function test_concrete_goes_into_two_buildings_the_moment_it_comes(): void
    {
        $order = $this->ordered($this->concrete, '100', '80', ['for_site_id' => 'none']);
        $receipt = $this->startReceipt($order);
        $receipt->update(['received_on' => today()->subDay()]);
        $line = $receipt->lines()->sole();
        $this->assertStringContainsString('Bir hissəsi və ya binalar üzrə', $this->said($this->get(route('receipts.show', $receipt->id))));
        $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => '90']])->assertRedirect($uses = route('receipts.uses', [$receipt->id, $line->id]));
        // What was typed in the draft is known here, and every building has a box.
        $page = $this->said($this->get($uses)->assertOk());
        $this->assertStringContainsString('Gəlib 90 m³', $page);
        $this->assertStringContainsString('Bina 01, m³ Bina 02, m³ Ümumi (bütün layihə üçün), m³', $page);
        $this->useUp($line, ['B01' => '60', 'B02' => '30'])->assertRedirect($draft = route('receipts.show', $receipt->id))->assertSessionHas('success');
        $this->assertStringContainsString('Bina 01, 60 m³; Bina 02, 30 m³ Dəyiş', $this->said($this->get($draft)));
        $this->press($receipt)->assertSessionHas('success', 'Qəbul təsdiqləndi. Material dərhal istifadə olunub, anbara yazılmayıb.');

        $stock = $this->stock($this->concrete);
        $this->assertNumbers(['0', '0', '90', '7200', '7200'], [$stock->at('stock'), $stock->at('site'), $stock->used(), $stock->usedValue(), $stock->boughtValue()]);
        $used = Handed::ofItem($this->concrete, $this->project->id)->used();
        $this->assertNumbers(['60', '30', '4800', '2400'], [$used[$this->site('B01')], $used[$this->site('B02')], ...array_map(fn (string $code) => $used[$this->site($code)]->multipliedBy($stock->averagePrice()), ['B01', 'B02'])]);
        $this->assertNumbers(['7200'], [(new ProjectMoney($this->project))->used()]);
        $open = Supply::arriving($this->project->id, [$this->concrete->ref()])->sole();
        $this->assertNumbers(['10', '800'], [$open->left, $open->left->multipliedBy(decimal($open->price))]);
        $this->assertSame('partial', $order->refresh()->status);
        // One document: what has come and what was used up have the same day and the same owner, and the store is never left with less than nothing.
        $this->assertSame([
            ['receipt', null, 'stock', '90.0000', null], ['use', 'stock', null, '60.0000', $this->site('B01')], ['use', 'stock', null, '30.0000', $this->site('B02')],
        ], StockMovement::orderBy('id')->get()->map(fn (StockMovement $movement) => array_values($movement->only(['kind', 'from_place', 'to_place', 'quantity', 'for_site_id'])))->all());
        $this->assertSame([[$line->id, 'company', today()->subDay()->format('Y-m-d')]], StockMovement::get()->map(fn (StockMovement $movement) => [$movement->receipt_line_id, $movement->owner, $movement->happened_on->format('Y-m-d')])->unique()->values()->all());
        $this->assertStringContainsString('dərhal istifadə olunub: UM-001 90 m³', str_replace("\u{00A0}", ' ', LogEntry::where('text', 'like', '%təsdiqləndi%')->latest('id')->value('text')));
    }

    /** The other example of the customer: 60 and 30 were typed when 90 stood there, and then somebody corrects it to 80. */
    public function test_less_than_was_used_up_is_not_posted(): void
    {
        $receipt = $this->waybill([[$this->concrete, '90', '80']]);
        $line = $receipt->lines()->sole();
        $this->useUp($line, ['B01' => '60', 'B02' => '30'])->assertSessionHasNoErrors();
        $box = "lines.{$line->id}.quantity";
        $this->press($receipt, 'post', [$line->id => ['quantity' => '80']])->assertSessionHasErrors([$box => "Gəlib: 80 m³, dərhal istifadə: 90 m³. Miqdarı və ya istifadəni düzəldin."]);
        $answer = $this->press($receipt, 'post', [$line->id => ['quantity' => '80']], looks: true)->assertSee('value="80"', false);
        $this->assertStringContainsString('Gəlib: 80 m³, dərhal istifadə: 90 m³.', $this->said($answer));
        $this->assertStringContainsString('Bina 01, 60 m³; Bina 02, 30 m³', $this->said($answer));
        // Nothing has come, but it was used up: one of the two is wrong, and only a person knows which.
        $this->press($receipt, 'post', [$line->id => ['quantity' => '']])->assertSessionHasErrors([$box => "Gəlib: 0 m³, dərhal istifadə: 90 m³. Miqdarı və ya istifadəni düzəldin."]);
        $this->assertSame([0, null, '90.0000'], [StockMovement::count(), $receipt->refresh()->posted_at, $line->refresh()->quantity]);

        $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => '80']]);
        $this->useUp($line, ['B01' => '50', 'B02' => '30'])->assertSessionHasNoErrors();
        $this->press($receipt)->assertSessionHas('success');
        $this->assertStock('0', '0', '80', $this->concrete);
        $this->assertSame(['B01' => '50', 'B02' => '30'], $this->usedBy($this->concrete));
    }

    public function test_a_tick_uses_up_all_of_it_in_its_own_building(): void
    {
        [$plaster, $bricks] = [$this->line('2', '100', 'B01', ['name' => 'Suvaq']), $this->line('3', '100', 'B02', ['name' => 'Kərpic'])];
        $receipt = $this->waybill([[$plaster, '40', '5'], [$bricks, '25', '3']]);
        [$first, $second] = $receipt->lines()->get();
        $this->assertStringContainsString('Hamısı dərhal istifadə olunub', $this->said($this->get(route('receipts.show', $receipt->id))));
        // Whatever is pressed, the tick stays as it was put, and is taken off again.
        $ticks = fn () => array_column($this->shown($receipt), 'used_up');
        $this->press($receipt, 'add', [$first->id => ['used_up' => '1'], $second->id => ['used_up' => '1']])->assertRedirect(route('receipts.line', $receipt->id));
        $this->assertSame(['1', '1'], $ticks());
        $this->press($receipt, 'keep', [$second->id => ['used_up' => '0']])->assertRedirect(route('receipts.show', $receipt->id));
        $this->assertSame(['1', '0'], $ticks());
        // Whoever wants to say how much less it was finds all of it there, and until he has said so the tick stays.
        $boxes = fn (ReceiptLine $line) => preg_match_all('/name="rows\[\d+\]"[^>]*value="([^"]*)"/', $this->get(route('receipts.uses', [$receipt->id, $line->id]))->assertOk()->getContent(), $found) ? $found[1] : [];
        $this->assertSame([['40'], ['']], [$boxes($first), $boxes($second)]);
        $this->assertSame(['1', '0'], $ticks());
        // The quantity may change after that: it is all of it, however much it is.
        $this->press($receipt, 'post', [$first->id => ['quantity' => '38']])->assertSessionHas('success', 'Qəbul təsdiqləndi. Dərhal istifadə olunan çıxılıb, qalan material anbardadır.');
        $this->assertStock('0', '0', '38', $plaster);
        $this->assertStock('25', '0', '0', $bricks);
        $this->assertNumbers(['190', '0'], [$this->stock($plaster)->usedValue(), $this->stock($bricks)->usedValue()]);
        // Only general material has to be told whose it was.
        $this->assertNull(StockMovement::where('kind', 'use')->sole()->for_site_id);
        $this->assertSame([[$first->id, $this->site('B01'), '38.0000']], ReceiptUse::get()->map(fn (ReceiptUse $use) => [$use->receipt_line_id, $use->site_id, $use->quantity])->all());
    }

    public function test_general_material_has_a_tick_only_where_one_building_stands(): void
    {
        $this->project = $this->makeProject('Bağça');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->project->sites()->create(['code' => 'B01', 'name' => 'Bina 01']);
        $sand = $this->line('1', '500', 'UM', ['name' => 'Qum', 'unit' => 'm³']);
        $this->ticked($this->waybill([[$sand, '30']]))->assertSessionHas('success');
        $this->assertStock('0', '0', '30', $sand);
        $this->assertSame($this->site('B01'), StockMovement::where('kind', 'use')->sole()->for_site_id);

        $receipt = $this->waybill([[$sand, '20']]);
        $line = $receipt->lines()->sole();
        $this->press($receipt, 'keep', [$line->id => ['used_up' => '1']]);
        // While the draft waited, the project has got another building. Now somebody has to say which one it was.
        $this->project->sites()->create(['code' => 'B02', 'name' => 'Bina 02']);
        $this->press($receipt)->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Layihədə bir neçə bina var. Dərhal istifadəni binalar üzrə yazın.']);
        $this->useUp($line, ['B02' => '20'])->assertSessionHasNoErrors();
        $this->press($receipt)->assertSessionHas('success');
        $this->assertSame(['B01' => '30', 'B02' => '20'], $this->usedBy($sand));

        $next = $this->waybill([[$sand, '10']]);
        $this->assertArrayNotHasKey('used_up', $this->shown($next)[$next->lines()->sole()->id]);
        $this->assertStringContainsString('Bir hissəsi və ya binalar üzrə', $this->said($this->get(route('receipts.show', $next->id))));
        $this->ticked($next)->assertSessionHasErrors("lines.{$next->lines()->sole()->id}.quantity");
        $this->assertStock('0', '0', '50', $sand);
    }

    public function test_what_was_not_used_up_lies_in_the_store(): void
    {
        $bricks = $this->line('3', '500', 'B02', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $receipt = $this->waybill([[$bricks, '100', '2']]);
        $line = $receipt->lines()->sole();
        // Its own building is known, so there is one box and nothing to choose.
        $this->assertStringContainsString('Bina 02, ədəd', $page = $this->said($this->get(route('receipts.uses', [$receipt->id, $line->id]))));
        $this->assertStringNotContainsString('Bina 01', $page);
        $this->useUp($line, ['B02' => '60,5'])->assertSessionHasNoErrors();
        // Where the building was named there is no tick any more, and the page of the uses brings back what was typed.
        $this->assertArrayNotHasKey('used_up', $this->shown($receipt)[$line->id]);
        $this->get(route('receipts.uses', [$receipt->id, $line->id]))->assertSee('value="60,5"', false);
        $this->press($receipt)->assertSessionHas('success');
        $this->assertStock('39.5', '0', '60.5', $bricks);
        $this->assertNumbers(['121', '79', '200'], [$this->stock($bricks)->usedValue(), $this->stock($bricks)->value(), $this->stock($bricks)->boughtValue()]);

        $posted = $this->said($this->get(route('receipts.show', $receipt->id)));
        $this->assertStringContainsString('Dərhal istifadə olunub: Bina 02, 60,5 ədəd', $posted);
        $this->assertStringContainsString('Anbara alınıb', $posted);
        $this->move($bricks, 'ver', '39,5')->assertSessionHasNoErrors();
    }

    public function test_more_than_has_come_is_refused_where_it_is_typed(): void
    {
        $receipt = $this->waybill([[$this->concrete, '90']]);
        $line = $receipt->lines()->sole();
        $page = route('receipts.uses', [$receipt->id, $line->id]);
        [$one, $two] = [$this->site('B01'), $this->site('B02')];
        $answer = $this->from($page)->followingRedirects()->useUp($line, ['B01' => '60', 'B02' => '30,0001'])->assertOk()->assertSee('value="60"', false)->assertSee('value="30,0001"', false);
        $this->assertStringContainsString('Gəlib: 90 m³, siz cəmi 90,0001 m³ yazmısınız. Bundan çox yazmaq olmaz.', $this->said($answer));
        $this->useUp($line, ['B01' => '60', 'B02' => '31'])->assertSessionHasErrors("rows.{$two}")->assertSessionDoesntHaveErrors("rows.{$one}");
        foreach (['çox' => 'Rəqəm yazın. Məsələn: 12,5', '-1' => 'Rəqəm mənfi ola bilməz.', '1,23456' => 'Vergüldən sonra ən çox 4 rəqəm yazın.'] as $typed => $problem) {
            $this->useUp($line, ['B01' => (string) $typed, 'B02' => '5'])->assertSessionHasErrors(["rows.{$one}" => $problem]);
        }
        $this->assertSame(0, ReceiptUse::count());
        $this->useUp($line, ['B01' => '60', 'B02' => '30'])->assertSessionHasNoErrors();
        $this->assertSame(['60.0000', '30.0000'], $line->uses()->pluck('quantity')->all());
        // Empty boxes mean that all of it goes to the store.
        // The same is true of a form that was opened and sent back empty, though there was nothing to take away.
        foreach ([1, 2] as $press) {
            $this->useUp($line, ['B01' => '', 'B02' => '0'])->assertSessionHas('success', 'Dərhal istifadə yazılmayıb. Gələn material anbara yazılacaq.');
        }
        $this->assertSame(0, ReceiptUse::count());
        // Before that the quantity has to be known.
        $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => '']]);
        $this->get($page)->assertRedirect(route('receipts.show', $receipt->id))->assertSessionHasErrors(["lines.{$line->id}.quantity" => 'Əvvəlcə gələn miqdarı yazın.']);
        $this->useUp($line, ['B01' => '1'])->assertSessionHasErrors();
        $this->assertSame(0, ReceiptUse::count());
    }

    public function test_only_what_the_estimator_has_confirmed_is_used_up_at_once(): void
    {
        $receipt = $this->startReceipt(null);
        foreach (['Bolt', 'Vint'] as $name) {
            $this->post(route('receipts.line', $receipt->id), ['esas' => 'yox', 'site_id' => $this->site('B01'), 'name' => $name, 'unit' => 'ədəd', 'extra_reason' => 'x', 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $lines = $receipt->lines()->get();
        $this->assertSame([[], []], array_map(fn (array $boxes) => array_intersect(['used_up', 'uses'], array_keys($boxes)), array_values($this->shown($receipt))));
        $this->get(route('receipts.show', $receipt->id))->assertDontSee('Dərhal istifadə')->assertDontSee('dərhal istifadə');
        $refusal = 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər dərhal istifadə yazılmır.';
        $this->get(route('receipts.uses', [$receipt->id, $lines[0]->id]))->assertRedirect(route('receipts.show', $receipt->id))->assertSessionHas('warning', $refusal);
        $this->useUp($lines[0], ['B01' => '5'])->assertSessionHasErrors();
        // No page sends it, but the server is asked all the same.
        $this->ticked($receipt)->assertSessionHasErrors(["lines.{$lines[0]->id}.quantity" => $refusal, "lines.{$lines[1]->id}.quantity" => $refusal]);
        $this->assertSame([0, 0], [ReceiptUse::count(), StockMovement::count()]);

        // Beside a material that may be used up it says why this one may not.
        ExtraMaterial::where('name', 'Bolt')->update(['approved_at' => now()]);
        $this->assertStringContainsString('Vint', $page = $this->said($this->get(route('receipts.show', $receipt->id))));
        $this->assertSame([1, 1], [substr_count($page, 'Hamısı dərhal istifadə olunub'), substr_count($page, 'Smeta mühəndisi bu materialı hələ təsdiqləməyib.')]);
        ExtraMaterial::query()->update(['approved_at' => now()]);
        $this->ticked($receipt)->assertSessionHas('success');
        $this->assertStock('0', '0', '5', ExtraMaterial::firstWhere('name', 'Bolt'));
    }

    /** 100 in the store, 90 have come and were used up at once: cancelled, 100 are in the store and nothing is used up. The same with an empty store. */
    public function test_a_cancelled_receipt_gives_back_what_was_used_up(): void
    {
        foreach (['100', '0'] as $index => $there) {
            $item = $this->line((string) (10 + $index), '500', 'B01', ['name' => "Suvaq {$index}"]);
            if ($there !== '0') {
                $this->bring($item, $there, '7');
            }
            $order = $this->ordered($item, '90', '5', ['excess_reason' => 'x']);
            $receipt = $this->startReceipt($order);
            $this->ticked($receipt)->assertSessionHas('success');
            $this->assertStock($there, '0', '90', $item);
            $this->assertSame('received', $order->refresh()->status);
            $this->get($page = route('receipts.show', $receipt->id))->assertSee('Dərhal istifadə geri alınacaq');

            $this->cancel($receipt)->assertSessionHas('success', 'Qəbul ləğv edildi. Dərhal istifadə də geri alındı.');
            $this->assertStock($there, '0', '0', $item);
            $this->assertSame(['ordered', 4], [$order->refresh()->status, StockMovement::whereIn('receipt_line_id', $receipt->lines()->pluck('id'))->count()]);
            $this->assertNumbers(['0'], [$this->stock($item)->usedValue()]);
            $this->assertStringContainsString('Ləğv edilib: Səhv qaimə', $this->said($this->get($page)));
            $this->cancel($receipt)->assertSessionHasErrorsIn('cancel', ['reason' => 'Bu qəbul artıq ləğv edilib.']);
        }
        // The same with general material, building by building.
        $this->bring($this->concrete, '100', '80');
        $receipt = $this->poured(['B01' => '60', 'B02' => '30']);
        $this->assertStock('100', '0', '90', $this->concrete);
        $this->cancel($receipt)->assertSessionHas('success');
        $this->assertStock('100', '0', '0', $this->concrete);
        $this->assertSame([], $this->usedBy($this->concrete));
    }

    public function test_a_receipt_is_cancelled_wholly_or_not_at_all(): void
    {
        [$plaster, $bricks] = [$this->line('2', '500', 'B01', ['name' => 'Suvaq']), $this->line('3', '500', 'B02', ['name' => 'Kərpic'])];
        $receipt = $this->waybill([[$plaster, '50'], [$bricks, '100']]);
        [$first, $second] = $receipt->lines()->get();
        $this->useUp($second, ['B02' => '60'])->assertSessionHasNoErrors();
        $this->press($receipt, 'post', [$first->id => ['used_up' => '1']])->assertSessionHas('success');
        $this->move($bricks, 'ver', '40')->assertSessionHasNoErrors();
        // What was used up at once would come back for a moment, but nobody finds it in the store.
        $this->cancel($receipt)->assertSessionHasErrorsIn('cancel', ['reason' => 'B02-003: anbarda cəmi 0 m² qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.']);
        $this->assertStock('0', '0', '50', $plaster);
        $this->assertStock('0', '40', '60', $bricks);
        $this->assertSame(0, StockMovement::whereNotNull('reverses_id')->count());
        $this->move($bricks, 'qaytar', '40')->assertSessionHasNoErrors();
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->assertStock('0', '0', '0', $plaster);
        $this->assertStock('0', '0', '0', $bricks);
    }

    public function test_its_movements_are_turned_back_only_together(): void
    {
        [$plaster, $bricks] = [$this->line('2', '500', 'B01', ['name' => 'Suvaq']), $this->line('3', '500', 'B02', ['name' => 'Kərpic'])];
        $receipt = $this->waybill([[$plaster, '50'], [$bricks, '100']]);
        $this->press($receipt, 'post', [$receipt->lines()->first()->id => ['used_up' => '1']])->assertSessionHas('success');
        $plain = $this->bring($plaster, '7');
        $button = fn (StockMovement $movement) => route('stock.reverse', $movement->id);
        [$came, $used, $beside, $other] = [
            StockMovement::where('kind', 'receipt')->whereBelongsTo($plaster)->first(), StockMovement::where('kind', 'use')->sole(), StockMovement::where('kind', 'receipt')->whereBelongsTo($bricks)->sole(), $plain->lines()->sole()->movement,
        ];
        $page = $this->switchTo('storekeeper')->get(route('stock.item', [$this->project->id, $plaster->ref()]))->assertOk()->assertSee($button($other))->assertDontSee($button($came))->assertDontSee($button($used));
        $this->assertStringContainsString('Dərhal istifadə olundu Bina 01 Qəbula bax −50 m²', $this->said($page));
        $this->assertStringNotContainsString('İstifadə olundu Anbar', $this->said($page));
        // It came on the same waybill: the whole paper is cancelled, or nothing of it.
        $this->get(route('stock.item', [$this->project->id, $bricks->ref()]))->assertOk()->assertDontSee($button($beside));
        foreach ([$came, $used, $beside] as $movement) {
            $this->post($button($movement), ['reason' => 'x'])->assertSessionHasErrorsIn("back{$movement->id}", ['reason' => 'Bu qəbulda dərhal istifadə olunan material var, ona görə onun hərəkətləri tək-tək geri alınmır. Qəbulu açın və bütövlükdə ləğv edin.']);
        }
        $this->assertStock('7', '0', '50', $plaster);
        $this->post($button($other), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertStock('0', '0', '50', $plaster);
        // Afterwards there is nothing left to cancel, and nobody is sent to do it.
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->post($button($came), ['reason' => 'x'])->assertSessionHasErrorsIn("back{$came->id}", ['reason' => 'Bu əməliyyat artıq geri alınıb və ya geri alına bilməz.']);
        $this->assertStringContainsString('Geri alındı: Dərhal istifadə olundu Bina 01', $this->said($this->get(route('stock.item', [$this->project->id, $plaster->ref()]))));
    }

    public function test_what_was_used_up_is_not_returned_to_the_supplier(): void
    {
        $bricks = $this->line('3', '900', 'B02', ['name' => 'Kərpic', 'unit' => 'ədəd']);
        $this->bring($bricks, '200', '2');
        $receipt = $this->waybill([[$bricks, '100', '2']]);
        $line = $receipt->lines()->sole();
        $this->useUp($line, ['B02' => '60']);
        $this->press($receipt)->assertSessionHas('success');
        $return = fn (string $quantity) => $this->move($bricks, 'techizatciya', $quantity, ['receipt_line_id' => $line->id, 'reason' => 'Zay']);
        $return('41')->assertSessionHasErrors(['quantity' => 'Bu qəbuldan ən çox 40 ədəd qaytarmaq olar.']);
        $return('30')->assertSessionHasNoErrors();
        $return('11')->assertSessionHasErrors(['quantity' => 'Bu qəbuldan ən çox 10 ədəd qaytarmaq olar.']);
        $this->assertStock('210', '0', '60', $bricks);
        // The return comes first. It is a paper of its own, so it is turned back on its own.
        $this->cancel($receipt)->assertSessionHasErrorsIn('cancel', ['reason' => 'B02-003: bu qəbuldan təchizatçıya qaytarma var. Əvvəlcə onu geri alın.']);
        $back = StockMovement::where('kind', 'supplier_return')->sole();
        $this->get(route('stock.item', [$this->project->id, $bricks->ref()]))->assertSee(route('stock.reverse', $back->id));
        $this->post(route('stock.reverse', $back->id), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->assertStock('200', '0', '0', $bricks);
        // Of what was used up wholly nothing is offered.
        $whole = $this->waybill([[$bricks, '5']]);
        $this->ticked($whole)->assertSessionHas('success');
        $this->assertSame([200], app(Warehouse::class)->returnable($bricks, $this->project->id)->map(fn (ReceiptLine $line) => $line->left->toInt())->all());
    }

    public function test_the_report_of_that_day_and_building_says_it_first(): void
    {
        $receipt = $this->poured(['B01' => '60', 'B02' => '30'], price: '87,65');
        Receipt::whereKey($receipt->id)->update(['waybill_number' => null]);
        $number = "qəbul № {$receipt->id}";
        [$first, $second, $before, $common] = [$this->report(), $this->report(site: 'B02'), $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')]), $this->report(site: 'UM')];
        $page = fn (int $id) => $this->said($this->get(route('reports.show', $id))->assertOk());
        $this->assertStringContainsString("Sahədə var UM-001 Birbaşa istifadə: Beton, 60 m³, {$number} Qəbulda yazılıb, hesabata ikinci dəfə yazmayın.", $page($first->id));
        $this->assertStringContainsString("Birbaşa istifadə: Beton, 30 m³, {$number}", $page($second->id));
        foreach ([$before, $common] as $other) {
            $this->assertStringNotContainsString('Birbaşa istifadə', $page($other->id));
        }
        // It stands before what the foreman has written himself, and he can neither change nor delete it.
        $plaster = $this->line('2', '100', 'B01', ['name' => 'Suvaq']);
        $this->fill($first, [[$plaster, '5']], [[$plaster, '4']]);
        $html = $this->get(route('reports.show', $first->id))->getContent();
        $this->assertLessThan(strpos($html, 'Suvaq', strpos($html, 'id="materiallar"')), strpos($html, 'Birbaşa istifadə'));
        $this->assertSame(1, substr_count(explode('</section>', explode('id="materiallar"', $html)[1])[0], '>Sil</button>'));
        $this->post(route('reports.send', $first->id))->assertSessionHasNoErrors();
        foreach (['director', 'manager', 'estimator', 'foreman'] as $role) {
            $this->switchTo($role)->get(route('reports.show', $first->id))->assertOk()->assertSee(route('receipts.show', $receipt->id))->assertDontSee('87,65')->assertDontSee('87.65')->assertDontSee(azn('5259'));
        }
        // Two waybills are two rows, and one material in two lines of a waybill is one.
        $more = $this->waybill([[$this->concrete, '5'], [$this->concrete, '7']]);
        foreach ($more->lines()->get() as $line) {
            $this->useUp($line, ['B01' => '4']);
        }
        $this->press($more)->assertSessionHas('success');
        $said = $this->switchTo('foreman') ? $page($first->id) : '';
        $this->assertStringContainsString("Beton, 60 m³, {$number} UM-001 Birbaşa istifadə: Beton, 8 m³, qəbul, qaimə № Q-7 B01-002 Suvaq", $said);
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $said = $this->switchTo('foreman') ? $page($first->id) : '';
        $this->assertStringNotContainsString($number, $said);
        $this->assertStringContainsString('Birbaşa istifadə: Beton, 8 m³', $said);
    }

    public function test_the_foreman_sees_it_where_he_chooses_the_material(): void
    {
        $plaster = $this->line('2', '100', 'B01', ['name' => 'Suvaq']);
        $this->poured(['B01' => '60', 'B02' => '30']);
        $report = $this->report();
        $list = $this->said($this->get($url = route('reports.material', $report->id))->assertOk());
        $this->assertStringContainsString('UM-001 Beton Smeta S-1, Dam işləri Birbaşa istifadə: Beton, 60 m³, qəbul, qaimə № Q-7 Sahədə yoxdur', $list);
        $this->assertSame(1, substr_count($list, 'Birbaşa istifadə'));
        $form = $this->said($this->get("{$url}?movqe={$this->concrete->ref()}")->assertOk());
        $this->assertStringContainsString('Birbaşa istifadə: Beton, 60 m³, qəbul, qaimə № Q-7', $form);
        $this->assertStringContainsString('ikinci dəfə yazmayın', $form);
        $this->assertStringNotContainsString('Birbaşa istifadə', $this->said($this->get("{$url}?movqe={$plaster->ref()}")->assertOk()));
    }

    public function test_a_refused_report_says_that_it_was_used_up_at_the_receipt(): void
    {
        $plaster = $this->line('2', '100', 'B01', ['name' => 'Suvaq']);
        $this->poured(['B01' => '60', 'B02' => '30']);
        // The foreman does not know of the receipt and writes the concrete once more.
        $report = $this->reported([[$plaster, '5']], [[$this->concrete, '60'], [$plaster, '4']]);
        $this->approve($report)->assertSessionHasErrorsIn('materiallar', ['materials']);
        $texts = array_map(fn (string $text) => str_replace("\u{00A0}", ' ', $text), session('errors')->getBag('materiallar')->get('materials'));
        $this->assertSame([
            'UM-001 Beton: sahədə cəmi 0 m³ var, hesabatda 60 yazılıb. Birbaşa istifadə: Beton, 60 m³, qəbul, qaimə № Q-7. Hesabata ikinci dəfə yazılmır.',
            'B01-002 Suvaq: sahədə cəmi 0 m² var, hesabatda 4 yazılıb.',
        ], $texts);
        $this->assertSame('sent', $report->refresh()->status);
        $this->assertStock('0', '0', '90', $this->concrete);
    }

    /** Works are done when a report says so. The concrete says nothing about them. */
    public function test_the_percent_of_works_stays(): void
    {
        $line = $this->line('2', '100', 'B01', ['name' => 'Bünövrə', 'unit' => 'm³']);
        $this->ticked($this->waybill([[$line, '40', '80']]))->assertSessionHas('success');
        $this->assertSame('0.0', $this->percent());
        $this->approve($this->reported([[$line, '40']]))->assertSessionHasNoErrors();
        $percent = $this->percent();
        $this->assertNotSame('0.0', $percent);
        $this->ticked($this->waybill([[$line, '10', '80']]))->assertSessionHas('success');
        $this->assertSame($percent, $this->percent());
        // Used up once, and the report has nothing to add to it.
        $this->assertStock('0', '0', '50', $line);
    }

    public function test_every_figure_counts_it_once(): void
    {
        $this->poured(['B01' => '60', 'B02' => '30']);
        $plaster = $this->line('2', '100', 'B01', ['name' => 'Suvaq']);
        $this->bring($plaster, '20', '10');
        $this->move($plaster, 'ver', '20');
        $this->approve($this->reported([[$plaster, '5']], [[$plaster, '15']]))->assertSessionHasNoErrors();
        // 7 200 at once and 15 × 10 by a report; 5 × 10 are left on the site.
        $money = new ProjectMoney($this->project);
        $this->assertNumbers(['7350', '50'], [$money->used(), $money->stockValue()]);
        $this->assertNumbers(['410'], [$this->need($this->concrete)->toBuy()]);
        $this->switchTo('director')->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun']))->assertOk()->assertSee(azn('7350'));
        $item = $this->said($this->get(route('stock.item', [$this->project->id, $this->concrete->ref()]))->assertOk());
        $this->assertStringContainsString('Alınıb 7 200,00 AZN İstifadə olunub 7 200,00 AZN', $item);
        $this->assertStringContainsString('Bina 01 0 m³ 0 m³ 60 m³ 4 800,00 AZN Bina 02 0 m³ 0 m³ 30 m³ 2 400,00 AZN Ümumi (bütün layihə üçün) 0 m³ 0 m³ 0 m³ 0,00 AZN', $item);
        $this->allow('director');
        $told = $this->asks('director', 'reports');
        $this->assertStringContainsString('birbaşa istifadə: Beton 60 m³', $told);
        $this->assertStringContainsString('istifadə olunan material: Suvaq 15 m²', $told);
        $this->assertStringNotContainsString('30 m³', $told);
        // The search names both only if there are two of them.
        $this->bring($this->line('9', '10', 'B01', ['name' => 'Beton', 'unit' => 'm³']), '4');
        $found = $this->said($this->switchTo('director')->get(route('search', ['q' => 'qalıq beton']))->assertOk());
        $this->assertMatchesRegularExpression('/UM-001 Beton .* 0 m³ B01-009 Beton .* 4 m³/u', $found);
    }

    /** Step 18: the supplier has sold the concrete together with its pouring. Every building has used up its own concrete, and the pouring stands apart. */
    public function test_concrete_that_was_sold_with_its_pouring(): void
    {
        $this->poured(['B01' => '60', 'B02' => '30'], order: $this->ordered($this->concrete, '90', '80', ['for_site_id' => $this->site('B01')]));
        $said = fn () => $this->said($this->switchTo('director')->get(route('stock.item', [$this->project->id, $this->concrete->ref()]))->assertOk());
        $this->assertStringContainsString('İstifadə olunub 7 200,00 AZN', $said());
        $row = $this->invoice([[$this->concrete, '90', '80']])->lines()->sole();
        $this->divide($row, '1800')->assertSessionHasNoErrors();
        $this->assertNumbers(['5400', '1800', '7200'], [(new ProjectMoney($this->project))->used(), $this->wages()->of($this->project->id)->montage, Debts::totals([$this->project->id])["{$row->invoice->supplier_id}.{$this->project->id}"]->debt()]);
        $this->assertStringContainsString('Alınıb 5 400,00 AZN İstifadə olunub 5 400,00 AZN', $said());
        $this->assertStringContainsString('Bina 01 0 m³ 0 m³ 60 m³ 3 600,00 AZN Bina 02 0 m³ 0 m³ 30 m³ 1 800,00 AZN', $said());
    }

    /** One waybill for the orders of two buildings: every part keeps what its own building has used up. */
    public function test_a_delivery_for_two_orders_is_divided_together_with_its_uses(): void
    {
        $orders = [];
        foreach (['B01' => '60', 'B02' => '40'] as $code => $quantity) {
            $orders[$code] = $this->ordered($this->concrete, $quantity, '80', ['for_site_id' => $this->site($code)]);
        }
        $parts = fn (Receipt $receipt) => $receipt->lines()->with('uses.site')->get()->map(fn (ReceiptLine $line) => qty($line->quantity).': '.$line->uses->map(fn (ReceiptUse $use) => "{$use->site->code} ".qty($use->quantity))->implode(', '))->all();
        $deliver = function (array $uses) use ($orders): Receipt {
            $receipt = $this->startReceipt($orders['B01']);
            $line = $receipt->lines()->sole();
            $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => '100']]);
            $this->useUp($line, $uses)->assertSessionHasNoErrors();
            $this->press($receipt)->assertSessionHasErrors('over');
            $this->assertSame(1, $receipt->lines()->count());
            $this->press($receipt, more: ['confirm_over' => '1'])->assertSessionHas('success');
            $this->assertSame(['received', 'received'], array_map(fn (PurchaseOrder $order) => $order->refresh()->status, array_values($orders)));

            return $receipt;
        };

        $receipt = $deliver(['B01' => '50', 'B02' => '30']);
        $this->assertSame(['60: B01 50', '40: B02 30'], $parts($receipt));
        $this->assertStock('20', '0', '80', $this->concrete);
        // What is left is kept for the building that has asked for it.
        $kept = Kept::ofItem($this->concrete, $this->project->id);
        $this->assertNumbers(['10', '10', '0'], [$kept->claimed($this->site('B01')), $kept->claimed($this->site('B02')), $kept->free()]);
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->assertStock('0', '0', '0', $this->concrete);
        $this->assertNumbers(['0'], [Kept::ofItem($this->concrete, $this->project->id)->total()]);
        $this->assertSame(['ordered', 'ordered'], array_map(fn (PurchaseOrder $order) => $order->refresh()->status, array_values($orders)));

        // One building has taken more than was bought for it: the rest is taken from the other part, and no part gives more than it has.
        $receipt = $deliver(['B02' => '90', 'B01' => '5']);
        $this->assertSame(['60: B01 5, B02 50', '40: B02 40'], $parts($receipt));
        $this->assertSame(['B01' => '5', 'B02' => '90'], $this->usedBy($this->concrete));
        $kept = Kept::ofItem($this->concrete, $this->project->id);
        $this->assertNumbers(['5', '0', '0'], [$kept->claimed($this->site('B01')), $kept->claimed($this->site('B02')), $kept->free()]);
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->assertStock('0', '0', '0', $this->concrete);
    }

    public function test_the_tick_goes_with_every_part(): void
    {
        $plaster = $this->line('2', '500', 'B01', ['name' => 'Suvaq']);
        $orders = [$this->ordered($plaster, '100', '12'), $this->ordered($plaster, '50', '13')];
        $receipt = $this->startReceipt($orders[0]);
        $line = $receipt->lines()->sole();
        // 10 more than anybody waits for: they stay in the line that somebody has typed.
        $this->press($receipt, 'post', [$line->id => ['quantity' => '160', 'used_up' => '1']], ['confirm_over' => '1'])->assertSessionHas('success');
        $this->assertSame([['110.0000', true, '110.0000'], ['50.0000', true, '50.0000']], $receipt->lines()->with('uses')->get()->map(fn (ReceiptLine $line) => [$line->quantity, $line->used_up, $line->uses->sole()->quantity])->all());
        $this->assertStock('0', '0', '160', $plaster);
        // 110 × 12 + 50 × 13
        $this->assertNumbers(['1970'], [$this->stock($plaster)->usedValue()]);
        $this->assertSame(['received', 'received'], array_map(fn (PurchaseOrder $order) => $order->refresh()->status, $orders));
        $this->assertStringContainsString('dərhal istifadə olunub: B01-002 160 m²', str_replace("\u{00A0}", ' ', LogEntry::where('text', 'like', '%təsdiqləndi%')->latest('id')->value('text')));
    }

    /** Nothing is kept in the store for a request of what never lay there. */
    public function test_what_was_used_up_is_not_kept_for_the_request(): void
    {
        $plaster = $this->line('2', '500', 'B01', ['name' => 'Suvaq']);
        $order = $this->ordered($plaster, '100', '12');
        $line = ($receipt = $this->startReceipt($order))->lines()->sole();
        $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => '90']]);
        $this->useUp($line, ['B01' => '60']);
        $this->press($receipt)->assertSessionHas('success');
        $kept = Kept::ofItem($plaster, $this->project->id);
        $this->assertNumbers(['30', '0'], [$kept->claimed(), $kept->free()]);
        // 10 are still to come, and 20 more than that have come: only what the request lacks is kept for it.
        $line = ($receipt = $this->startReceipt($order))->lines()->sole();
        $this->press($receipt, "uses-{$line->id}", [$line->id => ['quantity' => '30']]);
        $this->useUp($line, ['B01' => '4']);
        $this->press($receipt, more: ['confirm_over' => '1'])->assertSessionHas('success');
        $kept = Kept::ofItem($plaster, $this->project->id);
        $this->assertNumbers(['36', '20'], [$kept->claimed(), $kept->free()]);
        $this->assertStock('56', '0', '64', $plaster);
        $this->assertSame(['done', 'received'], [$order->lines()->sole()->requestLine->status, $order->refresh()->status]);
        // Wholly used up: nothing is kept at all.
        $second = $this->ordered($this->concrete, '10', '80', ['for_site_id' => $this->site('B01')]);
        $this->poured(['B02' => '10'], '10', $second);
        $this->assertSame(0, StockReserve::where('estimate_line_id', $this->concrete->id)->count());
    }

    /** The goods of an issue that was a mistake come back to the store, and by then the receipt that had brought them is cancelled. What was used up at once is no reason to keep them. */
    public function test_nothing_is_kept_in_the_place_of_what_was_used_up(): void
    {
        $plaster = $this->line('2', '500', 'B01', ['name' => 'Suvaq']);
        $order = $this->ordered($plaster, '100', '12');
        $this->poured(['B01' => '40'], '40', $order);
        $kept = fn () => Kept::ofItem($plaster, $this->project->id);
        $this->postReceipt($receipt = $this->startReceipt($order), ['60'])->assertSessionHasNoErrors();
        $this->move($plaster, 'ver', '60')->assertSessionHasNoErrors();
        $this->bring($plaster, '60');
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '0'], [$kept()->claimed(), $kept()->free()]);
        $this->post(route('stock.reverse', StockMovement::where('kind', 'issue')->sole()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertStock('60', '0', '40', $plaster);
        $this->assertNumbers(['0', '60'], [$kept()->claimed(), $kept()->free()]);
    }

    public function test_the_customers_own_material_costs_nothing(): void
    {
        $receipt = $this->waybill([[$this->concrete, '90']], 'customer');
        $this->useUp($receipt->lines()->sole(), ['B01' => '60', 'B02' => '30']);
        $this->press($receipt)->assertSessionHas('success');
        $stock = $this->stock($this->concrete);
        $this->assertNumbers(['90', '0', '0', '0', '0'], [$stock->used('customer'), $stock->used('company'), $stock->onHand(), $stock->usedValue(), (new ProjectMoney($this->project))->used()]);
        $this->assertSame(['customer'], StockMovement::distinct()->pluck('owner')->all());
        $this->assertStringContainsString('Dərhal istifadə olundu Bina 01, sifarişçinin materialı Qəbula bax −60 m³', $this->said($this->get(route('stock.item', [$this->project->id, $this->concrete->ref()]))));
        $report = $this->report();
        $this->assertStringContainsString('Birbaşa istifadə: Beton, 60 m³', $this->said($this->get(route('reports.show', $report->id))));
        $this->cancel($receipt)->assertSessionHasNoErrors();
        $this->assertStock('0', '0', '0', $this->concrete);
    }

    /** More than was ordered, another product, no agreement: the questions are the same as before, and what was typed waits for the answer. */
    public function test_the_questions_of_the_receipt_stay(): void
    {
        [$tiles, $glue] = [$this->line('4', '500', 'B01', ['name' => 'Kafel']), $this->line('5', '500', 'B01', ['name' => 'Yapışqan', 'section' => 'Kafel işləri'])];
        $this->agreed($tiles, '100');
        $receipt = $this->startReceipt($this->ordered($tiles, '50', '10'));
        $this->demandApproval('Kafel işləri');
        $this->switchTo('storekeeper')->post(route('receipts.line', $receipt->id), ['movqe' => $glue->ref(), 'quantity' => '8', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        [$first, $second] = $receipt->lines()->get();
        $this->useUp($second, ['B01' => '3'])->assertSessionHasNoErrors();
        $typed = [$first->id => ['quantity' => '55', 'used_up' => '1']];
        $this->press($receipt, 'post', $typed)->assertSessionHasErrors("lines.{$first->id}.fits");
        $typed[$first->id]['fits'] = '1';
        $answer = $this->press($receipt, 'post', $typed, looks: true)->assertSee('confirm_over')->assertSee('confirm_unagreed')->assertSee('value="55"', false);
        $this->assertMatchesRegularExpression("/name=\"lines\[{$first->id}\]\[used_up\]\" value=\"1\"\s+checked/", $answer->getContent());
        $this->assertStringContainsString('Bina 01, 3 m² Dəyiş', $this->said($answer));
        $this->assertSame([0, false], [StockMovement::count(), $first->refresh()->used_up]);
        $this->press($receipt, 'post', $typed, ['confirm_over' => '1', 'confirm_unagreed' => '1'])->assertSessionHas('success');
        $this->assertStock('0', '0', '55', $tiles);
        $this->assertStock('5', '0', '3', $glue);
        $this->assertSame([true, null], [$first->refresh()->fits, $second->refresh()->fits]);
    }

    public function test_a_second_press_writes_nothing_twice(): void
    {
        $receipt = $this->waybill([[$this->concrete, '90', '80']]);
        $line = $receipt->lines()->sole();
        foreach (['first', 'second'] as $press) {
            $this->useUp($line, ['B01' => '60', 'B02' => '30'])->assertSessionHasNoErrors();
            $this->assertSame(['60.0000', '30.0000'], $line->uses()->pluck('quantity')->all(), $press);
        }
        $form = ['action' => 'post', 'lines' => $this->shown($receipt)];
        $this->post(route('receipts.save', $receipt->id), $form)->assertSessionHas('success');
        $this->post(route('receipts.save', $receipt->id), $form)->assertSessionHas('warning');
        $this->assertSame([3, 2], [StockMovement::count(), ReceiptUse::count()]);
        $this->assertStock('0', '0', '90', $this->concrete);
    }

    /** A page posts only what it has shown: in another window somebody may have said since then where the concrete went. */
    public function test_an_old_page_posts_nothing_that_it_has_not_shown(): void
    {
        $receipt = $this->waybill([[$this->concrete, '90', '80']]);
        $line = $receipt->lines()->sole();
        [$save, $changed] = [route('receipts.save', $receipt->id), ["lines.{$line->id}.quantity" => 'Dərhal istifadə başqa pəncərədə dəyişib. Yoxlayın və qəbulu yenidən təsdiqləyin.']];
        $before = ['action' => 'post', 'lines' => $this->shown($receipt)];
        $this->useUp($line, ['B01' => '60', 'B02' => '30']);
        $this->post($save, $before)->assertSessionHasErrors($changed);
        $between = ['action' => 'post', 'lines' => $this->shown($receipt)];
        $this->useUp($line, ['B01' => '90']);
        $this->post($save, $between)->assertSessionHasErrors($changed);
        // The other buttons of an old page keep the quantity, and what was written by building stays.
        $this->post($save, ['action' => 'keep', 'lines' => [$line->id => ['quantity' => '95', 'used_up' => '1']]])->assertSessionHasNoErrors();
        $this->assertSame(['95.0000', false, ['90.0000']], [$line->refresh()->quantity, $line->used_up, $line->uses()->pluck('quantity')->all()]);
        $this->assertSame(0, StockMovement::count());
        $this->useUp($line, []);
        $this->post($save, $between)->assertSessionHasErrors($changed);
        // Now it is seen, and the quantity is what this page had.
        $this->press($receipt)->assertSessionHas('success');
        $this->assertStock('90', '0', '0', $this->concrete);
    }

    /** The same, but in the very moment when the button has been pressed. */
    public function test_what_changes_while_the_receipt_is_posted_is_asked_again(): void
    {
        $receipt = $this->waybill([[$this->concrete, '90', '80']]);
        $line = $receipt->lines()->sole();
        $this->useUp($line, ['B01' => '60', 'B02' => '30']);
        $form = ['action' => 'post', 'lines' => $this->shown($receipt)];
        $this->meanwhile(fn () => ReceiptUse::where('receipt_line_id', $line->id)->where('site_id', $this->site('B02'))->update(['quantity' => '20']));
        $this->post(route('receipts.save', $receipt->id), $form)->assertSessionHasErrors("lines.{$line->id}.quantity");
        $this->assertSame(0, StockMovement::count());

        // Posted in another window while the page of the uses was open.
        $this->meanwhile(fn () => Receipt::whereKey($receipt->id)->update(['posted_at' => now()]));
        $this->useUp($line, ['B01' => '1'])->assertSessionHasErrors(['project' => Receipt::FIXED]);
        // The other person of this test works inside the same transaction, so nothing at all has happened.
        $this->assertSame(['60.0000', '30.0000'], $line->uses()->pluck('quantity')->all());
    }

    public function test_the_uses_go_away_with_the_line_and_with_the_draft(): void
    {
        [$one, $two] = [$this->line('2', '100', 'B01'), $this->line('3', '100', 'B02')];
        $receipt = $this->waybill([[$one, '10'], [$two, '20'], [$this->concrete, '30']]);
        $lines = $receipt->lines()->get();
        foreach (['B01' => '1', 'B02' => '2'] as $code => $quantity) {
            $this->useUp($lines[$code === 'B01' ? 0 : 1], [$code => $quantity])->assertSessionHasNoErrors();
        }
        $this->useUp($lines[2], ['B01' => '3', 'B02' => '4']);
        $this->assertSame(4, ReceiptUse::count());
        $this->press($receipt, "remove-{$lines[0]->id}");
        $this->assertSame([2, 3], [$receipt->lines()->count(), ReceiptUse::count()]);
        // The page of a line that is not there any more leads back to the receipt.
        foreach (['get', 'post'] as $method) {
            $this->{$method}(route('receipts.uses', [$receipt->id, $lines[0]->id]))->assertRedirect(route('receipts.show', $receipt->id))->assertSessionHas('warning', 'Bu sətir artıq qəbulda yoxdur.');
        }
        $this->delete(route('receipts.drop', [$this->project->id, $receipt->id]))->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [ReceiptLine::count(), ReceiptUse::count()]);
    }

    public function test_only_who_receives_the_goods_says_what_was_used_up(): void
    {
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $this->concrete->ref(), 'quantity' => '90', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $line = $receipt->lines()->sole();
        $page = route('receipts.uses', [$receipt->id, $line->id]);
        $rows = ['rows' => [$this->site('B01') => '5']];
        // A draft belongs to its author alone, whoever else receives goods.
        $answers = ['storekeeper' => [200, 302], 'pricer' => [404, 404], 'estimator' => [404, 404]] + array_fill_keys(['director', 'admin', 'manager', 'foreman', 'buyer', 'finance', 'customer'], [403, 403]);
        foreach ($answers as $who => $expected) {
            $this->switchTo($who);
            $this->assertSame($expected, [$this->get($page)->getStatusCode(), $this->post($page, $rows)->getStatusCode()], $who);
        }
        // A line of another receipt does not open through one's own.
        $other = $this->waybill([[$this->concrete, '10']]);
        $this->get(route('receipts.uses', [$other->id, $line->id]))->assertRedirect(route('receipts.show', $other->id))->assertSessionHas('warning');
        $this->post(route('receipts.uses', [$other->id, $line->id]), $rows)->assertRedirect(route('receipts.show', $other->id));
        $this->assertSame(['5.0000'], ReceiptUse::pluck('quantity')->all());

        $this->project->members()->detach($this->people['storekeeper']);
        $this->switchTo('storekeeper')->get($page)->assertNotFound();
        $this->post($page, $rows)->assertNotFound();
        $this->project->members()->attach($this->people['storekeeper']);
        Project::whereKey($this->project->id)->update(['status' => 'closed']);
        foreach (['get', 'post'] as $method) {
            $this->{$method}($page, ...$method === 'get' ? [] : [$rows])->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        }
        $this->assertSame(1, ReceiptUse::count());
    }

    public function test_a_posted_receipt_does_not_change(): void
    {
        $receipt = $this->poured(['B01' => '60', 'B02' => '30']);
        $line = $receipt->lines()->sole();
        $page = route('receipts.show', $receipt->id);
        $this->switchTo('pricer')->get(route('receipts.uses', [$receipt->id, $line->id]))->assertRedirect($page)->assertSessionHas('warning', Receipt::FIXED);
        $this->useUp($line, ['B01' => '1'])->assertSessionHasErrors(['project' => Receipt::FIXED]);
        $this->post(route('receipts.save', $receipt->id), ['action' => "uses-{$line->id}", 'lines' => [$line->id => ['quantity' => '1']]])->assertSessionHasErrors(['project' => Receipt::FIXED]);
        $this->assertSame(['60.0000', '30.0000'], $line->uses()->pluck('quantity')->all());
        $said = $this->said($this->get($page));
        $this->assertStringContainsString('Dərhal istifadə olunub: Bina 01, 60 m³; Bina 02, 30 m³', $said);
        $this->assertStringNotContainsString('Anbara alınıb', $said);
    }

    /** The waybill said 80 and somebody has typed 90: it is cancelled and written anew, and every figure is that of the new one. */
    public function test_a_corrected_receipt(): void
    {
        $order = $this->ordered($this->concrete, '100', '80', ['for_site_id' => 'none']);
        $wrong = $this->poured(['B01' => '60', 'B02' => '30'], '90', $order);
        $this->cancel($wrong, 'Miqdar səhvdir')->assertSessionHasNoErrors();
        $right = $this->poured(['B01' => '50', 'B02' => '30'], '80', $order);
        $stock = $this->stock($this->concrete);
        $this->assertNumbers(['0', '80', '6400', '6400'], [$stock->onHand(), $stock->used(), $stock->usedValue(), $stock->boughtValue()]);
        $this->assertSame(['B01' => '50', 'B02' => '30'], $this->usedBy($this->concrete));
        $this->assertNumbers(['20'], [Supply::arriving($this->project->id, [$this->concrete->ref()])->sole()->left]);
        $report = $this->report();
        $said = $this->said($this->get(route('reports.show', $report->id)));
        $this->assertSame(1, substr_count($said, 'Birbaşa istifadə'));
        $this->assertStringContainsString('Birbaşa istifadə: Beton, 50 m³', $said);
        // The invoice covers what has come, wherever it went.
        $this->invoice([[$this->concrete, '80', '80']]);
        $this->assertNumbers(['6400'], [$this->debt()->debt()]);
        $this->assertNotSame($wrong->id, $right->id);
    }

    public function test_prices_stay_with_those_who_may_see_them(): void
    {
        $order = $this->ordered($this->concrete, '100', '87.65', ['for_site_id' => 'none']);
        $receipt = $this->startReceipt($order);
        $line = $receipt->lines()->sole();
        $this->useUp($line, ['B01' => '60']);
        $pages = [route('receipts.show', $receipt->id), route('receipts.uses', [$receipt->id, $line->id])];
        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertDontSee('87,65')->assertDontSee('87.65');
        }
        $this->press($receipt)->assertSessionHas('success');
        foreach (['storekeeper', 'manager', 'foreman', 'estimator'] as $role) {
            $this->switchTo($role);
            foreach ([$pages[0], route('stock.item', [$this->project->id, $this->concrete->ref()])] as $page) {
                $this->get($page)->assertOk()->assertSee('Bina 01')->assertDontSee('87,65')->assertDontSee('87.65')->assertDontSee(azn('5259'));
            }
        }
        $this->assertSame(0, LogEntry::where('text', 'like', '%87%')->count());
    }
}
