<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\SharesMaterial;
use Tests\TestCase;

/** Whose the general material is: on the site, in the store, in the schedule, and after it was poured. Days in which one document is late, wrong or written twice. */
class WhoseMaterialTest extends TestCase
{
    use RefreshDatabase, SharesMaterial;

    // ---- (a) whose is what lies on the site

    /** The storekeeper writes down in the evening what he has given out in the morning. By then the report of Bina 01 is approved. */
    public function test_a_handout_that_is_written_after_the_report_leaves_the_other_building_its_own(): void
    {
        $this->bring($this->cement, '100');
        $this->issue('B02', '30');
        $this->day('B01', [[$this->wall('B01'), '10']], [[$this->cement, '30']]);
        $this->issue('B01', '30');
        $this->assertSame(['B01' => '0', 'B02' => '30', '' => '0'], $this->held());
        $this->back('B02', '30')->assertSessionHasNoErrors();
    }

    /** The cement was written into the report by mistake, and the correction does not have it. The next report of the building is about its own bags. */
    public function test_a_correction_without_the_material_says_nothing_about_the_next_report(): void
    {
        $this->bring($this->cement, '100');
        $this->issue('B02', '20');
        $report = $this->day('B01', [[$this->wall('B01'), '10']], [[$this->cement, '20']]);
        $this->assertSame(['B01' => '0', 'B02' => '0', '' => '0'], $this->held());
        $this->correctReport($report, fn (DailyReport $new) => $this->delete(route('reports.remove', [$new->id, 'material', $new->materials()->sole()->id]))->assertSessionHasNoErrors());
        $this->assertSame(['B01' => '0', 'B02' => '20', '' => '0'], $this->held());
        $this->travelTo('2027-02-23 09:00');
        $this->issue('B01', '20');
        $this->day('B01', [[$this->wall('B01'), '10']], [[$this->cement, '20']]);
        $this->assertSame(['B01' => '0', 'B02' => '20', '' => '0'], $this->held());
    }

    /** The same with a work in Bina 02 that begins on Wednesday. Its 30 bags lie on the site, and nobody has to buy them once more. */
    public function test_a_handout_that_is_written_after_the_report_makes_nobody_buy_twice(): void
    {
        $this->bring($this->cement, '60');
        $second = $this->needing('B02', '30', '2027-02-24');
        $this->issue('B02', '30');
        $this->assertSame(['30', '30', '0', '0'], $this->given($second));
        // Thirty bags are taken for Bina 01 in the morning, laid during the day, and the report is approved in the evening. The storekeeper writes his paper on the next morning, with the right day on it.
        $this->travelTo('2027-02-22 19:00');
        $this->day('B01', [[$this->wall('B01'), '10']], [[$this->cement, '30']]);
        $this->travelTo('2027-02-23 08:00');
        $this->issue('B01', '30', ['happened_on' => '2027-02-22']);
        $this->assertSame(['30', '30', '0', '0'], $this->given($second));
        $this->assertSame([], $this->toldToBuy());
    }

    /** With one building nobody is asked for whom the bags are handed out, and they go to the general work. A second building changes nothing in that. */
    public function test_a_second_building_takes_nothing_from_what_was_handed_out_for_the_general_work(): void
    {
        $this->withOneBuilding();
        $general = $this->needing('UM', '50', '2027-02-24');
        $this->bring($this->cement, '50');
        $this->move($this->cement, 'ver', '50')->assertSessionHasNoErrors();
        $this->assertSame(['50', '50', '0', '0'], $this->given($general));
        $this->switchTo('manager')->post(route('sites.store', $this->project->id), ['code' => 'B02', 'name' => 'Bina 02'])->assertSessionHasNoErrors();
        $this->project = $this->project->fresh();
        $this->assertSame(['50', '50', '0', '0'], $this->given($general));
        $this->assertSame([], $this->toldToBuy());
    }

    /** Nobody was asked for whom the bags are, as before the update. The foreman took 30 on Monday and laid them on the same day, the storekeeper wrote his paper on Tuesday, and then the report of Monday was approved. The next 20 are for Bina 01 and nobody has used them. */
    public function test_what_is_handed_out_for_nobody_first_pays_what_the_buildings_have_used(): void
    {
        $this->travelTo('2027-02-22 09:00');
        $this->bring($this->cement, '100');
        $this->travelTo('2027-02-23 09:00');
        $this->issue('', '30');
        $this->day('B01', [[$this->wall('B01'), '10']], [[$this->cement, '30']], daysAgo: 1);
        $this->assertSame(['B01' => '0', 'B02' => '0', '' => '0'], $this->held());
        $this->travelTo('2027-02-25 09:00');
        $this->issue('B01', '20');
        $this->assertSame(['B01' => '20', 'B02' => '0', '' => '0'], $this->held());
        $this->back('B01', '5')->assertSessionHasNoErrors();
    }

