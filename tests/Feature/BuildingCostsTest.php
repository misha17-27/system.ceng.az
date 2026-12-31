<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Site;
use App\Models\StockMovement;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Summary\Costs;
use App\Support\Supply\Handed;
use App\Support\Supply\Supply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 17: what the general material has cost every building that used it. */
class BuildingCostsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        foreach (['B01' => 'Bina 1', 'B02' => 'Bina 2', 'B03' => 'Bina 3'] as $code => $name) {
            $this->project->sites()->create(['code' => $code, 'name' => $name]);
        }
    }

    private function general(string $seq, string $name, string $unit = 'ədəd'): EstimateLine
    {
        return $this->line($seq, '1000', 'UM', ['name' => $name, 'unit' => $unit, 'kind' => 'material', 'labor_price' => null]);
    }

    /**
     * Handed out and used up, as the daily reports of these buildings say.
     *
     * @param  array<string, string>  $used  how much, by building
     */
    private function spent(EstimateLine|ExtraMaterial $item, array $used, string $owner = 'company', int $daysAgo = 0): void
    {
        foreach ($used as $site => $quantity) {
            $this->move($item, 'ver', $quantity, ['owner' => $owner])->assertSessionHasNoErrors();
            $report = $this->report('foreman', $site, ['work_date' => today()->subDays($daysAgo)->format('Y-m-d'), 'idle_reason' => 'Yağış']);
            $this->fill($report, [], [[$item, $quantity, $owner]]);
            $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
            $this->approve($report)->assertSessionHasNoErrors();
        }
    }

    private function page(EstimateLine|ExtraMaterial $item, string $who = 'director'): string
    {
        return $this->switchTo($who)->get(route('stock.item', [$this->project->id, $item->ref()]))->assertOk()->getContent();
    }

    /** @return array<string, string> what the table with the buildings says about each of them */
    private function buildings(EstimateLine|ExtraMaterial $item, string $who = 'director'): array
    {
        preg_match_all('/<tr><td class="what"><strong>(.*?)<\/strong>(.*?)<\/tr>/s', explode('</table>', explode('id="rezerv"', $this->page($item, $who))[1])[0], $rows);

        return array_map($this->said(...), array_combine($rows[1], $rows[2]));
    }

    /** The page of all costs with one kind opened. */
    private function opened(string $kind = 'material', array $more = []): string
    {
        return route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'nov' => $kind, ...$more]);
    }

    /** @return list<string> what stands on the page of this material: "Bina 1 4 800,00" */
    private function costs(string $kind = 'material'): array
    {
        $page = $this->switchTo('director')->get($this->opened($kind))->assertOk()->getContent();
        preg_match_all('/<div>(.*?)<\/div>/s', explode('</dl>', explode('Binalar üzrə işlədilən material, AZN</h2>', $page)[1] ?? '')[0], $rows);

        return array_map($this->said(...), $rows[1]);
    }

    /** Every building together is what the used material of the project has cost, and each of them opens its own part of it. */
    private function assertCostsAddUp(string $kind = 'material'): void
    {
        $project = $this->project->fresh(['sites', 'estimates']);
        $costs = fn (?Site $site = null) => new Costs([$project->id], new Sums([$project->id]), site: $site);
        $buildings = $costs()->buildings($project, $kind);
        $all = [(string) (new ProjectMoney($project))->used(), (string) $costs()->kinds()[$kind]->amount, (string) Debts::sum(array_filter(array_column($buildings, 'amount')))];
        $this->assertSame([$all[0], $all[0], $all[0]], $all);
        foreach (array_filter($buildings, fn (object $one) => $one->code !== null) as $one) {
            $this->assertSame([(string) ($one->amount ?? '0.00'), $one->isPart], [(string) ($here = $costs($project->sites->firstWhere('code', $one->code))->kinds()[$kind])->amount, $here->isPart]);
        }
    }

    /** What the buildings have cost together is what the used material has cost, to the last qəpik. */
    private function assertAddsUp(EstimateLine|ExtraMaterial $item): void
    {
        $stock = Supply::stock($this->project->id, [$item->ref()]);
        $this->assertSame((string) $stock[$item->ref()]->usedValue(), (string) Debts::sum(Handed::of($this->project->id, $stock)[$item->ref()]->costs()));
    }

    public function test_30_pieces_for_100_in_three_buildings(): void
    {
        $lamp = $this->general('1', 'Lampa');
        $this->bring($lamp, '30', '3.3333');
        $this->assertNumbers(['100'], [$this->stock($lamp)->boughtValue()]);
        $this->spent($lamp, ['B02' => '10', 'B01' => '10', 'B03' => '10']);
        $this->assertSame(['0 ədəd 0 ədəd 10 ədəd 33,34 AZN', '0 ədəd 0 ədəd 10 ədəd 33,33 AZN', '0 ədəd 0 ədəd 10 ədəd 33,33 AZN', '0 ədəd 0 ədəd 0 ədəd 0,00 AZN'], array_values($this->buildings($lamp)));
        $this->assertAddsUp($lamp);
        // The largest one takes the rest, wherever it stands: 14 + 8 + 8 of 100 are 46,666, 26,666 and 26,666.
        $wire = $this->general('2', 'Naqil', 'm');
        $this->bring($wire, '30', '3.3333');
        $this->spent($wire, ['B01' => '8', 'B02' => '8', 'B03' => '14'], daysAgo: 1);
        $this->assertSame(['0 m 0 m 8 m 26,67 AZN', '0 m 0 m 8 m 26,67 AZN', '0 m 0 m 14 m 46,66 AZN', '0 m 0 m 0 m 0,00 AZN'], array_values($this->buildings($wire)));
        $this->assertAddsUp($wire);
    }

    public function test_90_cubic_metres_by_80_in_two_buildings(): void
    {
        $concrete = $this->general('1', 'Beton', 'm³');
        $this->bring($concrete, '100', '80');
        $this->spent($concrete, ['B01' => '60', 'B02' => '30']);
        $this->assertSame([
            'Bina 1' => '0 m³ 0 m³ 60 m³ 4 800,00 AZN', 'Bina 2' => '0 m³ 0 m³ 30 m³ 2 400,00 AZN', 'Bina 3' => '0 m³ 0 m³ 0 m³ 0,00 AZN', 'Ümumi (bütün layihə üçün)' => '0 m³ 0 m³ 0 m³ 0,00 AZN',
        ], $this->buildings($concrete));
        $this->assertAddsUp($concrete);
        // The works of the whole project are a line of their own.
        $this->spent($concrete, ['UM' => '5'], daysAgo: 1);
        $this->assertSame(['0 m³ 0 m³ 60 m³ 4 800,00 AZN', '0 m³ 0 m³ 30 m³ 2 400,00 AZN', '0 m³ 0 m³ 0 m³ 0,00 AZN', '0 m³ 0 m³ 5 m³ 400,00 AZN'], array_values($this->buildings($concrete)));
        $this->assertAddsUp($concrete);
        // A corrected report counts once, with what it says now. The rest lies on the site again, and it was handed out for nobody in particular.
        $wrong = DailyReport::whereRelation('site', 'code', 'B02')->sole();
        $this->switchTo('foreman')->post(route('reports.correct', $wrong->id), ['reason' => '20 yazılmalı idi'])->assertSessionHasNoErrors();
        $right = DailyReport::where('corrects_id', $wrong->id)->sole();
        $this->fill($right, [], [[$concrete, '20']]);
        $this->post(route('reports.send', $right->id))->assertSessionHasNoErrors();
        $this->assertSame('0 m³ 0 m³ 30 m³ 2 400,00 AZN', $this->buildings($concrete)['Bina 2']);
        $this->approve($right)->assertSessionHasNoErrors();
        $said = $this->buildings($concrete);
        $this->assertSame(['0 m³ 0 m³ 60 m³ 4 800,00 AZN', '0 m³ 0 m³ 20 m³ 1 600,00 AZN', '0 m³ 10 m³ 0 m³ 0,00 AZN'], [$said['Bina 1'], $said['Bina 2'], $said['Binası bilinmir'] ?? '']);
        $this->assertSame(['Bina 1 4 800,00', 'Bina 2 1 600,00', 'Ümumi (bütün layihə üçün) 400,00'], $this->costs());
        $this->assertAddsUp($concrete);
        $this->assertCostsAddUp();
    }

    public function test_an_unknown_price_is_not_zero(): void
    {
        [$sand, $gravel] = [$this->general('1', 'Qum', 'ton'), $this->general('2', 'Çınqıl', 'ton')];
        $this->bring($sand, '40');
        $this->spent($sand, ['B01' => '10', 'B02' => '5']);
        $this->assertSame(['Bina 1' => '0 ton 0 ton 10 ton məlum deyil', 'Bina 2' => '0 ton 0 ton 5 ton məlum deyil', 'Bina 3' => '0 ton 0 ton 0 ton 0,00 AZN'], array_slice($this->buildings($sand), 0, 3));
        // A part of it has a price: that is said above, and the sums are those of the known part.
        $this->bring($gravel, '10', '30');
        $this->bring($gravel, '10');
        $this->spent($gravel, ['B01' => '4', 'B03' => '8'], daysAgo: 1);
        $this->assertSame(['0 ton 0 ton 4 ton 120,00 AZN', '0 ton 0 ton 0 ton 0,00 AZN', '0 ton 0 ton 8 ton 240,00 AZN'], array_slice(array_values($this->buildings($gravel)), 0, 3));
        $this->assertStringContainsString('Bəzi qəbulların qiyməti məlum deyil. Orta qiymət yalnız qiyməti məlum olanlardan hesablanıb.', $this->said($this->page($gravel)));
        $this->assertAddsUp($gravel);
    }

    /** The customer's own costs nothing, however much of it a building has used. */
    public function test_only_the_material_of_the_company_costs(): void
    {
        $tile = $this->general('1', 'Kafel', 'm²');
        $this->bring($tile, '100', '20');
        $this->bring($tile, '50', source: 'customer');
        $this->spent($tile, ['B01' => '30']);
        $this->assertStringNotContainsString('Sifarişçinin materialı istifadənin dəyərinə daxil deyil', $this->page($tile));
        $this->spent($tile, ['B01' => '10', 'B02' => '40'], 'customer', daysAgo: 1);
        $this->assertSame(['0 m² 0 m² 40 m² 600,00 AZN', '0 m² 0 m² 40 m² 0,00 AZN'], array_slice(array_values($this->buildings($tile)), 0, 2));
        $this->assertStringContainsString('Sifarişçinin materialı istifadənin dəyərinə daxil deyil.', $this->said($this->page($tile)));
        $this->assertAddsUp($tile);
    }

    /** Nobody has named a building for it. It must not disappear from the sum, and no building may be blamed for it. */
    public function test_what_was_used_without_a_building_is_said_apart(): void
    {
        $nails = $this->general('1', 'Mismar', 'kq');
        $this->bring($nails, '100', '3');
        $this->spent($nails, ['B02' => '20']);
        $this->assertArrayNotHasKey('Binası bilinmir', $this->buildings($nails));
        $this->move($nails, 'ver', '7')->assertSessionHasNoErrors();
        $this->useOnSite($nails, '7');
        $said = $this->buildings($nails);
        $this->assertSame(['0 kq 0 kq 20 kq 60,00 AZN', '0 kq 0 kq 7 kq 21,00 AZN'], [$said['Bina 2'], $said['Binası bilinmir']]);
        $this->assertAddsUp($nails);
    }

    public function test_only_those_who_see_costs_see_the_sums(): void
    {
        $concrete = $this->general('1', 'Beton', 'm³');
        $this->bring($concrete, '100', '80');
        $this->spent($concrete, ['B01' => '61', 'B02' => '30']);
        foreach ($this->people as $who => $person) {
            if (! $person->seesStock()) {
                $this->switchTo($who)->get(route('stock.item', [$this->project->id, $concrete->ref()]))->assertForbidden();
            } elseif ($person->seesCosts()) {
                $this->assertSame('0 m³ 0 m³ 61 m³ 4 880,00 AZN', $this->buildings($concrete, $who)['Bina 1'], $who);
            } else {
                $this->assertSame('0 m³ 0 m³ 61 m³', $this->buildings($concrete, $who)['Bina 1'], $who);
                $page = self::withoutMarks($this->page($concrete, $who));
                foreach (['4880', "4\u{00A0}880", '2400', "2\u{00A0}400", 'dəyər', 'AZN'] as $sum) {
                    $this->assertStringNotContainsString($sum, $page, $who);
                }
            }
            $page = $this->get($this->opened());
            $person->seesCosts() ? $page->assertOk()->assertSee('Binalar üzrə işlədilən material') : $page->assertForbidden();
        }
    }

    /** General material counts where it was used up, all the rest in the building of its own position. */
    public function test_the_real_cost_is_told_by_building(): void
    {
        [$concrete, $sand, $roof, $wall] = [$this->general('1', 'Beton', 'm³'), $this->general('2', 'Qum', 'ton'), $this->line('3', '100', 'B02', ['kind' => 'material']), $this->line('4', '100', 'B03', ['kind' => 'material'])];
        $this->assertSame([], $this->costs());
        $this->bring($concrete, '100', '80');
        $this->spent($concrete, ['B01' => '60', 'B02' => '30']);
        $this->assertSame(['Bina 1 4 800,00', 'Bina 2 2 400,00'], $this->costs());
        // (1 × 10,01 + 2 × 3,33) is 16,67 for 3 tons, each building has used one and a half: twice 8,335, so that one of them has a qəpik less. The customer's five cost nothing.
        $this->bring($sand, '1', '10.01');
        $this->bring($sand, '2', '3.33');
        $this->bring($sand, '5', source: 'customer');
        $this->spent($sand, ['B01' => '1.5', 'B03' => '1.5'], daysAgo: 1);
        $this->spent($sand, ['B03' => '5'], 'customer', daysAgo: 2);
        $this->bring($roof, '10', '12.345');
        $this->spent($roof, ['B02' => '7'], daysAgo: 3);
        $this->spent($concrete, ['UM' => '1'], daysAgo: 3);
        $this->assertSame(['Bina 1 4 808,33', 'Bina 2 2 486,42', 'Bina 3 8,34', 'Ümumi (bütün layihə üçün) 80,00'], $this->costs());
        $this->assertCostsAddUp();
        // Not one price of it is known: the sum says that it is not whole, and the building that has used nothing else has no sum at all.
        $this->bring($wall, '10');
        $this->spent($wall, ['B03' => '4'], daysAgo: 4);
        $this->assertSame(['Bina 1 4 808,33', 'Bina 2 2 486,42', 'Bina 3 8,34 natamam', 'Ümumi (bütün layihə üçün) 80,00'], $this->costs());
        $this->assertCostsAddUp();
        $gravel = $this->general('5', 'Çınqıl', 'ton');
        $this->project->sites()->create(['code' => 'B04', 'name' => 'Bina 4']);
        $this->bring($gravel, '10');
        $this->spent($gravel, ['B04' => '2'], daysAgo: 4);
        $this->assertSame('Bina 4 məlum deyil', $this->costs()[3]);
        // As soon as one delivery has a price, there is a sum, and it is not whole.
        $this->bring($gravel, '10', '15');
        $this->assertSame('Bina 4 30,00 natamam', $this->costs()[3]);
        $this->assertCostsAddUp();
        // Nobody knows the building.
        $this->move($concrete, 'ver', '2')->assertSessionHasNoErrors();
        $this->useOnSite($concrete, '2');
        $this->assertSame('Binası bilinmir 160,00', $this->costs()[5]);
        $this->assertCostsAddUp();
    }

    /** What the estimate does not have is general as well, or belongs to one building, and costs the same. */
    public function test_material_outside_the_estimate_costs_the_buildings_too(): void
    {
        $extra = function (string $site, string $name): ExtraMaterial {
            $material = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $this->project->sites()->where('code', $site)->value('id'), 'name' => $name, 'unit' => 'm', 'reason' => 'Lazımdır', 'user_id' => $this->people['pricer']->id]);
            $this->bring($material, '30', '3.3333');
            $this->switchTo('estimator')->post(route('extras.approve', $material->id))->assertSessionHasNoErrors();

            return $material->refresh();
        };
        [$rope, $tape, $pipe] = [$extra('UM', 'Kəndir'), $extra('UM', 'Lent'), $extra('B02', 'Boru')];
        $this->spent($rope, ['B01' => '10', 'B02' => '10', 'B03' => '10']);
        $this->spent($tape, ['B03' => '15'], daysAgo: 1);
        $this->spent($pipe, ['B02' => '30'], daysAgo: 1);
        $this->assertSame(['0 m 0 m 10 m 33,34 AZN', '0 m 0 m 10 m 33,33 AZN', '0 m 0 m 10 m 33,33 AZN', '0 m 0 m 0 m 0,00 AZN'], array_values($this->buildings($rope)));
        $this->assertAddsUp($rope);
        $this->assertSame(['Bina 1 33,34', 'Bina 2 133,33', 'Bina 3 83,33'], $this->costs('kenar'));
        $this->assertCostsAddUp('kenar');
    }

    /** Bought for one building and given to another: it costs the one that has used it up. */
    public function test_what_another_building_has_given_costs_the_one_that_used_it(): void
    {
        [$one, $two] = [$this->line('1', '100', 'B01', ['kind' => 'material']), $this->line('1', '100', 'B02', ['kind' => 'material'])];
        $this->bring($one, '100', '12');
        $transfer = DB::table('transfers')->insertGetId([
            'project_id' => $this->project->id, 'number' => 1, 'site_id' => $one->site_id, 'estimate_line_id' => $one->id, 'to_site_id' => $two->site_id, 'to_line_id' => $two->id,
            'owner' => 'company', 'quantity' => '50', 'happened_on' => today(), 'reason' => 'Orada lazımdır', 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key(),
        ]);
        foreach ([[$one, 'stock', null], [$two, null, 'stock']] as [$item, $out, $in]) {
            (new StockMovement(['project_id' => $this->project->id, 'owner' => 'company', 'kind' => 'transfer', 'from_place' => $out, 'to_place' => $in, 'quantity' => '50', 'transfer_id' => $transfer, 'user_id' => $this->people['manager']->id, 'happened_on' => today()]))->setItem($item)->save();
        }
        $this->spent($two, ['B02' => '30']);
        $this->assertSame(['Bina 2 360,00'], $this->costs());
        $this->assertCostsAddUp();
    }

    /** One building: its general material is its own, and the list would say the same sum once more. */
    public function test_one_building_has_no_list_of_buildings(): void
    {
        $house = $this->project = $this->makeProject('Villa');
        $house->members()->attach(array_map(fn ($person) => $person->id, $this->people));
        $this->line('1', '10', 'V01', project: $house);
        $sand = $this->line('2', '100', 'UM', ['name' => 'Qum', 'unit' => 'ton', 'kind' => 'material'], $house);
        $this->bring($sand, '10', '15');
        $this->spent($sand, ['V01' => '4']);
        $page = $this->switchTo('director')->get($this->opened())->assertOk()->assertDontSee('Binalar üzrə');
        $this->assertStringContainsString('Cəmi, AZN 60,00', $this->said($page));
        $this->assertStringNotContainsString('İstifadənin dəyəri', $this->page($sand));
    }

    /** Only all of it is told by building: neither a month nor what somebody has looked for. */
    public function test_a_part_of_the_costs_has_no_list_of_buildings(): void
    {
        $this->bring($concrete = $this->general('1', 'Beton', 'm³'), '10', '80');
        $this->spent($concrete, ['B01' => '2', 'B02' => '1']);
        $this->assertSame(['Bina 1 160,00', 'Bina 2 80,00'], $this->costs());
        foreach ([['dovr' => 'bu'], ['bina' => 'B01'], ['q' => 'Beton'], ['movqe' => $concrete->ref()], ['nov' => null], ['yazan' => $this->people['foreman']->id]] as $more) {
            $this->get($this->opened(more: $more))->assertOk()->assertSee('Material')->assertDontSee('Binalar üzrə');
        }
    }

    /** Whoever leafs through a long list of materials has seen the buildings already. The sum at the top stays. */
    public function test_the_buildings_stand_on_the_first_page_alone(): void
    {
        $this->bring($concrete = $this->general('1', 'Beton', 'm³'), '10', '80');
        $this->spent($concrete, ['B01' => '2', 'B02' => '1']);
        $used = StockMovement::where('kind', 'use')->first();
        foreach (range(101, 150) as $number) {
            $used->replicate()->forceFill(['report_material_id' => null, 'for_site_id' => null, 'estimate_line_id' => $this->line((string) $number, '10', 'B03', ['kind' => 'material'])->id])->save();
        }
        // Not one of those fifty has a price, so they stand before the concrete.
        $this->assertSame(['Bina 1 160,00', 'Bina 2 80,00', 'Bina 3 məlum deyil'], $this->costs());
        $page = $this->said($this->get($this->opened(more: ['sehife' => 2]))->assertOk());
        $this->assertStringContainsString('Cəmi, AZN 240,00', $page);
        $this->assertStringContainsString('Beton', $page);
        $this->assertStringNotContainsString('Binalar üzrə', $page);
    }

    /** However many materials there are, the sums of the buildings are read at once. */
    public function test_more_general_materials_do_not_ask_the_database_more_often(): void
    {
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            $asked[] = $query->sql;
        });
        $read = function () use (&$asked): array {
            $counts = [];
            foreach ([$this->opened(), route('stock.item', [$this->project->id, EstimateLine::where('seq', '1')->sole()->ref()]), route('stock', $this->project->id)] as $page) {
                $this->switchTo('director')->get($page)->assertOk();
                $asked = [];
                $this->get($page)->assertOk();
                $counts[] = count($asked);
            }

            return $counts;
        };
        $this->bring($this->general('1', 'Beton', 'm³'), '10', '80');
        $this->spent(EstimateLine::where('seq', '1')->sole(), ['B01' => '2', 'B02' => '2']);
        $before = $read();
        foreach (range(2, 6) as $number) {
            $this->bring($item = $this->general((string) $number, "Material {$number}"), '10', '5');
            $this->spent($item, ['B01' => '1', 'B02' => '1', 'B03' => '1'], daysAgo: $number);
        }
        $this->assertSame($before, $read());
    }
}
