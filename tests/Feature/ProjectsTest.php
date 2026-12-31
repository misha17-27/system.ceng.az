<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\Site;
use App\Models\Tender;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** The card of a project: from the day it is opened until it is closed, and opened again. */
class ProjectsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** A company begins with a tender. The director sees every project, so nobody has to put this person into one. */
    public function test_a_tender_alone_is_no_project_on_the_first_page(): void
    {
        $this->tender();
        foreach ([$this->project->estimates(), $this->project->sites(), $this->project->newQuery()->whereKey($this->project->id)] as $rows) {
            $rows->delete();
        }
        $this->switchTo('director')->get(route('home'))->assertOk()->assertSee('Hələ layihə yoxdur')->assertDontSee('təyin edilməyib');
    }

    public function test_a_card_saved_from_an_old_page_does_not_undo_what_a_colleague_has_written(): void
    {
        $old = $this->projectForm(['name' => 'Köhnə səhifə'], who: 'manager');
        $this->saveProject(['address' => 'Nizami küçəsi 5', 'ends_on' => '2027-06-30'])->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('success');

        // The page says so and keeps what was typed. Saved again, it is the person who decides.
        $answer = $this->switchTo('manager')->from(route('projects.edit', $this->project->id))->followingRedirects()->put(route('projects.update', $this->project->id), $old);
        $answer->assertSee('Siz yazarkən başqa əməkdaş bu məlumatı dəyişib')->assertSee('value="Köhnə səhifə"', false);
        $this->assertSame(['Məktəb', 'Nizami küçəsi 5', '2027-06-30'], [$this->project->refresh()->name, $this->project->address, $this->project->ends_on->format('Y-m-d')]);
        $this->saveProject(['name' => 'Yeni məktəb'], who: 'manager')->assertSessionHas('success');
        $this->assertSame(['Yeni məktəb', 'Nizami küçəsi 5'], [$this->project->refresh()->name, $this->project->address]);
    }

    public function test_the_reminders_of_the_day_do_not_make_a_card_old(): void
    {
        $form = $this->projectForm(['name' => 'Yeni məktəb']);
        DB::table('projects')->where('id', $this->project->id)->update(['reminded_on' => '2026-12-22']);
        $this->put(route('projects.update', $this->project->id), $form)->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('success');
        $this->assertSame('Yeni məktəb', $this->project->refresh()->name);
    }

    public function test_a_second_press_makes_one_project(): void
    {
        $this->switchTo('manager')->get(route('projects.create'))->assertSee('name="form_key"', false);
        $form = ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'preparing', 'form_key' => $this->key()];
        foreach (['success' => 'Layihə yaradıldı.', 'warning' => 'Bu layihə artıq yaradılıb, təkrar yazılmadı.'] as $kind => $answer) {
            $this->post(route('projects.store'), $form)->assertRedirect(route('projects.show', $this->project->id + 1))->assertSessionHas($kind, $answer);
        }
        $this->assertSame([2, 1], [Project::count(), LogEntry::where('text', 'Layihə yaradıldı')->count()]);
        // The same name in a new form is another project.
        $this->post(route('projects.store'), [...$form, 'form_key' => $this->key()])->assertSessionHas('success');
        $this->assertSame(['L-002', 'L-003'], Project::where('name', 'Bağça')->orderBy('id')->pluck('code')->all());
    }

    public function test_a_code_that_was_given_out_in_the_same_moment_is_not_an_error(): void
    {
        $this->meanwhile(fn () => Project::create(['name' => 'Eyni anda', 'customer_id' => $this->project->customer_id]), after: 'select "code" from "projects"');
        $this->switchTo('manager')->post(route('projects.store'), ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'preparing', 'form_key' => $this->key()])->assertSessionHas('success');
        $this->assertSame('L-002', Project::where('name', 'Bağça')->sole()->code);
    }

    public function test_a_year_of_two_digits_is_refused_in_the_card(): void
    {
        $form = ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'preparing', 'form_key' => $this->key()];
        foreach (['starts_on', 'ends_on'] as $day) {
            $this->switchTo('manager')->post(route('projects.store'), [...$form, $day => '0026-12-30'])->assertSessionHasErrors([$day => 'Tarixi yoxlayın: ili dörd rəqəmlə yazın.']);
            $this->saveProject([$day => '0026-12-30'])->assertSessionHasErrors($day);
        }
        $this->post(route('projects.store'), [...$form, 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-01'])->assertSessionHasErrors(['ends_on' => 'Bitmə tarixi başlanğıcdan əvvəl ola bilməz.']);
        $this->assertSame([1, null, null], [Project::count(), $this->project->refresh()->starts_on, $this->project->ends_on]);
        $this->post(route('projects.store'), [...$form, 'starts_on' => '2026-12-01', 'ends_on' => '2027-06-30'])->assertSessionHas('success');
    }

    public function test_a_project_is_handed_over_on_a_day_that_everybody_can_read(): void
    {
        foreach (['' => 'Obyektin təhvil verildiyi günü yazın.', '2026-12-24' => 'Bu gün hələ gəlməyib.', '0026-12-20' => 'Tarixi yoxlayın: ili dörd rəqəmlə yazın.'] as $day => $refusal) {
            $this->handOver($day, 'manager')->assertSessionHasErrors(['handed_on' => $refusal]);
        }
        $this->assertSame('active', $this->project->refresh()->status);

        $said = fn (): string => LogEntry::latest('id')->value('text');
        $this->handOver('2026-12-20', 'manager')->assertSessionHas('success', 'Obyekt təhvil verildi: 20.12.2026.');
        $this->assertSame('Layihə təhvil verildi. Status: Təhvil verilib, 20.12.2026. Əvvəl: İcrada', $said());
        $this->switchTo('foreman')->get(route('projects.show', $this->project->id))->assertSee('Təhvil verilib: 20.12.2026');
        // The day was wrong: only with a reason.
        $this->takeHandoverBack('', 'manager')->assertSessionHasErrorsIn('geri', ['reason' => 'Səbəbi yazın.']);
        $this->takeHandoverBack('Gün səhvdir', 'manager')->assertSessionHas('success', 'Təhvil geri alındı, layihə yenidən icradadır.');
        $this->assertSame('Təhvil geri alındı. Status: İcrada. Əvvəl: Təhvil verilib, 20.12.2026. Səbəb: Gün səhvdir', $said());
        $this->assertSame(['active', null], [$this->project->refresh()->status, $this->project->handed_on]);
        $this->get(route('projects.show', $this->project->id))->assertDontSee('Təhvil verilib');
        $this->takeHandoverBack()->assertSessionHas('warning', 'Bu obyekt onsuz da təhvil verilməyib.');
    }

    public function test_the_card_does_not_hand_over_and_does_not_close_a_project(): void
    {
        $refusal = ['status' => 'Siyahıdan seçin. Obyekti təhvil vermək və ya layihəni bağlamaq üçün onun səhifəsində “Təhvil və bağlanış” sözünə basın.'];
        foreach (['handed', 'closed'] as $status) {
            $this->saveProject(['status' => $status, 'handed_on' => '2026-12-20'], who: 'manager')->assertSessionHasErrors($refusal);
            $this->get(route('projects.edit', $this->project->id))->assertOk()->assertDontSee("value=\"{$status}\"", false);
            $this->post(route('projects.store'), ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => $status, 'form_key' => $this->key()])->assertSessionHasErrors($refusal);
        }
        $this->assertSame([1, 'active'], [Project::count(), $this->project->refresh()->status]);

        // Handed over while the card was open: whoever saves it now does not bring the project back to work.
        $old = $this->projectForm(['name' => 'Yeni məktəb', 'handed_on' => '2026-12-01']);
        $this->handOver('2026-12-20');
        $this->put(route('projects.update', $this->project->id), $old)->assertSessionHasErrors('project');
        $this->get(route('projects.edit', $this->project->id))->assertSeeInOrder(['Təhvil günü', '20.12.2026', route('projects.finish', $this->project->id)])->assertDontSee('name="status"', false);
        $this->saveProject(['name' => 'Yeni məktəb', 'status' => 'active', 'handed_on' => '2026-12-01'])->assertSessionHas('success');
        $this->assertSame(['Yeni məktəb', 'handed', '2026-12-20', 'Layihə dəyişdirildi'], [$this->project->refresh()->name, $this->project->status, $this->project->handed_on->format('Y-m-d'), LogEntry::latest('id')->value('text')]);
    }

    public function test_the_page_of_closing_names_what_is_still_open_and_refuses_nothing(): void
    {
        [$line, $other] = [$this->line('1', '100'), $this->line('2', '100', more: ['name' => 'Suvaq'])];
        $open = ['Təsdiq gözləyən gündəlik hesabatlar 1', 'Təchizatçıdan hələ tam gəlməyən sifarişlər 1', 'Gəlib, amma invoysu olmayan materiallar 1', 'Anbarda və sahədə qalan materiallar 2', 'Açıq material sifarişləri 1'];
        $this->bring($line, '40', '10');
        $this->bring($other, '5', '3');
        $this->invoice([[$other, '5', '3']]);
        $this->ordered($line, '20');
        $this->reported([[$line, '10']]);
        [$page, $finish] = [route('projects.show', $this->project->id), route('projects.finish', $this->project->id)];

        // To find it out takes a while, so it has a page of its own.
        $this->switchTo('manager')->get($page)->assertSee('href="'.$finish.'"', false)->assertDontSee('invoysu olmayan')->assertDontSee('ayihəni bağla');
        $this->assertSame([...$open, 'Təchizatçılara borc var'], array_keys($this->unfinished('manager')));
        $this->assertStringNotContainsString('15,00', $this->said($this->get($finish)));
        $this->assertSame([...$open, 'Təchizatçılara borc 15,00 AZN'], array_keys($this->unfinished()));
        $this->get($finish)->assertSeeInOrder(['Bitməyib', 'Ödənilməyib', 'Bağlanmış layihəyə yalnız baxmaq olar', 'Bəli, layihəni bağla']);

        $this->closeProject('manager')->assertRedirect($page)->assertSessionHas('success', 'Layihə bağlandı.');
        $this->closeProject('manager')->assertRedirect($page)->assertSessionHas('warning', Project::CLOSED);
        $this->assertSame('closed', $this->project->refresh()->status);
        $this->assertSame(['Layihə bağlandı. Əvvəl: İcrada. Açıq qalıb: təsdiq gözləyən gündəlik hesabatlar: 1, təchizatçıdan hələ tam gəlməyən sifarişlər: 1, gəlib, amma invoysu olmayan materiallar: 1, anbarda və sahədə qalan materiallar: 2, açıq material sifarişləri: 1, təchizatçılara borc'], LogEntry::where('text', 'like', 'Layihə bağlandı%')->pluck('text')->all());
        $this->get($finish)->assertOk()->assertDontSee('Bəli, layihəni bağla');
    }

    /** Before a building is handed over its defects are given out as tasks, and in a closed project nobody can finish them any more. */
    public function test_the_page_of_closing_begins_with_the_tasks_that_nobody_has_finished(): void
    {
        $rows = fn () => array_keys($this->unfinished('manager'));
        $this->reported([[$this->line('1', '100'), '10']]);
        $this->assertSame([$report = 'Təsdiq gözləyən gündəlik hesabatlar 1'], $rows());

        // One is new, two are being worked on, one of them is late, and a fourth belongs to another project.
        [$new, $late, $crack] = [$this->task(), $this->task('storekeeper', ['due_on' => today()->format('Y-m-d')]), $this->task(more: ['title' => 'Fasaddakı çatı düzəlt'])];
        [$school, $this->project] = [$this->project, $this->makeProject('Bağça')];
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->task();
        $this->project = $school;
        foreach (['storekeeper' => $late, 'foreman' => $crack] as $who => $task) {
            $this->switchTo($who)->post(route('tasks.move', $task->id), ['action' => 'start'])->assertSessionHasNoErrors();
        }
        $this->travelTo(now()->addDays(3));
        $this->assertSame(['Açıq tapşırıqlar 3', $report], $rows());

        // Finished and cancelled ones are not waited for.
        $this->switchTo('foreman')->post(route('tasks.move', $crack->id), ['action' => 'done'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('tasks.cancel', $new->id), ['reason' => 'Lazım deyil', 'version' => $this->versionOf(route('tasks.show', $new->id))])->assertSessionHasNoErrors();
        $this->assertSame(['Açıq tapşırıqlar 1', $report], $rows());
        $this->switchTo('storekeeper')->post(route('tasks.move', $late->id), ['action' => 'done'])->assertSessionHasNoErrors();
        $this->assertSame([$report], $rows());
    }

    /** Somebody still waits for what lies in the store for a request, and nothing can be handed out in a closed project. What was only put aside for a building waits for nobody. */
    public function test_the_page_of_closing_names_what_requests_have_not_got_yet(): void
    {
        [$cement, $plaster] = [$this->line('7', '500', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material', 'labor_price' => null]), $this->line('2', '100', more: ['name' => 'Suvaq'])];
        $two = $this->line('1', '100', 'B02')->site_id;
        $this->bring($cement, '100');
        $this->bring($plaster, '40');
        $rows = fn () => array_keys($this->unfinished('manager'));
        $here = 'Anbarda və sahədə qalan materiallar 2';
        $reserve = route('stock.reserve', [$this->project->id, $cement->ref()]);
        $this->post($reserve, ['kept' => ['company' => [$two => '30']], 'version' => $this->versionOf($reserve), 'form_key' => $this->key()])->assertSessionHas('success', 'Rezerv saxlanıldı.');
        $this->assertSame(['Gəlib, amma invoysu olmayan materiallar 2', $here], $rows());

        // Two requests for one material are one material, like in the line below it.
        foreach ([[$cement, '10', $two], [$cement, '20', null], [$plaster, '5', null]] as [$item, $quantity, $site]) {
            $this->decide($this->ask($item, $quantity, ['for_site_id' => $site ?? 'none']), $quantity)->assertSessionHasNoErrors();
        }
        $this->assertSame(['Sifarişlər üçün ayrılıb, sahəyə verilməyən materiallar 2', $here], array_slice($rows(), 1, 2));
        $this->move($plaster, 'ver', '5')->assertSessionHasNoErrors();
        $this->assertSame(['Sifarişlər üçün ayrılıb, sahəyə verilməyən materiallar 1', $here], array_slice($rows(), 1, 2));
    }

    public function test_the_page_of_closing_is_short_when_nothing_is_open(): void
    {
        $line = $this->line('1', '100');
        $this->bring($line, '5', '3');
        $this->invoice([[$line, '5', '3']]);
        $this->paid($this->account(), '15');
        $this->useOnSite($line, '5');
        $this->assertSame([], $this->unfinished());
        $this->get(route('projects.finish', $this->project->id))->assertSee('Açıq iş qalmayıb.')->assertSee('Bəli, layihəni bağla')->assertDontSee('Bitməyib')->assertDontSee('Ödənilməyib');
    }

    public function test_a_closed_project_is_only_read(): void
    {
        [$page, $form] = [route('projects.show', $this->project->id), $this->projectForm(['name' => 'Yeni ad'])];
        $site = route('sites.edit', [$this->project->id, $this->project->sites()->create(['code' => 'B01', 'name' => 'Bina 1'])->id]);
        $buttons = ['Düzəliş et', 'Smeta yüklə', 'Bina əlavə et', 'Adını dəyiş'];
        $this->switchTo('director')->get($page)->assertSeeInOrder($buttons);
        $this->closeProject()->assertSessionHas('success');
        $this->get(route('projects.finish', $this->project->id))->assertOk()->assertSee('Layihəni yenidən aç')->assertDontSee('Layihəni bağla')->assertDontSee('Təhvil verildi');
        $shown = $this->get($page)->assertOk();
        foreach ($buttons as $button) {
            $shown->assertDontSee($button);
        }
        foreach ([
            fn () => $this->get(route('projects.edit', $this->project->id)), fn () => $this->put(route('projects.update', $this->project->id), $form),
            fn () => $this->get(route('sites.create', $this->project->id)), fn () => $this->post(route('sites.store', $this->project->id), ['code' => 'B09', 'name' => 'Bina 9']),
            fn () => $this->get($site), fn () => $this->put($site, ['name' => 'Yeni ad']),
        ] as $write) {
            $write()->assertRedirect($page)->assertSessionHas('warning', Project::CLOSED);
        }
        $this->assertSame(['Məktəb', 'closed', ['B01' => 'Bina 1']], [$this->project->refresh()->name, $this->project->status, $this->project->sites()->where('code', '!=', 'UM')->pluck('name', 'code')->all()]);
    }

    /** Two people add a building at the same moment, or the project is closed just then. */
    public function test_a_building_that_a_colleague_has_just_added_is_not_added_twice(): void
    {
        [$url, $show] = [route('sites.create', $this->project->id), route('projects.show', $this->project->id)];
        $add = fn (string $code, string $name) => $this->from($url)->post(route('sites.store', $this->project->id), ['code' => $code, 'name' => $name]);
        $this->switchTo('manager');
        $this->meanwhile(fn () => $this->project->sites()->create(['code' => 'B07', 'name' => 'İdman zalı']));
        $add('b07', 'Yeməkxana')->assertRedirect($url)->assertSessionHasErrors(['code' => 'Bu kod başqa binanındır: İdman zalı. Başqa kod yazın.']);
        $this->get($url)->assertSee('Yeməkxana');
        foreach (range(1, 2) as $press) {
            $add('B07', 'Yeməkxana')->assertRedirect($show)->assertSessionHas('success', 'B07 əlavə edildi.');
        }
        $this->assertSame([1, 1], [$this->project->sites()->where('code', 'B07')->count(), LogEntry::where('text', 'Bina əlavə edildi: B07')->count()]);
        $this->meanwhile(fn () => $this->project->forceFill(['status' => 'closed'])->save());
        $add('B08', 'Qazanxana')->assertSessionHasErrors('project');
        $this->assertFalse($this->project->sites()->where('code', 'B08')->exists());
    }

    public function test_a_building_is_added_and_renamed_in_an_open_tender_and_not_in_a_decided_one(): void
    {
        $tender = $this->tender();
        [$show, $building] = [route('tenders.show', $tender->id), ['code' => 'B09', 'name' => 'Bnia 9']];
        $this->switchTo('manager')->get(route('sites.create', $tender->id))->assertOk();
        $this->post(route('sites.store', $tender->id), $building)->assertRedirect($show)->assertSessionHas('success');
        $page = route('sites.edit', [$tender->id, $tender->sites()->where('code', 'B09')->sole()->id]);
        $this->get($show)->assertSeeInOrder(['Bina əlavə et', 'Bnia 9', $page]);
        $this->renameSite('B09', 'Bina 9', $tender)->assertRedirect($show)->assertSessionHas('success');
        // The customer's answer is written down in the same moment.
        $this->meanwhile(fn () => Tender::where('project_id', $tender->id)->update(['outcome' => 'accepted']));
        $this->renameSite('B09', 'Yeni ad', $tender)->assertSessionHasErrors('project');
        Tender::where('project_id', $tender->id)->update(['outcome' => null]);

        $this->post(route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'decided_on' => '2026-12-23', 'reason' => 'Qiymət yüksəkdir'])->assertSessionHasNoErrors();
        $this->get($show)->assertSee('Bina 9')->assertDontSee('Bina əlavə et')->assertDontSee('Adını dəyiş');
        foreach ([
            fn () => $this->get(route('sites.create', $tender->id)), fn () => $this->post(route('sites.store', $tender->id), [...$building, 'code' => 'B10']),
            fn () => $this->get($page), fn () => $this->put($page, ['name' => 'Yeni ad']),
        ] as $write) {
            $write()->assertRedirect($show)->assertSessionHas('warning', $tender->refresh()->tender->locked());
        }
        $this->assertSame(['B01' => 'Bina B01', 'B09' => 'Bina 9'], $tender->sites()->where('code', '!=', 'UM')->pluck('name', 'code')->all());
    }

    public function test_the_name_of_a_building_is_corrected_and_its_code_stays(): void
    {
        $this->project->sites()->createMany([['code' => 'B01', 'name' => 'Bina 1'], ['code' => 'B02', 'name' => 'Bnia 2']]);
        [$show, $page] = [route('projects.show', $this->project->id), route('sites.edit', [$this->project->id, $this->project->sites()->where('code', 'B02')->sole()->id])];
        $this->switchTo('manager')->get($show)->assertSeeInOrder(['Bnia 2', $page]);
        $this->get($page)->assertOk()->assertSee('B02')->assertSee('value="Bnia 2"', false)->assertDontSee('name="code"', false);
        $form = ['name' => 'Bina 2', 'version' => $this->versionOf($page)];
        // The button was pressed twice.
        foreach ([1, 2] as $press) {
            $this->put($page, $form)->assertRedirect($show)->assertSessionHas('success', 'B02: ad saxlanıldı.');
        }
        $this->assertSame(['Binanın adı dəyişdirildi: B02 Bnia 2 → Bina 2'], LogEntry::where('text', 'like', 'Binanın adı%')->pluck('text')->all());
        $this->get($show)->assertSee('Bina 2')->assertDontSee('Bnia 2');

        $this->renameSite('B02', '')->assertSessionHasErrors('name');
        $this->from($page)->followingRedirects()->put($page, [...$form, 'name' => 'Köhnə səhifə'])->assertSee('Siz yazarkən başqa əməkdaş bu məlumatı dəyişib')->assertSee('value="Köhnə səhifə"', false);
        $this->assertSame(['B01' => 'Bina 1', 'B02' => 'Bina 2', 'UM' => 'Ümumi (bütün layihə üçün)'], $this->project->sites()->pluck('name', 'code')->all());
    }

    public function test_the_general_area_and_a_building_of_another_project_are_not_renamed_here(): void
    {
        $this->project->sites()->create(['code' => 'B01', 'name' => 'Bina 1']);
        $foreign = $this->makeProject('Körpü')->sites()->create(['code' => 'B07', 'name' => 'Bina 7']);
        foreach ([$this->project->sites()->where('code', 'UM')->sole(), $foreign] as $site) {
            $page = route('sites.edit', [$this->project->id, $site->id]);
            $this->switchTo('director')->get(route('projects.show', $this->project->id))->assertDontSee($page);
            $this->get($page)->assertNotFound();
            $this->put($page, ['name' => 'Yeni ad'])->assertNotFound();
        }
        // Whoever cannot write the card of the project does not name its buildings either.
        foreach (['admin', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'] as $who) {
            $this->renameSite('B01', 'Yeni ad', who: $who)->assertForbidden();
            $this->get(route('projects.show', $this->project->id))->assertDontSee('Adını dəyiş');
        }
        $this->renameSite('B01', 'Yeni ad', who: $this->person('stranger', [Role::Manager]))->assertNotFound();
        $this->assertSame(0, Site::where('name', 'Yeni ad')->count());
    }

    public function test_a_closed_project_is_opened_again_with_a_reason(): void
    {
        [$page, $finish] = [route('projects.show', $this->project->id), route('projects.finish', $this->project->id)];
        // Where the day of the handover is known, the work is over all the same.
        foreach ([['2026-12-20', 'handed', 'Təhvil verilib, 20.12.2026'], [null, 'active', 'İcrada']] as [$day, $status, $stage]) {
            $this->project->refresh()->forceFill(['status' => $day ? 'handed' : 'preparing', 'handed_on' => $day])->save();
            $this->closeProject()->assertSessionHas('success');
            $this->get($finish)->assertSee('Layihəni yenidən aç');
            $this->reopenProject('')->assertSessionHasErrorsIn('ac', ['reason' => 'Səbəbi yazın.']);
            $this->assertTrue($this->project->refresh()->isClosed());

            $this->reopenProject(who: 'manager')->assertRedirect($page)->assertSessionHas('success', 'Layihə yenidən açıldı.');
            $this->assertSame([$status, $day], [$this->project->refresh()->status, $this->project->handed_on?->format('Y-m-d')]);
            $this->assertSame("Layihə yenidən açıldı. Status: {$stage}. Səbəb: Zəmanət işi var", $said = LogEntry::latest('id')->value('text'));
            $this->get($finish)->assertDontSee('Layihəni yenidən aç');
            $this->get($page)->assertSee('Düzəliş et');
            $this->reopenProject()->assertRedirect($page)->assertSessionHas('warning', 'Bu layihə onsuz da açıqdır.');
            $this->assertSame(1, LogEntry::where('text', $said)->count());
        }
    }

    public function test_two_people_who_open_a_project_in_the_same_moment_do_it_once(): void
    {
        $this->closeProject();
        $this->meanwhile(fn () => Project::whereKey($this->project->id)->update(['status' => 'preparing']), after: 'select * from "projects" where');
        $this->reopenProject()->assertSessionHas('warning', 'Bu layihə onsuz da açıqdır.');
        $this->assertSame(['preparing', 0], [$this->project->refresh()->status, LogEntry::where('text', 'like', 'Layihə yenidən açıldı%')->count()]);
    }

    public function test_closing_a_project_puts_its_notices_away_but_not_those_about_payments(): void
    {
        $line = $this->line('1', '100');
        $this->inForce($line, '100', '2026-12-21', '2027-01-09');
        $this->task();
        $this->invoice([[$line, '5', '3']], ['due_on' => '2026-12-24']);
        $other = $this->makeProject('Körpü');
        Notices::tell('task', 'task:0', $other, [$this->people['foreman']], 'Başqa layihə');
        $unread = fn (Project $project): array => Notice::where('project_id', $project->id)->whereNull('read_at')->distinct()->orderBy('type')->pluck('type')->all();
        $this->assertSame(['due', 'purchase', 'task', 'work_late', 'work_material'], $unread($this->project));

        $this->closeProject()->assertSessionHas('success');
        $this->assertSame([['due'], ['task']], [$unread($this->project), $unread($other)]);
        // What waits because of the schedule is counted again. What was put away stays so.
        $this->reopenProject()->assertSessionHas('success');
        $this->assertSame(['due', 'purchase', 'work_late', 'work_material'], $unread($this->project));
        $this->assertWarningsAreTrue();
    }

    public function test_a_foreman_owes_reports_only_while_the_project_is_open(): void
    {
        Duties::sync();
        $owes = fn (): bool => DB::table('report_duties')->where('user_id', $this->people['foreman']->id)->whereNull('ends_on')->exists();
        $this->assertTrue($owes());
        $this->closeProject()->assertSessionHas('success');
        $this->assertFalse($owes());
        $this->reopenProject()->assertSessionHas('success');
        $this->assertTrue($owes());
    }

    public function test_only_a_director_or_a_manager_of_the_project_closes_it_and_opens_it_again(): void
    {
        $stranger = $this->person('stranger', [Role::Manager]);
        foreach (['active' => $this->closeProject(...), 'closed' => fn (User|string $who) => $this->reopenProject(who: $who)] as $status => $press) {
            $this->project->update(['status' => $status]);
            foreach (['admin', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'] as $who) {
                $press($who)->assertForbidden();
                $this->get(route('projects.show', $this->project->id))->assertDontSee('Təhvil və bağlanış');
                $this->get(route('projects.finish', $this->project->id))->assertForbidden();
            }
            $press($stranger)->assertNotFound();
            $this->get(route('projects.finish', $this->project->id))->assertNotFound();
            $this->assertSame($status, $this->project->refresh()->status);
        }
    }

    /** The money that a supplier gives back and a forgotten paper are written in a closed project too, so the question before the closing says so. */
    public function test_the_page_of_closing_names_all_that_can_still_be_written_afterwards(): void
    {
        $bank = $this->account();
        $this->paid($bank, '500', more: ['advance_project_id' => $this->project->id]);
        $expense = $this->spend('50');
        $page = $this->said($this->switchTo('director')->get(route('projects.finish', $this->project->id))->assertOk());
        $this->assertSame(1, preg_match('/Bağlanmış layihəyə yalnız baxmaq olar.*?yenidən açmaq mümkündür/u', $page, $question));
        $this->assertStringContainsString('qaytardığı pul', $question[0]);
        $this->assertStringContainsString('fayl', $question[0]);

        $this->closeProject();
        $this->switchTo('finance')->post(route('cash.create', 'qaytarma'), ['advance' => "{$this->supplier->id}-{$this->project->id}", 'to_account_id' => $bank->id, 'amount' => '500', 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame('0.00', (string) $this->debt()->advance);
        $this->post(route('expenses.attach', $expense->id), ['file' => $this->picture()])->assertSessionHas('success');
        $this->assertSame(1, $expense->attachments()->count());
    }
}