    /** With one building nobody is asked for whom, and the papers are written a day after the work. Then the project gets a second building. */
    public function test_a_second_building_does_not_find_the_debts_of_the_first(): void
    {
        $this->withOneBuilding();
        $this->travelTo('2027-02-22 09:00');
        $this->bring($this->cement, '100');
        foreach (['2027-02-23', '2027-02-24', '2027-02-25'] as $day) {
            $this->travelTo("{$day} 09:00");
            $this->move($this->cement, 'ver', '10')->assertSessionHasNoErrors();
            $this->day('B01', [[$this->wall('B01'), '5']], [[$this->cement, '10']], daysAgo: 1);
        }
        $this->switchTo('manager')->post(route('sites.store', $this->project->id), ['code' => 'B02', 'name' => 'Bina 02'])->assertSessionHasNoErrors();
        $this->project = $this->project->fresh();
        $this->issue('B01', '20');
        $this->assertSame(['B01' => '20', 'B02' => '0', '' => '0'], $this->held());
    }

    /** The same with the schedule. The 20 bags lie on the site for Bina 01, and Bina 02 begins earlier: somebody has to buy for it. */
    public function test_a_debt_that_is_paid_leaves_the_next_handout_to_its_building(): void
    {
        $this->travelTo('2027-02-22 09:00');
        $this->bring($this->cement, '50');
        $this->travelTo('2027-02-23 09:00');
        $this->issue('', '30');
        $this->day('B01', [[$this->wall('B01'), '10']], [[$this->cement, '30']], daysAgo: 1);
        $this->travelTo('2027-02-25 09:00');
        [$first, $second] = [$this->needing('B02', '20', '2027-03-08'), $this->needing('B01', '20', '2027-03-22')];
        $this->issue('B01', '20');
        $this->assertSame([['20', '0', '0', '20'], ['20', '20', '0', '0']], [$this->given($first), $this->given($second)]);
    }

    // ---- (b) the store

    /** Ten of the bags on the site were bad. They came back and went to the supplier, and he brings ten new ones for the same building. */
    public function test_new_goods_instead_of_bad_ones_from_the_site_are_kept_for_the_building(): void
    {
        $line = $this->toBuy('B01', '100');
        $order = $this->buy([[$line, '100', '10']]);
        $first = $this->comes($order, '60');
        $this->issue('B01', '60');
        $this->comes($order, '30');
        $this->back('B01', '10')->assertSessionHasNoErrors();
        $this->toSupplier($first, '10')->assertSessionHasNoErrors();
        $this->assertSame(['30', '30', '0', '0'], $this->kept());
        // The ten that were still to come and ten new ones.
        $this->comes($order, '20');
        $this->assertSame(['50', '50', '0', '0'], $this->kept());
    }

    /** Two materials of one request were written off, and one of the two losses was a mistake. The other one still has to be bought. */
    public function test_one_mended_loss_does_not_silence_the_other(): void
    {
        $sand = $this->line('5', '1000', 'UM', ['kind' => 'material', 'name' => 'Qum', 'unit' => 'kisə']);
        $this->bring($this->cement, '50');
        $this->bring($sand, '50');
        $line = $this->ask($this->cement, '50', $this->forSite('B01'), send: false);
        $form = $this->requestForm($sand, '50', $this->forSite('B01'));
        $this->post(route('requests.line', $line->request_id), $form)->assertSessionHasNoErrors();
        $this->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        $other = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->decide($line, '50')->assertSessionHasNoErrors();
        $this->decide($other, '50')->assertSessionHasNoErrors();
        $told = fn () => Notice::for($this->people['buyer'])->whereNull('read_at')->where('type', 'request')->count();
        $this->assertSame(0, $told());
        $lose = fn (EstimateLine $item) => $this->move($item, 'silinme', '20', ['place' => "stock:{$this->site('B01')}", 'reason' => 'Nəm çəkib', 'sure' => 1])->assertSessionHasNoErrors();
        $lose($this->cement);
        $mistake = StockMovement::latest('id')->first();
        $lose($sand);
        $this->assertSame(1, $told());
        $this->undo($mistake)->assertSessionHasNoErrors();
        $this->assertSame(['50.0000', '30.0000'], [$line->refresh()->stock_quantity, $other->refresh()->stock_quantity]);
        $this->assertSame(1, $told(), 'twenty of the sand still have to be bought');
    }

    /** The simplest case of all: ten bags that were handed out are bad. They come back and go to the supplier, and the 90 good ones still wait for their building. */
    public function test_bad_goods_from_the_site_take_nothing_from_the_good_ones_in_the_store(): void
    {
        $order = $this->buy([[$line = $this->toBuy('B01', '100'), '100', '10']]);
        $receipt = $this->comes($order, '100');
        $this->issue('B01', '10');
        $this->back('B01', '10')->assertSessionHasNoErrors();
        $this->assertSame(['100', '90', '0', '10'], $this->kept());
        $this->toSupplier($receipt, '10')->assertSessionHasNoErrors();
        $this->assertSame(['90', '90', '0', '0'], $this->kept());
    }

    /** 100 bags came for a request of 60. The 40 that nobody has asked for go back, and the 60 stay with the building. */
    public function test_what_was_too_much_goes_back_and_the_request_keeps_its_own(): void
    {
        $order = $this->buy([[$line = $this->toBuy('B01', '60'), '60', '10']]);
        $receipt = $this->comes($order, '100');
        $this->assertSame(['100', '60', '0', '40'], $this->kept());
        $this->toSupplier($receipt, '40')->assertSessionHasNoErrors();
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
    }

