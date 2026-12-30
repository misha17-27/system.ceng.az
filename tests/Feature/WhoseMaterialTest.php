<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\Receipt;
use App\Models\ScheduleTask;
use App\Models\StockMovement;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\Handed;
use App\Support\Supply\Kept;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Whose the general material is: on the site, in the store, in the schedule, and after it was poured. Days in which one document is late, wrong or written twice. */
class WhoseMaterialTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase {
        ChecksSchedule::setUp as prepareSchedule;
    }

    private EstimateLine $cement;

    protected function setUp(): void
    {
        $this->prepareSchedule();
        $this->cement = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə']);
        foreach (['B01', 'B02'] as $code) {
            $this->line('9', '1000', $code, ['name' => 'Hörgü', 'kind' => 'work', 'unit' => 'm³']);
        }
        $this->project = $this->project->fresh();
    }

    private function site(string $code): int
    {
        return $this->project->sites()->where('code', $code)->sole()->id;
    }

    private function wall(string $code): EstimateLine
    {
        return EstimateLine::with(['site', 'estimate'])->where('seq', '9')->where('site_id', $this->site($code))->sole();
    }

    /** A second or a third time the same material is asked for only with a reason. */
    private function forSite(?string $code): array
    {
        return ['for_site_id' => $code === null ? 'none' : $this->site($code), 'excess_reason' => 'Yenə lazımdır'];
    }

    private function issue(string $code, string $quantity, array $more = [], EstimateLine|ExtraMaterial|null $item = null): TestResponse
    {
        return $this->move($item ?? $this->cement, 'ver', $quantity, ['for_site_id' => $code === '' ? 'none' : $this->site($code), ...$more])->assertSessionHasNoErrors();
    }

    private function back(string $code, string $quantity, array $more = [], EstimateLine|ExtraMaterial|null $item = null): TestResponse
    {
        return $this->move($item ?? $this->cement, 'qaytar', $quantity, ['for_site_id' => $code === '' ? 'none' : $this->site($code), ...$more]);
    }

    /** @return array<string, string> what lies on the site for whom */
    private function held(EstimateLine|ExtraMaterial|null $item = null): array
    {
        $handed = Handed::ofItem($item ?? $this->cement, $this->project->id);

        return ['B01' => qty($handed->held($this->site('B01'))), 'B02' => qty($handed->held($this->site('B02'))), '' => qty($handed->held(null))];
    }

    /** @return list<string> in the store, kept for B01, for B02, free */
    private function kept(EstimateLine|ExtraMaterial|null $item = null): array
    {
        $kept = Kept::ofItem($item ?? $this->cement, $this->project->id);

        return array_map(fn ($number) => qty($number), [$kept->stock->at('stock'), $kept->forSite($this->site('B01')), $kept->forSite($this->site('B02')), $kept->free()]);
    }

    private function claim(MaterialRequestLine $line): string
    {
        return qty(Kept::ofLines([$line->id])[$line->id] ?? 0);
    }

    private function toBuy(string $code, string $quantity, EstimateLine|ExtraMaterial|null $item = null): MaterialRequestLine
    {
        $this->decide($line = $this->ask($item ?? $this->cement, $quantity, $this->forSite($code)), '0')->assertSessionHasNoErrors();

        return $line;
    }

    private function comes($order, string $quantity): Receipt
    {
        $this->postReceipt($receipt = $this->startReceipt($order), [$quantity], ['confirm_over' => '1'])->assertSessionHasNoErrors();

        return $receipt->refresh();
    }

    private function toSupplier(Receipt $receipt, string $quantity, EstimateLine|ExtraMaterial|null $item = null): TestResponse
    {
        return $this->move($item ?? $this->cement, 'techizatciya', $quantity, ['receipt_line_id' => $receipt->lines()->first()->id, 'reason' => 'Zay']);
    }

    private function undo(?StockMovement $movement = null): TestResponse
    {
        $movement ??= StockMovement::latest('id')->first();

        return $this->switchTo('storekeeper')->post(route('stock.reverse', $movement->id), ['reason' => 'Səhv yazılıb']);
    }

    /** Written, sent and approved. The foreman writes one report a day for a building. */
    private function day(string $code, array $works, array $materials = [], int $daysAgo = 0, string $who = 'foreman'): DailyReport
    {
        $this->fill($report = $this->report($who, $code, ['work_date' => today()->subDays($daysAgo)->format('Y-m-d')]), $works, $materials);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report->refresh(), $who === 'manager' ? 'director' : 'manager')->assertSessionHasNoErrors();
        $this->assertSame('approved', $report->refresh()->status);

        return $report;
    }

    /** The report was wrong. @param callable(DailyReport): void $change */
    private function correctReport(DailyReport $report, callable $change): DailyReport
    {
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazmışam'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $report->id)->latest('id')->firstOrFail();
        $change($new);
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new->refresh())->assertSessionHasNoErrors();
        $this->assertSame('approved', $new->refresh()->status);

        return $new;
    }

    /** A work of this building that needs so much of the material by its first day. */
    private function needing(string $site, string $quantity, string $from, string $seq = '2', EstimateLine|ExtraMaterial|null $item = null, string $days = '3', int $length = 5): ScheduleTask
    {
        $task = $this->inForce($this->work($seq, $quantity, $site, ['name' => "Bünövrə {$site}", 'unit' => 'm³']), $quantity, $from, date('Y-m-d', strtotime("{$from} +{$length} days")));
        $this->putMaterial($task, $item ?? $this->cement, ['quantity' => $quantity, 'delivery_days' => $days])->assertSessionHasNoErrors();

        return $task;
    }

    /** @return ?list<string> needed, here, on its way, missing. Null: it needs nothing */
    private function given(ScheduleTask $task): ?array
    {
        $need = (new Schedule($this->project->fresh()))->materials()->first(fn (WorkMaterial $need) => $need->work->task->id === $task->id);

        return $need ? array_map(fn ($number) => qty($number), [$need->needed, $need->here, $need->coming->plus($need->delayed), $need->missing]) : null;
    }

    /** @return list<string> what the buyer is told to buy */
    private function toldToBuy(string $who = 'buyer'): array
    {
        return array_values(array_filter($this->told($who), fn (string $text) => str_starts_with($text, 'purchase')));
    }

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
        $this->project = $this->makeProject('Bir binalı layihə');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $cement = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə']);
        $this->line('9', '1000', 'B01');
        $this->project = $this->project->fresh();
        $general = $this->needing('UM', '50', '2027-02-24', '2', $cement);
        $this->bring($cement, '50');
        $this->move($cement, 'ver', '50')->assertSessionHasNoErrors();
        $this->assertSame(['50', '50', '0', '0'], $this->given($general));
        $this->switchTo('manager')->post(route('sites.store', $this->project->id), ['code' => 'B02', 'name' => 'Bina 02'])->assertSessionHasNoErrors();
        $this->project = $this->project->fresh();
        $this->assertSame(['50', '50', '0', '0'], $this->given($general));
        $this->assertSame([], $this->toldToBuy());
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

    /** @param array<string, string> $uses by building */
    private function pour(Receipt $receipt, string $quantity, array $uses): Receipt
    {
        $line = $receipt->lines()->sole();
        $this->post(route('receipts.save', $receipt->id), ['action' => "uses-{$line->id}", 'lines' => [$line->id => ['quantity' => $quantity]]]);
        $this->post(route('receipts.uses', [$receipt->id, $line->id]), ['rows' => collect($uses)->mapWithKeys(fn (string $some, string $code) => [$this->site($code) => $some])->all()])->assertSessionHasNoErrors();
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'confirm_over' => '1', 'lines' => [$line->id => ['quantity' => $quantity, 'uses' => $line->refresh()->usesMark()]]])->assertSessionHas('success');

        return $receipt->refresh();
    }
}
