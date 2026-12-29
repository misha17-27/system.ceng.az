<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\ScheduleTask;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** General material is meant for one building or another. The schedule knows for which, and says so when it is put aside for the wrong one. */
class ScheduleReservesTest extends TestCase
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

    private function site(string $code): int
    {
        return $this->project->sites()->where('code', $code)->sole()->id;
    }

    /** A work of this building, six days long, that needs so much of the cement by its first day. */
    private function needing(string $site, string $cement, string $from, string $seq = '2', EstimateLine|ExtraMaterial|null $item = null): ScheduleTask
    {
        $task = $this->inForce($this->work($seq, '100', $site, ['name' => "Bünövrə {$site}"]), '100', $from, date('Y-m-d', strtotime("{$from} +5 days")));
        $this->putMaterial($task, $item ?? $this->cement, ['quantity' => $cement, 'delivery_days' => '3'])->assertSessionHasNoErrors();

        return $task;
    }

    /** @param array<string, string> $kept what is put aside from now on, by the code of the building */
    private function putAside(array $kept, EstimateLine|ExtraMaterial|null $item = null, string $owner = 'company'): TestResponse
    {
        $version = $this->switchTo('storekeeper')->versionOf($url = route('stock.reserve', [$this->project->id, ($item ?? $this->cement)->ref()]));
        $sites = [];
        foreach ($kept as $code => $quantity) {
            $sites[$this->site($code)] = $quantity;
        }

        return $this->post($url, ['kept' => [$owner => $sites], 'reason' => 'Qrafik dəyişib', 'version' => $version, 'form_key' => $this->key()]);
    }

    private function need(ScheduleTask $task): WorkMaterial
    {
        return (new Schedule($this->project->fresh()))->materials()->sole(fn (WorkMaterial $need) => $need->work->task->id === $task->id);
    }

    /** @return list<string> what is here for this work, what comes in time, what comes too late and what is missing */
    private function given(ScheduleTask $task): array
    {
        $need = $this->need($task);

        return array_map(fn (BigDecimal $number) => (string) $number->strippedOfTrailingZeros()->toScale(0), [$need->here, $need->coming, $need->delayed, $need->missing]);
    }

    /** A second or a third time the same material is asked for only with a reason. */
    private function forSite(?string $code): array
    {
        return ['for_site_id' => $code === null ? 'none' : $this->site($code), 'excess_reason' => 'Yenə lazımdır'];
    }

    // ---- whose material it is

    /** 100 in the store, 60 of them for Bina 01. Bina 02 begins earlier and needs 60: it lacks 20, whether those 60 still lie in the store or have been handed out. */
    public function test_what_is_kept_for_one_building_is_not_there_for_another(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->bring($this->cement, '100');
        $this->assertSame([['60', '0', '0', '0'], ['40', '0', '0', '20']], [$this->given($earlier), $this->given($later)]);
        $this->putAside(['B01' => '60'])->assertSessionHasNoErrors();
        $this->assertSame([['40', '0', '0', '20'], ['60', '0', '0', '0']], [$this->given($earlier), $this->given($later)]);
        $this->move($this->cement, 'ver', '60', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->assertSame([['40', '0', '0', '20'], ['60', '0', '0', '0']], [$this->given($earlier), $this->given($later)]);
        // It has come back and belongs to nobody any more, so the first work has it again.
        $this->move($this->cement, 'qaytar', '60', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->assertSame([['60', '0', '0', '0'], ['40', '0', '0', '20']], [$this->given($earlier), $this->given($later)]);
    }

    /** The works that are written down for the whole project have a part of their own, like any building. */
    public function test_the_general_works_are_a_building_of_their_own(): void
    {
        [$general, $first] = [$this->needing('UM', '50', '2027-03-22', '9'), $this->needing('B01', '80', '2027-03-15')];
        $this->line('3', '10', 'B02');
        $this->bring($this->cement, '100');
        $this->assertSame([['80', '0', '0', '0'], ['20', '0', '0', '30']], [$this->given($first), $this->given($general)]);
        $this->putAside(['UM' => '40'])->assertSessionHasNoErrors();
        $this->assertSame([['60', '0', '0', '20'], ['40', '0', '0', '10']], [$this->given($first), $this->given($general)]);
        $this->move($this->cement, 'ver', '40', ['for_site_id' => $this->site('UM')])->assertSessionHasNoErrors();
        $this->assertSame([['60', '0', '0', '20'], ['40', '0', '0', '10']], [$this->given($first), $this->given($general)]);
    }

    /** A request that does not know its building yet, and what was handed out without one, are there for whoever begins first. */
    public function test_what_belongs_to_nobody_in_particular_goes_by_the_days(): void
    {
        [$later, $earlier] = [$this->needing('B01', '70', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->bring($this->cement, '100');
        $this->move($this->cement, 'ver', '30')->assertSessionHasNoErrors();
        $this->decide($this->ask($this->cement, '10', $this->forSite(null)), '10')->assertSessionHasNoErrors();
        $this->assertSame([['60', '0', '0', '0'], ['40', '0', '0', '30']], [$this->given($earlier), $this->given($later)]);
        // What the buyer has taken from the store for a request of Bina 01 is kept for it like what was put aside by hand.
        $this->decide($this->ask($this->cement, '55', $this->forSite('B01')), '55')->assertSessionHasNoErrors();
        $this->assertSame([['45', '0', '0', '15'], ['55', '0', '0', '15']], [$this->given($earlier), $this->given($later)]);
        $this->assertNumbers(['0', '55'], [$this->need($earlier)->own, $this->need($later)->own]);
    }

    /** With one building nobody has to share. What is written down for it is only its own once there is another one. */
    public function test_one_building_shares_with_nobody(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('UM', '60', '2027-03-15', '9')];
        $this->bring($this->cement, '100');
        $this->move($this->cement, 'ver', '60')->assertSessionHasNoErrors();
        $this->ordered($this->cement, '20', more: ['excess_reason' => 'Ehtiyat']);
        $this->assertSame([['60', '0', '0', '0'], ['40', '20', '0', '0']], [$this->given($earlier), $this->given($later)]);
        $this->line('3', '10', 'B02');
        $this->assertSame([['40', '20', '0', '0'], ['60', '0', '0', '0']], [$this->given($earlier), $this->given($later)]);
    }

    /** Bought because of a drawing, and written into the estimate later: the same film lies under two codes, and something of each of them is kept for Bina 01. */
    public function test_a_material_with_two_codes_is_one_heap_for_every_building(): void
    {
        [$first, $second] = [$this->work('2', '100', 'B01', ['name' => 'Dam B01']), $this->work('2', '100', 'B02', ['name' => 'Dam B02'])];
        $drawn = $this->volume($this->drawing(), 'Hidroizolyasiya', '150', ['site_id' => $this->site('UM')]);
        $this->decideGap($this->gap($drawn), 'extra')->assertSessionHasNoErrors();
        $form = ['ferq' => "c{$drawn->id}", 'esas' => 'yox', 'name' => 'Hidroizolyasiya', 'unit' => 'm²', 'site_id' => $drawn->site_id, 'extra_reason' => 'Cizgi', 'quantity' => '5', 'needed_on' => '2027-03-10', 'form_key' => $this->key()];
        $this->switchTo('manager')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $this->post(route('requests.send', MaterialRequest::sole()->id))->assertSessionHasNoErrors();
        $order = $this->ordered($extra = ExtraMaterial::with('site')->sole(), '50', more: $this->forSite('B01'));
        $film = $this->line('15', '170', 'UM', ['kind' => 'material', 'name' => 'Hidroizolyasiya']);
        [$later, $earlier] = [$this->inForce($first, '100', '2027-03-22', '2027-03-27'), $this->inForce($second, '100', '2027-03-15', '2027-03-20')];
        foreach ([[$later, '70'], [$earlier, '60']] as [$task, $quantity]) {
            $this->putMaterial($task, $film, ['quantity' => $quantity, 'delivery_days' => '3'])->assertSessionHasNoErrors();
        }
        $this->bring($film, '40');
        $this->putAside(['B01' => '10'], $film)->assertSessionHasNoErrors();
        // Bina 01 waits for 50 of its own and has 10. Bina 02 has what is free, and nothing of them.
        $this->assertSame([['30', '0', '0', '30'], ['10', '50', '0', '10']], [$this->given($earlier), $this->given($later)]);
        $this->receive($order, '50');
        $this->assertSame([['30', '0', '0', '30'], ['60', '0', '0', '10']], [$this->given($earlier), $this->given($later)]);
        $this->assertEqualsCanonicalizing([$film->ref(), $extra->ref()], $this->need($later)->refs);
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        $this->move($extra, 'ver', '50', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->assertSame([['30', '0', '0', '30'], ['60', '0', '0', '10']], [$this->given($earlier), $this->given($later)]);
    }

    // ---- what has not come yet

    /** What was ordered for a building is for its works first, although another one begins earlier. What these works leave goes by the days, like an order that names no building. */
    public function test_an_order_is_for_the_building_that_has_asked(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $order = $this->ordered($this->cement, '40', more: $this->forSite('B01'));
        $this->assertSame([['0', '0', '0', '60'], ['0', '40', '0', '20']], [$this->given($earlier), $this->given($later)]);
        $this->ordered($this->cement, '30', more: $this->forSite(null));
        $this->assertSame([['0', '30', '0', '30'], ['0', '40', '0', '20']], [$this->given($earlier), $this->given($later)]);
        $more = $this->ordered($this->cement, '40', more: $this->forSite('B01'));
        $this->assertSame([['0', '50', '0', '10'], ['0', '60', '0', '0']], [$this->given($earlier), $this->given($later)]);
        // No work of the third building needs cement, so nobody knows how much of this it wants.
        $this->line('3', '10', 'B03');
        $this->ordered($this->cement, '100', more: $this->forSite('B03'));
        $this->assertSame([['0', '50', '0', '10'], ['0', '60', '0', '0']], [$this->given($earlier), $this->given($later)]);
        // It has come: from now on it is kept for the building that has asked, and the other one gets nothing of it.
        $this->receive($order, '40');
        $this->receive($more, '40');
        $this->assertSame([['0', '30', '0', '30'], ['60', '0', '0', '0']], [$this->given($earlier), $this->given($later)]);
    }

    public function test_a_request_is_for_the_building_that_has_asked(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $asked = function () use ($earlier, $later): array {
            return array_map(fn (ScheduleTask $task) => array_map(fn (BigDecimal $number) => qty($number), [$this->need($task)->asked, $this->need($task)->toAsk()]), [$earlier, $later]);
        };
        $this->ask($this->cement, '25', $this->forSite('B01'));
        $this->assertSame([['0', '60'], ['25', '35']], $asked());
        $this->ask($this->cement, '10', $this->forSite(null));
        $this->assertSame([['10', '50'], ['25', '35']], $asked());
        $this->ask($this->cement, '55', $this->forSite('B01'));
        $this->assertSame([['30', '30'], ['60', '0']], $asked());
        $this->line('3', '10', 'B03');
        $this->ask($this->cement, '100', $this->forSite('B03'));
        $this->assertSame([['30', '30'], ['60', '0']], $asked());
    }

    /** The buyer sees for which work each request has to be bought, and that is a work of the building that has asked. */
    public function test_the_buyer_goes_by_the_works_of_the_building_that_has_asked(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->line('3', '10', 'B03');
        $lines = [];
        foreach ([['B01', '11', '2027-03-01'], ['B02', '12', '2027-03-02'], [null, '13', '2027-03-03'], ['B03', '14', '2027-02-25']] as [$code, $quantity, $day]) {
            $lines[$quantity] = $this->decided($this->cement, $quantity, ['needed_on' => $day, ...$this->forSite($code)]);
        }
        $page = $this->page('purchases', ['project' => $this->project->id], 'buyer');
        $this->assertSays(['sifariş № 2 Bünövrə B02 (B02-002), son alış günü: 11.03.2027 12 kisə', 'sifariş № 3 Bünövrə B02 (B02-002), son alış günü: 11.03.2027 13 kisə', 'sifariş № 1 Bünövrə B01 (B01-002), son alış günü: 18.03.2027 11 kisə'], $page);
        // No work of the third building needs it, so its request goes by the day that was written in it.
        $this->assertSays(['25.02.2027 tarixinə, sifariş № 4 14 kisə'], $page);
        $this->assertSame(['14 kisə', '12 kisə', '13 kisə', '11 kisə'], array_map(fn (string $quantity) => "{$quantity} kisə", $this->inTurn($page, array_keys($lines))));
        $this->assertSame([[], []], [$this->need($earlier)->orders, $this->need($later)->orders]);
    }

    /** @param list<int|string> $quantities @return list<string> in the order in which they stand on the page */
    private function inTurn(string $page, array $quantities): array
    {
        usort($quantities, fn (int|string $one, int|string $other) => strpos($page, "{$one} kisə") <=> strpos($page, "{$other} kisə"));

        return array_map(strval(...), $quantities);
    }
}
