<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\MaterialRequestLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** Saves pages to look at. Never committed. */
class ZzPicturesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private int $day = 0;

    private function keep(string $name, string $who, string $url): void
    {
        $page = $this->switchTo($who)->get($url)->assertOk()->getContent();
        file_put_contents(getenv('AUD_SAVE')."/{$who}__{$name}.html", '<!-- '.parse_url($url, PHP_URL_PATH)." -->\n".$page);
    }

    private function setAside(EstimateLine $item, array $kept): void
    {
        $page = route('stock.reserve', [$this->project->id, $item->ref()]);
        $version = $this->switchTo('director')->versionOf($page);
        $this->post($page, ['kept' => ['company' => $kept], 'version' => $version, 'reason' => 'Yeni plan', 'form_key' => $this->key()])->assertSessionHas('success', 'Rezerv saxlanıldı.');
    }

    private function spent(EstimateLine $item, string $site, string $quantity): void
    {
        $id = $this->project->sites()->where('code', $site)->value('id');
        $this->move($item, 'ver', $quantity, $item->site->isGeneral() ? ['for_site_id' => $id] : [])->assertSessionHasNoErrors();
        $report = $this->report('foreman', $site, ['idle_reason' => 'Yağış', 'work_date' => today()->subDays($this->day++)->format('Y-m-d')]);
        $this->fill($report, [], [[$item, $quantity, 'company']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
    }

    public function test_pages(): void
    {
        $this->travelTo('2027-01-11 09:00');
        $this->buildProject();
        foreach (['B01' => 'Bina 1, dərs korpusu', 'B02' => 'Bina 2, idman zalı və yeməkxana', 'B03' => 'Qazanxana'] as $code => $name) {
            $this->project->sites()->create(['code' => $code, 'name' => $name]);
        }
        $cement = $this->line('7', '40000', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material', 'spec' => 'M400 Norm, 50 kq', 'section' => 'Materiallar']);
        $concrete = $this->line('8', '9000', 'UM', ['name' => 'Hazır beton qarışığı', 'unit' => 'm³', 'kind' => 'material', 'spec' => 'B25 W8 F200', 'section' => 'Materiallar']);
        $sand = $this->line('9', '900', 'UM', ['name' => 'Qum', 'unit' => 'm³', 'kind' => 'material', 'spec' => null, 'section' => 'Materiallar']);
        $roof = $this->line('14', '2500', 'B01', ['spec' => 'Ruflon TPP-3,5']);
        $wall = $this->line('21', '12000', 'B02', ['name' => 'Kərpic hörgüsü', 'unit' => 'ədəd', 'spec' => 'M150']);
        $this->bring($cement, '12500', '8.35');
        $this->bring($concrete, '340.5', '96.40');
        $this->bring($sand, '80');
        $this->bring($roof, '1000', '12.4');
        $this->bring($wall, '9000');
        $this->bring($wall, '1000', '0.4');
        $this->spent($cement, 'B01', '1200');
        $this->spent($cement, 'B02', '2300.5');
        $this->spent($concrete, 'B01', '120.25');
        $this->spent($concrete, 'B03', '60');
        $this->spent($roof, 'B01', '250');
        $this->spent($wall, 'B02', '1000');
        $sites = $this->project->sites()->pluck('id', 'code');
        $this->setAside($cement, [$sites['B01'] => '4000', $sites['B02'] => '2500', $sites['B03'] => '300']);
        $this->setAside($concrete, [$sites['B02'] => '100']);
        $this->decide($this->ask($roof, '600'), '600')->assertSessionHasNoErrors();
        $this->decide($this->ask($cement, '500', ['for_site_id' => $sites['B03']]), '500')->assertSessionHasNoErrors();
        $this->ask($cement, '5000', ['for_site_id' => $sites['B02'], 'excess_reason' => 'Bir də lazımdır']);
        $this->ask($roof, '400', ['excess_reason' => 'Bir də lazımdır']);
        $this->ask($sand, '10', ['for_site_id' => $sites['B02']]);
        $this->setAside($concrete, [$sites['B02'] => '160.25']);
        $this->ask($concrete, '20', ['for_site_id' => $sites['B01']]);
        $task = $this->inForce($this->line('30', '800', 'B02', ['name' => 'Fasad suvağı', 'unit' => 'm²']), '800', '2027-02-01', '2027-02-20');
        foreach ([[$cement, '4000'], [$concrete, '30'], [$sand, '10']] as [$item, $quantity]) {
            $page = route('schedule.material', [$task->id, 'movqe' => $item->ref()]);
            $version = $this->switchTo('manager')->versionOf($page);
            $this->post($page, ['movqe' => $item->ref(), 'quantity' => $quantity, 'delivery_days' => '3', 'version' => $version])->assertSessionHasNoErrors();
        }
        $id = $this->project->id;
        $this->keep('01-material-direktor', 'director', route('stock.item', [$id, $cement->ref()]));
        $this->keep('02-material-prorab', 'foreman', route('stock.item', [$id, $cement->ref()]));
        $this->keep('03-anbar-direktor', 'director', route('stock', $id));
        $this->keep('04-anbar-anbardar', 'storekeeper', route('stock', $id));
        $this->keep('05-maya-direktor', 'director', route('panel.show', [$id, 'maya']));
        $this->keep('06-sifaris-umumi', 'foreman', route('requests.create', [$id, 'movqe' => $cement->ref()]));
        $this->keep('07-sifaris-binanin', 'foreman', route('requests.create', [$id, 'movqe' => $roof->ref()]));
        $this->keep('08-satinalma', 'buyer', route('purchases'));
        $this->keep('09-vermek', 'storekeeper', route('stock.move', [$id, $cement->ref(), 'ver']));
        $this->keep('10-vermek-binanin', 'storekeeper', route('stock.move', [$id, $roof->ref(), 'ver']));
        $this->keep('11-is', 'manager', route('schedule.show', $task->id));
        $this->line('10', '100', 'B01', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material', 'spec' => 'M500', 'section' => 'Materiallar']);
        $this->bring(EstimateLine::where('seq', '10')->sole(), '15', '9');
        $this->keep('12-axtaris', 'director', route('search', ['q' => 'qalıq sement']));
        $this->keep('13-anbar-suzgec', 'storekeeper', route('stock', [$id, 'q' => 'beton']));
        $this->assertTrue(true);
    }
}
