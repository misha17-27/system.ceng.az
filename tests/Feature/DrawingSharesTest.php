<?php

namespace Tests\Feature;

use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksDrawings;
use Tests\OrdersFromDrawings;
use Tests\TestCase;

/** The same material stands under several codes: it was ordered before the estimate had it, or the estimate has lost its line. Whatever happens to the drawings and to the estimate, it is bought once. */
class DrawingSharesTest extends TestCase
{
    use ChecksDrawings, OrdersFromDrawings, RefreshDatabase;

    /** What the drawings need and the estimate does not have, ordered from its question and on its way. */
    private function film(string $quantity = '150'): DrawingLine
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', $quantity);
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->buyAll();

        return $film;
    }

    /** The estimate gets it. */
    private function planned(string $quantity, array $more = []): EstimateLine
    {
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', $quantity, $more)]);

        return EstimateLine::where('name', 'Hidroizolyasiya')->whereNull('removed_in')->sole();
    }

    /** The estimate has a pipe as well, but the engineer has said that the one in the drawing is another one. What is bought for one of them is not there for the other. */
    public function test_what_somebody_has_told_apart_is_counted_apart(): void
    {
        $pipe = $this->line('2', '30', more: ['name' => 'Boru', 'unit' => 'm']);
        $volume = $this->volume($this->drawing(), $pipe, '50');
        $this->unlinkVolume($volume)->assertSessionHasNoErrors();
        $this->decideGap($this->gap($volume), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($volume))->assertSessionHasNoErrors();
        $this->buyAll();
        // Everything that the drawing needs is on its way: nothing is offered any more, and the pipe of the estimate has still to be bought.
        $this->assertNull($this->button($this->gap($volume)));
        $this->assertStringContainsString('Cizgiyə görə cəmi 50 m lazımdır, 50 m artıq sifariş olunub və ya alınıb.', $this->gapPage($volume, 'manager'));
        $this->assertNumbers(['50', '0', '30', '30'], [$this->need(ExtraMaterial::sole())->total(), $this->need(ExtraMaterial::sole())->toBuy(), $this->need($pipe)->total(), $this->need($pipe)->toBuy()]);
        // The next version of the drawing needs less.
        $this->correctVolume($volume, ['quantity' => '20'])->assertSessionHasNoErrors();
        $this->assertNumbers(['30'], [$this->need($pipe)->toBuy()]);
    }

    /** Two lines of the estimate are called like the volume, and nobody has said which of them it is, or that it is neither. */
    public function test_a_question_never_offers_more_than_it_needs(): void
    {
        $one = $this->line('2', '30', more: ['name' => 'Boru', 'unit' => 'm']);
        $two = $this->line('3', '40', more: ['name' => 'Boru', 'unit' => 'm']);
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, 'Boru', '50', ['unit' => 'm']);
        $this->decideGap($this->gap($volume), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($volume))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->assertSame(['50'], $this->asked());
        $this->assertNull($this->button($this->gap($volume)));
        $this->assertStringContainsString('Cizgiyə görə cəmi 50 m lazımdır, 50 m artıq sifariş olunub və ya alınıb.', $this->gapPage($volume, 'manager'));
        // The drawing needs ten more, and so much of it was bought too much for the estimate.
        $this->ordered($one, '30');
        $this->ordered($two, '60', more: ['excess_reason' => 'Ehtiyat']);
        $this->correctVolume($volume, ['quantity' => '60'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($volume), 'extra')->assertSessionHasNoErrors();
        $this->assertNull($this->button($this->gap($volume)));
        $this->assertStringContainsString('Smeta ilə birlikdə cəmi 130 m lazımdır, 140 m artıq sifariş olunub və ya alınıb.', $this->gapPage($volume, 'manager'));
    }

    /** 100 of 150 lie on the site already, under the code that the line had while the estimate had it. */
    public function test_what_lies_on_the_site_under_a_lost_line_is_not_bought_again(): void
    {
        $line = $this->line('2', '100', more: ['name' => 'Hidroizolyasiya']);
        $film = $this->volume($this->drawing(), $line, '150');
        $this->receive($this->ordered($line, '100'), '100');
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480')]);
        $this->assertSame('missing', $this->gap($film)->kind);
        // Nobody has said yet who provides it.
        $this->assertNumbers(['0', '-100'], [$this->need($line->fresh())->total(), $this->need($line->fresh())->toBuy()]);
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->assertNumbers(['150', '50'], [$this->need($line->fresh())->total(), $this->need($line->fresh())->toBuy()]);
        $this->assertStringContainsString('Cizgiyə görə cəmi 150 m² lazımdır, 100 m² artıq sifariş olunub və ya alınıb.', $this->gapPage($film, 'manager'));
        // More than the rest is asked about, as with everything else, and what is there already is shown in the form.
        $this->orderFrom($this->gap($film), more: ['quantity' => '150'])->assertSessionHasErrors(['excess_reason' => 'Alınmalıdır: 50 m², siz 150 m² yazmısınız. Miqdarı azaldın və ya səbəbini yazın.']);
        $this->assertSame(0, ExtraMaterial::count());
        $this->assertStringContainsString('Başqa kodla sifariş olunub və ya alınıb 100 m² Alınmalıdır 50 m²', $this->said($this->get($this->button($this->gap($film)).'&esas=yox')->assertOk()));
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->assertSame(['100', '50'], $this->asked());
        $this->buyAll();
        $this->assertNumbers(['0', '0'], [$this->need($line->fresh())->toBuy(), $this->need(ExtraMaterial::sole())->toBuy()]);
    }

    /** Asked for because of the drawings, and nobody has ordered it yet. */
    private function askedFor(string $quantity): MaterialRequestLine
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', $quantity);
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->send()->assertSessionHasNoErrors();
        $line = MaterialRequestLine::sole();
        $this->decide($line, '0')->assertSessionHasNoErrors();

        return $line;
    }

    /** 100 were ordered under the first code, and the other 50 are asked for under the second one. Then the order is called off, and the estimate falls to 100. */
    public function test_one_order_under_both_codes_does_not_buy_more_than_is_needed(): void
    {
        $first = $this->askedFor('100');
        $order = $this->buy([[$first, '100', '12']]);
        $second = $this->decided($this->planned('150'), '50', ['needed_on' => '2026-12-31']);
        $this->switchTo('buyer')->post(route('orders.cancel', $order->id), ['reason' => 'Təchizatçı gecikir'])->assertSessionHasNoErrors();
        $this->planned('100');
        $this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk()->assertSeeInOrder(['data-l="Almaq lazımdır">100 m²', 'data-l="Almaq lazımdır">0 m²'], false);
        $order = fn (string $one, string $other) => $this->post(route('orders.store', $this->project->id), $this->orderForm([[$first, $one, '12'], [$second, $other, '12']]));
        $order('100', '50')->assertSessionHasErrors("lines.{$second->id}.excess_reason")->assertSessionDoesntHaveErrors("lines.{$first->id}.excess_reason");
        // Less under the first code leaves more for the second one.
        $order('50', '50')->assertSessionHasNoErrors();
        $this->assertNumbers(['0'], [$this->need($second->item())->toBuy()]);
    }

    /** Somebody has said why they want 20 more than is needed, and that was ordered first. */
    public function test_more_with_a_reason_under_one_code_takes_nothing_away_from_the_other(): void
    {
        $first = $this->askedFor('150');
        $line = $this->planned('150');
        $this->travel(1)->minutes();
        $this->ordered($line, '20', more: ['excess_reason' => 'Tullantı üçün']);
        $this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk()->assertSee('data-l="Almaq lazımdır">150 m²', false)->assertDontSee('indi cəmi');
        $this->buy([[$first, '150', '12']]);
    }

    /** The estimate has got the material, and then its volume or the whole document is deleted: what was ordered is still on its way. */
    public function test_an_order_counts_for_the_estimate_without_its_drawing(): void
    {
        $film = $this->film();
        $line = $this->planned('170');
        $this->assertNumbers(['20'], [$this->need($line)->toBuy()]);
        $this->eraseVolume($film);
        $this->assertNumbers(['20'], [$this->need($line)->toBuy()]);
        $this->dropDrawing($film->drawing)->assertSessionHasNoErrors();
        $this->assertNumbers(['20', '20'], [$this->need($line)->toBuy(), $this->need(ExtraMaterial::sole())->toBuy()]);
    }

    /** The foreman has asked for the first 100 by hand, and the rest was ordered from the question under the same code. */
    public function test_the_rest_of_a_material_of_the_foreman_counts_for_the_estimate(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $form = ['esas' => 'yox', 'elave' => 1, 'name' => 'Hidroizolyasiya', 'unit' => 'm²', 'site_id' => $film->site_id, 'extra_reason' => 'Dam üçün', 'quantity' => '100', 'needed_on' => '2026-12-30', 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $this->buyAll('foreman');
        // The question knows of it, and offers the rest under the same code.
        $this->orderFrom($this->gap($film))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->assertSame([['100', '50'], [$film->id]], [$this->asked(), ExtraMaterial::sole()->drawing_lines]);
        $line = $this->planned('150');
        $this->assertSame('none', $this->gap($film)->kind);
        $this->assertNumbers(['0'], [$this->need($line)->toBuy()]);
    }

    /** A volume of another sheet turns out to be something else and is taken off the line: the order for the first one stays where it was. */
    public function test_an_order_does_not_leave_its_volume_for_a_namesake(): void
    {
        $film = $this->film();
        $line = $this->planned('150');
        $this->assertNumbers(['0'], [$this->need($line)->toBuy()]);
        $other = $this->volume($film->drawing, 'Hidroizolyasiya', '30', ['place' => 'vərəq 2']);
        $this->unlinkVolume($other);
        $this->assertSame(['missing', 'none'], [$this->gap($other)->kind, $this->gap($film)->kind]);
        $this->assertNumbers(['0'], [$this->need($line)->toBuy()]);
        // These 30 are ordered once as well.
        $this->decideGap($this->gap($other), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($other))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->assertSame(['150', '30'], $this->asked());
        $this->assertNumbers(['0', '0'], [$this->need($line)->toBuy(), $this->need(ExtraMaterial::sole())->toBuy()]);
        $this->assertNull($this->button($this->gap($other)));
    }

    /** One material for two floors, and the estimate gets a line for each of them. */
    public function test_an_order_for_two_floors_covers_both_lines_of_the_estimate(): void
    {
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'Hidroizolyasiya', '80', ['place' => 'vərəq 1']);
        $two = $this->volume($drawing, 'Hidroizolyasiya', '70', ['place' => 'vərəq 2']);
        $this->decideGap($this->gap($one), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($one))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->assertSame(['150'], $this->asked());
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '80', ['section' => 'Mərtəbə 1']), $this->row('3', 'Hidroizolyasiya', '100', ['section' => 'Mərtəbə 2'])]);
        [$first, $second] = [EstimateLine::where('section', 'Mərtəbə 1')->sole(), EstimateLine::where('section', 'Mərtəbə 2')->sole()];
        // Which of them it is nobody can tell by the name, so somebody is asked. Before that nothing is bought twice either.
        $this->assertSame(['missing', 'changed'], [$this->gap($one)->kind, $this->gap($one)->state()]);
        $this->assertNumbers(['0', '30'], [$this->need($first)->toBuy(), $this->need($second)->toBuy()]);
        $this->linkGap($this->gap($one), $first, more: ['ticked' => [$one->id]])->assertSessionHasNoErrors();
        $this->linkGap($this->gap($two), $second, more: ['ticked' => [$two->id]])->assertSessionHasNoErrors();
        $this->assertSame(['none', 'quantity'], [$this->gap($first)->kind, $this->gap($second)->kind]);
        $material = ExtraMaterial::sole();
        $this->assertNumbers(['0', '30', '180', '30'], [$this->need($first)->toBuy(), $this->need($second)->toBuy(), $this->need($material)->total(), $this->need($material)->toBuy()]);
        $this->assertNumbers(['80', '70'], [$this->need($first)->elsewhere(), $this->need($second)->elsewhere()]);
    }

    /** The estimate gets the work and the material of it as two lines, as estimates often do. The order is for the material, whichever of the two the engineer chooses. */
    public function test_an_order_is_for_the_material_and_not_for_the_work(): void
    {
        $film = $this->film();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '150', ['kind' => 'İş']), $this->row('3', 'Hidroizolyasiya', '150', ['kind' => 'Material'])]);
        [$work, $material] = [EstimateLine::where('name', 'Hidroizolyasiya')->where('kind', 'work')->sole(), EstimateLine::where('name', 'Hidroizolyasiya')->where('kind', 'material')->sole()];
        $this->assertSame('changed', $this->gap($film)->state());
        $this->assertNumbers(['0'], [$this->need($material)->toBuy()]);
        $this->linkGap($this->gap($film), $work)->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '0'], [$this->need($material)->toBuy(), $this->need(ExtraMaterial::sole())->toBuy()]);
        $this->unlinkVolume($film);
        $this->linkGap($this->gap($film), $material)->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '0'], [$this->need($material)->toBuy(), $this->need(ExtraMaterial::sole())->toBuy()]);
    }

    /** The drawings call it otherwise than the estimate, and a second sheet of it is still a question. */
    public function test_an_order_counts_for_a_line_with_another_name(): void
    {
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'Hidroizolyasiya', '100', ['place' => 'vərəq 1']);
        $two = $this->volume($drawing, 'Hidroizolyasiya', '50', ['place' => 'vərəq 2']);
        $this->decideGap($this->gap($one), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($one))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Bitum örtük', '100')]);
        $line = EstimateLine::where('name', 'Bitum örtük')->sole();
        $this->linkGap($this->gap($one), $line, more: ['ticked' => [$one->id]])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($two), 'extra')->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '150', '0'], [$this->need($line)->toBuy(), $this->need(ExtraMaterial::sole())->total(), $this->need(ExtraMaterial::sole())->toBuy()]);
        $this->assertNull($this->button($this->gap($two)));
    }

    /** The customer provides the 40 m² that the estimate does not have. The company still has to buy its 480. */
    public function test_what_the_customer_provides_beyond_the_estimate_does_not_replace_the_estimate(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'customer')->assertSessionHasNoErrors();
        $this->assertNumbers(['480'], [$this->need($this->plaster)->toBuy()]);
        $this->bring($this->plaster, '25', source: 'customer');
        $this->assertNumbers(['505', '480'], [$this->need($this->plaster)->total(), $this->need($this->plaster)->toBuy()]);
        // What they bring beyond that, the company does not have to buy.
        $this->bring($this->plaster, '35', source: 'customer');
        $this->assertNumbers(['520', '460'], [$this->need($this->plaster)->total(), $this->need($this->plaster)->toBuy()]);
        // The drawing is corrected, and nobody has decided about the new numbers yet.
        $this->correctVolume(DrawingLine::sole(), ['quantity' => '530'])->assertSessionHasNoErrors();
        $this->assertNumbers(['480', '420'], [$this->need($this->plaster)->total(), $this->need($this->plaster)->toBuy()]);
    }

    /** The pipe has its mark in its name, and the estimate has the mark in a column of its own. The document is replaced by another one, and its pipe is written down anew. */
    public function test_an_order_for_a_marked_pipe_counts_after_its_document_is_replaced(): void
    {
        $drawing = $this->drawing('AR-1');
        $pipe = $this->volume($drawing, 'PVC boru Ø20', '100', ['unit' => 'm']);
        $this->decideGap($this->gap($pipe), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($pipe))->assertSessionHasNoErrors();
        $this->buyAll();
        $rows = [$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'PVC boru', '100', ['spec' => 'Ø20', 'unit' => 'm'])];
        $this->renewEstimate($rows);
        $line = EstimateLine::where('spec', 'Ø20')->sole();
        $this->assertNumbers(['0'], [$this->need($line)->toBuy()]);
        $this->dropDrawing($drawing)->assertSessionHasNoErrors();
        $again = $this->volume($this->drawing('AR-2'), 'PVC boru Ø20', '100', ['unit' => 'm']);
        $this->assertSame([$line->id, 'none'], [$again->fresh()->estimate_line_id, $this->gap($again)->kind]);
        $this->assertNumbers(['0'], [$this->need($line)->toBuy()]);
        // Another pipe with the same name is another one.
        $this->renewEstimate([...$rows, $this->row('3', 'PVC boru', '60', ['spec' => 'Ø32', 'unit' => 'm'])]);
        $this->assertNumbers(['0', '60'], [$this->need($line)->toBuy(), $this->need(EstimateLine::where('spec', 'Ø32')->sole())->toBuy()]);
    }

    /** Without its mark nobody can tell which of the two pipes it is, so it counts for neither of them until somebody says it. */
    public function test_an_order_without_a_mark_counts_for_neither_of_two_pipes(): void
    {
        $pipe = $this->volume($this->drawing(), 'PVC boru', '100', ['unit' => 'm']);
        $this->decideGap($this->gap($pipe), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($this->gap($pipe))->assertSessionHasNoErrors();
        $this->buyAll();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'PVC boru', '100', ['spec' => 'Ø20', 'unit' => 'm']), $this->row('3', 'PVC boru', '60', ['spec' => 'Ø32', 'unit' => 'm'])]);
        [$thin, $thick] = [EstimateLine::where('spec', 'Ø20')->sole(), EstimateLine::where('spec', 'Ø32')->sole()];
        $this->assertSame('changed', $this->gap($pipe)->state());
        $this->assertNumbers(['100', '60'], [$this->need($thin)->toBuy(), $this->need($thick)->toBuy()]);
        $this->linkGap($this->gap($pipe), $thin)->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '60'], [$this->need($thin)->toBuy(), $this->need($thick)->toBuy()]);
    }

    /** Whoever asks for something by hand has their own reason. It is not set off against the estimate, even if it is called the same. */
    public function test_a_material_that_was_added_by_hand_is_one_of_its_own(): void
    {
        $rope = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $this->plaster->site_id, 'name' => 'Fasad suvağı', 'unit' => 'm²', 'reason' => 'Nümunə divarı', 'user_id' => $this->people['foreman']->id]);
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $this->ask($rope, '20');
        $this->assertNumbers(['520', '0'], [$this->need($this->plaster)->toBuy(), $this->need($this->plaster)->asked()]);
        $this->assertNull($this->need($rope)->total());
        $this->assertSame(1, MaterialRequestLine::count());
    }
}
