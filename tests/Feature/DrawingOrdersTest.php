<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\PurchaseOrder;
use App\Models\Notice;
use App\Models\PurchaseOrderLine;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksDrawings;
use Tests\OrdersFromDrawings;
use Tests\TestCase;

/** What the drawings need more than the estimate has can be ordered from the question itself: all of it, and only once. */
class DrawingOrdersTest extends TestCase
{
    use ChecksDrawings, OrdersFromDrawings, RefreshDatabase;

    /** A confirmed shortage becomes a request, and with it goes where it came from. */
    public function test_a_shortage_becomes_a_request(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520', ['place' => 'vərəq 3']);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150,5');
        // Until it is decided there is nothing to order.
        $this->assertStringNotContainsString('Material sifariş et', $this->gapPage($film, 'manager'));
        $this->get(route('requests.create', [$this->project->id, 'ferq' => "c{$film->id}", 'elave' => 1]))->assertRedirect(route('check', $this->project->id))->assertSessionHas('warning');
        $this->decideGap($this->gap($film), 'customer')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Material sifariş et', $this->gapPage($film, 'manager'));
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->decideGap($this->gap($this->plaster), 'included')->assertSessionHasNoErrors();

        // The estimator does not order.
        $this->assertStringNotContainsString('Material sifariş et', $this->gapPage($film));
        $page = $this->switchTo('manager')->get(route('gaps.show', [$this->project->id, "c{$film->id}"]))->assertOk();
        $url = route('requests.create', [$this->project->id, 'ferq' => "c{$film->id}", 'elave' => 1]);
        $page->assertSee($url);
        // It is asked as always whether this is an extra part of something.
        $this->get($url)->assertOk()->assertSee('Bu əlavə detaldır?')->assertSee(route('requests.create', [$this->project->id, 'ferq' => "c{$film->id}", 'elave' => 1, 'esas' => 'yox']));
        $form = $this->get(route('requests.create', [$this->project->id, 'ferq' => "c{$film->id}", 'elave' => 1, 'esas' => 'yox']))->assertOk()->getContent();
        foreach (['name="ferq" value="c'.$film->id.'"', 'value="Hidroizolyasiya"', 'value="150,5"', 'value="Cizgi ilə yoxlama: Smetada yoxdur, cizgidə 150,5'] as $text) {
            $this->assertStringContainsString($text, $form);
        }
        $data = ['ferq' => "c{$film->id}", 'esas' => 'yox', 'name' => 'Hidroizolyasiya', 'unit' => 'm²', 'site_id' => $film->site_id, 'extra_reason' => 'Cizgidə var', 'quantity' => '150,5', 'needed_on' => '2026-12-30', 'form_key' => $this->key()];
        $this->post(route('requests.create', $this->project->id), $data)->assertSessionHasNoErrors();
        $material = ExtraMaterial::sole();
        $this->assertSame([[$film->id], 'Hidroizolyasiya', '150.5000'], [$material->drawing_lines, $material->name, MaterialRequestLine::sole()->quantity]);
        // The estimator still has to confirm it, as every material that is not in the estimate.
        $this->assertFalse($material->isApproved());
        $this->assertStringContainsString("Bu material artıq sifarişə yazılıb: B01-ƏM{$material->id}", $this->gapPage($film, 'manager'));
        // A colleague does not see the draft, but cannot order the same thing a second time either.
        $this->assertStringNotContainsString('artıq sifarişə yazılıb', $this->gapPage($film, 'director'));
        $this->post(route('requests.create', $this->project->id), [...$data, 'form_key' => $this->key()])->assertSessionHasErrors(['project' => 'Cizgidəki bu materialı Manager artıq sifarişə yazıb. Təkrar sifariş olunmasın deyə, əvvəlcə onunla danışın.']);
        $this->assertSame(1, ExtraMaterial::count());

