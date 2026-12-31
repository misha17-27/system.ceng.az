<?php

namespace Tests\Feature;

use App\Models\ExtraMaterial;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Summary\Costs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** What was asked for or bought although no estimate has it. */
class OutsideTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function extra(string $name, array $more = []): ExtraMaterial
    {
        $line = $this->project->sites()->firstOrCreate(['code' => 'B01'], ['name' => 'Bina B01']);

        return tap(ExtraMaterial::forceCreate(['project_id' => $this->project->id, 'site_id' => $line->id, 'name' => $name, 'unit' => 'ədəd', 'reason' => 'Çertyojda var', 'user_id' => $this->people['foreman']->id, 'approved_at' => now(), ...$more]))->load('site');
    }

    /** @return array<string, string> the texts of one row of the page by the name of its column */
    private function rowOf(string $page, string $name): array
    {
        $this->assertSame(1, preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*'.preg_quote($name, '/').'(?:(?!<\/tr>).)*<\/tr>/su', $page, $row), $name);
        preg_match_all('/<td class="[^"]*n[^"]*"[^>]*data-l="([^"]+)"[^>]*>(.*?)<\/td>/su', $row[0], $cells, PREG_SET_ORDER);

        return array_filter(array_combine(array_column($cells, 1), array_map(fn (array $cell) => trim(preg_replace('/\s+/u', ' ', strip_tags($cell[2]))), $cells)), filled(...));
    }

    public function test_how_much_of_it_is_where_and_what_it_has_cost(): void
    {
        $line = $this->line('1', '100');
        [$valve, $detail] = [$this->extra('Ventil'), $this->extra('Dam vinti', ['parent_line_id' => $line->id])];
        $waiting = $this->extra('Kabel', ['approved_at' => null]);
        $this->receive($this->ordered($valve, '20', '5'), '12');
        $this->receive($this->ordered($detail, '10', '3'), '10');
        $this->ask($waiting, '7');
        foreach ([[$valve, '12', '9'], [$detail, '10', '10']] as [$item, $given, $used]) {
            $this->move($item, 'ver', $given)->assertSessionHasNoErrors();
            $report = $this->reported([[$line, '1']], [[$item, $used]], $item === $valve ? 0 : 1);
            $this->approve($report)->assertSessionHasNoErrors();
        }
        $this->move($valve, 'silinme', '1', ['reason' => 'Sınıb', 'place' => 'site', 'sure' => 1])->assertSessionHasNoErrors();
        $page = $this->switchTo('director')->get(route('extras', $this->project->id))->assertOk()->assertSee('yoxlama gözləyir')->getContent();
        $this->assertSame(['Yoldadır' => '8', 'Gəlib' => '12', 'İşlədilib' => '9', 'İtki' => '1', 'Qalıb' => '2', 'Orta alış qiyməti' => '5,00', 'İşlədilənin dəyəri, AZN' => '45,00'], $this->rowOf($page, 'Ventil'));
        $this->assertSame(['Sifariş gözləyir' => '7'], $this->rowOf($page, 'Kabel'));
        // The same figure on the panel, in the list of all costs and here. What was written off is a loss, and it stands with the losses.
        $money = new ProjectMoney($this->project, $sums = new Sums([$this->project->id]));
        $kinds = (new Costs([$this->project->id], $sums))->kinds();
        $this->assertSame(['75.00', '75.00', '5.00'], [(string) $money->outside(), (string) $kinds['kenar']->amount, (string) $kinds['itki']->amount]);
        $this->assertStringContainsString('<dt>Smetadan kənar material, AZN</dt><dd><span class="fig">75,00</span></dd>', $page);
        // The change of the contract has made a line of it: it is not outside any more, and it is counted with that line.
        $line2 = $this->line('2', '20', more: ['name' => 'Ventil mövqeyi']);
        DB::table('extra_materials')->where('id', $valve->id)->update(['line_id' => $line2->id]);
        $this->get(route('extras', $this->project->id))->assertSee('B01-002 mövqeyi olub')->assertSee('<dt>Smetadan kənar material, AZN</dt><dd><span class="fig">30,00</span></dd>', false);
        $this->assertSame('30.00', (string) (new ProjectMoney($this->project))->outside());
    }

    /** Excel says beside every material who answers for it, whether the customer has agreed to it, and what the estimate planned for it. */
    public function test_what_only_excel_has(): void
    {
        [$valve, $cable] = [$this->extra('Ventil', ['approved_by' => $this->people['estimator']->id]), $this->extra('Kabel', ['approved_at' => null])];
        $this->receive($this->ordered($valve, '20', '5'), '12');
        $this->ask($cable, '7');
        $line = $this->line('2', '20', more: ['name' => 'Ventil mövqeyi', 'purchase_price' => '4.5']);
        DB::table('extra_materials')->where('id', $valve->id)->update(['line_id' => $line->id]);
        $this->demandApproval();
        $rows = function (string $who): array {
            file_put_contents($path = $this->tempFile(), $this->switchTo($who)->get(route('extras.excel', $this->project->id))->assertOk()->streamedContent());
            $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet()->toArray(null, false, false);
            $names = array_values(array_filter($rows, fn (array $row) => $row[0] === 'Material'))[0];
            $found = [];
            foreach ($rows as $row) {
                if (preg_match('/ (Ventil|Kabel)\b/u', (string) $row[0], $name)) {
                    $found[$name[1]] = array_filter(array_combine($names, $row), filled(...));
                }
            }

            return $found;
        };
        $all = $rows('director');
        $this->assertSame(['Estimator', '4.5', '5'], [$all['Ventil']['Məsul'], (string) $all['Ventil']['Smetada alış qiyməti'], (string) $all['Ventil']['Orta alış qiyməti']]);
        // As long as nobody has confirmed it, whoever can do that answers for it.
        $this->assertSame('Estimator', $all['Kabel']['Məsul']);
        $this->assertArrayNotHasKey('Smetada alış qiyməti', $all['Kabel']);
        $this->assertArrayNotHasKey('Smetada alış qiyməti', $rows('storekeeper')['Ventil']);
        // The page itself stays as short as it was.
        $this->switchTo('director')->get(route('extras', $this->project->id))->assertDontSee('Smetada alış qiyməti')->assertDontSee('Məsul');
    }

    public function test_who_sees_it_and_what(): void
    {
        $this->assertStringContainsString('Smetadan kənar material yoxdur', $this->switchTo('storekeeper')->get(route('extras', $this->project->id))->assertOk()->getContent());
        $this->get(route('projects.show', $this->project->id))->assertOk()->assertDontSee('Smetadan kənar materiallar');
        $valve = $this->extra('Ventil');
        $this->receive($this->ordered($valve, '20', '5.55'), '20');
        $this->switchTo('storekeeper')->get(route('projects.show', $this->project->id))->assertSee(route('extras', $this->project->id))->assertSee('1 material');
        $draft = $this->ask($this->extra('Gizli'), '3', send: false);
        foreach (['storekeeper', 'foreman', 'buyer'] as $role) {
            foreach (['extras', 'extras.excel'] as $route) {
                $answer = $this->switchTo($role)->get(route($route, $this->project->id))->assertOk();
                $text = $route === 'extras' ? $answer->getContent() : $this->textOf($answer->streamedContent());
                $this->assertStringContainsString('Ventil', $text);
                $this->assertStringNotContainsString('5,55', $text, $role);
                $this->assertStringNotContainsString('5.55', $text, $role);
                $this->assertStringNotContainsString('qiyməti', $text, $role);
                // A draft is nobody else's business.
                $role === 'foreman' || $this->assertStringNotContainsString('Gizli', $text, $role);
            }
        }
        foreach (['admin', 'customer'] as $role) {
            $this->switchTo($role)->get(route('extras', $this->project->id))->assertForbidden();
        }
        $this->project->members()->detach($this->people['storekeeper']->id);
        $this->switchTo('storekeeper')->get(route('extras', $this->project->id))->assertNotFound();
        $this->get(route('extras.excel', $this->project->id))->assertNotFound();
    }

    /** All that stands in the file, whatever cell it is in. */
    private function textOf(string $file): string
    {
        file_put_contents($path = $this->tempFile(), $file);
        $zip = new \ZipArchive;
        $zip->open($path);
        $text = $zip->getFromName('xl/sharedStrings.xml').$zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        return $text;
    }
}
