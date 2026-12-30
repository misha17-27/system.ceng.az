<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
    private function putAside(array $kept, EstimateLine|ExtraMaterial|null $item = null, string $owner = 'company', ?string $key = null): TestResponse
    {
        $version = $this->switchTo('storekeeper')->versionOf($url = route('stock.reserve', [$this->project->id, ($item ?? $this->cement)->ref()]));
        $sites = [];
        foreach ($kept as $code => $quantity) {
            $sites[$this->site($code)] = $quantity;
        }

        return $this->post($url, ['kept' => [$owner => $sites], 'reason' => 'Qrafik dəyişib', 'version' => $version, 'form_key' => $key ?? $this->key()]);
    }

    /** What the page proposes by the schedule. @return array<string, string> by the code of the building, in the order of the page */
    private function filled(EstimateLine|ExtraMaterial|null $item = null, string $owner = 'company'): array
    {
        $page = $this->switchTo('manager')->get(route('stock.reserve', [$this->project->id, ($item ?? $this->cement)->ref(), 'qrafik' => 1]))->assertOk()->getContent();
        preg_match_all('/name="kept\['.$owner.'\]\[(\d+)\]" value="([^"]*)"/', $page, $found, PREG_SET_ORDER);
        $codes = $this->project->sites()->pluck('code', 'id');

        return array_column(array_map(fn (array $box) => [$codes[$box[1]], $box[2]], $found), 1, 0);
    }

    /** What the page where it is put aside says, without what stands in the boxes. */
    private function reservePage(EstimateLine|ExtraMaterial|null $item = null, string $who = 'manager'): string
    {
        return $this->page('stock.reserve', [$this->project->id, ($item ?? $this->cement)->ref()], $who);
    }

    /** @return list<string> what this person is told about material that is put aside for the wrong building. What has been read is marked */
    private function toldOf(string $who = 'manager'): array
    {
        return array_values(array_map(fn (string $text) => preg_replace('/^reserve:? /', '', $text), array_filter($this->told($who), fn (string $text) => str_starts_with($text, 'reserve'))));
    }

    /** Moves the first day of a work of six days, and has it approved. */
    private function shift(ScheduleTask $task, string $from): void
    {
        $this->change($task, ['starts_on' => $from, 'ends_on' => date('Y-m-d', strtotime("{$from} +5 days"))])->assertSessionHasNoErrors();
        $this->approveSchedule('Növbə dəyişib')->assertSessionHasNoErrors();
    }

    /** So much of the work was done today, and the report is approved. */
    private function done(ScheduleTask $task, string $quantity, string $site = 'B01', ?string $cement = null): void
    {
        $this->fill($report = $this->report(site: $site), [[$task->line()->sole(), $quantity]], $cement === null ? [] : [[$this->cement, $cement]]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report->refresh())->assertSessionHasNoErrors();
        $this->assertSame('approved', $report->refresh()->status);
    }

    /** What was changed past the pages is counted with whatever happens next in the project. */
    private function countAnew(): void
    {
        DB::table('projects')->update(['reminded_on' => null]);
        $this->project->fresh()->exclusively(fn () => null);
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

    /** With one building nobody has to share, and nobody is asked for whom something is. So the second one changes nothing in what is there already. */
    public function test_one_building_shares_with_nobody(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('UM', '60', '2027-03-15', '9')];
        $this->bring($this->cement, '100');
        $this->move($this->cement, 'ver', '60')->assertSessionHasNoErrors();
        $this->ordered($this->cement, '20', more: ['excess_reason' => 'Ehtiyat']);
        $this->assertSame([['60', '0', '0', '0'], ['40', '20', '0', '0']], [$this->given($earlier), $this->given($later)]);
        $this->line('3', '10', 'B02');
        $this->assertSame([['60', '0', '0', '0'], ['40', '20', '0', '0']], [$this->given($earlier), $this->given($later)]);
    }

    /**
     * Bought because of a drawing, and written into the estimate later: the same film lies under two codes. Bina 01 needs 70 of it on 22.03 and has asked for 50, Bina 02 needs 60 on 15.03.
     *
     * @return array{EstimateLine, ExtraMaterial, PurchaseOrder, ScheduleTask, ScheduleTask} both codes, the order for Bina 01, and the works: first the later one
     */
    private function film(): array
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

        return [$film, $extra, $order, $later, $earlier];
    }

    /** What is kept for Bina 01 under either of the two codes is there for its works, and for nobody else. */
    public function test_a_material_with_two_codes_is_one_heap_for_every_building(): void
    {
        [$film, $extra, $order, $later, $earlier] = $this->film();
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

    /** What was ordered for a building is for its works, although another one begins earlier. If it is too much for them, nobody else is promised the rest: when it comes, it is kept for the building that has asked. */
    public function test_an_order_is_for_the_building_that_has_asked(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $order = $this->ordered($this->cement, '40', more: $this->forSite('B01'));
        $this->assertSame([['0', '0', '0', '60'], ['0', '40', '0', '20']], [$this->given($earlier), $this->given($later)]);
        $this->ordered($this->cement, '30', more: $this->forSite(null));
        $this->assertSame([['0', '30', '0', '30'], ['0', '40', '0', '20']], [$this->given($earlier), $this->given($later)]);
        $more = $this->ordered($this->cement, '40', more: $this->forSite('B01'));
        $this->assertSame([['0', '30', '0', '30'], ['0', '60', '0', '0']], [$this->given($earlier), $this->given($later)]);
        // No work of the third building needs cement, so nobody knows how much of this it wants.
        $this->line('3', '10', 'B03');
        $this->ordered($this->cement, '100', more: $this->forSite('B03'));
        $this->assertSame([['0', '30', '0', '30'], ['0', '60', '0', '0']], [$this->given($earlier), $this->given($later)]);
        // On the day when it comes nobody hears anything new.
        $toBuy = fn (): array => array_values(array_filter($this->told('buyer'), fn (string $text) => str_starts_with($text, 'purchase')));
        $told = $toBuy();
        $this->receive($order, '40');
        $this->receive($more, '40');
        $this->assertSame([['0', '30', '0', '30'], ['60', '0', '0', '0']], [$this->given($earlier), $this->given($later)]);
        $this->assertSame($told, $toBuy());
    }

    /** Bina 01 has got along with less than it had asked for, and its work is over. What lies there for its request and what is still on the way is for the next building. */
    public function test_what_a_building_does_not_need_any_more_goes_to_the_others(): void
    {
        [$first, $second] = [$this->needing('B01', '100', '2027-02-22'), $this->needing('B02', '80', '2027-03-08')];
        $order = $this->ordered($this->cement, '100', more: $this->forSite('B01'));
        $this->ask($this->cement, '10', $this->forSite('B01'));
        $this->receive($order, '60');
        $this->travelTo('2027-02-24 18:00');
        $this->assertSame([['60', '40', '0', '0'], ['0', '0', '0', '80']], [$this->given($first), $this->given($second)]);
        $this->done($first, '60');
        $this->closeWork($first)->assertSessionHasNoErrors();
        $this->assertSame(['60', '20', '0', '0'], $this->given($second));
        // What people have put aside for it by hand stays, and they are told that it is too much.
        $this->bring($this->cement, '60');
        $this->putAside(['B01' => '20'])->assertSessionHasNoErrors();
        $this->assertSame(['80', '0', '0', '0'], $this->given($second));
        $this->assertCount(1, $this->toldOf());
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
        $this->assertSame([['10', '50'], ['60', '0']], $asked());
        $this->line('3', '10', 'B03');
        $this->ask($this->cement, '100', $this->forSite('B03'));
        $this->assertSame([['10', '50'], ['60', '0']], $asked());
    }

    /** With one building nobody is asked which one it is for. The second one changes nothing in what the works have already, and the reminders are counted anew at once. */
    public function test_a_second_building_takes_nothing_from_the_general_works(): void
    {
        $this->line('3', '10', 'B01');
        $general = $this->needing('UM', '80', '2027-03-08', '9');
        $this->receive($this->ordered($this->cement, '50'), '50');
        $this->ordered($this->cement, '30', more: ['excess_reason' => 'Yenə lazımdır'])->update(['expected_on' => '2027-03-01']);
        $this->countAnew();
        $this->assertSame(['50', '30', '0', '0'], $this->given($general));
        $told = $this->told('buyer');
        $this->switchTo('manager')->post(route('sites.store', $this->project->id), ['code' => 'B02', 'name' => 'Bina 02'])->assertSessionHasNoErrors();
        $this->project = $this->project->fresh();
        $this->assertSame(['50', '30', '0', '0'], $this->given($general));
        $this->assertSame($told, $this->told('buyer'));
        $this->assertWarningsAreTrue();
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

    // ---- where it is put aside

    /** What is free goes to the work that begins first, and the page says for every building what the schedule says. */
    public function test_the_page_proposes_what_the_schedule_would_give(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->bring($this->cement, '100');
        $this->assertSays(['Bina B02 15.03.2027 tarixinə, Bünövrə B02 60 kisə 0 kisə 0 kisə', 'Bina B01 22.03.2027 tarixinə, Bünövrə B01 60 kisə 0 kisə 0 kisə', 'Qrafikə görə doldur'], $this->reservePage());
        $this->assertSame(['B02' => '60', 'B01' => '40', 'UM' => '0'], $this->filled());
        $this->putAside($this->filled())->assertSessionHasNoErrors();
        $this->assertSame([['60', '0', '0', '0'], ['40', '0', '0', '20']], [$this->given($earlier), $this->given($later)]);
        // Nobody loses anything to the schedule: Bina 01 keeps its 40 although Bina 02 begins earlier and lacks something again.
        $this->putAside(['B02' => '30'])->assertSessionHasNoErrors();
        $this->move($this->cement, 'silinme', '10', ['place' => 'stock', 'reason' => 'Yaş olub', 'sure' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['B02' => '50', 'B01' => '40', 'UM' => '0'], $this->filled());
        // What was handed out for it and what is kept for its request is there already.
        $this->move($this->cement, 'ver', '25', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->decide($this->ask($this->cement, '10', $this->forSite('B02')), '10')->assertSessionHasNoErrors();
        $this->assertSays(['Bünövrə B02 60 kisə 0 kisə 10 kisə', 'Bünövrə B01 60 kisə 25 kisə 0 kisə'], $this->reservePage());
        $this->assertSame(['B02' => '40', 'B01' => '15', 'UM' => '0'], $this->filled());
    }

    /** A building has more than one work. Its last one does not come before the first one of another building, or the button itself would put the material aside for the wrong one. */
    public function test_the_works_of_the_buildings_take_turns(): void
    {
        [$first, $second, $third] = [$this->needing('B01', '50', '2027-03-08'), $this->needing('B02', '60', '2027-03-22'), $this->needing('B01', '100', '2027-04-05', '3')];
        $this->bring($this->cement, '90');
        $this->bring($this->cement, '10', source: 'customer');
        $this->assertSame(['B01' => '50', 'B02' => '40', 'UM' => '0'], $this->filled());
        $this->assertSame(['B01' => '0', 'B02' => '10', 'UM' => '0'], $this->filled(owner: 'customer'));
        $this->assertStringContainsString('Bina B01 08.03.2027 tarixinə, Bünövrə B01 150 kisə', $this->reservePage());
        $this->putAside($this->filled())->assertSessionHasNoErrors();
        $this->putAside(['B02' => '10'], owner: 'customer')->assertSessionHasNoErrors();
        $this->assertSame([['50', '0', '0', '0'], ['50', '0', '0', '10'], ['0', '0', '0', '100']], [$this->given($first), $this->given($second), $this->given($third)]);
        // There is nothing left to give, and nobody has what another one needs before.
        $this->assertStringNotContainsString('Qrafikə görə doldur', $this->reservePage());
        $this->assertSame([], $this->toldOf());
    }

    /** The general works stand in the queue like a building, and whoever needs nothing stands below, whatever it has. */
    public function test_the_queue_begins_with_whoever_needs_it_first(): void
    {
        [$this->needing('B02', '30', '2027-03-22'), $this->needing('UM', '20', '2027-03-15', '9')];
        [$this->line('3', '10', 'B01'), $this->line('3', '10', 'B03')];
        $this->bring($this->cement, '45');
        $this->assertSame(['UM' => '20', 'B02' => '25', 'B01' => '0', 'B03' => '0'], $this->filled());
        $this->assertStringContainsString('Bina B01 Qrafikdə bu material yoxdur', $this->reservePage());
        $this->putAside(['B03' => '15'])->assertSessionHasNoErrors();
        $this->assertSame(['UM' => '20', 'B02' => '10', 'B01' => '0', 'B03' => '15'], $this->filled());
    }

    /** What lies for the building under the other code counts as well, and the page says so: otherwise its numbers would not add up. */
    public function test_the_page_knows_the_other_code_of_a_material(): void
    {
        [$film, $extra, $order] = $this->film();
        $this->bring($film, '40');
        $this->putAside(['B01' => '5'], $film)->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Başqa kodla', $this->reservePage($film));
        $this->receive($order, '50');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        $this->assertSays(['Bina B02 15.03.2027 tarixinə, Dam B02 60 m² 0 m² 0 m²', 'Bina B01 22.03.2027 tarixinə, Dam B01 Başqa kodla bu bina üçün 50 m² var 70 m² 0 m² 0 m²'], $this->reservePage($film));
        $this->assertSame(['B02' => '35', 'B01' => '5', 'UM' => '0'], $this->filled($film));
        // On the page of the other code it is the other way round. Nothing of that one is free.
        $this->assertSays(['Dam B02 60 m² 0 m² 0 m²', 'Dam B01 Başqa kodla bu bina üçün 5 m² var 70 m² 0 m² 50 m²'], $this->reservePage($extra));
        $this->assertStringNotContainsString('Qrafikə görə doldur', $this->reservePage($extra));
        // Bina 02 has 35 now, so 15 more are all that Bina 01 can get of the next delivery.
        $this->putAside($this->filled($film), $film)->assertSessionHasNoErrors();
        $this->bring($film, '100');
        $this->assertSame(['B02' => '60', 'B01' => '20', 'UM' => '0'], $this->filled($film));
    }

    // ---- put aside for the wrong building

    /** 30 are put aside for Bina 01, and then Bina 02 is moved before it. Nobody touches the reserve, but whoever can do that is told. Once it is moved, there is nothing to say. */
    public function test_a_reserve_that_another_building_needs_earlier_is_told_of(): void
    {
        [, $two] = [$this->needing('B01', '30', '2027-03-15'), $this->needing('B02', '30', '2027-03-22')];
        $this->bring($this->cement, '30');
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $this->assertSame([[], []], [$this->toldOf('manager'), $this->toldOf('storekeeper')]);
        $this->shift($two, '2027-03-08');
        $text = 'Bina B02 üçün 08.03.2027 tarixindən 30 kisə çatmır. Bina B01 üçün 30 kisə ayrılıb, qrafikə görə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 0, Bina B02 üçün 30 kisə ayırın';
        $this->assertSame(["Sement (UM-001): {$text}"], $this->toldOf('manager'));
        $this->assertSame(["Sement (UM-001): {$text}"], $this->toldOf('storekeeper'));
        foreach (['director', 'estimator', 'foreman', 'buyer', 'finance', 'customer'] as $who) {
            $this->assertSame([], $this->toldOf($who), $who);
        }
        $this->assertSame(['B02' => '0', 'B01' => '30', 'UM' => '0'], $this->filled());
        $notice = Notice::where('type', 'reserve')->where('notifiable_id', $this->people['manager']->id)->sole();
        $this->switchTo('manager')->get(route('notices.open', $notice->id))->assertRedirect(route('stock.reserve', [$this->project->id, $this->cement->ref()]));
        $this->assertStringContainsString($text, $this->reservePage());
        $this->assertSame(["(oxunub): Sement (UM-001): {$text}"], $this->toldOf('manager'));
        $this->putAside(['B01' => '0', 'B02' => '30'])->assertSessionHasNoErrors();
        $this->assertSame([[], [], 0], [$this->toldOf('manager'), $this->toldOf('storekeeper'), Notice::where('type', 'reserve')->count()]);
        $this->assertStringNotContainsString('çatmır', $this->reservePage());
    }

    /** 60 of 100 are put aside for Bina 01. The 40 that are free do for a part of the first work, so only 20 have to be moved, and Bina 01 keeps the others. */
    public function test_no_more_is_moved_than_is_lacking(): void
    {
        [$later, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->bring($this->cement, '100');
        $this->putAside(['B01' => '60'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 15.03.2027 tarixindən 20 kisə çatmır. Bina B01 üçün 60 kisə ayrılıb, qrafikə görə 22.03.2027 tarixindən lazımdır. Bina B01 üçün 40, Bina B02 üçün 20 kisə ayırın'], $this->toldOf());
        $this->putAside(['B01' => '40', 'B02' => '20'])->assertSessionHasNoErrors();
        $this->assertSame([['60', '0', '0', '0'], ['40', '0', '0', '20']], [$this->given($earlier), $this->given($later)]);
        $this->assertSame([], $this->toldOf());
    }

    /** What two works of the later building need goes back from its last one, and its first one keeps what it needs before the other building does. */
    public function test_only_what_is_needed_later_can_be_moved(): void
    {
        [$this->needing('B01', '20', '2027-03-08'), $this->needing('B01', '40', '2027-04-05', '3')];
        [$first, $second] = [$this->needing('B02', '25', '2027-03-15'), $this->needing('B02', '30', '2027-03-29', '3')];
        $this->bring($this->cement, '70');
        $this->putAside(['B01' => '60', 'B02' => '10'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 15.03.2027 tarixindən 45 kisə çatmır. Bina B01 üçün 60 kisə ayrılıb, qrafikə görə ondan 40 kisə 05.04.2027 tarixindən lazımdır. Bina B01 üçün 20, Bina B02 üçün 50 kisə ayırın'], $this->toldOf());
        // The second work of Bina 02 comes after all of Bina 01 now, and has to wait.
        $this->shift($second, '2027-04-12');
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 15.03.2027 tarixindən 15 kisə çatmır. Bina B01 üçün 60 kisə ayrılıb, qrafikə görə ondan 40 kisə 05.04.2027 tarixindən lazımdır. Bina B01 üçün 45, Bina B02 üçün 25 kisə ayırın'], $this->toldOf());
        // On one day with the last work of Bina 01 nobody is before anybody.
        $this->shift($first, '2027-04-05');
        $this->assertSame([], $this->toldOf());
    }

    /** More than the works of the building still need. Whoever lacks something gets it, whatever the day, and the rest is free. */
    public function test_more_than_a_building_needs_is_told_of(): void
    {
        $one = $this->needing('B01', '60', '2027-03-15');
        $this->line('3', '10', 'B02');
        $this->bring($this->cement, '100');
        $this->putAside(['B01' => '80'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B01 üçün 80 kisə ayrılıb, qrafikə görə ondan 60 kisə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 60 kisə ayırın, qalanı sərbəst olsun'], $this->toldOf());
        $this->putAside(['B01' => '60'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        // Half of the work is not to be done after all.
        $this->change($one, ['quantity' => '50'])->assertSessionHasNoErrors();
        $this->approveSchedule('Həcm azalıb')->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B01 üçün 60 kisə ayrılıb, qrafikə görə ondan 30 kisə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 30 kisə ayırın, qalanı sərbəst olsun'], $this->toldOf());
        $this->needing('B02', '50', '2027-03-22');
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 22.03.2027 tarixindən 10 kisə çatmır. Bina B01 üçün 60 kisə ayrılıb, qrafikə görə ondan 30 kisə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 30, Bina B02 üçün 10 kisə ayırın, qalanı sərbəst olsun'], $this->toldOf());
        $this->putAside(['B01' => '30', 'B02' => '10'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
    }

    /** What lies on the site for the building and what is kept for its requests is used first, and cannot be put aside for another one. Only what was put aside by hand is spoken of. */
    public function test_only_what_was_put_aside_by_hand_is_spoken_of(): void
    {
        [$one, $two] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->bring($this->cement, '100');
        $this->decide($this->ask($this->cement, '30', $this->forSite('B01')), '30')->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        // Bina 02 lacks 10, and Bina 01 has 50 on the site for later. That is no reserve.
        $this->assertSame([['50', '0', '0', '10'], ['50', '0', '0', '10'], []], [$this->given($two), $this->given($one), $this->toldOf()]);
        $this->putAside(['B01' => '25'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 15.03.2027 tarixindən 35 kisə çatmır. Bina B01 üçün 25 kisə ayrılıb, qrafikə görə ondan 10 kisə 22.03.2027 tarixindən lazımdır. Bina B01 üçün 0, Bina B02 üçün 25 kisə ayırın'], $this->toldOf());
    }

    /** If the schedule has never named the material for this building, nobody knows how much it needs. Once its last work has ended or has left the schedule, it needs nothing. */
    public function test_a_building_that_the_schedule_does_not_name_is_left_alone(): void
    {
        [$one, $two] = [$this->needing('B01', '40', '2027-03-15'), $this->needing('B02', '30', '2027-03-22')];
        $this->line('3', '10', 'B03');
        $this->bring($this->cement, '100');
        $this->putAside(['B01' => '40', 'B02' => '30', 'B03' => '30'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        $this->travelTo('2027-03-15 18:00');
        $this->done($one, '10');
        $this->assertSame(['Sement (UM-001): Bina B01 üçün 40 kisə ayrılıb, qrafikə görə ondan 36 kisə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 36 kisə ayırın, qalanı sərbəst olsun'], $this->toldOf());
        $this->closeWork($one)->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B01 üçün 40 kisə ayrılıb, qrafikə görə artıq lazım deyil. Bu rezervi sərbəst buraxın'], $this->toldOf());
        $this->assertStringContainsString('Bina B01 Qrafikdə bu material yoxdur', $this->reservePage());
        $this->putAside(['B01' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        $this->leave($two)->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        $this->approveSchedule('Bina 02 dayandı')->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 30 kisə ayrılıb, qrafikə görə artıq lazım deyil. Bu rezervi sərbəst buraxın'], $this->toldOf());
        // Another work of this building is being planned, and nobody has approved it yet. It may well need all of that.
        $new = $this->planned($this->work('4', '100', 'B02'), '100', '2027-04-05', '2027-04-10');
        $this->putMaterial($new, $this->cement, ['quantity' => '30'])->assertSessionHasNoErrors();
        $this->approveSchedule('Yeni iş')->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
    }

    /** Told once. What is handed out and reported, and a new day, only bring the numbers up to date. It is news again when somebody has changed the reserve or the schedule, and it goes away when enough has come. */
    public function test_a_wrong_reserve_is_news_once(): void
    {
        [, $earlier] = [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $this->bring($this->cement, '60');
        $this->putAside(['B01' => '60'])->assertSessionHasNoErrors();
        $says = fn (string $lacks, string $kept, string $later, string $to, string $day = '15.03.2027') => "Sement (UM-001): Bina B02 üçün {$day} tarixindən {$lacks} kisə çatmır. Bina B01 üçün {$kept} kisə ayrılıb, qrafikə görə ".($later === $kept ? '' : "ondan {$later} kisə ")."22.03.2027 tarixindən lazımdır. Bina B01 üçün ".((int) $later - (int) $to).", Bina B02 üçün {$to} kisə ayırın";
        $this->assertSame([$says('60', '60', '60', '60')], $this->toldOf());
        $this->reads('manager');
        $this->travelTo('2027-03-15 18:00');
        $this->assertSame(['(oxunub): '.$says('60', '60', '60', '60')], $this->toldOf());
        $this->move($this->cement, 'ver', '10', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->assertSame(['(oxunub): '.$says('60', '50', '50', '50')], $this->toldOf());
        $this->done($earlier, '50', 'B02');
        $this->assertSame(['(oxunub): '.$says('30', '50', '50', '30')], $this->toldOf());
        // Somebody has changed it, and not enough. Pressed twice, that is no second change.
        $this->putAside(['B01' => '45'], key: $key = $this->key())->assertSessionHasNoErrors();
        $this->assertSame([$says('25', '45', '45', '25')], $this->toldOf());
        $this->reads('manager');
        $this->putAside(['B01' => '45'], key: $key)->assertSessionHas('success', 'Rezerv saxlanıldı.');
        $this->assertSame(['(oxunub): '.$says('25', '45', '45', '25')], $this->toldOf());
        $this->change($earlier, ['ends_on' => '2027-03-25'])->assertSessionHasNoErrors();
        $this->approveSchedule('Usta azdır')->assertSessionHasNoErrors();
        $this->assertSame(['(oxunub): '.$says('25', '45', '45', '25')], $this->toldOf());
        $this->change($earlier, ['quantity' => '90'])->assertSessionHasNoErrors();
        $this->approveSchedule('Həcm azalıb')->assertSessionHasNoErrors();
        $this->assertSame([$says('19', '45', '45', '19')], $this->toldOf());
        $this->bring($this->cement, '40');
        $this->assertSame([], $this->toldOf());
        $this->assertSame(0, Notice::where('type', 'reserve')->count());
    }

    /** The manager keeps more for Bina 01 than it needs, and does so on purpose. When the part of its first work is handed out, only the numbers change. */
    public function test_a_handout_does_not_make_it_news_again(): void
    {
        [$this->needing('B01', '30', '2027-03-08'), $this->needing('B01', '30', '2027-03-22', '3')];
        $this->line('4', '10', 'B02');
        $this->bring($this->cement, '100');
        $this->putAside(['B01' => '80'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->toldOf());
        $this->reads('manager');
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->assertSame(['(oxunub): Sement (UM-001): Bina B01 üçün 50 kisə ayrılıb, qrafikə görə ondan 30 kisə 22.03.2027 tarixindən lazımdır. Bina B01 üçün 30 kisə ayırın, qalanı sərbəst olsun'], $this->toldOf());
        $this->move($this->cement, 'ver', '30', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->assertSame(['(oxunub): Sement (UM-001): Bina B01 üçün 20 kisə ayrılıb, qrafikə görə artıq lazım deyil. Bu rezervi sərbəst buraxın'], $this->toldOf());
        // Another plan is news.
        $this->shift(ScheduleTask::orderByDesc('id')->first(), '2027-03-29');
        $this->assertStringNotContainsString('oxunub', $this->toldOf()[0]);
    }

    /** The manager and the storekeepers. Where a project has neither, the directors. Whoever cannot do anything about it any more is rid of it. */
    public function test_whoever_can_change_the_reserve_is_told(): void
    {
        [$this->needing('B01', '30', '2027-03-22'), $this->needing('B02', '30', '2027-03-15')];
        $this->bring($this->cement, '30');
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $told = function (): array {
            $this->countAnew();

            return User::whereIn('id', Notice::where('type', 'reserve')->select('notifiable_id'))->orderBy('username')->pluck('username')->all();
        };
        $this->assertSame(['manager', 'pricer', 'storekeeper'], $told());
        $this->people['storekeeper']->setRoles(['foreman']);
        $this->project->members()->detach($this->people['pricer']);
        $this->assertSame(['manager'], $told());
        $this->people['storekeeper']->setRoles(['storekeeper']);
        $this->project->members()->detach($this->people['manager']);
        $this->assertSame(['storekeeper'], $told());
        $this->people['storekeeper']->forceFill(['is_active' => false])->save();
        $this->assertSame(['director'], $told());
    }

    /** Whoever opens the page where it is put aside has read of it, in whatever way they came there. For the others it is as new as before. */
    public function test_whoever_opens_the_page_of_the_reserve_has_read_of_it(): void
    {
        [$this->needing('B01', '30', '2027-03-22'), $this->needing('B02', '30', '2027-03-15')];
        $this->bring($this->cement, '30');
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $isRead = fn (string $who): bool => Notice::where('type', 'reserve')->where('notifiable_id', $this->people[$who]->id)->sole()->read_at !== null;
        $this->reservePage(who: 'estimator');
        $this->assertSame([false, false], [$isRead('manager'), $isRead('storekeeper')]);
        $this->reservePage(who: 'storekeeper');
        $this->assertSame([false, true], [$isRead('manager'), $isRead('storekeeper')]);
    }

    /** While the storekeeper saves a reserve, the manager has another plan approved. Whoever comes second counts what the first one has left. */
    public function test_two_people_leave_one_true_notification(): void
    {
        [$this->needing('B01', '30', '2027-03-15'), $two = $this->needing('B02', '30', '2027-03-22')];
        $this->bring($this->cement, '40');
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $this->meanwhile(fn () => ScheduleTask::whereKey($two->id)->update(['starts_on' => '2027-03-08', 'ends_on' => '2027-03-13']));
        $this->putAside(['B01' => '35'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B02 üçün 08.03.2027 tarixindən 25 kisə çatmır. Bina B01 üçün 35 kisə ayrılıb, qrafikə görə ondan 30 kisə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 10, Bina B02 üçün 25 kisə ayırın'], $this->toldOf());
        $this->assertSame(1, Notice::where('type', 'reserve')->where('notifiable_id', $this->people['manager']->id)->count());
        $this->assertWarningsAreTrue();
    }

    /** Nobody needs anything in a project that is handed over or closed, and with one building there is nobody else to give it to. */
    public function test_where_nobody_needs_it_there_is_nothing_to_say(): void
    {
        [$this->needing('B01', '30', '2027-03-22'), $this->needing('B02', '30', '2027-03-15')];
        $this->bring($this->cement, '30');
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->toldOf());
        $this->saveProject(['status' => 'handed', 'handed_on' => '2027-02-22'])->assertSessionHas('success');
        $this->assertSame([], $this->toldOf());
        $this->assertStringNotContainsString('çatmır', $this->reservePage());
        $this->saveProject(['status' => 'active'])->assertSessionHas('success');
        $this->assertCount(1, $this->toldOf());
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        $this->reopenProject()->assertSessionHasNoErrors();
        $this->assertCount(1, $this->toldOf());
        // The second building is taken out of the project: whatever is written down for the first one, it is the only one.
        EstimateLine::where('site_id', $this->site('B02'))->update(['site_id' => $this->site('UM'), 'seq' => '8']);
        $this->project->sites()->where('code', 'B02')->delete();
        $this->countAnew();
        $this->assertSame([], $this->toldOf());
    }

    /** The works for the whole project give and take like a building, and are called by their own name. */
    public function test_the_general_works_are_told_of_by_their_name(): void
    {
        [$first, $general] = [$this->needing('B01', '30', '2027-03-15'), $this->needing('UM', '20', '2027-03-22', '9')];
        $this->line('3', '10', 'B02');
        $this->bring($this->cement, '30');
        $this->putAside(['UM' => '20'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): Bina B01 üçün 15.03.2027 tarixindən 20 kisə çatmır. Ümumi işlər üçün 20 kisə ayrılıb, qrafikə görə 22.03.2027 tarixindən lazımdır. Ümumi işlər üçün 0, Bina B01 üçün 20 kisə ayırın'], $this->toldOf());
        $this->putAside(['UM' => '0', 'B01' => '30'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        $this->shift($general, '2027-03-08');
        $this->assertSame(['Sement (UM-001): Ümumi işlər üçün 08.03.2027 tarixindən 20 kisə çatmır. Bina B01 üçün 30 kisə ayrılıb, qrafikə görə 15.03.2027 tarixindən lazımdır. Bina B01 üçün 10, Ümumi işlər üçün 20 kisə ayırın'], $this->toldOf());
        $this->assertSame([['0', '0', '0', '20'], ['30', '0', '0', '0']], [$this->given($general), $this->given($first)]);
    }

    /** The same film lies under two codes, and each of them is put aside on a page of its own. Whoever has put one of them right finds the other one right as well, or with other numbers. */
    public function test_both_codes_of_a_material_are_told_of(): void
    {
        [$film, $extra, $order] = $this->film();
        $this->bring($film, '40');
        $this->receive($order, '50');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        $this->putAside(['B01' => '40'], $film)->assertSessionHasNoErrors();
        // Its works need 70, and 50 lie there for its request already.
        $text = "Hidroizolyasiya ({$film->code()}): Bina B02 üçün 15.03.2027 tarixindən 60 m² çatmır. Bina B01 üçün 40 m² ayrılıb, qrafikə görə ondan 20 m² 22.03.2027 tarixindən lazımdır. Bina B01 üçün 0, Bina B02 üçün 40 m² ayırın";
        $this->assertSame([$text], $this->toldOf());
        $line = $order->lines()->sole()->request_line_id;
        $this->switchTo('manager')->post(route('stock.release', $line), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->putAside(['B01' => '50'], $extra)->assertSessionHasNoErrors();
        $other = "Hidroizolyasiya ({$extra->code()}): Bina B02 üçün 15.03.2027 tarixindən 60 m² çatmır. Bina B01 üçün 50 m² ayrılıb, qrafikə görə ondan 30 m² 22.03.2027 tarixindən lazımdır. Bina B01 üçün 0, Bina B02 üçün 50 m² ayırın";
        $this->assertSame([$text, $other], $this->toldOf());
        $this->putAside(['B01' => '0', 'B02' => '40'], $film)->assertSessionHasNoErrors();
        $this->assertSame(["Hidroizolyasiya ({$extra->code()}): Bina B02 üçün 15.03.2027 tarixindən 20 m² çatmır. Bina B01 üçün 50 m² ayrılıb, qrafikə görə 22.03.2027 tarixindən lazımdır. Bina B01 üçün 30, Bina B02 üçün 20 m² ayırın"], $this->toldOf());
        $this->putAside(['B01' => '30', 'B02' => '20'], $extra)->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
    }

    /** The schedule names the film for Bina 01 under one code, and it is put aside there under the other one. When the work is over, it is too much all the same. */
    public function test_the_other_code_of_a_material_is_named_as_well(): void
    {
        [, $extra, $order, $later] = $this->film();
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertSessionHasNoErrors();
        // 50 of them come for the request of Bina 01.
        $this->bring($extra, '90');
        $this->putAside(['B01' => '40'], $extra->refresh()->load('site'))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-23 18:00');
        $this->done($later, '60');
        $this->closeWork($later)->assertSessionHasNoErrors();
        $this->assertCount(1, $told = $this->toldOf());
        $this->assertStringContainsString('Bina B01 üçün 40 m² ayrılıb', $told[0]);
    }

    /** A newer version of the estimate has left the cement out, and it lies in the store all the same. Its page still opens, and there it can be made free. */
    public function test_a_material_that_has_left_the_estimate_can_be_made_free(): void
    {
        [$this->needing('B01', '30', '2027-03-22'), $this->line('3', '10', 'B02')];
        $this->bring($this->cement, '30');
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
        $this->cement->forceFill(['removed_in' => 2])->save();
        $this->countAnew();
        $this->assertSame(['Sement (UM-001): Bina B01 üçün 30 kisə ayrılıb, qrafikə görə artıq lazım deyil. Bu rezervi sərbəst buraxın'], $this->toldOf());
        $this->assertStringContainsString('artıq lazım deyil. Bu rezervi sərbəst buraxın.', $this->reservePage());
        $this->putAside(['B01' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->toldOf());
    }

    /** A third of ten sacks was used twice, and the reports say 3.3333 each time. What is left over by that is not worth a word. */
    public function test_what_only_comes_from_rounding_is_not_spoken_of(): void
    {
        $task = $this->needing('B01', '10', '2027-03-15');
        $this->line('3', '10', 'B02');
        $this->change($task, ['quantity' => '90'])->assertSessionHasNoErrors();
        $this->putMaterial($task, $this->cement, ['quantity' => '10', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        $this->approveSchedule('Ölçü dəqiqləşib')->assertSessionHasNoErrors();
        $this->bring($this->cement, '10');
        $this->putAside(['B01' => '10'])->assertSessionHasNoErrors();
        $this->travelTo('2027-03-16 18:00');
        $this->move($this->cement, 'ver', '6.6666', ['for_site_id' => $this->site('B01')])->assertSessionHasNoErrors();
        $this->done($task, '30', cement: '3.3333');
        $this->travelTo('2027-03-17 18:00');
        $this->done($task, '30', cement: '3.3333');
        $this->assertNumbers(['3.3333', '3.3333'], [$this->need($task)->needed, $this->need($task)->own]);
        $this->assertNumbers(['0.0001'], [$this->need($task)->spare]);
        $this->assertSame([], $this->toldOf());
    }

    // ---- when it is counted

    /** How often the warnings are counted anew while this is done. After it they must be true in any case. */
    private function counted(callable $do): int
    {
        $count = 0;
        $isOver = false;
        DB::listen(function (QueryExecuted $query) use (&$count, &$isOver): void {
            $count += ! $isOver && str_starts_with($query->sql, 'update "projects" set "reminded_on"') ? 1 : 0;
        });
        $do();
        $isOver = true;
        $this->assertWarningsAreTrue();

        return $count;
    }

    /** To count the warnings of a big project takes longer than to hand something out. So that is only done where a work may have more or less now: with material that several buildings share, and with whatever comes and goes. */
    public function test_the_warnings_are_counted_when_a_building_gets_or_loses_something(): void
    {
        [$this->needing('B01', '60', '2027-03-22'), $this->needing('B02', '60', '2027-03-15')];
        $wood = $this->line('5', '100', 'B01', ['kind' => 'material', 'name' => 'Taxta']);
        $this->bring($this->cement, '100');
        $this->bring($wood, '100');
        $asked = fn (EstimateLine $item, string $quantity) => $this->ask($item, $quantity, $item->site->isGeneral() ? $this->forSite('B01') : ['excess_reason' => 'Yenə lazımdır']);
        $undo = fn () => $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::latest('id')->first()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        foreach ([[$this->cement, 1], [$wood, 0]] as [$item, $expected]) {
            $for = $expected ? ['for_site_id' => $this->site('B01')] : [];
            $line = null;
            foreach ([
                'handed out' => fn () => $this->move($item, 'ver', '10', $for)->assertSessionHasNoErrors(),
                'taken back' => fn () => $this->move($item, 'qaytar', '5', $for)->assertSessionHasNoErrors(),
                'a mistake' => $undo,
                'kept for a request' => function () use (&$line, $item, $asked): void {
                    $this->decide($line = $asked($item, '20'), '20')->assertSessionHasNoErrors();
                },
                'the buyer thinks again' => function () use (&$line): void {
                    $this->switchTo('buyer')->post(route('purchases.decide', $line->id), ['undo' => '1'])->assertSessionHasNoErrors();
                },
                'kept once more' => function () use (&$line): void {
                    $this->decide($line, '15')->assertSessionHasNoErrors();
                },
                'nobody needs it for the request' => function () use (&$line): void {
                    $this->switchTo('manager')->post(route('stock.release', $line->id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
                },
            ] as $what => $do) {
                $this->assertSame($expected, $this->counted($do), "{$item->name}: {$what}");
            }
            $this->decide($line = $asked($item, '10'), '5')->assertSessionHasNoErrors();
            $this->assertSame($expected, $this->counted(fn () => $this->switchTo('manager')->post(route('requests.cancel', $line->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors()), "{$item->name}: the request is cancelled");
            $this->assertSame(0, $this->counted(fn () => $asked($item, '1')), "{$item->name}: asked for");
            $this->assertSame(1, $this->counted(fn () => $this->move($item, 'silinme', '1', ['place' => 'stock', 'reason' => 'Yaş olub', 'sure' => 1])->assertSessionHasNoErrors()), "{$item->name}: spoilt");
        }
        $this->assertSame(1, $this->counted(fn () => $this->putAside(['B01' => '30'])->assertSessionHasNoErrors()));
        $this->assertSame(0, $this->counted(fn () => $this->putAside(['B01' => '30'])->assertSessionHas('warning', 'Heç nə dəyişməyib.')));
    }

    /** With one building all of it is for the same works, wherever it lies. */
    public function test_with_one_building_nothing_is_counted_for_what_is_handed_out(): void
    {
        $this->needing('B01', '60', '2027-03-22');
        $this->bring($this->cement, '100');
        $this->assertSame(0, $this->counted(fn () => $this->move($this->cement, 'ver', '10')->assertSessionHasNoErrors()));
        $this->assertSame(0, $this->counted(fn () => $this->move($this->cement, 'qaytar', '5')->assertSessionHasNoErrors()));
    }

    /** The notification calls the building by its name, so another name must not leave the old one there. */
    public function test_a_building_that_is_called_otherwise_is_called_so_in_the_notification(): void
    {
        [$this->needing('B01', '30', '2027-03-22'), $this->needing('B02', '30', '2027-03-15')];
        $this->bring($this->cement, '30');
        $this->assertSame(0, $this->counted(fn () => $this->renameSite('B01', 'Məktəb')->assertSessionHas('success')));
        $this->putAside(['B01' => '30'])->assertSessionHasNoErrors();
        $this->reads('manager');
        $this->assertSame(1, $this->counted(fn () => $this->renameSite('B02', 'Yataqxana')->assertSessionHas('success')));
        // Nothing else has changed, so nobody has to read it once more.
        $this->assertSame(['(oxunub): Sement (UM-001): Yataqxana üçün 15.03.2027 tarixindən 30 kisə çatmır. Məktəb üçün 30 kisə ayrılıb, qrafikə görə 22.03.2027 tarixindən lazımdır. Məktəb üçün 0, Yataqxana üçün 30 kisə ayırın'], $this->toldOf());
    }

    /** A notification has room for 250 characters, and what has to be done stands at the end of it. With names like these it says the codes of the buildings, and the page where it leads says the names. */
    public function test_what_has_to_be_done_is_not_cut_off_by_long_names(): void
    {
        [$this->needing('B01', '40', '2027-03-22'), $this->needing('B02', '30', '2027-03-15')];
        $this->renameSite('B01', '14 nömrəli yaşayış binası')->assertSessionHas('success');
        $this->renameSite('B02', 'Mətbəx və yeməkxana bloku')->assertSessionHas('success');
        $this->bring($this->cement, '60');
        $this->putAside(['B01' => '60'])->assertSessionHasNoErrors();
        $this->assertSame(['Sement (UM-001): B02 üçün 15.03.2027 tarixindən 30 kisə çatmır. B01 üçün 60 kisə ayrılıb, qrafikə görə ondan 40 kisə 22.03.2027 tarixindən lazımdır. B01 üçün 30, B02 üçün 30 kisə ayırın'], $this->toldOf());
        $this->assertStringContainsString('Mətbəx və yeməkxana bloku üçün 15.03.2027 tarixindən 30 kisə çatmır. 14 nömrəli yaşayış binası üçün 60 kisə ayrılıb, qrafikə görə ondan 40 kisə 22.03.2027 tarixindən lazımdır. 14 nömrəli yaşayış binası üçün 30, Mətbəx və yeməkxana bloku üçün 30 kisə ayırın.', $this->reservePage());
    }

    /** @param list<int|string> $quantities @return list<string> in the order in which they stand on the page */
    private function inTurn(string $page, array $quantities): array
    {
        usort($quantities, fn (int|string $one, int|string $other) => strpos($page, "{$one} kisə") <=> strpos($page, "{$other} kisə"));

        return array_map(strval(...), $quantities);
    }
}