    /** 50 were bought for Bina 01, and 30 of them went into Bina 02 the moment they came. Bina 01 has had 20 and still waits for 30: somebody has to know that. */
    public function test_a_request_that_another_building_was_served_from_is_not_done(): void
    {
        $line = $this->toBuy('B01', '50');
        $order = $this->buy([[$line, '50', '10']]);
        $this->pour($this->startReceipt($order), '50', ['B02' => '30']);
        $this->assertSame(['20', '20', '0', '0'], $this->kept());
        $this->assertNotSame('done', $line->refresh()->status);
    }

    /** 40 of 50 came, then 30, and 20 of those are too much. The first waybill was typed wrongly: it is cancelled and written anew, and everything is as it was. */
    public function test_a_receipt_that_is_written_anew_brings_the_request_all_it_had(): void
    {
        $order = $this->buy([[$line = $this->toBuy('B01', '50'), '50', '10']]);
        $first = $this->comes($order, '40');
        $this->comes($order, '30');
        $this->assertSame(['70', '50', '0', '20'], $this->kept());
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $first->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->comes($order->refresh(), '40');
        $this->assertSame(['70', '50', '0', '20'], $this->kept());
    }

    /** The storekeeper writes that Bina 02 has used up all that was ordered for Bina 01, so the buyer is free to decide anew, and takes his decision back. But the waybill was wrong: the bags are for Bina 01, and so is the order. */
    public function test_an_order_is_for_its_request_again_when_the_receipt_was_wrong(): void
    {
        $order = $this->buy([[$line = $this->toBuy('B01', '30'), '30', '10']]);
        $wrong = $this->pour($this->startReceipt($order), '30', ['B02' => '30']);
        $this->switchTo('buyer')->post(route('purchases.decide', $line->id), ['undo' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($line->refresh()->stock_quantity);
        $this->cancelReceipt($wrong)->assertSessionHasNoErrors();
        $this->comes($order->refresh(), '30');
        $this->assertSame(['30', '30', '0', '0'], $this->kept());
        $this->assertSame(['done', 'done'], [$line->refresh()->status, $line->request->status]);
    }

    /** 60 of the 100 for Bina 01 lie in the store. The second lorry brings 60 instead of 40, and Bina 01 uses all of them up at once. So it needs only 40 of those that lie there, and others may have the rest. */
    public function test_what_a_building_uses_up_at_once_frees_what_it_no_longer_needs(): void
    {
        $order = $this->buy([[$line = $this->toBuy('B01', '100'), '100', '10']]);
        $this->comes($order, '60');
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
        $second = $this->pour($this->startReceipt($order->refresh()), '60', ['B01' => '60']);
        $this->assertSame(['60', '40', '0', '20'], $this->kept());
        $this->assertSame('done', $line->refresh()->status);
        $this->cancelReceipt($second)->assertSessionHasNoErrors();
        $this->assertSame(['60', '40', '0', '20'], $this->kept(), 'what is free stays free');
    }

    /** The same, and it was the system that asked for a new decision: other bags have passed from Bina 02 into the general store. */
    public function test_a_transfer_before_the_receipt_is_corrected_leaves_the_order_to_its_request(): void
    {
        $this->bring($own = $this->line('5', '100', 'B02', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə']), '10');
        $order = $this->buy([[$line = $this->toBuy('B01', '30'), '30', '10']]);
        $wrong = $this->pour($this->startReceipt($order), '30', ['B02' => '30']);
        $this->give($own, $this->cement, '10');
        $this->assertNull($line->refresh()->stock_quantity);
        $this->cancelReceipt($wrong)->assertSessionHasNoErrors();
        $this->comes($order->refresh(), '30');
        $this->assertSame(['40', '30', '0', '10'], $this->kept());
        $this->assertSame(['done', 'done'], [$line->refresh()->status, $line->request->status]);
    }

    /** Ten bags are free, and 60 of the 100 for Bina 01 have come. Ten of those are bad, and the storekeeper gives ten away that nobody has asked for. When the rest has come, the request has all that it wanted and no more. */
    public function test_bad_goods_of_a_receipt_are_taken_from_what_is_free(): void
    {
        $this->bring($this->cement, '10');
        $line = $this->toBuy('B01', '100');
        $order = $this->buy([[$line, '100', '10']]);
        $first = $this->comes($order, '60');
        $this->assertSame(['70', '60', '0', '10'], $this->kept());
        $this->toSupplier($first, '10')->assertSessionHasNoErrors();
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
        $this->comes($order->refresh(), '50');
        $this->assertSame(['110', '100', '0', '10'], $this->kept());
    }

    /** The bad ones went back at once, and everything else was handed out. The second waybill is cancelled and written anew. The same supplier has brought the ten that the order still lacked, and they are for the request. */
    public function test_a_receipt_that_is_written_anew_after_everything_was_handed_out(): void
    {
        $line = $this->toBuy('B01', '100');
        $order = $this->buy([[$line, '100', '10']]);
        $first = $this->comes($order, '60');
        $this->toSupplier($first, '10')->assertSessionHasNoErrors();
        $this->assertSame(['50', '50', '0', '0'], $this->kept());
        $second = $this->comes($order->refresh(), '10');
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
        $this->issue('B01', '60');
        $this->bring($this->cement, '10');
        $this->assertSame(['10', '10', '0', '0'], $this->kept());
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $second->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
        $this->assertSame(['0', '0', '0', '0'], $this->kept());
        $this->comes($order->refresh(), '10');
        $this->assertSame(['10', '10', '0', '0'], $this->kept());
    }

    /** 60 have come for Bina 01 and were let go. 40 more come and are kept. The first waybill is cancelled: its own 60 lay there for everybody. */
    public function test_a_cancelled_receipt_whose_goods_were_let_go_takes_nothing_from_the_next_one(): void
    {
        $line = $this->toBuy('B01', '100');
        $order = $this->buy([[$line, '100', '10']]);
        $first = $this->comes($order, '60');
        $this->switchTo('manager')->post(route('stock.release', $line->id), ['reason' => 'Hələ lazım deyil'])->assertSessionHasNoErrors();
        $this->assertSame(['60', '0', '0', '60'], $this->kept());
        $this->comes($order->refresh(), '40');
        $this->assertSame(['100', '40', '0', '60'], $this->kept());
        $this->cancelReceipt($first)->assertSessionHasNoErrors();
        $this->assertSame(['40', '40', '0', '0'], $this->kept());
    }

    /** 150 are bought for a request of 100. Bina 02 takes the 20 that were too much, ten bad ones go back, and the next lorry brings others for them. */
    public function test_good_ones_for_bad_ones_are_kept_when_the_surplus_is_gone(): void
    {
        $line = $this->toBuy('B01', '100');
        $order = $this->buy([[$line, '150', '10']], ['lines' => [$line->id => ['excess_reason' => 'Ehtiyat']]]);
        $this->comes($order, '60');
        $second = $this->comes($order->refresh(), '60');
        $this->assertSame(['120', '100', '0', '20'], $this->kept());
        $this->issue('B02', '20');
        $this->toSupplier($second, '10')->assertSessionHasNoErrors();
        $this->assertSame(['90', '90', '0', '0'], $this->kept());
        $this->comes($order->refresh(), '30');
        $this->assertSame(['120', '100', '0', '20'], $this->kept());
    }

    // ---- (c) the schedule

    /** A lorry brings 100 bags, and the building has asked for 60 of them. The other 40 are free on the day when they come, and until then somebody is told to buy them. */
    public function test_what_an_order_has_more_than_its_request_is_for_everybody_before_it_comes_as_well(): void
    {
        [$first, $second] = [$this->needing('B01', '60', '2027-03-08'), $this->needing('B02', '40', '2027-03-08')];
        $line = $this->toBuy('B01', '60');
        $order = $this->buy([[$line, '100', '10']], ['expected_on' => '2027-03-01', 'lines' => [$line->id => ['excess_reason' => 'Maşın 100 kisə gətirir']]]);
        $before = [$this->given($first), $this->given($second)];
        $this->comes($order, '100');
        $this->assertSame([['60', '60', '0', '0'], ['40', '40', '0', '0']], [$this->given($first), $this->given($second)]);
        $this->assertSame([['60', '0', '60', '0'], ['40', '0', '40', '0']], $before);
    }

    /** Every day 30 m³ go into the general area, and the report of Bina 01 counts 26 of them. The work still needs what is not done. */
    public function test_what_was_lost_while_pouring_the_general_area_is_bought_all_the_same(): void
    {
        $concrete = $this->line('3', '200', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        $task = $this->inForce($concrete, '200', '2027-02-22', '2027-03-06');
        foreach (['2027-02-22', '2027-02-23', '2027-02-24', '2027-02-25'] as $day) {
            $this->travelTo("{$day} 18:00");
            $order = $this->ordered($concrete, '30', more: $this->forSite(null));
            $this->pour($this->startReceipt($order), '30', ['UM' => '30']);
            $this->day('B01', [[$concrete, '26']]);
        }
        // A week later nobody will write anything about these days any more.
        $this->travelTo('2027-03-05 09:00');
        $this->assertSame(['96', '0', '0', '96'], $this->given($task));
    }

    /** The general concrete is poured in the evening, and the report of the general area says so. Nobody has asked which building it was: the receipt says the only one. */
    public function test_the_report_of_the_general_area_counts_what_was_poured_in_a_building(): void
    {
        $concrete = $this->line('3', '100', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        $task = $this->inForce($concrete, '100', '2027-02-22', '2027-03-06');
        $order = $this->ordered($concrete, '60', more: $this->forSite(null));
        $this->pour($this->startReceipt($order), '60', ['B01' => '60']);
        $this->assertSame(['40', '0', '0', '40'], $this->given($task));
        $this->day('UM', [[$concrete, '60']]);
        $this->assertSame(['40', '0', '0', '40'], $this->given($task));
    }

    /** In January the road was poured. It was never in the schedule, and the report of Bina 01 has counted it on the same day. In March the kerbs need the same concrete. */
    public function test_what_was_poured_for_a_work_outside_the_schedule_is_not_there_for_another(): void
    {
        $concrete = $this->line('3', '500', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $road = $this->work('4', '90', 'UM', ['name' => 'Daxili yol', 'unit' => 'm³']);
        $kerbs = $this->needing('UM', '100', '2027-03-15', '5', $concrete);
        $order = $this->ordered($concrete, '90', more: $this->forSite(null));
        $this->pour($this->startReceipt($order), '90', ['UM' => '90']);
        $this->day('B01', [[$road, '90']]);
        $this->travelTo('2027-03-09 09:00');
        $this->assertSame(['100', '0', '0', '100'], $this->given($kerbs));
    }

    /** The same in a building: the foundation is not in the schedule, and the foreman has written it into the report of the next day. */
    public function test_what_was_poured_for_another_work_of_the_building_is_not_there_for_this_one(): void
    {
        $concrete = $this->line('3', '500', 'B01', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $foundation = $this->work('4', '60', 'B01', ['name' => 'Bünövrə', 'unit' => 'm³']);
        $columns = $this->needing('B01', '80', '2027-03-15', '5', $concrete);
        $this->travelTo('2027-02-22 18:00');
        $this->pour($this->startReceipt($this->ordered($concrete, '60')), '60', ['B01' => '60']);
        $this->travelTo('2027-02-23 18:00');
        $this->day('B01', [[$foundation, '60']]);
        $this->travelTo('2027-03-09 09:00');
        $this->assertSame(['80', '0', '0', '80'], $this->given($columns));
    }

    /** Thirty bags were used up at the receipt, and nobody has written a report on that day. On the next day thirty more were taken from the site, and the report says for which work. */
    public function test_a_report_that_has_its_own_material_does_not_count_what_was_poured_before(): void
    {
        $task = $this->needing('B01', '100', '2027-02-22', length: 12);
        $this->bring($this->cement, '30');
        $this->issue('B01', '30');
        $this->pour($this->startReceipt($this->ordered($this->cement, '30', more: $this->forSite('B01'))), '30', ['B01' => '30']);
        $this->assertSame(['70', '30', '0', '40'], $this->given($task));
        $this->travelTo('2027-02-23 18:00');
        $this->day('B01', [[$task->line()->sole(), '30']], [[$this->cement, '30']]);
        $this->assertSame(['40', '0', '0', '40'], $this->given($task));
    }

    /** The masonry of Bina 01 is over. Now its foreman asks for cement for the plaster, which the schedule does not name. It is meant for him, and Bina 02 is not told that it has it. */
    public function test_what_a_building_asks_for_after_its_works_is_its_own(): void
    {
        $first = $this->needing('B01', '20', '2027-02-22');
        $this->bring($this->cement, '20');
        $this->issue('B01', '20');
        $this->day('B01', [[$first->line()->sole(), '20']], [[$this->cement, '20']]);
        $this->assertNull($this->given($first));
        $second = $this->needing('B02', '50', '2027-03-03');
        $order = $this->buy([[$this->toBuy('B01', '50'), '50', '10']], ['expected_on' => '2027-03-02']);
        $this->travelTo('2027-02-24 10:00');
        $told = $this->toldToBuy();
        $this->travelTo('2027-03-02 10:00');
        $this->comes($order, '50');
        $this->issue('B01', '50');
        // On the day before the work begins everybody sees that there is nothing.
        $this->assertSame(['50', '0', '0', '50'], $this->given($second));
        $this->assertCount(1, $told, 'the buyer has to hear in time that Bina 02 lacks 50');
    }

    /** The manager takes the cement out of the work, and nothing of that is left in the schedule: it does not know that it has ever named it. So what was ordered for the building stays there, as with everything that the schedule does not name. */
    public function test_what_is_crossed_out_of_a_work_stays_with_the_building_that_has_asked(): void
    {
        $first = $this->needing('B01', '50', '2027-03-08');
        $second = $this->needing('B02', '50', '2027-03-15');
        $this->buy([[$this->toBuy('B01', '50'), '50', '10']], ['expected_on' => '2027-03-01']);
        $this->dropMaterial($first, $first->materials()->sole())->assertSessionHasNoErrors();
        $this->assertNull($this->given($first));
        $this->assertSame(['50', '0', '0', '50'], $this->given($second));
    }

    /** Two brigades pour the road. The storekeeper writes "Ümumi" on one receipt and "Bina 01" on the other. The foreman of Bina 01 reports his own 20, and nobody has to buy them again. */
    public function test_a_building_counts_its_own_concrete_for_the_general_work_first(): void
    {
        $concrete = $this->line('3', '100', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        $road = $this->inForce($concrete, '100', '2027-02-22', '2027-03-06');
        $this->pour($this->startReceipt($this->ordered($concrete, '30', more: $this->forSite(null))), '30', ['UM' => '30']);
        $this->pour($this->startReceipt($this->ordered($concrete, '20', more: $this->forSite(null))), '20', ['B01' => '20']);
        $this->assertSame(['50', '0', '0', '50'], $this->given($road));
        $this->day('B01', [[$concrete, '20']]);
        $this->assertSame(['50', '0', '0', '50'], $this->given($road));
    }

    /** The same, and both reports are written on the next day. All 40 are counted, and 60 have still to be bought. */
    public function test_what_all_reports_have_counted_is_not_taken_off_once_more(): void
    {
        $concrete = $this->line('3', '100', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        $road = $this->inForce($concrete, '100', '2027-02-22', '2027-03-06');
        $this->pour($this->startReceipt($this->ordered($concrete, '20', more: $this->forSite(null))), '20', ['UM' => '20']);
        $this->pour($this->startReceipt($this->ordered($concrete, '20', more: $this->forSite(null))), '20', ['B01' => '20']);
        $this->travelTo('2027-02-23 18:00');
        $this->day('B01', [[$concrete, '20']]);
        $this->day('B02', [[$concrete, '20']]);
        $this->assertSame(['60', '0', '0', '60'], $this->given($road));
    }

    /** The foundation is ready and its report waits for the manager. Its concrete was not poured for the columns, which still need all of theirs. */
    public function test_what_a_work_has_had_whose_report_waits_is_not_there_for_the_next_one(): void
    {
        $concrete = $this->line('3', '500', 'B01', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        [$foundation, $columns] = [$this->needing('B01', '30', '2027-02-22', '4', $concrete, '1'), $this->needing('B01', '40', '2027-02-24', '5', $concrete, '1')];
        $this->travelTo('2027-02-22 18:00');
        $this->pour($this->startReceipt($this->ordered($concrete, '30')), '30', ['B01' => '30']);
        $this->assertSame([null, ['40', '0', '0', '40']], [$this->given($foundation), $this->given($columns)]);
        $report = $this->reported([[$foundation->line()->sole(), '30']]);
        $this->assertSame(['40', '0', '0', '40'], $this->given($columns), 'the report waits for the manager');
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['40', '0', '0', '40'], $this->given($columns));
    }

    /** Two foremen pour on the same day, and each of them writes his own report. The first one is approved, and only a little of the day is left. It is no loss as long as the other report waits for the manager, who reads there which work has had it. */
    public function test_a_little_is_only_lost_when_all_reports_of_the_day_are_approved(): void
    {
        $concrete = $this->line('3', '500', 'B01', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        [$walls, $stairs] = [$this->needing('B01', '100', '2027-02-22', '4', $concrete, '1'), $this->needing('B01', '20', '2027-02-24', '5', $concrete, '1')];
        $this->travelTo('2027-02-22 18:00');
        $this->pour($this->startReceipt($this->ordered($concrete, '35')), '35', ['B01' => '35']);
        $missing = fn (): array => array_map(fn (ScheduleTask $task) => $this->given($task)[3] ?? '0', [$walls, $stairs]);
        $this->assertSame(['65', '20'], $missing());
        $this->fill($second = $this->report('manager', 'B01', ['work_date' => '2027-02-22']), [[$stairs->line()->sole(), '5']]);
        $this->post(route('reports.send', $second->id))->assertSessionHasNoErrors();
        $this->assertSame(['70', '15'], $missing());
        $this->day('B01', [[$walls->line()->sole(), '30']]);
        $this->assertSame(['70', '15'], $missing());
        $this->approve($second->refresh(), 'director')->assertSessionHasNoErrors();
        $this->assertSame(['70', '15'], $missing());
    }

    /** Half is bought from each of two suppliers, and the first brings ten more than he was asked for. Of the second half only 40 are still for Bina 01. Then the rest comes as it was ordered, and nothing changes. */
    public function test_an_order_is_for_everybody_as_far_as_another_one_has_brought_too_much(): void
    {
        $this->needing('B01', '100', '2027-03-15');
        $wall = $this->needing('B02', '10', '2027-03-22');
        $line = $this->toBuy('B01', '100');
        $first = $this->buy([[$line, '50', '10']]);
        $other = Supplier::forceCreate([...collect($this->supplier->getAttributes())->except(['id', 'form_key', 'voen', 'created_at', 'updated_at'])->all(), 'name' => 'Başqa təchizatçı']);
        $second = $this->buy([[$line, '50', '10']], ['supplier_id' => $other->id]);
        $this->comes($first, '60');
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
        $before = $this->given($wall);
        $this->comes($second, '50');
        $this->assertSame(['110', '100', '0', '10'], $this->kept());
        $this->assertSame(['10', '10', '0', '0'], $this->given($wall));
        $this->assertSame(['10', '0', '10', '0'], $before);
    }

    /** 60 were ordered without a reason, and then 60 more with one. The second lorry comes first, and what is too much comes with the other one. */
    public function test_what_is_too_much_comes_with_the_order_that_is_still_on_its_way(): void
    {
        $this->needing('B01', '100', '2027-03-15');
        $wall = $this->needing('B02', '20', '2027-03-22');
        $line = $this->toBuy('B01', '100');
        $older = $this->buy([[$line, '60', '10']]);
        $newer = $this->buy([[$line, '60', '10']], ['lines' => [$line->id => ['excess_reason' => 'Ehtiyat']]]);
        $this->assertSame(['20', '0', '20', '0'], $this->given($wall));
        $this->comes($newer, '60');
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
        $before = $this->given($wall);
        $this->comes($older, '60');
        $this->assertSame(['120', '100', '0', '20'], $this->kept());
        $this->assertSame(['20', '20', '0', '0'], $this->given($wall));
        $this->assertSame(['20', '0', '20', '0'], $before);
    }

    /** Two orders for one request bring 20 too much. The one that was written last comes first, and Bina 01 takes from it what it has asked for. */
    public function test_what_is_too_much_comes_with_the_last_lorry(): void
    {
        $foundation = $this->needing('B01', '100', '2027-03-22');
        $wall = $this->needing('B02', '20', '2027-03-22');
        $line = $this->toBuy('B01', '100');
        $this->buy([[$line, '60', '10']], ['expected_on' => '2027-04-05']);
        $early = $this->buy([[$line, '60', '10']], ['expected_on' => '2027-03-08', 'lines' => [$line->id => ['excess_reason' => 'Ehtiyat']]]);
        $inTime = fn (ScheduleTask $task) => (new Schedule($this->project->fresh()))->materials()->filter(fn (WorkMaterial $need) => $need->work->task->id === $task->id)->map(fn (WorkMaterial $need) => [qty($need->here), qty($need->coming), qty($need->delayed)])->sole();
        // Whatever comes on the 8th is kept for Bina 01, see below. So the wall has nothing of it.
        $this->assertSame([['0', '60', '40'], ['0', '0', '20']], [$inTime($foundation), $inTime($wall)]);
        $this->comes($early, '60');
        $this->assertSame(['60', '60', '0', '0'], $this->kept());
    }

    /** Yesterday Bina 02 got concrete for its own wall. Today Bina 01 has poured some for the yard, which belongs to all of them, and has written so in the report that the manager has not read yet. */
    public function test_a_waiting_report_of_one_building_does_not_count_the_concrete_of_another(): void
    {
        $concrete = $this->line('8', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $yard = $this->needing('UM', '100', '2027-03-08', '21', $concrete);
        $wall = $this->needing('B02', '10', '2027-03-08', '22', $concrete);
        $this->pour($this->startReceipt($this->ordered($concrete, '10', more: $this->forSite(null))), '10', ['B02' => '10']);
        $this->travel(1)->days();
        $this->assertNull($this->given($wall));
        $this->assertSame('100', $this->given($yard)[0]);
        $this->pour($this->startReceipt($this->ordered($concrete, '10', more: $this->forSite(null))), '10', ['B01' => '10']);
        $this->assertNull($this->given($wall));
        $this->assertSame('90', $this->given($yard)[0]);
        $this->fill($report = $this->report('foreman', 'B01'), [[$yard->line, '10']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame([null, '90'], [$this->given($wall), $this->given($yard)[0]]);
    }

    /** The foundation was poured on the first day, and its report still waits for the manager, who is away. On the seventh day the columns get 20 m³. That is not the concrete of the foundation, and two days later it is not either. */
    public function test_a_report_that_waits_for_long_does_not_count_the_concrete_of_today(): void
    {
        $concrete = $this->line('8', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $foundation = $this->needing('B01', '50', '2027-02-22', '21', $concrete);
        $columns = $this->needing('B01', '100', '2027-03-01', '22', $concrete, length: 19);
        $this->pour($this->startReceipt($this->ordered($concrete, '50', more: $this->forSite('B01'))), '50', ['B01' => '50']);
        $this->fill($report = $this->report('foreman', 'B01'), [[$foundation->line()->sole(), '50']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame([null, '100'], [$this->given($foundation), $this->given($columns)[0]]);
        $this->travel(6)->days();
        $this->pour($this->startReceipt($this->ordered($concrete, '20', more: $this->forSite('B01'))), '20', ['B01' => '20']);
        $this->assertSame([null, '80'], [$this->given($foundation), $this->given($columns)[0]]);
        $this->travel(2)->days();
        $this->assertSame([null, '80'], [$this->given($foundation), $this->given($columns)[0]]);
    }

    /** The film stands in the work under two codes: a part of it was asked for before the estimate had it. The report that waits for the manager has used both of them up, each as much as the work wants of it. */
    public function test_a_waiting_report_counts_a_material_under_each_of_its_codes(): void
    {
        $drawn = $this->volume($this->drawing(), 'Hidroizolyasiya', '1500', ['site_id' => $this->site('UM')]);
        $this->decideGap($this->gap($drawn), 'extra')->assertSessionHasNoErrors();
        $form = ['ferq' => "c{$drawn->id}", 'esas' => 'yox', 'name' => 'Hidroizolyasiya', 'unit' => 'm²', 'site_id' => $drawn->site_id, 'extra_reason' => 'Cizgi', 'quantity' => '5', 'needed_on' => '2027-03-10', 'form_key' => $this->key()];
        $this->switchTo('manager')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $film = $this->line('15', '1700', 'UM', ['kind' => 'material', 'name' => 'Hidroizolyasiya', 'unit' => 'm²']);
        $this->switchTo('estimator')->post(route('extras.approve', ExtraMaterial::sole()->id))->assertSessionHasNoErrors();
        $roof = $this->inForce($this->work('4', '100', 'UM', ['name' => 'Dam', 'unit' => 'm²']), '100', '2027-02-22', '2027-03-06');
        $this->putMaterial($roof, $film, ['quantity' => '30', 'delivery_days' => '1'])->assertSessionHasNoErrors();
        $this->putMaterial($roof, ExtraMaterial::sole(), ['quantity' => '60', 'delivery_days' => '1'])->assertSessionHasNoErrors();
        $this->pour($this->startReceipt($this->ordered($film, '45', more: $this->forSite(null))), '45', ['UM' => '45']);
        $this->fill($report = $this->report('foreman', 'UM'), [[$roof->line()->sole(), '50']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $left = (new Schedule($this->project->fresh()))->materials()->mapWithKeys(fn (WorkMaterial $need) => [$need->item()->code() => qty($need->needed)])->all();
        $this->assertEquals([$film->code() => '15', ExtraMaterial::sole()->code() => '30'], $left);
    }

    /** 60 m³ of the general concrete come, and the storekeeper writes "Ümumi". They went into the foundation of Bina 01, and its report of the same day says so. The road of the general area has had nothing. */
    public function test_general_concrete_that_a_building_has_reported_is_not_there_for_the_road(): void
    {
        $concrete = $this->line('3', '500', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        [$foundation, $road] = [$this->needing('B01', '60', '2027-02-22', '4', $concrete, '1'), $this->needing('UM', '90', '2027-02-26', '5', $concrete, '1')];
        $this->travelTo('2027-02-22 12:00');
        $this->pour($this->startReceipt($this->ordered($concrete, '60', more: ['for_site_id' => $this->site('UM')])), '60', ['UM' => '60']);
        $this->travelTo('2027-02-22 18:00');
        $this->approve($this->reported([[$foundation->line()->sole(), '60']]))->assertSessionHasNoErrors();
        $this->travelTo('2027-02-25 09:00');
        $this->assertSame([null, ['90', '0', '0', '90']], [$this->given($foundation), $this->given($road)]);
    }

    /** The foundation has got its concrete, and its report waits for the manager. Meanwhile he takes this work out of the schedule. The columns still need all of theirs, before he has read the report and after it. */
    public function test_a_waiting_report_about_a_work_that_has_left_the_schedule_counts_its_concrete(): void
    {
        $concrete = $this->line('8', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $foundation = $this->needing('B01', '100', '2027-02-22', '21', $concrete, length: 12);
        $columns = $this->needing('B01', '100', '2027-03-01', '22', $concrete, length: 19);
        $this->pour($this->startReceipt($this->ordered($concrete, '10', more: $this->forSite('B01'))), '10', ['B01' => '10']);
        $this->fill($report = $this->report('foreman', 'B01'), [[$foundation->line()->sole(), '10']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame('100', $this->given($columns)[0]);
        $this->leave($foundation)->assertSessionHasNoErrors();
        $this->approveSchedule('Lazım deyil')->assertSessionHasNoErrors();
        $this->assertNotNull($foundation->refresh()->removed_in);
        $this->assertSame('100', $this->given($columns)[0], 'the report waits for the manager');
        $this->approve($report, 'director')->assertSessionHasNoErrors();
        $this->assertSame('100', $this->given($columns)[0]);
    }

    /** Concrete is bought for the road, and the lorry has poured it at Bina 01. Nobody has to buy it once more. */
    public function test_a_request_for_the_general_work_is_done_when_a_building_has_poured_it(): void
    {
        $concrete = $this->line('3', '100', 'UM', ['name' => 'Beton', 'unit' => 'm³']);
        $road = $this->inForce($concrete, '100', '2027-02-22', '2027-03-06');
        $this->decide($line = $this->ask($concrete, '60', ['for_site_id' => $this->site('UM')]), '0')->assertSessionHasNoErrors();
        $this->pour($this->startReceipt($this->buy([[$line, '60', '10']])), '60', ['B01' => '60']);
        $this->assertSame(['40', '0', '0', '40'], $this->given($road));
        $this->assertSame('done', $line->refresh()->status);
    }

    /** Concrete for the whole project, and it went to two buildings. Their reports have counted it. Whoever orders it once more is asked for a reason. */
    public function test_what_two_buildings_have_poured_of_the_general_concrete_is_not_bought_twice(): void
    {
        $concrete = $this->line('3', '500', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        [$first, $second] = [$this->needing('B01', '60', '2027-02-22', '4', $concrete, '1'), $this->needing('B02', '30', '2027-02-22', '6', $concrete, '1')];
        $this->decide($line = $this->ask($concrete, '90', ['for_site_id' => $this->site('UM')]), '0')->assertSessionHasNoErrors();
        $this->pour($this->startReceipt($this->buy([[$line, '90', '80']])), '90', ['B01' => '60', 'B02' => '30']);
        $this->approve($this->reported([[$first->line()->sole(), '60']]))->assertSessionHasNoErrors();
        $other = $this->report('foreman', 'B02');
        $this->fill($other, [[$second->line()->sole(), '30']]);
        $this->post(route('reports.send', $other->id))->assertSessionHasNoErrors();
        $this->approve($other->refresh())->assertSessionHasNoErrors();
        $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $this->orderForm([[$line, '90', '80']]))->assertSessionHasErrors();
        $this->assertSame(['done', 1], [$line->refresh()->status, PurchaseOrder::count()]);
    }

    /** Bina 01 has asked, the storekeeper has written that it was used up on the general area, and the report of Bina 01 has counted it. */
    public function test_what_the_receipt_calls_general_is_not_bought_twice_for_the_building_that_asked(): void
    {
        $concrete = $this->line('3', '500', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        $first = $this->needing('B01', '60', '2027-02-22', '4', $concrete, '1');
        $this->decide($line = $this->ask($concrete, '60', ['for_site_id' => $this->site('B01')]), '0')->assertSessionHasNoErrors();
        $this->pour($this->startReceipt($this->buy([[$line, '60', '80']])), '60', ['UM' => '60']);
        $this->approve($this->reported([[$first->line()->sole(), '60']]))->assertSessionHasNoErrors();
        $this->assertSame('done', $line->refresh()->status);
    }
}
