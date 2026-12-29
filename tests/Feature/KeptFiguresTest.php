<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 17: wherever people read how much there is in the store, they read as well what of it is kept for others and what is free. */
class KeptFiguresTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    private const STAFF = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];

    private Site $one;

    private Site $two;

    /** General material, for both buildings. */
    private EstimateLine $cement;

    /** Material of the first building alone. */
    private EstimateLine $roof;

    /** General as well, but nothing of it is kept for anybody. */
    private EstimateLine $sand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-24 10:00');
        $this->buildProject();
        $this->roof = $this->line('14', '1000');
        [$this->one, $this->two] = [$this->roof->site, $this->line('14', '1000', 'B02')->site];
        $this->cement = $this->line('7', '1000', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material', 'spec' => 'M400', 'section' => 'Materiallar']);
        $this->sand = $this->line('8', '1000', 'UM', ['name' => 'Qum', 'unit' => 'm³', 'kind' => 'material', 'spec' => null, 'section' => 'Materiallar']);
    }

    /** @param array<string, string> $kept by the code of the building */
    private function setAside(EstimateLine $item, array $kept): void
    {
        $sites = Project::find($item->estimate->project_id)->sites->pluck('id', 'code');
        $page = route('stock.reserve', [$item->estimate->project_id, $item->ref()]);
        $version = $this->switchTo('director')->versionOf($page);
        $this->post($page, ['kept' => ['company' => array_combine(array_map(fn (string $code) => $sites[$code], array_keys($kept)), $kept)], 'version' => $version, 'reason' => 'Yeni plan', 'form_key' => $this->key()])->assertSessionHas('success', 'Rezerv saxlanıldı.');
    }

    /** 120 bags have come: 20 are on the site of the first building, 50 are put aside for it, 30 for the other one, and 20 are free. Of 100 m² of the roof 60 are kept for a request. */
    private function store(): void
    {
        $this->bring($this->cement, '120', '8');
        $this->bring($this->roof, '100', '10');
        $this->bring($this->sand, '40', '5');
        $this->move($this->cement, 'ver', '20', ['for_site_id' => $this->one->id])->assertSessionHasNoErrors();
        $this->setAside($this->cement, ['B01' => '50', 'B02' => '30']);
        $this->decide($this->ask($this->roof, '60'), '60')->assertSessionHasNoErrors();
    }

    /** What a person reads on the page. */
    private function reads(string $who, string $page): string
    {
        return $this->said($this->switchTo($who)->get($page)->assertOk());
    }

    public function test_the_store_and_the_page_of_a_material_say_the_same(): void
    {
        $this->store();
        foreach (self::STAFF as $who) {
            $list = $this->reads($who, route('stock', $this->project->id));
            $this->assertStringContainsString('100 kisə Binalara ayrılıb: 80 Sərbəst: 20 20 kisə 120 kisə', $list, $who);
            $this->assertStringContainsString('100 m² Sifarişlər üçün ayrılıb: 60 Sərbəst: 40 0 m² 100 m²', $list, $who);
            // Where nothing is kept, one figure says everything.
            $this->assertStringContainsString('40 m³ 0 m³ 40 m³', $list, $who);
            $this->assertStringContainsString('Anbarda 100 kisə Binalara ayrılıb 80 kisə Sərbəst 20 kisə Sahədə 20 kisə', $this->reads($who, route('stock.item', [$this->project->id, $this->cement->ref()])), $who);
            $this->assertStringContainsString('Anbarda 100 m² Sifarişlər üçün ayrılıb 60 m² Sərbəst 40 m² Sahədə 0 m²', $this->reads($who, route('stock.item', [$this->project->id, $this->roof->ref()])), $who);
        }
    }

    public function test_whoever_asks_for_a_material_sees_what_is_free(): void
    {
        $form = fn (EstimateLine $item) => $this->reads('foreman', route('requests.create', [$this->project->id, 'movqe' => $item->ref()]));
        $this->assertStringNotContainsString('Sərbəst', $form($this->cement));
        $this->store();
        $page = $form($this->cement);
        $this->assertStringContainsString('Mövcuddur 120 kisə', $page);
        $this->assertStringContainsString('Anbarda 100 kisə. Sərbəst: 20. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30.', $page);
        $this->assertStringContainsString('Hansı bina üçün?', $page);
        // Nobody else needs the material of one building, but it is not all free either.
        $page = $form($this->roof);
        $this->assertStringContainsString('Anbarda 100 m². Sərbəst: 40. Sifarişlər üçün ayrılıb: 60.', $page);
        $this->assertStringNotContainsString('Hansı bina üçün?', $page);
        $page = $form($this->sand);
        $this->assertStringContainsString('Mövcuddur 40 m³', $page);
        $this->assertStringNotContainsString('Sərbəst', $page);
    }

    public function test_the_buyer_sees_what_there_is_and_what_may_be_taken(): void
    {
        $this->store();
        $cement = $this->ask($this->cement, '80', ['for_site_id' => $this->two->id]);
        $roof = $this->ask($this->roof, '50', ['excess_reason' => 'Bir də lazımdır']);
        $this->ask($this->sand, '10', ['for_site_id' => $this->two->id]);
        $page = $this->reads('buyer', route('purchases'));
        $this->assertStringContainsString('Anbarda 100 kisə var. Bu sifariş üçün anbardan ən çox 50 kisə götürmək olar. Sərbəst: 20. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30. Qalanı satın alınacaq.', $page);
        // Both requests are of the same building, so it says for what the rest is kept, and not for whom.
        $told = 'Bu sifariş üçün anbardan ən çox 40 m² götürmək olar. Sərbəst: 40. Sifarişlər üçün ayrılıb: 60.';
        $this->assertStringContainsString("Anbarda 100 m² var. {$told} Qalanı satın alınacaq.", $page);
        $this->assertStringContainsString('Anbarda 40 m³ var. Qalanı satın alınacaq.', $page);
        // The refusal has the same numbers as the hint, so they stand there once.
        $this->switchTo('buyer')->get(route('purchases'))->assertOk();
        $refused = $this->post(route('purchases.decide', $roof->id), ['stock' => '41']);
        $this->assertSame(1, substr_count($this->said($this->get($refused->headers->get('Location'))->assertOk()), $told));
        $this->decide($roof, '41')->assertSessionHasErrorsIn("line{$roof->id}", ['stock' => $told]);
        $this->decide($cement, '51')->assertSessionHasErrorsIn("line{$cement->id}", ['stock' => 'Bu sifariş üçün anbardan ən çox 50 kisə götürmək olar. Sərbəst: 20. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30.']);
        // All that is left is taken: for the next request there is nothing.
        $this->decide($roof, '40')->assertSessionHasNoErrors();
        $this->ask($this->roof, '5', ['excess_reason' => 'Bir də lazımdır']);
        $this->assertStringContainsString('Anbarda sərbəst material yoxdur. Sərbəst: 0. Sifarişlər üçün ayrılıb: 100.', $this->reads('buyer', route('purchases')));
        // Nobody may know yet for which building somebody has asked. What is kept for him is named all the same, or the figures would not add up.
        $this->decide($this->ask($this->cement, '5', ['for_site_id' => 'none', 'excess_reason' => 'Bir də lazımdır']), '5')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Sərbəst: 15. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30, binası bilinməyən sifarişlər üçün 5.', $this->reads('buyer', route('purchases')));
    }

    public function test_whoever_hands_it_out_sees_what_is_kept(): void
    {
        $this->store();
        $form = fn (EstimateLine $item, string $action = 'ver') => $this->reads('storekeeper', route('stock.move', [$this->project->id, $item->ref(), $action]));
        $this->assertStringContainsString('anbarda 100 kisə . Sərbəst: 20. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30.', $form($this->cement));
        $this->assertStringContainsString('anbarda 100 m² . Sərbəst: 40. Sifarişlər üçün ayrılıb: 60.', $form($this->roof));
        $this->assertStringNotContainsString('Sərbəst', $form($this->sand));
        // What is on the site is not kept for anybody in the store.
        $this->assertStringNotContainsString('Sərbəst', $form($this->cement, 'qaytar'));
    }

    public function test_the_page_of_a_work_says_why_it_does_not_get_all_that_is_there(): void
    {
        $this->store();
        $task = $this->inForce($this->line('14', '1000', 'B02', ['seq' => '15', 'name' => 'Fasad']), '100', '2027-01-11', '2027-01-15');
        foreach ([[$this->cement, '60'], [$this->sand, '10'], [$this->roof, '5']] as [$item, $quantity]) {
            $page = route('schedule.material', [$task->id, 'movqe' => $item->ref()]);
            $version = $this->switchTo('manager')->versionOf($page);
            $this->post($page, ['movqe' => $item->ref(), 'quantity' => $quantity, 'delivery_days' => '3', 'version' => $version])->assertSessionHasNoErrors();
        }
        foreach (['foreman', 'finance'] as $who) {
            $page = $this->reads($who, route('schedule.show', $task->id));
            $this->assertSame(1, substr_count($page, 'Sərbəst'), $page);
            $this->assertStringContainsString('Anbarda 100 kisə. Sərbəst: 20. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30.', $page);
        }
    }

    public function test_the_search_says_it_for_every_project_at_once(): void
    {
        $this->store();
        [$first, $this->project] = [$this->project, $this->makeProject('Xəstəxana')];
        $this->project->members()->attach([$this->people['pricer']->id, $this->people['storekeeper']->id]);
        $this->line('1', '10', 'X01', project: $this->project);
        $this->line('1', '10', 'X02', project: $this->project);
        $this->bring($here = $this->line('3', '500', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material'], $this->project), '45');
        $this->project = $first;
        $this->setAside($here, ['X02' => '15']);
        [$asked, $find] = [0, fn () => $this->switchTo('director')->get(route('search', ['q' => 'qalıq sement']))->assertOk()];
        DB::listen(function ($query) use (&$asked) {
            $asked += str_contains($query->sql, 'from "stock_reserves"') ? 1 : 0;
        });
        $page = $this->said($find());
        $this->assertStringContainsString('Anbarda 100 kisə, binalara ayrılıb 80 kisə, sərbəst 20 kisə 120 kisə', $page);
        $this->assertStringContainsString('Anbarda 45 kisə, binalara ayrılıb 15 kisə, sərbəst 30 kisə 45 kisə', $page);
        $this->assertSame(1, $asked);
        // Of what nobody keeps anything of, the balance is enough.
        $this->line('9', '10', 'B01', ['name' => 'Qum', 'unit' => 'm³', 'kind' => 'material']);
        $this->bring(EstimateLine::where('seq', '9')->sole(), '3');
        $this->assertStringNotContainsString('sərbəst', $this->said($this->get(route('search', ['q' => 'qalıq qum']))->assertSee('B01-009 Qum')));
    }

    public function test_the_assistant_says_the_same_as_the_pages(): void
    {
        $this->allow('manager', 'foreman', 'buyer', 'storekeeper', 'finance', 'estimator');
        $this->store();
        // For the whole store the figures are enough, for one material it is told too who has how much of it.
        $all = $this->asks('foreman', 'stock');
        $this->assertStringContainsString('qalıq 120 kisə, anbarda 100 kisə, binalara ayrılıb 80 kisə, sərbəst 20 kisə, sahədə 20 kisə', $all);
        $this->assertStringContainsString('qalıq 100 m², anbarda 100 m², sifarişlər üçün ayrılıb 60 m², sərbəst 40 m², sahədə 0 m²', $all);
        $this->assertStringContainsString('qalıq 40 m³, anbarda 40 m³, sahədə 0 m³', $all);
        $this->assertStringContainsString('anbarda 100 kisə, binalara ayrılıb 80 kisə (Bina B01 üçün 50, Bina B02 üçün 30), sərbəst 20 kisə, sahədə 20 kisə, smeta üzrə', $this->asks('foreman', 'stock', ['material' => 'sement']));
        // Without a project, and with the words of the search field.
        $this->makeProject('Xəstəxana');
        $this->assertStringContainsString('qalıq 120 kisə, anbarda 100, binalara ayrılıb 80, sərbəst 20, sahədə 20', $this->asks('director', 'stock', ['material' => 'sement']));
        $this->assertStringContainsString('120 kisə, anbarda 100 kisə, binalara ayrılıb 80 kisə, sərbəst 20 kisə, http', $this->asks('director', 'search', ['text' => 'qalıq sement']));

        // What is asked for has a building, and what lies in the store for it is said.
        $line = $this->ask($this->cement, '70', ['for_site_id' => $this->two->id, 'needed_on' => '2027-01-05']);
        $this->ask($this->roof, '50', ['excess_reason' => 'Ehtiyat', 'needed_on' => '2027-01-06']);
        $this->ask($this->sand, '10', ['for_site_id' => 'none', 'needed_on' => '2027-01-07']);
        $told = $this->asks('buyer', 'purchases');
        $this->assertStringContainsString('- Sement 70 kisə: Bina B02 üçün, 05.01.2027 tarixinə, anbarda 100 kisə, binalara ayrılıb 80 kisə (Bina B01 üçün 50, Bina B02 üçün 30), sərbəst 20 kisə, bu sifariş üçün anbardan ən çox 50 kisə götürmək olar, ', $told);
        $this->assertStringContainsString('- Dam örtüyü 50 m²: 06.01.2027 tarixinə, anbarda 100 m², sifarişlər üçün ayrılıb 60 m², sərbəst 40 m², bu sifariş üçün anbardan ən çox 40 m² götürmək olar, ', $told);
        $this->assertStringContainsString('- Qum 10 m³: 07.01.2027 tarixinə, anbarda 40 m³ var, ', $told);
        $this->decide($line, '50')->assertSessionHasNoErrors();
        $this->move($this->cement, 'ver', '15', ['for_site_id' => $this->two->id])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Sement 70 kisə, Bina B02 üçün, 05.01.2027 tarixinə, qismən təmin olunub (anbardan 50, təchizatçıya sifariş 0, gəlib 0, anbarda bu sifariş üçün ayrılıb 35)', $this->asks('manager', 'requests'));
    }

    /** The general area is a place like the buildings when something is kept for it. Its own name says for what it is already. */
    public function test_what_is_kept_for_the_general_works_is_called_so(): void
    {
        $this->allow('manager', 'buyer');
        $this->store();
        $this->setAside($this->cement, ['UM' => '15']);
        $asked = $this->ask($this->cement, '40', ['for_site_id' => $this->cement->site_id]);
        $kept = 'Sərbəst: 5. Ayrılıb: Bina B01 üçün 50, Bina B02 üçün 30, Ümumi işlər üçün 15.';
        $pages = [
            'store' => $this->reads('storekeeper', route('stock.move', [$this->project->id, $this->cement->ref(), 'ver'])), 'request' => $this->reads('foreman', route('requests.create', [$this->project->id, 'movqe' => $this->cement->ref()])),
            'purchases' => $this->reads('buyer', route('purchases')),
        ];
        foreach ($pages as $page) {
            $this->assertStringContainsString($kept, $page);
        }
        $this->assertStringContainsString('tarixinə, Ümumi işlər üçün', $pages['purchases']);
        $this->assertStringContainsString('Ümumi işlər üçün', $this->reads('foreman', route('requests.show', $asked->request_id)));
        $told = $this->asks('buyer', 'purchases');
        $this->assertStringContainsString('- Sement 40 kisə: Ümumi işlər üçün, ', $told);
        $this->assertStringContainsString('(Bina B01 üçün 50, Bina B02 üçün 30, Ümumi işlər üçün 15)', $told);
        $this->decide($asked, '20')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Sement 40 kisə, Ümumi işlər üçün, ', $this->asks('manager', 'requests'));
        $this->assertStringContainsString('tarixinə, Ümumi işlər üçün', $this->reads('storekeeper', route('stock', $this->project->id)));
        $this->assertStringContainsString('tarixinə, Ümumi işlər üçün', $this->reads('buyer', route('orders.create', $this->project->id)));
    }

    /** Nobody writes the name of a building down: a reserve, a request and what was handed out know the building itself. */
    public function test_a_renamed_building_has_its_new_name_everywhere(): void
    {
        $this->allow('manager', 'buyer');
        $this->store();
        [$given, $waiting] = [$this->ask($this->cement, '10', ['for_site_id' => $this->two->id]), $this->ask($this->cement, '70', ['for_site_id' => $this->two->id, 'excess_reason' => 'Bir də lazımdır'])];
        $this->decide($given, '10')->assertSessionHasNoErrors();
        $this->renameSite('B02', 'Məktəbin idman zalı')->assertSessionHasNoErrors();
        $item = [$this->project->id, $this->cement->ref()];
        foreach ([
            ['storekeeper', route('stock', $this->project->id)], ['storekeeper', route('stock.item', $item)], ['storekeeper', route('stock.move', [...$item, 'ver'])], ['storekeeper', route('stock.reserve', $item)],
            ['foreman', route('requests.create', [$this->project->id, 'movqe' => $this->cement->ref()])], ['foreman', route('requests.show', $given->request_id)], ['buyer', route('purchases')],
        ] as [$who, $page]) {
            $this->assertStringContainsString('Məktəbin idman zalı', $said = $this->reads($who, $page), $page);
            $this->assertStringNotContainsString('Bina B02', $said, $page);
        }
        $this->assertStringContainsString('Ayrılıb: Bina B01 üçün 50, Məktəbin idman zalı üçün 30.', $this->reads('buyer', route('purchases')));
        foreach (['stock' => ['material' => 'sement'], 'requests' => [], 'purchases' => []] as $question => $about) {
            $this->assertStringContainsString('Məktəbin idman zalı üçün', $said = $this->asks($question === 'purchases' ? 'buyer' : 'manager', $question, $about), $question);
            $this->assertStringNotContainsString('Bina B02', $said, $question);
        }
        $this->decide($waiting, '51')->assertSessionHasErrorsIn("line{$waiting->id}", ['stock' => 'Bu sifariş üçün anbardan ən çox 40 kisə götürmək olar. Sərbəst: 20. Ayrılıb: Bina B01 üçün 50, Məktəbin idman zalı üçün 30.']);
    }

    /** Who has asked for the material or put it aside does not matter: what is kept is kept for a building or a request. */
    public function test_what_is_kept_does_not_depend_on_people(): void
    {
        $this->store();
        $pages = fn () => array_map(fn (string $page) => preg_replace('/^.*?Axtar /s', '', $this->reads('manager', $page)), [route('stock', $this->project->id), route('stock.item', [$this->project->id, $this->cement->ref()]), route('stock.item', [$this->project->id, $this->roof->ref()])]);
        $before = $pages();
        foreach (['foreman', 'buyer', 'storekeeper'] as $who) {
            $this->people[$who]->forceFill(['is_active' => false])->save();
            $this->project->members()->detach($this->people[$who]);
        }
        $this->assertSame($before, $pages());
        // Whoever is there goes on with it.
        $this->switchTo('manager')->post(route('stock.release', MaterialRequestLine::sole()->id), ['reason' => 'Prorab dəyişib'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('100 m² 0 m² 100 m²', $this->reads('manager', route('stock', $this->project->id)));
    }
}
