<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Support\Control\Panel;
use App\Support\Money\Debts;
use App\Support\Supply\Handed;
use App\Support\Supply\Supply;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /** @return list<string> what stands on the page behind the real cost: "Bina 1 4 800,00" */
    private function costs(?Project $project = null): array
    {
        $page = $this->switchTo('director')->get(route('panel.show', [($project ?? $this->project)->id, 'maya']))->assertOk()->getContent();
        preg_match_all('/<div>(.*?)<\/div>/s', explode('</dl>', explode('Binalar üzrə işlədilən material, AZN</h2>', $page)[1] ?? '')[0], $rows);

        return array_map($this->said(...), $rows[1]);
    }

    /** Every building together is the figure "used material" of the same page. */
    private function assertCostsAddUp(): void
    {
        $panel = new Panel($this->project->fresh());
        $this->assertSame((string) $panel->money()->used(), (string) Debts::sum($panel->buildings()->pluck('value')->filter()));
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
        // The works of the whole project are a line of their own, and what a corrected report has used is counted once.
        $this->spent($concrete, ['UM' => '5'], daysAgo: 1);
        $this->assertSame(['0 m³ 0 m³ 60 m³ 4 800,00 AZN', '0 m³ 0 m³ 30 m³ 2 400,00 AZN', '0 m³ 0 m³ 0 m³ 0,00 AZN', '0 m³ 0 m³ 5 m³ 400,00 AZN'], array_values($this->buildings($concrete)));
        $this->assertAddsUp($concrete);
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
}
