<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ReportWork;
use App\Models\StockMovement;
use App\Support\Photo;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 3: the daily report and the percent of the project. */
class ReportsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    /** Bought and handed out to the site. */
    private function onSite(EstimateLine $item, string $bought, string $handed, ?string $price = null, string $owner = 'company'): void
    {
        $this->bring($item, $bought, $price, $owner);
        $this->move($item, 'ver', $handed, ['owner' => $owner])->assertSessionHasNoErrors();
    }

    public function test_report_goes_from_the_foreman_to_the_manager(): void
    {
        $line = $this->line('14', '100');
        $report = $this->report(more: ['plan_tomorrow' => 'Dam örtüyünə davam', 'idle_reason' => 'Yağış', 'lost_hours' => '2,5']);
        $this->get(route('reports.show', $report->id))->assertOk()->assertSee('Qaralama')->assertSee('Günəşli')->assertSee('Yağış')->assertSee('2,5')->assertSee('Dam örtüyünə davam')->assertSee('Hesabatı göndər');
        $this->get(route('reports.work', $report->id))->assertOk()->assertSee('B01-014')->assertSee('100 m²');
        $this->get(route('reports.work', [$report->id, 'movqe' => $line->ref()]))->assertOk()->assertSeeInOrder(['Smetada', '100 m²', 'Əvvəl görülüb', '0 m²', 'Qalıb', '100 m²'])->assertSee('Görülən həcm, m²');
        $this->fill($report, [[$line, '30']]);
        $this->get(route('reports.show', $report->id))->assertSee('data-l="Görülüb"><strong>30 m²', false)->assertSee('data-l="Qalır">70 m²', false);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame('sent', $report->fresh()->status);
        $this->switchTo('manager')->get(route('projects.show', $this->project->id))->assertSee('1 təsdiq gözləyir');
        $this->get(route('reports', $this->project->id))->assertSee('Göndərilib')->assertSee('Foreman');
        $this->assertSame('0.0', $this->percent());
        $this->approve($report)->assertSessionHasNoErrors()->assertRedirect(route('reports.show', $report->id));
        $this->assertSame(['approved', $this->people['manager']->id], [$report->fresh()->status, $report->fresh()->approved_by]);
        $this->assertSame('30.0', $this->percent());
        $this->get(route('projects.show', $this->project->id))->assertSee('30%')->assertDontSee('təsdiq gözləyir');
        foreach (['göndərildi', 'təsdiqləndi'] as $done) {
            $this->assertDatabaseHas('log_entries', ['text' => 'Hesabat '.today()->format('d.m.Y').", B01 {$done}", 'project_id' => $this->project->id]);
        }
    }

    public function test_80_of_100_were_done_and_25_more_are_reported(): void
    {
        $line = $this->line('14', '100');
        $this->approve($this->reported([[$line, '80']], daysAgo: 1))->assertSessionHasNoErrors();
        $report = $this->report();
        $this->get(route('reports.work', [$report->id, 'movqe' => $line->ref()]))->assertSeeInOrder(['Əvvəl görülüb', '80 m²', 'Qalıb', '20 m²']);
        $this->fill($report, [[$line, '25']]);
        $this->get(route('reports.show', $report->id))->assertSee('Smetadan artıq: 5 m²');
        $this->post(route('reports.send', $report->id));
        // Until it is approved the report keeps what the foreman wrote.
        $this->assertSame(['25.0000', '0.0000'], array_values($report->works()->sole()->only(['quantity', 'extra_quantity'])));
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame(['20.0000', '5.0000'], array_values($report->works()->sole()->only(['quantity', 'extra_quantity'])));
        $this->assertSame('100.0', $this->percent());
        $this->get(route('reports.show', $report->id))->assertSee('data-l="Görülüb"><strong>25 m²', false)->assertSee('Smetadan artıq: 5 m²');
        // Everything beyond the estimate stays apart.
        $more = $this->reported([[$line, '7']], who: 'manager');
        $this->approve($more, 'director')->assertSessionHasNoErrors();
        $this->assertSame(['0.0000', '7.0000'], array_values($more->works()->sole()->only(['quantity', 'extra_quantity'])));
        $this->assertSame('100.0', $this->percent());
    }

    public function test_percent_is_approved_volume_in_sale_prices(): void
    {
        [$roof, $wall, $cheap] = [$this->line('14', '100'), $this->line('15', '3', more: ['sale_price' => '33.335', 'kind' => 'work']), $this->line('16', '1000', more: ['sale_price' => '0', 'kind' => 'material'])];
        // 100 × 22 = 2200,00 and 3 × 33,335 = 100,005, rounded to 100,01.
        $this->approve($this->reported([[$roof, '40'], [$wall, '1'], [$cheap, '1000']]))->assertSessionHasNoErrors();
        // 880,00 + 33,34 of 2300,01 is 39,71 %.
        $this->assertSame('39.7', $this->percent());
        $this->switchTo('manager')->get(route('projects.show', $this->project->id))->assertSee('39,7%')->assertSee('913,34 AZN')->assertSee(azn('2300.01').' AZN');
        // The foreman sees the percent and not the prices behind it.
        $this->switchTo('foreman')->get(route('projects.show', $this->project->id))->assertSee('39,7%')->assertDontSee('913,34')->assertDontSee(azn('2300.01'));
        // Drafts, sent and returned reports do not count.
        $this->reported([[$roof, '10']], daysAgo: 1);
        $this->fill($this->report(more: ['work_date' => today()->subDays(2)->format('Y-m-d')]), [[$roof, '10']]);
        $this->assertSame('39.7', $this->percent());
    }

    /** One building is half done and behind the plan, the next one has not begun: the percent of the project says neither. */
    public function test_every_building_shows_its_own_percent_and_late_works(): void
    {
        [$one, $two] = [$this->line('14', '500'), $this->line('15', '420', 'B02')];
        $this->line('1', '9', 'UM', ['kind' => 'material', 'name' => 'Vida', 'sale_price' => '0']);
        $from = now()->next('Monday');
        [$day, $page] = [fn (int $more) => $from->copy()->addDays($more)->format('Y-m-d'), fn (string $who) => $this->said($this->switchTo($who)->get(route('projects.show', $this->project->id))->assertOk())];
        $this->planned($one, '500', $day(0), $day(5));
        $this->planned($two, '420', $day(14), $day(19));
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo($from->copy()->addDays(7)->setTime(9, 0));
        $this->approve($this->reported([[$one, '250']], daysAgo: 1))->assertSessionHasNoErrors();

        // 5 500,00 of 11 000,00 and nothing of 9 240,00: together 27,17 %.
        $said = $page('manager');
        $this->assertStringContainsString('27,2%', $said);
        $this->assertStringContainsString('B01 Bina B01 1 mövqe, icra faizi 50% 1 iş geri qalır Adını dəyiş 11 000,00 AZN B02 Bina B02 1 mövqe, icra faizi 0% Adını dəyiş 9 240,00 AZN UM Ümumi (bütün layihə üçün) 1 mövqe 0,00 AZN', $said);
        $this->get(route('projects.show', $this->project->id))->assertSee(e(route('schedule', [$this->project->id, 'bina' => 'B01', 'natamam' => 1])), false);
        $this->assertStringContainsString('B01 Bina B01 1 mövqe, icra faizi 50% 1 iş geri qalır B02 Bina B02 1 mövqe, icra faizi 0% UM Ümumi (bütün layihə üçün) 1 mövqe Komanda', $page('foreman'));
    }

    public function test_100_percent_only_when_everything_is_done(): void
    {
        [$big, $small] = [$this->line('14', '100000'), $this->line('15', '1')];
        $this->approve($this->reported([[$big, '100000']], daysAgo: 1));
        $this->assertSame('99.9', $this->percent());
        $this->approve($this->reported([[$small, '1']]));
        $this->assertSame('100.0', $this->percent());
    }

    public function test_without_a_sum_the_reason_is_shown_and_not_zero(): void
    {
        $page = route('projects.show', $this->project->id);
        $this->switchTo('manager')->get($page)->assertSee('bu layihədə hələ smeta yoxdur')->assertDontSee('0%');
        $line = $this->line('14', '100', more: ['sale_price' => '0']);
        $this->approve($this->reported([[$line, '10']]))->assertSessionHasNoErrors();
        $this->assertSame('unknown', $this->percent());
        $this->get($page)->assertSee('smetaların satış dəyəri sıfırdır')->assertDontSee('0%');
    }

    public function test_100_bags_at_9_and_20_of_the_customer(): void
    {
        $bags = $this->line('14', '500', more: ['unit' => 'kisə']);
        $this->onSite($bags, '100', '60', '9');
        $this->onSite($bags, '20', '10', owner: 'customer');
        $report = $this->report();
        $this->get(route('reports.material', $report->id))->assertSee('Sahədə: 70 kisə');
        $this->get(route('reports.material', [$report->id, 'movqe' => $bags->ref()]))->assertSee('Kimin materialı?')->assertSeeInOrder(['Sahədə, şirkətin', '60 kisə', 'Sahədə, sifarişçinin', '10 kisə']);
        $this->fill($report, [[$bags, '1']], [[$bags, '60'], [$bags, '10', 'customer']]);
        $this->post(route('reports.send', $report->id));
        $this->assertNumbers(['0'], [$this->stock($bags)->used()]);
        $this->approve($report)->assertSessionHasNoErrors();
        $stock = $this->stock($bags);
        $this->assertNumbers(['900', '540', '50', '40', '10', '360'], [$stock->boughtValue(), $stock->usedValue(), $stock->onHand(), $stock->onHand('company'), $stock->onHand('customer'), $stock->value()]);
        $this->switchTo('director')->get(route('stock.item', [$this->project->id, $bags->ref()]))->assertSee('900,00 AZN')->assertSee('540,00 AZN')->assertSee('Hesabata bax');
        $this->switchTo('storekeeper')->get(route('stock.item', [$this->project->id, $bags->ref()]))->assertDontSee('540,00')->assertDontSee('Hesabata bax');
        $this->assertDatabaseHas('stock_movements', ['kind' => 'use', 'from_place' => 'site', 'to_place' => null, 'owner' => 'company', 'report_material_id' => $report->materials[0]->id]);
    }

    public function test_100_metres_at_12_and_60_used(): void
    {
        $item = $this->line('14', '500');
        $this->onSite($item, '100', '60', '12');
        $this->approve($this->reported([[$item, '60']], [[$item, '60']]))->assertSessionHasNoErrors();
        $stock = $this->stock($item);
        $this->assertNumbers(['1200', '720', '480'], [$stock->boughtValue(), $stock->usedValue(), $stock->value()]);
        // What has been used is no longer needed: 500 − 60 − 40.
        $this->assertNumbers(['60', '400'], [$this->need($item)->used, $this->need($item)->toBuy()]);
    }

    public function test_use_is_taken_back_only_by_correcting_the_report(): void
    {
        $item = $this->line('14', '500');
        $this->onSite($item, '10', '10');
        $this->approve($this->reported([[$item, '1']], [[$item, '4']]))->assertSessionHasNoErrors();
        $use = StockMovement::where('kind', 'use')->sole();
        $page = $this->switchTo('storekeeper')->get(route('stock.item', [$this->project->id, $item->ref()]))->assertOk();
        $page->assertDontSee(route('stock.reverse', $use->id));
        $this->post(route('stock.reverse', $use->id), ['reason' => 'x'])->assertSessionHasErrorsIn("back{$use->id}", 'reason');
        $this->assertNumbers(['4'], [$this->stock($item)->used()]);
    }

    public function test_unknown_price_makes_the_expense_unknown_and_not_zero(): void
    {
        $item = $this->line('14', '500');
        $this->onSite($item, '10', '10');
        $this->approve($this->reported([[$item, '1']], [[$item, '4']]))->assertSessionHasNoErrors();
        $this->assertNumbers(['unknown', 'unknown', 'unknown'], [$this->stock($item)->boughtValue(), $this->stock($item)->usedValue(), $this->stock($item)->value()]);
        $this->switchTo('director')->get(route('stock.item', [$this->project->id, $item->ref()]))->assertSee('məlum deyil')->assertDontSee('0,00 AZN');
    }

    public function test_without_enough_material_on_the_site_nothing_is_approved(): void
    {
        [$roof, $wall] = [$this->line('14', '100'), $this->line('15', '100', more: ['name' => 'Divar'])];
        $this->onSite($roof, '50', '40');
        $report = $this->reported([[$roof, '40']], [[$roof, '41'], [$wall, '5']]);
        $this->switchTo('manager')->get(route('reports.show', $report->id))->assertSee('Sahədə çatmır');
        $refused = $this->approve($report)->assertRedirect(route('reports.show', $report->id).'#materiallar');
        foreach (['B01-014 Dam örtüyü: sahədə cəmi 40 m² var, hesabatda 41 yazılıb.', 'B01-015 Divar: sahədə cəmi 0 m² var, hesabatda 5 yazılıb.'] as $message) {
            $refused->assertSessionHasErrorsIn('materiallar', ['materials' => $message]);
        }
        $this->assertSame(['sent', '40.0000', '0.0000'], [$report->fresh()->status, ...array_values($report->works()->sole()->only(['quantity', 'extra_quantity']))]);
        $this->assertNumbers(['40', '0'], [$this->stock($roof)->at('site'), $this->stock($roof)->used()]);
        // As soon as the storekeeper has handed the rest out, the same report passes.
        $this->move($roof, 'ver', '1');
        $this->onSite($wall, '5', '5');
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '41', '5'], [$this->stock($roof)->at('site'), $this->stock($roof)->used(), $this->stock($wall)->used()]);
    }

    public function test_nobody_approves_their_own_report_but_the_director(): void
    {
        $line = $this->line('14', '100');
        $byForeman = $this->reported([[$line, '1']]);
        $byManager = $this->reported([[$line, '1']], who: 'manager');
        $byDirector = $this->reported([[$line, '1']], who: 'director');
        $this->approve($byForeman, 'foreman')->assertForbidden();
        $this->switchTo('manager')->get(route('reports.show', $byManager->id))->assertOk()->assertDontSee('Təsdiqlə</button>', false);
        $this->approve($byManager, 'manager')->assertForbidden();
        $this->post(route('reports.back', $byManager->id), ['reason' => 'x'])->assertForbidden();
        foreach (['estimator', 'buyer', 'storekeeper', 'finance', 'customer', 'admin'] as $role) {
            $this->approve($byForeman, $role)->assertForbidden();
        }
        $this->assertSame(3, DailyReport::where('status', 'sent')->count());
        $this->approve($byManager, 'director')->assertSessionHasNoErrors();
        $this->approve($byDirector, 'director')->assertSessionHasNoErrors();
        $this->approve($byForeman, 'manager')->assertSessionHasNoErrors();
        $this->assertSame(3, DailyReport::where('status', 'approved')->count());
    }

    public function test_who_sees_and_who_writes_reports(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '1']]);
        $sees = ['director', 'manager', 'estimator', 'foreman'];
        $writes = ['director', 'manager', 'foreman'];
        foreach (Role::cases() as $role) {
            $this->switchTo($role->value);
            foreach ([route('reports', $this->project->id), route('reports.show', $report->id)] as $url) {
                $this->get($url)->assertStatus(in_array($role->value, $sees, true) ? 200 : 403);
            }
            $this->get(route('reports.create', $this->project->id))->assertStatus(in_array($role->value, $writes, true) ? 200 : 403);
            $project = $this->get(route('projects.show', $this->project->id))->assertOk();
            in_array($role->value, $sees, true) ? $project->assertSee('Gündəlik hesabatlar') : $project->assertDontSee('Gündəlik hesabatlar');
        }
    }

    public function test_reports_of_another_project_do_not_exist(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '1']]);
        $draft = $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')]);
        $stranger = $this->person('stranger', [Role::Foreman, Role::Manager]);
        $this->makeProject('Bağça')->members()->attach($stranger);
        $this->switchTo($stranger);
        foreach (['reports.show', 'reports.edit', 'reports.work', 'reports.material'] as $page) {
            $this->get(route($page, $report->id))->assertNotFound();
        }
        $this->get(route('reports', $this->project->id))->assertNotFound();
        $this->get(route('reports.create', $this->project->id))->assertNotFound();
        foreach (['reports.send', 'reports.approve', 'reports.back', 'reports.correct', 'reports.photos'] as $action) {
            $this->post(route($action, $report->id), ['reason' => 'x'])->assertNotFound();
        }
        $this->delete(route('reports.drop', [$this->project->id, $draft->id]))->assertNotFound();
        $this->assertSame(['sent', 'draft'], [$report->fresh()->status, $draft->fresh()->status]);
    }

    public function test_draft_belongs_to_its_author(): void
    {
        $line = $this->line('14', '100');
        $report = $this->report();
        $this->fill($report, [[$line, '5']]);
        foreach (['director', 'manager', 'estimator'] as $role) {
            $this->switchTo($role)->get(route('reports.show', $report->id))->assertNotFound();
            $this->get(route('reports', $this->project->id))->assertDontSee('Qaralama');
        }
        $this->switchTo('manager')->post(route('reports.work', $report->id), ['movqe' => $line->ref(), 'quantity' => '9'])->assertNotFound();
        $this->post(route('reports.send', $report->id))->assertNotFound();
        // Once sent it is seen by the others, but still changed by nobody else.
        $this->switchTo('foreman')->post(route('reports.send', $report->id));
        $this->switchTo('manager')->get(route('reports.show', $report->id))->assertOk()->assertDontSee('İş əlavə et');
        $this->post(route('reports.back', $report->id), ['reason' => 'Həcmi yoxlayın'])->assertSessionHasNoErrors();
        $this->post(route('reports.work', $report->id), ['movqe' => $line->ref(), 'quantity' => '9'])->assertNotFound();
        $this->assertSame('5.0000', $report->works()->sole()->quantity);
    }

    public function test_one_report_for_a_building_a_day_and_a_person(): void
    {
        $line = $this->line('14', '100');
        $this->line('14', '100', 'B02');
        $first = $this->report();
        $form = ['site_id' => $first->site_id, 'work_date' => today()->format('Y-m-d'), 'weather' => 'rain', 'workers' => '3', 'form_key' => $this->key()];
        $this->post(route('reports.create', $this->project->id), $form)->assertRedirect(route('reports.show', $first->id))->assertSessionHas('warning');
        $this->assertSame([1, 'clear'], [DailyReport::count(), $first->fresh()->weather]);
        // Another building, another day and another person are other reports.
        $this->report(site: 'B02');
        $yesterday = $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')]);
        $this->report('manager');
        $this->assertSame(4, DailyReport::count());
        $this->switchTo('foreman')->put(route('reports.edit', $yesterday->id), [...$form, 'weather' => 'snow'])->assertSessionHasErrors(['work_date' => 'Bu tarix üçün hesabatınız artıq var. Başqa tarix seçin.']);
        $this->put(route('reports.edit', $yesterday->id), [...$form, 'work_date' => today()->subDays(2)->format('Y-m-d'), 'weather' => 'snow'])->assertSessionHasNoErrors();
        $this->assertSame(['snow', today()->subDays(2)->format('Y-m-d')], [$yesterday->fresh()->weather, $yesterday->fresh()->work_date->format('Y-m-d')]);
        $this->assertSame('100.0000', $line->quantity);
    }

    public function test_only_positions_of_this_building_and_of_the_whole_project(): void
    {
        [$own, $other, $general] = [$this->line('14', '100'), $this->line('14', '100', 'B02'), $this->line('14', '100', 'UM', ['name' => 'Beton'])];
        $foreign = $this->line('14', '100', project: $this->makeProject('Bağça'));
        $report = $this->report();
        foreach (['reports.work', 'reports.material'] as $page) {
            $this->get(route($page, $report->id))->assertSee('B01-014')->assertSee('UM-014')->assertDontSee('B02-014');
            foreach ([$other->ref(), $foreign->ref(), '999999', '0', 'x', '99999999999999999999'] as $ref) {
                $this->get(route($page, [$report->id, 'movqe' => $ref]))->assertStatus($ref === '0' ? 200 : 404);
                $this->post(route($page, $report->id), ['movqe' => $ref, 'quantity' => '1', 'owner' => 'company'])->assertNotFound();
            }
            $this->post(route($page, $report->id), ['quantity' => '1', 'owner' => 'company'])->assertNotFound();
        }
        $this->fill($report, [[$own, '1'], [$general, '2']], [[$general, '3']]);
        $this->assertSame([2, 1], [$report->works()->count(), $report->materials()->count()]);
        // Work can be reported and is not a material; the search does not need Azerbaijani letters.
        $work = $this->line('20', '5', more: ['kind' => 'work', 'name' => 'Söküntü işləri']);
        $this->get(route('reports.work', [$report->id, 'q' => 'sokuntu']))->assertSee('B01-020')->assertDontSee('B01-014');
        $this->get(route('reports.material', $report->id))->assertDontSee('B01-020');
        $this->post(route('reports.material', $report->id), ['movqe' => $work->ref(), 'quantity' => '1', 'owner' => 'company'])->assertNotFound();
    }

    public function test_without_an_estimate_the_foreman_reads_who_loads_it(): void
    {
        $report = $this->report();
        $this->get(route('reports.work', $report->id))->assertOk()->assertSee('Bu binanın smetasında hələ iş yoxdur. Smetanı smeta mühəndisi yükləyir.');
        $this->get(route('reports.material', $report->id))->assertOk()->assertSee('Bu binanın smetasında hələ material yoxdur. Smetanı smeta mühəndisi yükləyir.');
        // It is there: only the word was wrong.
        $this->line('14', '100');
        $this->get(route('reports.work', [$report->id, 'q' => 'qazon']))->assertOk()->assertSee('Uyğun mövqe tapılmadı.')->assertDontSee('smeta mühəndisi');
    }

    public function test_material_outside_the_estimate_is_reported_after_the_check(): void
    {
        $line = $this->line('14', '100');
        $extra = ExtraMaterial::create(['project_id' => $this->project->id, 'site_id' => $line->site_id, 'name' => 'Vint', 'unit' => 'ədəd', 'reason' => 'Bərkitmə', 'user_id' => $this->people['pricer']->id]);
        $report = $this->report();
        $this->get(route('reports.material', $report->id))->assertDontSee('Vint');
        $this->post(route('reports.material', $report->id), ['movqe' => $extra->ref(), 'quantity' => '1', 'owner' => 'company'])->assertNotFound();
        $this->bring($extra, '50', '1');
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id));
        $this->move($extra, 'ver', '50')->assertSessionHasNoErrors();
        $this->fill($report, [[$line, '1']], [[$extra, '20']]);
        $this->post(route('reports.send', $report->id));
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertNumbers(['20', '30', '20'], [$this->stock($extra)->used(), $this->stock($extra)->onHand(), $this->stock($extra)->usedValue()]);
    }

    public function test_the_same_line_written_again_replaces_its_volume(): void
    {
        $line = $this->line('14', '100');
        $report = $this->report();
        $this->fill($report, [[$line, '25'], [$line, '12,5']], [[$line, '3'], [$line, '4'], [$line, '2', 'customer']]);
        $this->assertSame(['12.5000'], $report->works()->pluck('quantity')->all());
        $this->assertSame(['company' => '4.0000', 'customer' => '2.0000'], $report->materials()->pluck('quantity', 'owner')->all());
        $this->get(route('reports.work', [$report->id, 'movqe' => $line->ref()]))->assertSee('value="12,5"', false);
        $this->get(route('reports.material', [$report->id, 'movqe' => $line->ref(), 'kimin' => 'customer']))->assertSee('value="2"', false);
        $this->delete(route('reports.remove', [$report->id, 'is', $report->works()->sole()->id]))->assertSessionHasNoErrors();
        $this->delete(route('reports.remove', [$report->id, 'material', $report->materials()->first()->id]))->assertSessionHasNoErrors();
        $this->assertSame([0, 1], [$report->works()->count(), $report->materials()->count()]);
    }

    public function test_typed_values_are_checked_and_kept(): void
    {
        $line = $this->line('14', '100');
        $url = route('reports.create', $this->project->id);
        $form = ['site_id' => $line->site_id, 'work_date' => today()->addDay()->format('Y-m-d'), 'weather' => '', 'workers' => 'on iki', 'lost_hours' => '3', 'plan_tomorrow' => 'Divar', 'form_key' => $this->key()];
        $this->switchTo('foreman')->from($url)->post($url, $form)->assertSessionHasErrors([
            'work_date' => 'Tarix bugündən sonra ola bilməz.', 'weather' => 'Havanın necə olduğunu seçin.', 'workers' => 'Tam rəqəm yazın. Məsələn: 12', 'idle_reason' => 'İş niyə dayanıb? Səbəbini yazın.',
        ]);
        $this->from($url)->followingRedirects()->post($url, $form)->assertSee('value="on iki"', false)->assertSee('>Divar</textarea>', false)->assertSee('value="3"', false);
        foreach (['site_id' => $this->makeProject('Bağça')->sites()->first()->id, 'weather' => 'fog', 'workers' => '-1', 'lost_hours' => '100000', 'work_date' => 'x', 'form_key' => ''] as $field => $bad) {
            $this->post($url, ['work_date' => today()->format('Y-m-d'), 'weather' => 'rain', 'workers' => '5', 'idle_reason' => 'Yağış', ...array_diff_key($form, ['work_date' => 0, 'weather' => 0, 'workers' => 0]), $field => $bad])->assertSessionHasErrors($field);
        }
        $this->assertSame(0, DailyReport::count());
        $report = $this->report();
        foreach (['', '0', '-5', 'abc', '99999999999'] as $bad) {
            $this->post(route('reports.work', $report->id), ['movqe' => $line->ref(), 'quantity' => $bad])->assertSessionHasErrors('quantity');
            $this->post(route('reports.material', $report->id), ['movqe' => $line->ref(), 'quantity' => $bad, 'owner' => 'company'])->assertSessionHasErrors('quantity');
        }
        $this->post(route('reports.material', $report->id), ['movqe' => $line->ref(), 'quantity' => '1', 'owner' => 'me'])->assertSessionHasErrors('owner');
        $this->assertSame(0, ReportWork::count());
    }

    public function test_empty_report_is_sent_only_with_a_reason(): void
    {
        $report = $this->report();
        $this->get(route('reports.show', $report->id))->assertDontSee('Hesabatı göndər');
        $this->post(route('reports.send', $report->id))->assertSessionHasErrorsIn('isler', ['works']);
        $this->assertSame('draft', $report->fresh()->status);
        $this->put(route('reports.edit', $report->id), ['work_date' => today()->format('Y-m-d'), 'weather' => 'rain', 'workers' => '0', 'idle_reason' => 'Leysan yağış'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report)->assertSessionHasNoErrors();
        $this->get(route('reports.show', $report->id))->assertSee('Leysan yağış')->assertSee('Həmin gün iş görülməyib.');
    }

    public function test_returned_report_is_put_right_and_sent_again(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '30']]);
        $page = route('reports.show', $report->id);
        $this->switchTo('manager')->from($page)->post(route('reports.back', $report->id), ['reason' => ''])->assertRedirect("{$page}#geri")->assertSessionHasErrorsIn('geri', 'reason');
        $this->post(route('reports.back', $report->id), ['reason' => 'Həcm səhvdir'])->assertSessionHasNoErrors();
        $this->assertSame(['returned', 'Həcm səhvdir'], [$report->fresh()->status, $report->fresh()->return_reason]);
        // It was opened before it was returned: approving it now would approve something else.
        $this->post(route('reports.approve', $report->id), ['version' => 'x'])->assertSessionHasErrors('project');
        $this->switchTo('foreman')->get($page)->assertSee('Geri qaytarılıb: Həcm səhvdir')->assertDontSee('Qaralamanı sil');
        $this->delete(route('reports.drop', [$this->project->id, $report->id]))->assertSessionHasErrors('project');
        $this->fill($report, [[$line, '20']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->switchTo('manager')->get($page)->assertSee('Əvvəl geri qaytarılmışdı: Həcm səhvdir');
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame('20.0', $this->percent());
        $this->assertDatabaseHas('log_entries', ['text' => 'Hesabat '.today()->format('d.m.Y').', B01 geri qaytarıldı: Həcm səhvdir']);
    }

    public function test_the_author_of_a_sent_report_reads_how_to_put_a_mistake_right(): void
    {
        $line = $this->line('14', '100');
        $asks = fn (string $whom) => "Hesabat yoxlanılır. Səhv görsəniz, {$whom} onu geri qaytarmağı xahiş edin: sonra düzəldib yenidən göndərəcəksiniz.";
        [$byForeman, $byManager, $byDirector] = array_map(fn (string $who) => $this->reported([[$line, '1']], who: $who), ['foreman', 'manager', 'director']);
        $page = fn (DailyReport $report, string $who) => $this->switchTo($who)->get(route('reports.show', $report->id))->assertOk();
        $page($byForeman, 'foreman')->assertSee($asks('layihə rəhbərindən'));
        // Nobody asks themselves, and whoever can return it has the button for that.
        $page($byManager, 'manager')->assertSee($asks('şirkət rəhbərindən'));
        foreach ([[$byForeman, 'manager'], [$byManager, 'foreman'], [$byDirector, 'director']] as [$report, $who]) {
            $page($report, $who)->assertDontSee('Hesabat yoxlanılır');
        }
        $this->switchTo('manager')->post(route('reports.back', $byForeman->id), ['reason' => 'Həcm səhvdir'])->assertSessionHasNoErrors();
        $page($byForeman, 'foreman')->assertSee('Düzəldin və yenidən göndərin.')->assertDontSee('Hesabat yoxlanılır');
        // In a project that is over nobody returns anything.
        $this->project->update(['status' => 'closed']);
        $page($byManager, 'manager')->assertDontSee('Hesabat yoxlanılır');
    }

    public function test_approved_report_never_changes(): void
    {
        $line = $this->line('14', '100');
        $this->onSite($line, '50', '50');
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $this->fill($report, [[$line, '30']], [[$line, '10']]);
        $this->post(route('reports.send', $report->id));
        $see = fn () => [DailyReport::find($report->id)->getAttributes(), $report->works()->get()->toArray(), $report->materials()->get()->toArray(), $report->attachments()->count(), StockMovement::count()];
        $attack = function () use ($report, $line) {
            $this->switchTo('foreman');
            $this->put(route('reports.edit', $report->id), ['work_date' => today()->subDay()->format('Y-m-d'), 'weather' => 'rain', 'workers' => '1']);
            $this->post(route('reports.work', $report->id), ['movqe' => $line->ref(), 'quantity' => '99']);
            $this->post(route('reports.material', $report->id), ['movqe' => $line->ref(), 'quantity' => '1', 'owner' => 'company']);
            $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture('b.jpg')]]);
            foreach (['is' => $report->works(), 'material' => $report->materials(), 'foto' => $report->attachments()] as $part => $lines) {
                $this->delete(route('reports.remove', [$report->id, $part, $lines->first()->id]))->assertRedirect(route('reports.show', $report->id))->assertSessionHas('warning');
            }
            $this->delete(route('reports.drop', [$this->project->id, $report->id]));
            $this->post(route('reports.send', $report->id));
        };
        $sent = $see();
        $attack();
        $this->assertEquals($sent, $see());
        $this->approve($report)->assertSessionHasNoErrors();
        $approved = $see();
        $attack();
        // The second press of the button takes the material only once, and an approved report cannot be returned.
        $this->switchTo('manager')->post(route('reports.approve', $report->id))->assertSessionHasNoErrors();
        $this->post(route('reports.back', $report->id), ['reason' => 'x'])->assertSessionHasErrors(['project' => 'Bu hesabat artıq təsdiqlənib və ya geri qaytarılıb.']);
        $this->assertEquals($approved, $see());
        $this->assertNumbers(['10'], [$this->stock($line)->used()]);
    }

    public function test_correction_replaces_the_approved_report(): void
    {
        $line = $this->line('14', '100');
        $this->onSite($line, '50', '40', '12');
        $wrong = $this->reported([[$line, '30']], [[$line, '35']]);
        $this->approve($wrong)->assertSessionHasNoErrors();
        $frozen = [$wrong->fresh()->getAttributes(), $wrong->works()->get()->toArray(), $wrong->materials()->get()->toArray()];
        $page = route('reports.show', $wrong->id);
        $this->switchTo('foreman')->from($page)->post(route('reports.correct', $wrong->id), ['reason' => ''])->assertRedirect("{$page}#yeni")->assertSessionHasErrorsIn('yeni', 'reason');
        $this->post(route('reports.correct', $wrong->id), ['reason' => '20 yazılmalı idi'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $wrong->id)->sole();
        // The second press opens the same correction.
        $this->post(route('reports.correct', $wrong->id), ['reason' => 'yenə'])->assertRedirect(route('reports.show', $new->id));
        $this->assertSame([['30.0000'], ['35.0000'], 2], [$new->works()->pluck('quantity')->all(), $new->materials()->pluck('quantity')->all(), DailyReport::count()]);
        // What the old report has taken is there for the new one.
        $this->get(route('reports.work', [$new->id, 'movqe' => $line->ref()]))->assertSeeInOrder(['Əvvəl görülüb', '0 m²', 'Qalıb', '100 m²']);
        $this->get(route('reports.material', [$new->id, 'movqe' => $line->ref()]))->assertSeeInOrder(['Sahədə', '40 m²']);
        $this->fill($new, [[$line, '20']], [[$line, '38']]);
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        // Until the correction is approved, the old report counts.
        $this->assertSame('30.0', $this->percent());
        $this->assertNumbers(['35'], [$this->stock($line)->used()]);
        $this->approve($new)->assertSessionHasNoErrors();
        $this->assertSame('20.0', $this->percent());
        $this->assertNumbers(['38', '2', '456'], [$this->stock($line)->used(), $this->stock($line)->at('site'), $this->stock($line)->usedValue()]);
        // The old one stays as it was, and its material came back by an opposite movement with a reason.
        $this->assertEquals($frozen, [$wrong->fresh()->getAttributes(), $wrong->works()->get()->toArray(), $wrong->materials()->get()->toArray()]);
        $this->assertDatabaseHas('stock_movements', ['kind' => 'use', 'to_place' => 'site', 'reason' => 'Hesabat düzəldildi: 20 yazılmalı idi']);
        $this->get($page)->assertSee('Bu hesabat düzəldilib və artıq hesaba alınmır.')->assertDontSee('Düzəliş yaz');
        $this->get(route('reports', $this->project->id))->assertSee('Düzəldilib');
        // The correction can be corrected in its turn.
        $this->switchTo('foreman')->post(route('reports.correct', $new->id), ['reason' => '25'])->assertSessionHasNoErrors();
        $third = DailyReport::where('corrects_id', $new->id)->sole();
        $this->fill($third, [[$line, '25']]);
        $this->post(route('reports.send', $third->id));
        $this->approve($third)->assertSessionHasNoErrors();
        $this->assertSame('25.0', $this->percent());
        $this->assertNumbers(['38'], [$this->stock($line)->used()]);
    }

    public function test_a_correction_says_that_the_photos_stay_with_the_old_report(): void
    {
        $line = $this->line('14', '100');
        [$with, $without] = [$this->report(), $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')])];
        $this->post(route('reports.photos', $with->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $corrected = function (DailyReport $report) use ($line): DailyReport {
            $this->fill($report, [[$line, '10']]);
            $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
            $this->approve($report->refresh())->assertSessionHasNoErrors();
            $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazmışam'])->assertSessionHasNoErrors();

            return DailyReport::where('corrects_id', $report->id)->sole();
        };
        [$with, $without] = [$corrected($with), $corrected($without)];
        $said = 'Köhnə hesabatın fotoları orada qalır. Lazım olsa, yenilərini əlavə edin.';
        $this->get(route('reports.show', $with->id))->assertOk()->assertSeeInOrder(['Fotolar', $said, 'Foto seçin']);
        $this->get(route('reports.show', $without->id))->assertOk()->assertSee('Foto seçin')->assertDontSee($said);
        // It is said to the one who can still add them.
        $this->post(route('reports.send', $with->id))->assertSessionHasNoErrors();
        $this->get(route('reports.show', $with->id))->assertOk()->assertDontSee($said);
        $this->switchTo('manager')->get(route('reports.show', $with->id))->assertOk()->assertDontSee($said);
    }

    public function test_correction_frees_room_for_what_went_over(): void
    {
        $line = $this->line('14', '100');
        $first = $this->reported([[$line, '80']], daysAgo: 1);
        $this->approve($first);
        $this->approve($this->reported([[$line, '25']]));
        $this->assertSame('100.0', $this->percent());
        $this->switchTo('foreman')->post(route('reports.correct', $first->id), ['reason' => '70 olub']);
        $new = DailyReport::where('corrects_id', $first->id)->sole();
        $this->fill($new, [[$line, '70']]);
        $this->post(route('reports.send', $new->id));
        $this->approve($new)->assertSessionHasNoErrors();
        // 70 + 25 are done now, although the second report once had 5 over the estimate.
        $this->assertSame('95.0', $this->percent());
    }

    public function test_only_one_correction_is_ever_approved(): void
    {
        $line = $this->line('14', '100');
        $wrong = $this->reported([[$line, '30']]);
        $this->approve($wrong);
        foreach (['foreman', 'director'] as $who) {
            $this->switchTo($who)->post(route('reports.correct', $wrong->id), ['reason' => 'x'])->assertSessionHasNoErrors();
        }
        [$byForeman, $byDirector] = $wrong->corrections()->get()->all();
        $this->fill($byDirector, [[$line, '10']]);
        $this->post(route('reports.send', $byDirector->id))->assertSessionHasNoErrors();
        // A third person is told who has written it already.
        $this->switchTo('manager')->post(route('reports.correct', $wrong->id), ['reason' => 'x'])->assertSessionHasErrors(['project' => 'Bu hesabata düzəlişi artıq Director yazıb.']);
        $this->switchTo('foreman')->post(route('reports.send', $byForeman->id))->assertSessionHasNoErrors();
        $this->approve($byDirector, 'director')->assertSessionHasNoErrors();
        $this->approve($byForeman)->assertSessionHasErrors('project');
        $this->assertSame(['sent', '10.0'], [$byForeman->fresh()->status, $this->percent()]);
        // Nobody but the author and those who approve corrects a report.
        $other = $this->person('other', [Role::Foreman]);
        $this->project->members()->attach($other);
        $this->switchTo($other)->post(route('reports.correct', $byDirector->id), ['reason' => 'x'])->assertForbidden();
        $this->switchTo('estimator')->post(route('reports.correct', $byDirector->id), ['reason' => 'x'])->assertForbidden();
    }

    public function test_correction_may_move_the_report_to_its_real_day(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '30']]);
        $this->approve($report);
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Dünənki iş idi']);
        $new = DailyReport::where('corrects_id', $report->id)->sole();
        $this->put(route('reports.edit', $new->id), ['work_date' => today()->subDay()->format('Y-m-d'), 'weather' => 'rain', 'workers' => '4'])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $new->id));
        $this->approve($new)->assertSessionHasNoErrors();
        // Today is free again.
        $today = $this->reported([[$line, '5']]);
        $this->approve($today)->assertSessionHasNoErrors();
        $this->assertSame('35.0', $this->percent());
    }

    public function test_report_changed_after_it_was_opened_is_not_approved(): void
    {
        $line = $this->line('14', '100');
        $report = $this->reported([[$line, '30']]);
        preg_match('/name="version" value="([^"]+)"/', $this->switchTo('manager')->get(route('reports.show', $report->id))->getContent(), $seen);
        $this->post(route('reports.back', $report->id), ['reason' => 'x']);
        $this->fill($report, [[$line, '90']]);
        $this->post(route('reports.send', $report->id));
        $this->switchTo('manager')->post(route('reports.approve', $report->id), ['version' => $seen[1]])->assertSessionHasErrors(['project' => 'Siz baxandan sonra hesabat dəyişib. Yenidən yoxlayın və təsdiqləyin.']);
        $this->assertSame('sent', $report->fresh()->status);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame('90.0', $this->percent());
    }

    public function test_what_has_been_done_is_said_in_the_part_of_the_page_that_opens(): void
    {
        $line = $this->line('14', '100');
        $report = $this->report();
        $write = fn (string $page, array $more = []) => $this->post(route($page, $report->id), ['movqe' => $line->ref(), 'quantity' => '25', ...$more]);
        $photo = $this->picture();
        $send = fn () => $this->post(route('reports.photos', $report->id), ['photos' => [$this->upload('foto.jpg', $photo->getContent())]]);
        $this->assertSaidIn('isler', 'B01-014 yazıldı: 25', $write('reports.work'));
        $this->assertSaidIn('materiallar', 'B01-014 yazıldı: 25', $write('reports.material', ['owner' => 'company']));
        $this->assertSaidIn('fotolar', '1 foto əlavə edildi.', $send());
        $this->assertSaidIn('fotolar', 'Bu fotolar artıq hesabatdadır.', $send());
        foreach (['is' => ['isler', $report->works()], 'material' => ['materiallar', $report->materials()], 'foto' => ['fotolar', $report->attachments()]] as $kind => [$part, $lines]) {
            $this->assertSaidIn($part, 'Silindi.', $this->delete(route('reports.remove', [$report->id, $kind, $lines->sole()->id])));
        }
    }

    public function test_photos_are_made_small_and_kept_once(): void
    {
        $report = $this->report();
        $big = imagecreatetruecolor(2400, 1200);
        imagefilledellipse($big, 300, 300, 200, 200, 0xFF0000);
        ob_start();
        imagejpeg($big);
        $photo = fn () => $this->upload('Ən böyük foto.JPG', $GLOBALS['big']);
        $GLOBALS['big'] = ob_get_clean();
        $this->post(route('reports.photos', $report->id), ['photos' => [$photo(), $this->picture('b.png')]])->assertSessionHasNoErrors()->assertRedirect(route('reports.show', $report->id).'#fotolar');
        [$first] = $report->attachments;
        $this->assertSame(['Ən böyük foto.jpg', 'image/jpeg', 2], [$first->original_name, $first->mime, $report->attachments()->count()]);
        [$width, $height] = getimagesizefromstring(Storage::disk('local')->get($first->path));
        $this->assertSame([Photo::SIDE, 960], [$width, $height]);
        // The second press adds nothing.
        $this->post(route('reports.photos', $report->id), ['photos' => [$photo()]])->assertSessionHas('warning');
        $this->assertSame(2, $report->attachments()->count());
        // The album is made of small copies, a press opens the photo itself.
        $this->get(route('reports.show', $report->id))->assertSee('src="'.route('files.tile', $first->id).'"', false)->assertSee('href="'.route('files.show', $first->id).'"', false);
        $this->get(route('files.tile', $first->id))->assertOk();
        $this->assertCount(3, Storage::disk('local')->allFiles());
        $this->delete(route('reports.remove', [$report->id, 'foto', $first->id]))->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($first->path);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(1, $report->attachments()->count());
        // A dropped draft takes its files along.
        $left = $report->attachments()->sole();
        $this->delete(route('reports.drop', [$this->project->id, $report->id]))->assertRedirect(route('reports', $this->project->id));
        Storage::disk('local')->assertMissing($left->path);
        $this->assertSame([0, 0], [DailyReport::count(), Attachment::count()]);
    }

    public function test_photos_are_judged_by_content_and_counted(): void
    {
        $report = $this->report();
        $url = route('reports.photos', $report->id);
        $this->post($url, [])->assertSessionHasErrorsIn('fotolar', ['photos' => 'Əvvəlcə foto seçin.']);
        foreach (['<?php echo 1;', "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00!", '%PDF-1.4', str_repeat('a', 10)] as $content) {
            $this->post($url, ['photos' => [$this->upload('foto.jpg', $content)]])->assertSessionHasErrorsIn('fotolar', ['photos.0']);
        }
        // It starts like a photo, but cannot be opened.
        $this->post($url, ['photos' => [$this->upload('foto.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01")]])->assertSessionHasErrorsIn('fotolar', 'photos');
        $this->assertSame(0, Attachment::count());
        $many = fn (int $count, int $from = 1) => array_map(function (int $side) {
            ob_start();
            imagejpeg(imagecreatetruecolor($side, $side));

            return $this->upload("{$side}.jpg", ob_get_clean());
        }, range($from, $from + $count - 1));
        $this->post($url, ['photos' => $many(21)])->assertSessionHasErrorsIn('fotolar', ['photos' => 'Bir hesabatda ən çox 20 foto ola bilər.']);
        $this->post($url, ['photos' => $many(15)])->assertSessionHasNoErrors();
        $this->post($url, ['photos' => $many(6, 30)])->assertSessionHasErrorsIn('fotolar', ['photos' => 'Hesabatda ən çox 20 foto ola bilər. İndi 15 foto var, siz daha 6 seçmisiniz.']);
        $this->post($url, ['photos' => $many(5, 30)])->assertSessionHasNoErrors();
        $this->assertSame(20, $report->attachments()->count());
        $this->get(route('reports.show', $report->id))->assertDontSee('Fotoları əlavə et');
    }

    public function test_album_loads_small_copies_once(): void
    {
        $report = $this->report();
        $noise = imagecreatetruecolor(1200, 900);
        mt_srand(1);
        for ($i = 0; $i < 4000; $i++) {
            imagefilledrectangle($noise, $x = mt_rand(0, 1199), $y = mt_rand(0, 899), $x + 20, $y + 20, mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($noise);
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->upload('Tava.jpg', ob_get_clean()), $this->picture('Kicik.jpg')]])->assertSessionHasNoErrors();
        [$photo, $little] = $report->attachments()->orderBy('id')->get()->all();
        $disk = Storage::disk('local');
        $before = $disk->allFiles();
        $tile = $this->get(route('files.tile', $photo->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        [$made] = array_values(array_diff($disk->allFiles(), $before));
        $this->assertSame([480, 360], array_slice(getimagesizefromstring($disk->get($made)), 0, 2));
        $this->assertSame($disk->get($made), $tile->streamedContent());
        $this->assertLessThan($disk->size($photo->path) / 4, $disk->size($made));
        // The browser keeps the copy, but may show it only after it has asked.
        $this->assertSame('no-cache, private', $tile->headers->get('Cache-Control'));
        $mark = $tile->headers->get('ETag');
        $again = $this->get(route('files.tile', $photo->id), ['If-None-Match' => $mark])->assertStatus(304);
        $this->assertSame(['', 'no-cache, private', $mark], [$again->getContent(), $again->headers->get('Cache-Control'), $again->headers->get('ETag')]);
        $this->get(route('files.tile', $little->id), ['If-None-Match' => $mark])->assertOk();
        // The photo itself is not kept: once the person has signed out, the Back button does not bring it back.
        $whole = $this->get(route('files.show', $photo->id), ['If-None-Match' => $mark])->assertOk();
        $this->assertSame([$disk->get($photo->path), 'no-store, private', null], [$whole->streamedContent(), $whole->headers->get('Cache-Control'), $whole->headers->get('ETag')]);
        // Who may no longer see it gets nothing, not even the word that the copy is still good.
        $this->switchTo('manager')->get(route('files.tile', $photo->id), ['If-None-Match' => $mark])->assertNotFound();
        // A photo that is small already is not made larger, and the copies may be deleted at any moment.
        $tiles = array_diff($disk->allFiles(), $before);
        $this->assertCount(2, $tiles);
        $this->assertContains([8, 8], array_map(fn (string $path) => array_slice(getimagesizefromstring($disk->get($path)), 0, 2), $tiles));
        $disk->delete($tiles);
        $this->assertSame($tile->streamedContent(), $this->switchTo('foreman')->get(route('files.tile', $photo->id))->assertOk()->streamedContent());
        // Without the photo there is nothing to make a copy of.
        $disk->delete([$photo->path, $made]);
        $this->get(route('files.tile', $photo->id))->assertNotFound();
        $this->get(route('files.tile', 999999))->assertNotFound();
    }

    public function test_photos_open_only_to_those_who_see_the_report(): void
    {
        $line = $this->line('14', '100');
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]]);
        $file = route('files.show', $report->attachments()->sole()->id);
        $tile = route('files.tile', $report->attachments()->sole()->id);
        $this->get($file)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($tile)->assertOk();
        $this->switchTo('manager')->get($file)->assertNotFound();
        $this->get($tile)->assertNotFound();
        $this->fill($report, [[$line, '1']]);
        $this->post(route('reports.send', $report->id));
        foreach (Role::cases() as $role) {
            $status = in_array($role->value, ['director', 'manager', 'estimator', 'foreman'], true) ? 200 : 404;
            $this->switchTo($role->value)->get($file)->assertStatus($status);
            $this->get($tile)->assertStatus($status);
        }
        $this->switchTo($this->person('stranger', [Role::Foreman]))->get($file)->assertNotFound();
        $this->get($tile)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->flushSession()->get($tile)->assertRedirect(route('login'));
    }

    public function test_foreman_sees_no_prices_in_reports(): void
    {
        $line = $this->line('14', '100', more: ['sale_price' => '7777', 'purchase_price' => '5555', 'labor_price' => '3333']);
        $this->onSite($line, '50', '50', '4444');
        $report = $this->reported([[$line, '30']], [[$line, '10']]);
        $this->approve($report);
        $draft = $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')]);
        foreach ([route('reports', $this->project->id), route('reports.show', $report->id), route('reports.work', $draft->id), route('reports.work', [$draft->id, 'movqe' => $line->ref()]), route('reports.material', $draft->id), route('reports.material', [$draft->id, 'movqe' => $line->ref()]), route('projects.show', $this->project->id)] as $url) {
            $page = self::withoutMarks($this->get($url)->assertOk()->getContent());
            foreach (['7777', '7 777', '5555', '5 555', '3333', '3 333', '4444', '4 444', 'AZN'] as $price) {
                $this->assertStringNotContainsString(str_replace(' ', "\u{00A0}", $price), $page, $url);
            }
        }
    }

    public function test_closed_project_is_only_read(): void
    {
        $line = $this->line('14', '100');
        $sent = $this->reported([[$line, '30']]);
        $draft = $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')]);
        Project::whereKey($this->project->id)->update(['status' => 'closed']);
        $home = route('projects.show', $this->project->id);
        $this->switchTo('foreman')->get(route('reports.show', $draft->id))->assertOk()->assertDontSee('İş əlavə et')->assertDontSee('Hesabatı göndər');
        $this->get(route('reports.create', $this->project->id))->assertRedirect($home);
        $this->post(route('reports.work', $draft->id), ['movqe' => $line->ref(), 'quantity' => '1'])->assertRedirect($home);
        $this->post(route('reports.send', $draft->id))->assertRedirect($home);
        $this->switchTo('manager')->get(route('reports.show', $sent->id))->assertOk()->assertDontSee('Təsdiqlə</button>', false);
        $this->post(route('reports.approve', $sent->id))->assertRedirect($home);
        $this->post(route('reports.back', $sent->id), ['reason' => 'x'])->assertRedirect($home);
        $this->assertSame(['sent', 0], [$sent->fresh()->status, ReportWork::where('report_id', $draft->id)->count()]);
    }
}