        // More of something that the estimate has: where it comes from is written down already.
        $this->orderFrom($this->gap($this->plaster))->assertSessionHasNoErrors();
        $line = MaterialRequestLine::latest('id')->first();
        $this->assertSame(['40.0000', 'Cizgi ilə yoxlama: Smetada 480 m², cizgidə 520 m² (AR-12 Dam planı, vərəq 3)', null], [$line->quantity, str_replace("\u{00A0}", ' ', $line->note), $line->excess_reason]);
        // Work without material is not ordered.
        $this->plaster->forceFill(['kind' => 'work'])->save();
        $this->assertFalse($this->gap($this->plaster)->isShortage());
        // Those who do not see the drawings do not get anything out of them here.
        $this->switchTo('foreman')->get($url)->assertNotFound();
        $this->get(route('requests.create', [$this->project->id, 'ferq' => 'c1 or 1']))->assertNotFound();
    }

    /** Between the decision in the tender and the work there are months. What still has to be ordered is seen without opening every difference. */
    public function test_a_decided_shortage_says_how_much_of_it_is_still_to_be_ordered(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520');
        $screws = $this->volume($drawing, 'Şurup', '5000', ['unit' => 'ədəd']);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $list = fn (string $who = 'manager') => $this->page('check', $this->project->id, $who);
        $tag = function (string $who = 'manager'): string {
            $page = $this->switchTo($who)->get(route('projects.show', $this->project->id))->assertOk()->getContent();

            return preg_match('/Smeta və cizgilər<.*?<span class="tag \w+">([^<]*)</s', $page, $found) ? $found[1] : '';
        };
        $this->assertStringNotContainsString('Sifariş edilməlidir', $list());
        foreach ([[$this->plaster, 'extra'], [$screws, 'included'], [$film, 'customer']] as [$line, $decision]) {
            $this->assertStringContainsString('açıq sual', $tag());
            $this->decideGap($this->gap($line), $decision)->assertSessionHasNoErrors();
        }
        foreach (['manager', 'estimator'] as $who) {
            foreach (['Smetada 480 m², cizgidə 520 m² AR-12 Dam planı Sifariş edilməlidir: 40 m² Əlavə iş', 'cizgidə 5 000 ədəd AR-12 Dam planı Sifariş edilməlidir: 5 000 ədəd Mövcud qiymətə daxildir', 'cizgidə 150 m² AR-12 Dam planı Sifarişçi təmin edir'] as $text) {
                $this->assertStringContainsString($text, $list($who), $who);
            }
            $this->assertSame('2 material sifariş edilməlidir', $tag($who));
        }
        // The same number stands on the page of the difference, whatever has been ordered since.
        $this->orderFrom($this->gap($screws), more: ['quantity' => '1000'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Sifariş edilməlidir: 5 000 ədəd', $list(), 'a draft is not sent yet');
        $this->buyAll();
        $this->assertStringContainsString('Sifariş edilməlidir: 4 000 ədəd', $list());
        $this->assertStringContainsString('5 000 ədəd lazımdır, 1 000 ədəd artıq sifariş olunub', $this->gapPage($screws, 'manager'));
        $this->ordered($this->plaster, '520', '12');
        $this->orderFrom($this->gap($screws))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->assertStringNotContainsString('Sifariş edilməlidir', $list());
        $this->assertSame('açıq sual yoxdur', $tag());

        // It turns out to be in boxes. How many of them there are already only a person can say, and the page of the difference says that.
        $this->correctVolume($screws, ['quantity' => '60', 'unit' => 'qutu'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($screws), 'included')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Orada ölçü vahidi başqadır', $this->gapPage($screws, 'manager'));
        $this->assertStringNotContainsString('Sifariş edilməlidir', $list());
        // The film is ours after all, and then nobody orders anything any more.
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Sifariş edilməlidir: 150 m²', $list());
        $this->assertSame('1 material sifariş edilməlidir', $tag());
        $this->project->update(['status' => 'closed']);
        $this->assertStringNotContainsString('Sifariş edilməlidir', $list());
        $this->assertSame('açıq sual yoxdur', $tag());
    }

    /** 520 m² in the drawing, 480 m² in the estimate: whatever is bought first, in the end there are 520. */
    public function test_the_shortage_and_the_estimate_are_bought_together(): void
    {
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->assertNumbers(['480'], [$this->need($this->plaster)->toBuy()]);
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $this->assertNumbers(['480', '40', '520'], [$this->need($this->plaster)->plan, $this->need($this->plaster)->beyond, $this->need($this->plaster)->toBuy()]);
        $this->assertStringContainsString('Smeta üzrə 480 m² Cizgi üzrə əlavə 40 m²', $this->page('requests.create', [$this->project->id, 'movqe' => $this->plaster->ref()], 'foreman'));

        $this->ordered($this->plaster, '40', '12');
        $this->assertNumbers(['480'], [$this->need($this->plaster)->toBuy()]);
        $page = $this->gapPage($this->plaster, 'manager');
        $this->assertStringContainsString('Cizgiyə görə cəmi 520 m² lazımdır, 40 m² artıq sifariş olunub və ya alınıb.', $page);
        // The foreman asks for what the estimate has, and nobody asks why.
        $this->ordered($this->plaster, '480', '12');
        $this->assertNumbers(['0', '520'], [$this->need($this->plaster)->toBuy(), BigDecimal::of((string) PurchaseOrderLine::sum('quantity'))]);
        $this->assertStringNotContainsString('Material sifariş et', $this->gapPage($this->plaster, 'manager'));
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $this->requestForm($this->plaster, '1'))->assertSessionHasErrors('excess_reason');

        // The customer provides it after all: then there is too much of it already, and nothing is to be bought.
        $this->decideGap($this->gap($this->plaster), 'customer')->assertSessionHasNoErrors();
        $this->assertNull($this->need($this->plaster)->beyond);
        $this->assertNumbers(['-40'], [$this->need($this->plaster)->toBuy()]);
    }

    /** The estimate has only 400 m² of it now, and the drawing still 480. What the company provides because of the drawing is needed all the same. */
    public function test_an_order_is_not_too_much_when_the_drawings_need_it(): void
    {
        $this->volume($this->drawing(), $this->plaster, '480');
        $order = $this->ordered($this->plaster, '480');
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '400')]);
        $said = fn () => Notice::where('type', 'surplus')->whereNull('read_at')->distinct()->pluck('data')->map(fn (array $data) => str_replace("\u{00A0}", ' ', $data['text']))->all();
        $this->assertSame(["Sifariş № {$order->number}, Metal MMC. Fasad suvağı (B01-001): 80 m² artıqdır, indi cəmi 400 m² lazımdır"], $said());
        $this->decideGap($this->gap($this->plaster), 'included')->assertSessionHasNoErrors();
        $this->assertSame([], $said());
        $this->assertStringNotContainsString('artıqdır', $this->page('orders.show', $order->id, 'buyer'));
    }

    /** The manager and the director order the same 40 m² from the same question. */
    public function test_the_same_shortage_is_not_ordered_twice_unnoticed(): void
    {
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        // Both drafts are written before the first one is sent.
        $this->orderFrom($this->gap($this->plaster))->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($this->plaster), 'director')->assertSessionHasNoErrors();
        $this->send()->assertSessionHasNoErrors();
        $twice = 'Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.';
        $second = MaterialRequestLine::latest('id')->first();
        $this->send('director')->assertSessionHasErrors(["reasons.{$second->id}" => $twice]);
        $this->assertNumbers(['40'], [$this->need($this->plaster)->requested]);
        // On the page and in the form it is said as well.
        $page = $this->gapPage($this->plaster, 'manager');
        $this->assertStringContainsString('40 m² artıq sifariş olunub və ya alınıb', $page);
        $this->orderFrom($this->gap($this->plaster))->assertSessionHasErrors(['excess_reason' => $twice]);
        $this->orderFrom($this->gap($this->plaster), more: ['excess_reason' => 'İkinci mərhələ'])->assertSessionHasNoErrors();
        $this->assertSame(['40', '40', '40'], $this->asked());
        // Nothing of the question itself gets into the boxes.
        $form = $this->get(route('requests.create', [$this->project->id, 'ferq' => "s{$this->plaster->id}", 'movqe' => $this->plaster->ref()]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($form, "value=\"s{$this->plaster->id}\""));
    }

    /** What the estimate does not have stands in two documents, and is asked for once, whatever happens to the documents afterwards. */
    public function test_a_missing_material_is_ordered_once(): void
    {
        $plan = $this->drawing('AR-1');
        $one = $this->volume($plan, 'Hidroizolyasiya', '100');
        $two = $this->volume($this->drawing('Spesifikasiya'), 'Hidroizolyasiya', '50');
        $this->decideGap($this->gap($one), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($one))->assertSessionHasNoErrors();
        $this->assertSame([['150'], [$one->id, $two->id]], [$this->asked(), ExtraMaterial::sole()->drawing_lines]);
        $refused = fn () => $this->orderFrom($this->gap($two), 'director')->assertSessionHasErrors(['project' => 'Cizgidəki bu materialı Manager artıq sifarişə yazıb. Təkrar sifariş olunmasın deyə, əvvəlcə onunla danışın.']);
        $refused();
        // The first document gets a new version.
        $second = $this->newVersion($plan);
        $refused();
        // The volume that came first is deleted.
        $this->eraseVolume($second->lines()->sole());
        $this->decideGap($this->gap($two), 'extra')->assertSessionHasNoErrors();
        $this->assertSame("c{$two->id}", $this->gap($two)->ref);
        $refused();
        $this->assertStringContainsString('Bu material artıq sifarişə yazılıb', $this->gapPage($two, 'manager'));
        // It is written down anew in another document.
        $this->eraseVolume($two);
        $third = $this->volume($this->drawing('AR-3'), 'hidroizolyasiya', '50');
        $this->assertFalse($this->gap($third)->isOpen());
        $this->orderFrom($this->gap($third), 'director')->assertSessionHasErrors('project');
        $this->assertSame(1, ExtraMaterial::count());
        // The same thing in another building is another one.
        $this->line('1', '5', 'B02', ['name' => 'Beton']);
        $there = $this->volume($this->drawing('AR-4'), 'Hidroizolyasiya', '20', ['site_id' => $this->project->sites()->where('code', 'B02')->value('id')]);
        $this->decideGap($this->gap($there), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($there), 'director')->assertSessionHasNoErrors();
        $this->assertSame(['150', '20'], $this->asked());
    }

    /** The request was a mistake and is cancelled: the material is still missing, and it stays the same material. */
    public function test_what_was_cancelled_can_be_ordered_again(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $request = MaterialRequest::sole();
        $this->send()->assertSessionHasNoErrors();
        $this->assertStringContainsString('Cizgiyə görə cəmi 150 m² lazımdır, 150 m² artıq sifariş olunub və ya alınıb.', $page = $this->gapPage($film, 'manager'));
        $this->assertStringNotContainsString('sifariş et', $page);
        $this->post(route('requests.cancel', $request->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();

        $material = ExtraMaterial::sole();
        $page = $this->gapPage($film, 'manager');
        $this->assertStringNotContainsString('artıq sifarişə yazılıb', $page);
        $this->assertStringContainsString('çatmayan 150 m² üçün sifariş yaza bilərsiniz', $page);
        $url = route('requests.create', [$this->project->id, 'ferq' => "c{$film->id}", 'movqe' => $material->ref()]);
        $form = $this->get(route('gaps.show', [$this->project->id, "c{$film->id}"]))->assertSee($url)->assertOk() ? $this->get($url)->assertOk()->getContent() : '';
        $this->assertMatchesRegularExpression('/name="quantity"[^>]*value="150"/', $form);
        $this->post(route('requests.create', $this->project->id), $this->requestForm($material, '150', ['ferq' => "c{$film->id}"]))->assertSessionHasNoErrors();
        $this->assertSame([1, 2], [ExtraMaterial::count(), MaterialRequestLine::count()]);
    }

    /** 150 m² are missing in the estimate and 100 of them are on their way: what goes beyond the rest is asked about, as with every position. */
    public function test_more_than_is_missing_needs_a_reason(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film), more: ['quantity' => '100'])->assertSessionHasNoErrors();
        $this->buyAll();
        $material = ExtraMaterial::sole();
        $this->assertNumbers(['150', '50'], [$this->need($material)->total(), $this->need($material)->toBuy()]);
        $this->orderFrom($this->gap($film), more: ['quantity' => '150'])->assertSessionHasErrors(['excess_reason' => 'Alınmalıdır: 50 m², siz 150 m² yazmısınız. Miqdarı azaldın və ya səbəbini yazın.']);
        $this->assertSame(['100'], $this->asked());
        // The box has the rest already.
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->assertSame(['100', '50'], $this->asked());
        // While this is a draft, the customer takes it over: nothing more is needed.
        $this->decideGap($this->gap($film), 'customer', who: 'director')->assertSessionHasNoErrors();
        $line = MaterialRequestLine::latest('id')->first();
        $this->send()->assertSessionHasErrors(["reasons.{$line->id}" => 'Alınmalıdır: 0 m², siz 50 m² yazmısınız. Miqdarı azaldın və ya səbəbini yazın.']);
        $this->send(more: ['reasons' => [$line->id => 'Ehtiyat']])->assertSessionHasNoErrors();
        // A material that has nothing to do with the drawings is ordered as always.
        $rope = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $film->site_id, 'name' => 'Kəndir', 'unit' => 'm', 'reason' => 'Bağlamaq üçün', 'user_id' => $this->people['foreman']->id]);
        $this->assertSame([null, null], [$this->need($rope)->total(), $this->need($rope)->toBuy()]);
        $this->ask($rope, '500');
    }

    /** The volume turns out to be in rolls: m² that were asked for before cannot be set off against them. */
    public function test_a_material_in_another_unit_is_another_one(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->send()->assertSessionHasNoErrors();
        $this->correctVolume($film, ['quantity' => '15', 'unit' => 'rulon'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $page = $this->gapPage($film, 'manager');
        $this->assertStringContainsString('Bu material artıq sifarişə yazılıb: B01-ƏM'.ExtraMaterial::sole()->id.' Hidroizolyasiya, m². Orada ölçü vahidi başqadır', $page);
        $this->assertNull($this->button($this->gap($film)));
        $this->orderFrom($this->gap($film))->assertSessionHasErrors('project');
        $this->get(route('requests.create', [$this->project->id, 'ferq' => $this->gap($film)->ref, 'movqe' => ExtraMaterial::sole()->ref()]))->assertRedirect(route('check', $this->project->id))->assertSessionHas('warning');

        // The first request is taken back, and rolls are asked for: they are another material.
        $this->switchTo('manager')->post(route('requests.cancel', MaterialRequest::sole()->id), ['reason' => 'Səhv vahid'])->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $line = MaterialRequestLine::latest('id')->first();
        $this->assertSame(['15.0000', 'rulon', 2], [$line->quantity, $line->item()->unit, ExtraMaterial::count()]);
        $this->assertStringContainsString('Bu material artıq sifarişə yazılıb: B01-ƏM'.$line->extra_material_id.' Hidroizolyasiya, rulon.', $this->gapPage($film, 'manager'));
    }

    /** Two volumes were ordered as one material, and one of them turns out to be something else: that has not been ordered yet. */
    public function test_an_order_belongs_to_the_material_that_it_names(): void
    {
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'Hidroizolyasiya', '100', ['place' => '1']);
        $two = $this->volume($drawing, 'Hidroizolyasiya', '50', ['place' => '2']);
        $this->decideGap($this->gap($one), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($one))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->correctVolume($two, ['name' => 'Buxar izolyasiyası'])->assertSessionHasNoErrors();
        foreach ([$one, $two] as $line) {
            $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
        }
        $this->assertStringNotContainsString('artıq sifariş', $this->gapPage($two, 'manager'));
        $this->assertStringContainsString('Cizgiyə görə cəmi 100 m² lazımdır, 150 m² artıq sifariş olunub və ya alınıb.', $this->gapPage($one, 'manager'));
        $this->assertNull($this->button($this->gap($one)));
        $this->orderFrom($this->gap($two))->assertSessionHasNoErrors();
        $this->assertSame([['150', '50'], 'Buxar izolyasiyası'], [$this->asked(), ExtraMaterial::latest('id')->first()->name]);
        // Its name was only a typing error for the whole question: then the order goes along.
        $this->correctVolume($one, ['name' => 'Hidro-izolyasiya'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($one), 'extra')->assertSessionHasNoErrors();
        $this->assertNull($this->button($this->gap($one)));
    }

    /** 100 and 50 m² under two names, both on their way. Then it is one material, and nothing of it is missing. */
    public function test_two_questions_that_become_one_are_counted_together(): void
    {
        $drawing = $this->drawing();
        $lines = [$this->volume($drawing, 'Hidroizolyasiya', '100', ['place' => '1']), $this->volume($drawing, 'Hidroizalyasiya', '50', ['place' => '2'])];
        foreach ($lines as $line) {
            $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
            $this->orderFrom($this->gap($line))->assertSessionHasNoErrors();
            $this->buyAll();
        }
        $this->correctVolume($lines[1], ['name' => 'Hidroizolyasiya'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($lines[0]), 'extra')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Cizgiyə görə cəmi 150 m² lazımdır, 150 m² artıq sifariş olunub və ya alınıb.', $this->gapPage($lines[0], 'manager'));
        $this->assertNull($this->button($this->gap($lines[0])));
        foreach (ExtraMaterial::all() as $material) {
            $this->assertNumbers(['0'], [$this->need($material)->toBuy()]);
            $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $this->requestForm($material, '1'))->assertSessionHasErrors('excess_reason');
        }
        // 30 more: that much is missing now.
        $this->volume($drawing, 'Hidroizolyasiya', '30', ['place' => '3']);
        $this->decideGap($this->gap($lines[0]), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($lines[0]))->assertSessionHasNoErrors();
        $this->assertSame(['100', '50', '30'], $this->asked());
    }

    /** Extra work: the material is ordered at once, and then the estimate gets it. It is not bought a second time under the code of the estimate. */
    public function test_what_was_ordered_before_the_estimate_got_it_counts(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '170')]);
        $line = EstimateLine::where('name', 'Hidroizolyasiya')->sole();
        $this->assertNumbers(['170', '20', '150'], [$this->need($line)->total(), $this->need($line)->toBuy(), $this->need($line)->elsewhere()]);
        $page = $this->page('requests.create', [$this->project->id, 'movqe' => $line->ref()], 'foreman');
        $this->assertStringContainsString('Başqa kodla sifariş olunub və ya alınıb 150 m² Alınmalıdır 20 m²', $page);
        // How much of those 150 is used up already is not known here, so nothing is said about what is left.
        $this->assertStringNotContainsString('Qalan ehtiyac', $page);
        $this->post(route('requests.create', $this->project->id), $this->requestForm($line, '170'))->assertSessionHasErrors('excess_reason');
        // The other way round it is the same.
        $material = ExtraMaterial::sole();
        $this->assertNumbers(['20'], [$this->need($material)->toBuy()]);
        // The rest is asked for under one of the two codes, and not under both in one request.
        $this->post(route('requests.create', $this->project->id), $this->requestForm($line, '20'))->assertSessionHasNoErrors();
        $draft = MaterialRequest::where('status', 'draft')->sole();
        $this->post(route('requests.line', $draft->id), $this->requestForm($material, '20'))->assertSessionHasErrors(['excess_reason' => 'Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.']);
        $this->post(route('requests.send', $draft->id))->assertSessionHasNoErrors();
        $this->post(route('requests.create', $this->project->id), $this->requestForm($material, '20'))->assertSessionHasErrors(['excess_reason' => 'Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.']);
        // A material that somebody has added by hand under the same name is one of its own.
        $this->assertSame(['150', '20'], $this->asked());
    }

    /** The schedule counts it in the same way: a work finds what was bought for it under the former code. */
    public function test_a_planned_work_finds_what_was_ordered_under_another_code(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '170')]);
        $line = EstimateLine::where('name', 'Hidroizolyasiya')->sole();
        $first = $this->planned($line, '100', '2027-01-11', '2027-01-16', ['title' => 'Zirzəmi', 'delivery_days' => '3']);
        $this->planned($line, '70', '2027-02-01', '2027-02-03', ['title' => 'Dam', 'delivery_days' => '3']);
        $this->approveSchedule()->assertSessionHasNoErrors();
        [$cellar, $roof] = (new Schedule($this->project))->materials()->all();
        $this->assertNumbers(['100', '0', '50', '20'], [$cellar->coming, $cellar->missing, $roof->coming, $roof->missing]);
        $this->assertSame($first->id, $cellar->work->task->id);
        $this->assertEqualsCanonicalizing([$line->ref(), ExtraMaterial::sole()->ref()], $roof->refs);
        // What is still to be bought is the same purchase under both codes.
        $this->assertSame(2, count(array_filter(array_column((new Schedule($this->project))->toBuy(), 0), fn (WorkMaterial $need) => $need->work->task->title === 'Dam')));
        // And the purchases page finds it by any one of them.
        foreach ([$line, ExtraMaterial::sole()] as $item) {
            $need = Schedule::firstNeeds($this->project, collect([$item]))[$item->ref()][0];
            $this->assertSame([$roof->day, 'Dam'], [$need->day, $need->work->task->title]);
            $this->assertNumbers(['20', '50'], [$need->missing, $need->coming]);
        }
    }

    /** Glue is a part of the tiling and its price is there, but somebody still has to buy it. */
    public function test_a_part_of_a_work_can_be_ordered(): void
    {
        $tiles = $this->line('2', '60', more: ['name' => 'Kafel döşənməsi']);
        $glue = $this->volume($this->drawing(), 'Kafel yapışqanı', '300', ['unit' => 'kq']);
        $this->linkGap($this->gap($glue), $tiles, 'part')->assertSessionHasNoErrors();
        $this->assertStringContainsString('çatmayan 300 kq üçün sifariş yaza bilərsiniz', $this->gapPage($glue, 'manager'));
        $this->orderFrom($this->gap($glue))->assertSessionHasNoErrors();
        $this->assertSame([['300'], 'Kafel yapışqanı', 'kq'], [$this->asked(), ExtraMaterial::sole()->name, ExtraMaterial::sole()->unit]);
        // The tiles need no more than before.
        $this->assertNull($this->need($tiles)->beyond);
    }

    /** The form is open while the decision becomes another one, or the estimate gets the material. */
    public function test_an_old_form_orders_nothing_that_is_not_needed(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520');
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $more = ['ferq' => "s{$this->plaster->id}", ...$this->requestForm($this->plaster, '40')];
        $new = ['ferq' => "c{$film->id}", 'esas' => 'yox', 'name' => 'Hidroizolyasiya', 'unit' => 'm²', 'site_id' => $film->site_id, 'extra_reason' => 'Cizgidə var', 'quantity' => '150', 'needed_on' => '2026-12-30', 'form_key' => $this->key()];
        $this->decideGap($this->gap($this->plaster), 'customer', who: 'director')->assertSessionHasNoErrors();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '150')]);
        foreach ([$more, $new] as $form) {
            $this->switchTo('manager')->post(route('requests.create', $this->project->id), $form)->assertRedirect(route('check', $this->project->id))->assertSessionHas('warning');
        }
        $this->assertSame([0, 0], [MaterialRequestLine::count(), ExtraMaterial::count()]);
        // From the estimate it is ordered as always.
        $line = EstimateLine::where('name', 'Hidroizolyasiya')->sole();
        $this->post(route('requests.create', $this->project->id), $this->requestForm($line, '150'))->assertSessionHasNoErrors();
        $this->assertSame(['150'], $this->asked());
    }

    /** 5 000 screws are asked for because of the drawing. A new sheet needs 200 more, and nobody has decided about that yet. */
    public function test_a_question_that_is_open_again_does_not_call_its_material_unneeded(): void
    {
        $screws = $this->volume($this->drawing(), 'Şurup', '5000', ['unit' => 'ədəd']);
        $this->decideGap($this->gap($screws), 'included')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($screws))->assertSessionHasNoErrors();
        $this->send()->assertSessionHasNoErrors();
        $asked = MaterialRequestLine::sole();
        $this->decide($asked, '0')->assertSessionHasNoErrors();
        $this->correctVolume($screws, ['quantity' => '5200'])->assertSessionHasNoErrors();
        $form = $this->said($this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk());
        $this->assertStringNotContainsString('bu daha lazım deyil', $form);
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$asked, '5000', '0.05']]))->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseOrder::count());
    }

    /** The same with a line of the estimate: 480 + 40 of the drawing were asked for, and the drawing has 530 now. */
    public function test_a_question_that_is_open_again_does_not_take_its_part_away(): void
    {
        $line = $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $asked = $this->decided($this->plaster, '520');
        $this->correctVolume($line, ['quantity' => '530'])->assertSessionHasNoErrors();
        $form = $this->said($this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk());
        $this->assertStringNotContainsString('indi cəmi 480 m² lazımdır', $form);
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$asked, '520', '12']]))->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseOrder::count());
    }
}
