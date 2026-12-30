<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Models\SiteVisit;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Drawings;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsProject;
use Tests\TestCase;

/** Before the work: what the site looks like, what was found besides the estimate, and what has to be ready by which day. */
class MobilizationTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function page(string $route, mixed $parameters, string $who = 'manager'): string
    {
        return $this->said($this->switchTo($who)->get(route($route, $parameters))->assertOk());
    }

    private function list(string $who = 'manager'): string
    {
        return $this->page('preparations', $this->project->id, $who);
    }

    /** @param list<string> $texts */
    private function assertSays(array $texts, string $page): void
    {
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $page);
        }
    }

    // ---- what has to be ready

    /** The check of the plan: open work is seen together with the one who answers for it, and late work stands out. */
    public function test_open_work_is_seen_with_the_one_who_answers_and_late_work_stands_out(): void
    {
        $fence = $this->preparation('foreman', ['planned_on' => '2026-12-20', 'resource' => '60 m hasar, 2 fəhlə']);
        $this->preparation('storekeeper', ['title' => 'Anbar yeri', 'area' => 'supply', 'planned_on' => '2026-12-30']);
        $list = $this->list();
        $this->assertSays(['Açıq iş 2', 'Vaxtı keçib 1', 'Hazırdır 0', 'Ərazi Sahənin ətrafına hasar çəkmək Məsul: Foreman Plan: 20.12.2026 (3 gün gecikir) Vaxtı keçib', 'Təchizat Anbar yeri Məsul: Storekeeper Plan: 30.12.2026 Başlanmayıb'], $list);
        $this->assertSays(['Vaxtı keçib', 'Məsul şəxs Foreman', 'Plan tarixi 20.12.2026 3 gün gecikir', '60 m hasar, 2 fəhlə'], $this->page('preparations.show', $fence->id));
        // It is late from the day after, and late work of an area stands first.
        $this->preparation('foreman', ['title' => 'Köhnə tikilinin sökülməsi', 'planned_on' => '2026-12-23']);
        $this->assertMatchesRegularExpression('/hasar çəkmək.*tikilinin sökülməsi Məsul: Foreman Plan: 23\.12\.2026 Başlanmayıb/u', $this->list());
        $this->travelTo('2026-12-24 00:10');
        $this->assertSays(['tikilinin sökülməsi Məsul: Foreman Plan: 23.12.2026 (1 gün gecikir) Vaxtı keçib', 'Vaxtı keçib 2'], $this->list());
    }

    public function test_the_same_form_sent_twice_gives_one_work(): void
    {
        $form = $this->preparationForm();
        $send = fn () => $this->switchTo('manager')->post(route('preparations.create', $this->project->id), $form);
        $this->assertSaidIn('erazi', 'Yazıldı: Sahənin ətrafına hasar çəkmək. Məsul şəxs: Foreman.', $send());
        $send()->assertSessionHas('warning');
        $this->assertSame(1, Preparation::count());
    }

    public function test_what_a_work_needs_is_said_at_the_field(): void
    {
        $url = route('preparations.create', $this->project->id);
        $this->switchTo('manager')->post($url, ['form_key' => $this->key()])->assertSessionHasErrors([
            'title' => 'Nə hazır olmalıdır? Yazın.', 'area' => 'Hansı sahəyə aiddir? Seçin.', 'responsible_id' => 'Kim cavab verəcək? Əməkdaşı seçin.', 'planned_on' => 'Hansı tarixə hazır olmalıdır? Yazın.',
        ]);
        $stranger = $this->person('kenar', [Role::Foreman]);
        foreach ([$stranger, $this->people['customer'], $this->people['admin']] as $person) {
            $this->post($url, $this->preparationForm(more: ['responsible_id' => $person->id]))->assertSessionHasErrors(['responsible_id' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.']);
        }
        $this->post($url, $this->preparationForm(more: ['area' => 'roof']))->assertSessionHasErrors('area');
        $this->assertSame(0, Preparation::count());
    }

    public function test_the_one_who_answers_begins_and_finishes_it_and_something_shows_that(): void
    {
        $work = $this->preparation('foreman');
        $this->switchTo('foreman');
        $page = $this->said($this->get(route('preparations.show', $work->id))->assertOk());
        $this->assertSays(['İş hazırdırsa', 'baxış qeydi və foto', 'İşə başladım'], $page);
        $this->assertStringNotContainsString('Düzəliş et', $page);
        $this->post(route('preparations.move', $work->id), ['action' => 'start'])->assertRedirect(route('preparations.show', $work->id));
        $this->assertSame('working', $work->fresh()->status);
        // Neither words nor a paper: then nobody knows whether it is true.
        $this->finish($work, ['proof' => ''])->assertSessionHasErrors(['proof' => 'Hazır olduğunu nə göstərir? Qısa yazın və ya sənəd, foto əlavə edin.']);
        $this->finish($work, ['done_on' => '2026-12-24'])->assertSessionHasErrors(['done_on' => 'Bu tarix hələ gəlməyib. İşin hazır olduğu günü yazın.']);
        $this->finish($work, ['done_on' => ''])->assertSessionHasErrors(['done_on' => 'Nə vaxt hazır olub? Tarixi yazın.']);
        $this->assertSame('working', $work->fresh()->status);
        $this->finish($work, ['done_on' => '2026-12-22'])->assertSessionHas('success', 'İş hazırdır.');
        $this->assertSays(['Hazırdır', 'Faktiki tarix 22.12.2026', 'Hasar çəkilib, foto göndərilib', 'Hazır olduğunu qeyd edib: Foreman'], $this->page('preparations.show', $work->id));
        $this->assertSays(['Açıq iş 0', 'Hazırdır 1', 'Plan: 26.12.2026, hazır olub: 22.12.2026 Hazırdır'], $this->list());
        // The second press says the same; what was typed anew is not lost without a word.
        $this->finish($work, ['done_on' => '2026-12-22'])->assertSessionHas('success');
        $this->finish($work, ['proof' => 'Başqa söz'])->assertSessionHas('warning', 'Bu iş artıq bağlanıb, yazdığınız saxlanılmadı: “Başqa söz”');
        $this->assertSame(1, LogEntry::where('text', 'like', 'Hazırlıq işi hazırdır:%')->count());
        $this->assertSame('Hasar çəkilib, foto göndərilib', $work->fresh()->proof);
    }

    public function test_a_paper_is_a_proof_too_and_the_only_one_stays(): void
    {
        $work = $this->preparation('storekeeper', ['title' => 'Anbar yeri', 'area' => 'supply', 'planned_on' => '2026-12-20']);
        $paper = fn (string $name = 'Təhvil aktı.pdf') => $this->upload($name, self::PDF);
        $this->finish($work, ['proof' => '', 'files' => [$this->upload('akt.exe', "MZ\x90")]])->assertSessionHasErrors('files.0');
        $this->assertSame(['new', 0], [$work->fresh()->status, Attachment::count()]);
        $this->finish($work, ['proof' => '', 'files' => [$paper()]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $file = Attachment::sole();
        $this->assertSays(['Sübut sənədləri', 'Təhvil aktı.pdf', '3 gün gec'], $this->page('preparations.show', $work->id));
        foreach (['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'] as $who) {
            $this->switchTo($who)->get(route('files.show', $file->id))->assertOk();
        }
        foreach (['customer', 'admin'] as $who) {
            $this->switchTo($who)->get(route('files.show', $file->id))->assertNotFound();
        }
        // Without it nothing would show that the store is ready.
        $drop = fn () => $this->switchTo('storekeeper')->from(route('preparations.show', $work->id))->delete(route('preparations.detach', [$work->id, $file->id]));
        $drop()->assertSessionHasErrors(['project' => 'Bu fayl işin yeganə sübutudur. Əvvəlcə düzgün faylı əlavə edin, sonra bunu silin.']);
        Storage::disk('local')->assertExists($file->path);
        $add = fn () => $this->switchTo('storekeeper')->post(route('preparations.attach', $work->id), ['files' => [$this->upload('Açar.pdf', self::PDF.'2')]]);
        $this->assertSaidIn('fayllar', 'Fayl əlavə edildi.', $add());
        $this->assertSaidIn('fayllar', 'Bu fayl artıq əlavə edilib.', $add());
        $this->assertSaidIn('fayllar', 'Fayl silindi.', $drop());
        $drop()->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($file->path);
        $this->assertSame('Açar.pdf', Attachment::sole()->original_name);
    }

    public function test_others_look_but_only_the_one_who_answers_and_the_manager_move_it(): void
    {
        $work = $this->preparation('foreman');
        foreach (['estimator', 'buyer', 'storekeeper', 'finance'] as $who) {
            $page = $this->page('preparations.show', $work->id, $who);
            $this->assertStringNotContainsString('İş hazırdırsa', $page);
            $this->assertStringNotContainsString('Düzəliş et', $page);
            $this->assertStringNotContainsString('İş əlavə et', $this->list($who));
            $this->post(route('preparations.move', $work->id), ['action' => 'start'])->assertForbidden();
            $this->finish($work, who: $who)->assertForbidden();
            $this->post(route('preparations.attach', $work->id), ['files' => [$this->upload('a.pdf', self::PDF)]])->assertForbidden();
            $this->delete(route('preparations.detach', [$work->id, 1]))->assertForbidden();
        }
        // The foreman answers for it, but the plan is made by others.
        foreach (['foreman', 'storekeeper'] as $who) {
            $this->switchTo($who);
            foreach ([['get', 'preparations.create', $this->project->id], ['post', 'preparations.create', $this->project->id], ['get', 'preparations.pick', $this->project->id], ['post', 'preparations.pick', $this->project->id], ['post', 'preparations.keep', $this->project->id],
                ['get', 'preparations.edit', $work->id], ['put', 'preparations.edit', $work->id], ['post', 'preparations.skip', $work->id], ['post', 'preparations.reopen', $work->id], ['get', 'preparations.templates', []], ['get', 'preparations.templates.create', []], ['post', 'preparations.templates.create', []]] as [$method, $route, $id]) {
                $this->$method(route($route, $id))->assertForbidden();
            }
        }
        foreach (['customer', 'admin'] as $who) {
            $this->switchTo($who)->get(route('preparations', $this->project->id))->assertForbidden();
            $this->get(route('preparations.show', $work->id))->assertForbidden();
            $this->post(route('preparations.move', $work->id), ['action' => 'start'])->assertForbidden();
        }
        $this->assertSays(['Hazırdır', 'İş başlanıb'], $this->page('preparations.show', $work->id));
        $this->post(route('preparations.move', $work->id), ['action' => 'start'])->assertSessionHas('success', 'İş icradadır.');
        $this->finish($work, who: 'manager')->assertSessionHas('success');
        $this->assertSame('Manager', $work->fresh()->finisher->full_name);
    }

    public function test_work_of_another_project_is_not_there(): void
    {
        $other = $this->makeProject('Bağça');
        $work = Preparation::create([...$this->preparationForm(), 'project_id' => $other->id, 'user_id' => $this->people['director']->id]);
        foreach (['manager', 'foreman'] as $who) {
            $this->switchTo($who)->get(route('preparations', $other->id))->assertNotFound();
            $this->get(route('preparations.show', $work->id))->assertNotFound();
            $this->post(route('preparations.move', $work->id), ['action' => 'start'])->assertNotFound();
        }
        $this->switchTo('manager')->get(route('preparations.edit', $work->id))->assertNotFound();
        $this->put(route('preparations.edit', $work->id), $this->preparationForm())->assertNotFound();
        foreach (['preparations.skip', 'preparations.reopen'] as $route) {
            $this->post(route($route, $work->id), ['reason' => 'Səbəb'])->assertNotFound();
        }
        foreach (['preparations.create', 'preparations.pick'] as $route) {
            $this->get(route($route, $other->id))->assertNotFound();
            $this->post(route($route, $other->id), $this->preparationForm())->assertNotFound();
        }
        $this->post(route('preparations.keep', $other->id), ['name' => 'Siyahı'])->assertNotFound();
        $this->assertSame('new', $work->fresh()->status);
    }

    public function test_it_is_opened_again_or_not_needed_only_with_a_reason(): void
    {
        $work = $this->preparation('foreman');
        $this->finish($work)->assertSessionHas('success');
        $post = fn (string $route, array $data) => $this->switchTo('manager')->from($show = route('preparations.show', $work->id))->post(route($route, $work->id), ['version' => $this->versionOf($show), ...$data]);
        $post('preparations.reopen', [])->assertSessionHasErrorsIn('ac', 'reason');
        $this->switchTo('manager')->get(route('preparations.edit', $work->id))->assertRedirect(route('preparations.show', $work->id))->assertSessionHas('warning', 'Bu iş artıq bağlanıb. Dəyişmək üçün onu yenidən açın.');
        $post('preparations.reopen', ['reason' => 'Hasar yarımçıqdır'])->assertSessionHasNoErrors();
        $work->refresh();
        $this->assertSame(['new', null, null, null], [$work->status, $work->done_on, $work->done_by, $work->proof]);
        $this->assertTrue(LogEntry::where('text', 'Hazırlıq işi yenidən açıldı: Sahənin ətrafına hasar çəkmək. Səbəb: Hasar yarımçıqdır')->exists());
        $post('preparations.reopen', ['reason' => 'Yenə'])->assertSessionHasErrors(['project' => 'Bu iş artıq açıqdır.']);

        $post('preparations.skip', [])->assertSessionHasErrorsIn('lazim-deyil', 'reason');
        $post('preparations.skip', ['reason' => 'Hasar sifarişçidədir'])->assertSessionHasNoErrors();
        $this->travelTo('2027-02-01 10:00');
        // What is not needed is neither open nor late.
        $this->assertSays(['Açıq iş 0', 'Vaxtı keçib 0', 'Səbəb: Hasar sifarişçidədir Lazım deyil'], $this->list());
        $this->finish($work)->assertSessionHasErrors(['project' => 'Bu işin lazım olmadığı qeyd edilib.']);
        $post('preparations.reopen', ['reason' => 'Sifarişçi imtina etdi'])->assertSessionHasNoErrors();
        $this->assertSame(['late', null], [$work->fresh()->state(), $work->fresh()->skip_reason]);
    }

    public function test_the_cost_is_seen_only_by_those_who_see_costs(): void
    {
        $url = route('preparations.create', $this->project->id);
        $this->switchTo('manager')->get($url)->assertDontSee('name="cost"', false);
        // Whoever does not see it cannot write it either.
        $hidden = $this->preparation('foreman', ['cost' => '777']);
        $this->assertNull($hidden->cost);
        $form = $this->preparationForm(more: ['title' => 'Vaqon icarəsi', 'cost' => '1 250,50']);
        $this->switchTo('director')->get($url)->assertSee('name="cost"', false);
        $this->post($url, $form)->assertSessionHasNoErrors();
        $work = Preparation::where('form_key', $form['form_key'])->sole();
        $this->assertSame('1250.50', $work->cost);
        $this->assertSays(['Plan xərci 1 250,50 AZN 1 işin xərci məlum deyil'], $this->list('director'));
        $this->assertSays(['Xərc 1 250,50 AZN'], $this->page('preparations.show', $work->id, 'director'));
        $this->assertSays(['Xərc məlum deyil'], $this->page('preparations.show', $hidden->id, 'director'));
        $this->people['foreman']->forceFill(['can_view_costs' => false])->save();
        foreach (['manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'] as $who) {
            foreach ([$this->list($who), $this->page('preparations.show', $work->id, $who)] as $page) {
                $this->assertDoesNotMatchRegularExpression('/1 250|xərc/iu', $page);
            }
        }
        $this->switchTo('manager');
        $edit = route('preparations.edit', $work->id);
        $this->put($edit, [...$this->preparationForm(more: ['title' => 'Vaqon', 'cost' => '1']), 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame(['Vaqon', '1250.50'], [$work->fresh()->title, $work->fresh()->cost]);
        $this->assertSame(0, LogEntry::where('text', 'like', '%250%')->count());
        $this->assertSame(0, Notice::all()->filter(fn (Notice $notice) => str_contains($notice->data['text'], '250'))->count());
        // An empty field takes it away again; zero is a price, and nothing is not.
        $this->switchTo('director');
        foreach (['0' => '0.00', '' => null] as $typed => $kept) {
            $this->put($edit, [...$this->preparationForm(), 'cost' => (string) $typed, 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
            $this->assertSame($kept, $work->fresh()->cost);
        }
    }

    public function test_an_old_page_does_not_overwrite_a_colleague(): void
    {
        $work = $this->preparation('foreman');
        $url = route('preparations.edit', $work->id);
        $version = $this->switchTo('manager')->versionOf($url);
        $work->update(['title' => 'Hasar və qapı']);
        $this->put($url, [...$this->preparationForm(), 'version' => $version])->assertSessionHasErrors('project');
        $this->assertSame('Hasar və qapı', $work->fresh()->title);
        // The colleague saves while this one waits for its turn.
        $version = $this->versionOf($url);
        $this->meanwhile(fn () => Preparation::whereKey($work->id)->update(['title' => 'Bu anda dəyişib']));
        $this->put($url, [...$this->preparationForm(), 'version' => $version])->assertSessionHasErrors('project');
    }

    /** The one who had it is late with it, whoever gets it now is not. */
    public function test_whoever_takes_over_a_late_preparation_gets_a_new_day(): void
    {
        $work = $this->preparation('foreman', ['planned_on' => '2026-12-21']);
        $page = route('preparations.edit', $work->id);
        $form = fn (string $who, string $day, array $more = []) => [...$this->preparationForm($who, ['planned_on' => $day, ...$more]), 'version' => $this->switchTo('manager')->versionOf($page)];
        $now = fn () => [$work->refresh()->responsible_id, $work->planned_on->format('Y-m-d')];
        // With the same person the day stays, whatever else is put right. But nobody plans it anew for a day that is over.
        $this->put($page, $form('foreman', '2026-12-21', ['title' => 'Hasar və darvaza']))->assertSessionHasNoErrors();
        [$said, $over] = ['Son tarix keçib. Yeni əməkdaş üçün yeni tarix yazın.', 'Son tarix bugündən əvvəl ola bilməz.'];
        $this->put($page, $form('foreman', '2026-12-22'))->assertSessionHasErrors(['planned_on' => $over]);
        $this->put($page, $form('buyer', '2026-12-21'))->assertSessionHasErrors(['planned_on' => $said]);
        $this->put($page, $form('buyer', '2026-12-22'))->assertSessionHasErrors(['planned_on' => $over]);
        $this->assertSame([$this->people['foreman']->id, '2026-12-21'], $now());
        // It is said at the day, and what was typed stays.
        $typed = $form('buyer', '2026-12-21', ['title' => 'Hasar', 'resource' => '60 m hasar']);
        $html = $this->followingRedirects()->from($page)->put($page, $typed)->assertOk()->getContent();
        $this->assertStringContainsString($said, str($html)->after('name="planned_on"')->before('</div>'));
        foreach (['value="Hasar"', 'value="2026-12-21"', 'value="60 m hasar"', "<option value=\"{$this->people['buyer']->id}\" selected"] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }
        $this->put($page, [...$typed, 'planned_on' => '2026-12-23'])->assertSessionHasNoErrors();
        $this->assertSame([$this->people['buyer']->id, '2026-12-23'], $now());
    }

    /** Like a task: whoever gets it could not have done it in time. */
    public function test_a_preparation_is_not_written_for_a_day_that_is_over(): void
    {
        $over = 'Son tarix bugündən əvvəl ola bilməz.';
        $url = route('preparations.create', $this->project->id);
        $this->switchTo('manager')->post($url, $this->preparationForm(more: ['planned_on' => '2026-12-22']))->assertSessionHasErrors(['planned_on' => $over]);
        // Out of a ready list come several at once, for every area a person and a day.
        $url = route('preparations.pick', $this->project->id);
        $template = PreparationTemplate::sole();
        $first = array_map(fn (string $area) => (string) array_search($area, array_column($template->rows(), 'area'), true), ['site', 'crew', 'start']);
        $line = fn (string $who, string $day) => ['responsible_id' => (string) $this->people[$who]->id, 'planned_on' => $day];
        $form = $this->take($template, $first, ['site' => $line('foreman', '2026-12-22'), 'crew' => $line('buyer', '2026-12-23'), 'start' => $line('storekeeper', '2025-12-30')]);
        $this->post($url, $form)->assertSessionHasErrors(['lines.site.planned_on' => $over, 'lines.start.planned_on' => $over])->assertSessionDoesntHaveErrors('lines.crew.planned_on');
        $this->assertSame(0, Preparation::count());
        $html = $this->followingRedirects()->from($url)->post($url, $form)->assertOk()->getContent();
        foreach (['site' => ['2026-12-22', true], 'crew' => ['2026-12-23', false], 'start' => ['2025-12-30', true]] as $area => [$day, $isOver]) {
            $field = (string) str($html)->after("name=\"lines[{$area}][planned_on]\"")->before('</section>');
            $this->assertSame([true, $isOver], [str_contains($field, "value=\"{$day}\""), str_contains($field, $over)], $area);
        }
        $this->assertSame(3, substr_count($html, ' selected') - substr_count($html, 'value="" selected'));
        $this->post($url, array_replace_recursive($form, ['lines' => ['site' => ['planned_on' => '2026-12-23'], 'start' => ['planned_on' => '2026-12-30']]]))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(3, Preparation::count());
    }

    public function test_all_that_somebody_has_to_prepare_is_one_notification(): void
    {
        $this->preparation('foreman', ['title' => 'Hasar', 'planned_on' => '2026-12-28']);
        $this->preparation('foreman', ['title' => 'Su', 'area' => 'utilities', 'planned_on' => '2026-12-25']);
        $work = $this->preparation('storekeeper', ['title' => 'Anbar', 'area' => 'supply']);
        $text = fn (string $who) => Notice::where('notifiable_id', $this->people[$who]->id)->whereNull('read_at')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
        $this->assertSame([['Su (25.12.2026), Hasar (28.12.2026)'], ['Anbar (26.12.2026)']], [$text('foreman'), $text('storekeeper')]);
        $notice = Notice::where('notifiable_id', $this->people['foreman']->id)->sole();
        $this->switchTo('foreman')->get(route('notices.open', $notice->id))->assertRedirect(route('preparations', $this->project->id));
        $this->get(route('preparations', $this->project->id));
        $this->assertSame([], $text('foreman'));
        // Passed on: the first one has nothing left to do, the other one is told.
        $url = route('preparations.edit', $work->id);
        $this->switchTo('manager');
        $this->put($url, [...$this->preparationForm('foreman', ['title' => 'Anbar', 'area' => 'supply', 'planned_on' => '2026-12-26']), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame([], $text('storekeeper'));
        $this->assertSame(['Su (25.12.2026), Anbar (26.12.2026), Hasar (28.12.2026)'], $text('foreman'));
        // What is ready leaves the list, and with the last one the notification goes.
        foreach (Preparation::orderBy('planned_on')->pluck('id') as $index => $id) {
            $this->finish(Preparation::find($id))->assertSessionHasNoErrors();
            $this->assertSame([['Anbar (26.12.2026), Hasar (28.12.2026)'], ['Hasar (28.12.2026)'], []][$index], $text('foreman'));
        }
    }

    public function test_late_preparations_stand_where_everything_late_stands(): void
    {
        $late = $this->preparation('foreman', ['planned_on' => '2026-12-21']);
        $this->preparation('foreman', ['title' => 'Su çəkmək', 'area' => 'utilities', 'planned_on' => '2026-12-29']);
        $this->assertSays(['Hazırlıq işləri', '1 vaxtı keçib'], $this->page('projects.show', $this->project->id));
        $this->assertSays(['Vaxtı keçmiş hazırlıq işləri Sahənin ətrafına hasar çəkmək Foreman, hazır olmalı idi: 21.12.2026, '.$this->project->title().' 2 gün gecikir'], $this->page('control', [], 'director'));
        $this->assertSays(['Mənim hazırlıq işlərim Sahənin ətrafına hasar çəkmək hazır olmalıdır: 21.12.2026', 'Su çəkmək hazır olmalıdır: 29.12.2026'], $this->page('tasks', [], 'foreman'));
        $this->assertStringNotContainsString('hazırlıq işlərim', $this->page('tasks', [], 'buyer'));
        $this->assertSays(['Hazırlıq: Sahənin ətrafına hasar çəkmək, Foreman'], $this->page('panel.show', [$this->project->id, 'gecikme'], 'director'));
        $this->finish($late);
        $this->assertStringNotContainsString('hazırlıq işləri', $this->page('control', [], 'director'));
        $this->assertSays(['1 açıq iş'], $this->page('projects.show', $this->project->id));
        $this->finish(Preparation::where('area', 'utilities')->sole());
        $this->assertSays(['kim cavab verir hazırdır'], $this->page('projects.show', $this->project->id));
    }

    public function test_in_a_closed_project_everything_is_only_read(): void
    {
        [$work, $visit] = [$this->preparation('foreman', ['planned_on' => '2026-12-20']), $this->visit()];
        $this->project->update(['status' => 'closed']);
        foreach (['manager', 'foreman'] as $who) {
            foreach ([$this->list($who), $this->page('preparations.show', $work->id, $who), $this->page('visits.show', $visit->id, $who)] as $page) {
                $this->assertDoesNotMatchRegularExpression('/İş əlavə et|Baxış yaz|İş hazırdırsa|Düzəliş et|Lazım deyil|Əlavə iş yaz\b|Foto seçin/u', $page);
            }
        }
        $this->finish($work)->assertRedirect();
        $this->switchTo('manager');
        $this->put(route('preparations.edit', $work->id), $this->preparationForm());
        $this->post(route('preparations.skip', $work->id), ['reason' => 'Səbəb']);
        $this->post(route('preparations.create', $this->project->id), $this->preparationForm());
        $this->post(route('visits.create', $this->project->id), $this->visitForm());
        $this->put(route('visits.edit', $visit->id), $this->visitForm());
        $this->delete(route('visits.drop', $visit->id));
        $this->assertSame([1, 'new', 1], [Preparation::count(), $work->fresh()->status, SiteVisit::count()]);
        // Nothing there is waited for any more.
        $this->assertStringNotContainsString('hazırlıq işləri', $this->page('control', [], 'director'));
        $this->assertDoesNotMatchRegularExpression('/vaxtı keçib|açıq iş/u', $this->page('projects.show', $this->project->id));
    }

    // ---- ready lists

    private function take(PreparationTemplate $template, array $ticked, array $lines, array $more = []): array
    {
        return [...$this->marksOf($template), 'siyahi' => $template->id, 'form_key' => $this->key(), 'ticked' => $ticked, 'lines' => $lines, ...$more];
    }

    public function test_the_ready_list_of_the_company_is_taken_once(): void
    {
        $template = PreparationTemplate::sole();
        $this->assertSame(['Standart siyahı', 12], [$template->name, count($template->rows())]);
        $this->assertSame(array_keys(Preparation::AREAS), array_keys($template->works));
        $this->project->update(['starts_on' => '2027-01-11']);
        $url = route('preparations.pick', $this->project->id);
        $page = $this->switchTo('manager')->get($url)->assertOk();
        // There is only one list, so nobody has to choose it. All of it is needed, by the day when the work begins.
        $this->assertSame([12, 5], [substr_count($page->getContent(), 'checked'), substr_count($page->getContent(), 'value="2027-01-11"')]);
        $rows = $template->rows();
        $site = array_keys(array_filter($rows, fn (array $row) => $row['area'] === 'site'));
        $crew = array_key_first(array_filter($rows, fn (array $row) => $row['area'] === 'crew'));
        $areas = ['site' => ['responsible_id' => $this->people['foreman']->id, 'planned_on' => '2027-01-08'], 'crew' => ['responsible_id' => $this->people['manager']->id, 'planned_on' => '2027-01-10']];
        $form = $this->take($template, [...$site, $crew], $areas);
        $this->post($url, $form)->assertSessionHasNoErrors()->assertSessionHas('success', (count($site) + 1).' iş siyahıya əlavə edildi. Hər işi açıb məsul şəxsi və tarixi dəyişmək olar.');
        $this->post($url, $form)->assertSessionHas('warning');
        $this->assertSame([count($site) + 1, 1], [Preparation::count(), LogEntry::where('text', 'like', '%siyahısından%')->count()]);
        $this->assertSame([$this->people['manager']->id, '2027-01-10'], [Preparation::where('area', 'crew')->sole()->responsible_id, Preparation::where('area', 'crew')->sole()->planned_on->format('Y-m-d')]);
        $this->assertSame(1, Notice::where('type', 'preparation')->count(), 'the foreman is told once about all of them, the manager knows');
        // What is on the list already is not proposed once more.
        $again = $this->get($url)->getContent();
        $this->assertSame([12 - count($site) - 1, count($site) + 1], [substr_count($again, 'checked'), substr_count($again, 'siyahıda artıq var')]);
    }

    public function test_every_area_that_is_taken_needs_its_person_and_its_day(): void
    {
        $template = PreparationTemplate::sole();
        $url = route('preparations.pick', $this->project->id);
        $this->post($url, $this->take($template, [], []))->assertSessionHasErrors(['ticked' => 'Lazım olan işləri qeyd edin.']);
        $this->post($url, $this->take($template, ['0'], []))->assertSessionHasErrors(['lines.site.responsible_id' => 'Kim cavab verəcək? Əməkdaşı seçin.', 'lines.site.planned_on' => 'Hansı tarixə hazır olmalıdır? Yazın.'])->assertSessionDoesntHaveErrors('lines.crew.planned_on');
        $form = $this->take($template, ['0'], ['site' => ['responsible_id' => $this->people['foreman']->id, 'planned_on' => '']]);
        $this->followingRedirects()->from($url)->post($url, $form)->assertSee('id="lines-site-planned_on"', false)->assertSee('name="lines[site][planned_on]"', false)
            ->assertSee('<option value="'.$this->people['foreman']->id.'" selected', false)->assertSee('Hansı tarixə hazır olmalıdır? Yazın.');
        $this->post($url, $this->take($template, ['0'], ['site' => ['responsible_id' => $this->people['customer']->id, 'planned_on' => '2027-01-08']]))->assertSessionHasErrors('lines.site.responsible_id');
        $this->post($url, $this->take($template, ['900'], []))->assertSessionHasErrors('ticked');
        // Somebody has changed the list: the ticks would mean other works now.
        $form = $this->take($template, ['0'], ['site' => ['responsible_id' => $this->people['foreman']->id, 'planned_on' => '2027-01-08']]);
        $template->update(['works' => ['site' => ['Başqa iş']]]);
        $this->post($url, $form)->assertRedirect($url)->assertSessionHas('warning', 'Siz seçərkən bu siyahı dəyişib və ya silinib. Yenidən seçin.');
        $this->assertSame(0, Preparation::count());
    }

    /** An area of which nothing is taken needs no day, so the browser does not ask for one. The page says when it is needed. */
    public function test_the_page_says_which_areas_need_a_day(): void
    {
        $page = $this->switchTo('manager')->get(route('preparations.pick', $this->project->id))->assertOk()->getContent();
        $this->assertSame([5, 5, 0], [substr_count($page, 'Bu sahədə iş seçilibsə, mütləq yazın.'), substr_count($page, 'type="date"'), substr_count($page, ' required')]);
    }

    public function test_the_list_of_a_project_is_kept_for_the_next_one(): void
    {
        $keep = fn (string $name) => $this->switchTo('manager')->from(route('preparations', $this->project->id))->post(route('preparations.keep', $this->project->id), ['name' => $name]);
        $keep('Boş')->assertSessionHasErrorsIn('saxla', ['name' => 'Bu layihədə saxlamağa hazırlıq işi yoxdur.']);
        $this->preparation('foreman', ['title' => 'Hasar']);
        $this->preparation('foreman', ['title' => 'Su', 'area' => 'utilities']);
        $wagon = $this->preparation('foreman', ['title' => 'Vaqon', 'area' => 'crew']);
        $this->post(route('preparations.skip', $wagon->id), ['reason' => 'Lazım olmadı', 'version' => $this->versionOf(route('preparations.show', $wagon->id))])->assertSessionHasNoErrors();
        $this->assertSaidIn('saxla', 'Hazır siyahı saxlanıldı. Onu başqa layihədə götürmək olar.', $keep('Məktəb binası'));
        $template = PreparationTemplate::where('name', 'Məktəb binası')->sole();
        $this->assertSame(['site' => ['Hasar'], 'utilities' => ['Su']], $template->works);
        // The same button pressed twice, and another list with the same name.
        $keep('məktəb  binası')->assertSessionHasNoErrors();
        $this->preparation('foreman', ['title' => 'Yol']);
        $keep('Məktəb binası')->assertSessionHasErrorsIn('saxla', ['name' => '“Məktəb binası” adlı siyahı artıq var. Başqa ad yazın.']);
        $this->assertSame(2, PreparationTemplate::count());
        // Now there are two, and one has to be chosen.
        $this->assertSays(['Hansı siyahını götürək?', 'Məktəb binası Hasar, Su 2 iş', 'Standart siyahı'], $this->page('preparations.pick', $this->project->id));
    }

    public function test_a_ready_list_is_written_corrected_and_deleted(): void
    {
        $create = route('preparations.templates.create');
        $this->switchTo('manager')->post($create, ['name' => 'Anbar', 'rows' => ['site' => '', 'crew' => ' ']])->assertSessionHasErrors(['rows.site' => 'Heç olmasa bir iş yazın.']);
        $this->post($create, ['name' => '', 'rows' => ['site' => 'Hasar']])->assertSessionHasErrors(['name' => 'Siyahıya ad verin.']);
        $this->post($create, ['name' => 'Anbar', 'rows' => ['site' => str_repeat('ş', 201)]])->assertSessionHasErrors('rows.site');
        $this->post($create, ['name' => 'Anbar', 'rows' => ['site' => implode("\n", array_map(fn (int $number) => "İş {$number}", range(1, 101)))]])->assertSessionHasErrors(['name' => 'Bir siyahıda ən çox 100 iş ola bilər.']);
        $this->assertSame(1, PreparationTemplate::count());
        // One work in every line; what is written twice is one work.
        $this->post($create, ['name' => ' Anbar ', 'rows' => ['site' => " Hasar  çəkmək \r\n\r\nYol\r\nhasar çəkmək", 'start' => 'Tapşırıq', 'nothing' => 'Kənar']])->assertRedirect(route('preparations.templates'))->assertSessionHas('success');
        $template = PreparationTemplate::where('name', 'Anbar')->sole();
        $this->assertSame(['site' => ['Hasar çəkmək', 'Yol'], 'start' => ['Tapşırıq']], $template->works);
        $url = route('preparations.templates.edit', $template->id);
        $version = $this->versionOf($url);
        $this->put($url, ['name' => 'standart siyahı', 'version' => $version, 'rows' => ['site' => 'Yol']])->assertSessionHasErrors('name');
        $this->put($url, ['name' => 'Kiçik anbar', 'version' => $version, 'rows' => ['site' => 'Yol']])->assertSessionHasNoErrors();
        $this->put($url, ['name' => 'Köhnə səhifə', 'version' => $version, 'rows' => ['site' => 'Yol']])->assertSessionHasErrors('project');
        $this->assertSame(['Kiçik anbar', ['site' => ['Yol']]], [$template->fresh()->name, $template->fresh()->works]);
        $this->assertSays(['Kiçik anbar Yol 1 iş', 'Standart siyahı'], $this->page('preparations.templates', []));
        $seen = $this->versionOf($url);
        $this->delete($url, ['version' => $seen])->assertRedirect(route('preparations.templates'))->assertSessionHas('success');
        $this->delete($url, ['version' => $seen])->assertSessionHas('success');
        $this->get($url)->assertNotFound();
        PreparationTemplate::query()->delete();
        $this->assertSays(['Şirkətin hazır siyahısı yoxdur'], $this->page('preparations.pick', $this->project->id));
    }

    // ---- visits

    public function test_a_visit_keeps_what_was_seen(): void
    {
        $url = route('visits.create', $this->project->id);
        $this->switchTo('manager')->post($url, ['form_key' => $this->key()])->assertSessionHasErrors(['dated_on' => 'Baxış nə vaxt olub? Tarixi yazın.', 'participants' => 'Baxışda kimlər olub? Yazın.', 'state' => 'Obyekt indi nə vəziyyətdədir? Yazın.']);
        $this->post($url, $this->visitForm(['dated_on' => '2026-12-24']))->assertSessionHasErrors(['dated_on' => 'Bu tarix hələ gəlməyib. Baxış olan günü yazın.']);
        $this->assertSame([0, 0], [SiteVisit::count(), Drawing::count()]);
        $form = $this->visitForm(['access_limits' => 'Böyük maşın yalnız gecə girir', 'measurements' => 'Sahə 24 × 12 m']);
        $this->post($url, $form)->assertSessionHas('success');
        $this->post($url, $form)->assertSessionHas('warning', 'Bu baxış artıq yazılıb, təkrar yazılmadı.');
        $visit = SiteVisit::sole();
        $this->assertSame(1, Drawing::count());
        $page = $this->page('visits.show', $visit->id, 'storekeeper');
        $this->assertSays(['Əraziyə baxış 23.12.2026', 'İştirakçılar Əli Həsənov, sifarişçidən Rəşad Quliyev', 'Obyektin vəziyyəti Köhnə hasar yarımçıq sökülüb', 'Giriş məhdudiyyətləri Böyük maşın yalnız gecə girir', 'İlkin ölçülər Sahə 24 × 12 m'], $page);
        // What was found is a matter of the estimate.
        $this->assertStringNotContainsString('Aşkar edilən', $page);
        $this->visit(['dated_on' => '2026-12-10', 'state' => 'Hasar durur']);
        $this->assertMatchesRegularExpression('/Əraziyə baxış 23\.12\.2026 .*Əraziyə baxış 10\.12\.2026/u', $this->list('storekeeper'));
        $this->assertSays(['Əraziyə baxış Obyektin vəziyyəti, giriş məhdudiyyətləri, ölçülər və fotolar 23.12.2026'], $this->page('projects.show', $this->project->id));
    }

    public function test_photos_of_a_visit_are_kept_small_and_once(): void
    {
        $visit = $this->visit();
        $add = fn (array $photos) => $this->switchTo('manager')->from(route('visits.show', $visit->id))->post(route('visits.photos', $visit->id), ['photos' => $photos]);
        $this->assertSaidIn('fotolar', '2 foto əlavə edildi.', $add([$this->picture('a.png'), $this->picture('b.jpg')]));
        $this->assertSaidIn('fotolar', 'Bu fotolar artıq əlavə edilib.', $add([$this->picture('a.png')]));
        $add([$this->upload('c.jpg', 'no photo')])->assertSessionHasErrorsIn('fotolar', 'photos.0');
        $add(array_map(fn (int $number) => $this->picture("n{$number}.jpg"), range(1, 19)))->assertSessionHasErrorsIn('fotolar', ['photos' => 'Bir baxışda ən çox 20 foto ola bilər. İndi 2 foto var, siz daha 19 seçmisiniz.']);
        $this->assertSame(['a.jpg', 'b.jpg'], $visit->attachments()->pluck('original_name')->all());
        $photo = $visit->attachments()->first();
        foreach (['director', 'estimator', 'foreman', 'storekeeper', 'finance'] as $who) {
            $this->switchTo($who)->get(route('files.show', $photo->id))->assertOk();
            $this->assertStringContainsString(route('files.show', $photo->id), $this->get(route('visits.show', $visit->id))->getContent());
        }
        foreach (['customer', 'admin'] as $who) {
            $this->switchTo($who)->get(route('files.show', $photo->id))->assertNotFound();
            $this->get(route('visits.show', $visit->id))->assertForbidden();
        }
        $drop = fn () => $this->switchTo('manager')->delete(route('visits.photo', [$visit->id, $photo->id]));
        $this->assertSaidIn('fotolar', 'Foto silindi.', $drop());
        $drop()->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($photo->path);
        $this->assertSame(1, Attachment::count());
        $this->assertSame(['Əraziyə baxış 23.12.2026: 2 foto əlavə edildi', 'Əraziyə baxış 23.12.2026: foto silindi, a.jpg'], LogEntry::where('text', 'like', '%foto%')->orderBy('id')->pluck('text')->all());
    }

    /** What was found on the site goes the same way as a difference with a drawing: somebody decides about it. */
    public function test_work_found_on_the_site_becomes_a_question_of_the_estimate(): void
    {
        $fence = $this->line('1', '40', more: ['name' => 'Köhnə hasarın sökülməsi', 'unit' => 'm']);
        $visit = $this->visit();
        $this->assertNull(DrawingCheck::of($this->project), 'nothing was found yet');
        $this->assertSays(['Əlavə iş yazılmayıb.', 'Əlavə iş yaz'], $this->page('visits.show', $visit->id));
        $this->switchTo('manager')->get(route('drawings.line', $visit->drawing_id))->assertOk()->assertSee('Hansı iş?')->assertSee('Harada?')->assertDontSee('Cizgidə');
        $form = ['name' => 'Köhnə hasarın sökülməsi', 'site_id' => $fence->site_id, 'quantity' => '15', 'unit' => 'm', 'place' => 'şimal tərəf', 'form_key' => $this->key()];
        $this->assertSaidIn('hecmler', 'Yazıldı: Köhnə hasarın sökülməsi, 15 m.', $this->post(route('drawings.line', $visit->drawing_id), $form));
        $this->post(route('drawings.line', $visit->drawing_id), $form)->assertSessionHas('warning', 'Bu iş artıq yazılıb, təkrar yazılmadı.');
        $line = DrawingLine::sole();
        // It is called the same as a line of the estimate, and still it comes on top of it.
        $this->assertNull($line->estimate_line_id);
        $gap = $this->gap($line);
        $this->assertSame(['missing', 'undecided'], [$gap->kind, $gap->state()]);
        $this->assertSays(['Smetada yoxdur', 'Baxışda 15 m', 'Əraziyə baxış 23.12.2026', 'Harada', 'şimal tərəf', 'Smetadakı bir işin qiymətinə artıq daxildirsə, həmin işi göstərin.', 'Smetada eyni adlı mövqe var'], $this->page('gaps.show', [$this->project->id, $gap->ref]));
        $check = $this->page('check', $this->project->id);
        $this->assertSays(['Hələ cizgi yoxdur. Aşağıda əraziyə baxışda aşkar edilən işlər var.', 'Açıq suallar: 1', 'Smetada yoxdur, baxışda 15 m', 'Cizgidə yazılmayıb 0'], $check);
        $this->assertSays(['Köhnə hasarın sökülməsi 15 m şimal tərəf Smetada yoxdur Qərar gözləyir'], $this->page('visits.show', $visit->id, 'estimator'));

        $this->decideGap($gap, 'extra', ['comment' => 'Əlavə razılaşma ilə'])->assertSessionHasNoErrors();
        $this->assertSame('extra', $this->gap($line)->state());
        $this->assertTrue(LogEntry::where('text', 'like', 'Baxışda aşkar edilən iş: B01 Köhnə hasarın sökülməsi. Smetada yoxdur, baxışda 15 m. Qərar: %')->exists());
        $this->assertStringContainsString('Smetada: yoxdur, baxışda: 15 m', $this->page('gaps.show', [$this->project->id, $gap->ref]));
        // It is work and no material: there is nothing to order.
        $this->assertStringNotContainsString('Material sifariş et', $this->page('gaps.show', [$this->project->id, $gap->ref]));
        // When somebody measures it again, the decision was about something else.
        $edit = route('drawings.line.edit', [$visit->drawing_id, $line->id]);
        $this->put($edit, [...$form, 'quantity' => '18', 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame('changed', $this->gap($line)->state());
        $this->assertSaidIn('hecmler', 'İş silindi.', $this->delete($edit, ['version' => $this->versionOf($edit, last: true)]));
        $this->assertSame([0, 0], [DrawingLine::count(), Difference::count()]);
    }

    public function test_a_drawing_and_a_visit_are_never_added_up(): void
    {
        $plaster = $this->line('1', '480', more: ['name' => 'Fasad suvağı']);
        $drawing = $this->drawing();
        $this->volume($drawing, $plaster, '480');
        $drawn = $this->volume($drawing, 'Hidroizolyasiya', '30');
        [$first, $second] = [$this->visit()->drawing, $this->visit(['dated_on' => '2026-12-22'])->drawing];
        $found = $this->volume($first, 'Hidroizolyasiya', '12');
        $other = $this->volume($second, 'Hidroizolyasiya', null);
        $this->volume($first, 'Fasad suvağı', '5');
        $check = new DrawingCheck($this->project);
        $this->assertSame(['s'.$plaster->id], $check->equal->keys()->all());
        $this->assertSame([[1, '30.0000'], [1, '12.0000'], [1, null]], array_map(fn (DrawingLine $line) => [$check->find("c{$line->id}")->sources->count(), $check->find("c{$line->id}")->drawn?->__toString()], [$drawn, $found, $other]));
        $this->assertSame([4, 1], [$check->open()->count(), $check->drawings->count()]);
        $this->assertSays(['Smetada yoxdur, baxışda həcm məlum deyil'], $this->page('check', $this->project->id));
        // It is more than the estimate has, so it cannot be the same line; but it may be a part of one.
        $gap = $check->find("c{$found->id}");
        $url = route('gaps.link', [$this->project->id, $gap->ref]);
        $this->switchTo('manager')->get("{$url}?movqe={$plaster->ref()}")->assertSee('Bu işə daxildir?')->assertDontSee('Bəli, eyni mövqedir');
        $link = fn (string $way) => $this->from($url)->post($url, ['movqe' => $plaster->ref(), 'way' => $way, 'ticked' => [$found->id], 'version' => $gap->mark()]);
        $link('same')->assertSessionHasErrors('project');
        $this->assertNull($found->fresh()->estimate_line_id);
        $link('part')->assertSessionHasNoErrors();
        $this->assertSame(['part', 'included'], [$this->gap($found)->kind, $this->gap($found)->state()]);
        $this->assertSame('equal', (new DrawingCheck($this->project))->equal->has("s{$plaster->id}") ? 'equal' : 'different');
        // Taken apart again it is a question once more, and still no line of the estimate.
        $this->unlinkVolume($found)->assertSessionHas('success', 'Ayrıldı. İndi bu, smetada olmayan iş kimi sayılır.');
        $this->assertSame(['missing', null, true], [$this->gap($found)->kind, $found->fresh()->estimate_line_id, $found->fresh()->is_apart]);
    }

    /** Two old fences, one in the north and one in the south, and a drawing that has something with the same name. */
    public function test_a_decision_about_found_work_stays_with_it(): void
    {
        $this->line('1', '480', more: ['name' => 'Fasad suvağı']);
        $visit = $this->visit();
        [$north, $south] = [$this->volume($visit->drawing, 'Köhnə hasar', '10', ['place' => 'şimal']), $this->volume($visit->drawing, 'Köhnə hasar', '20', ['place' => 'cənub'])];
        $drawn = $this->volume($this->drawing(), 'Köhnə hasar', '7');
        foreach (['extra' => $north, 'included' => $drawn, 'customer' => $south] as $decision => $line) {
            $this->decideGap($this->gap($line), $decision)->assertSessionHasNoErrors();
        }
        // The estimate gets a line that is called the same: the drawing means that one, and what was found comes on top of it.
        $fence = $this->line('2', '7', more: ['name' => 'Köhnə hasar']);
        Drawings::follow($this->project);
        $this->assertSame([$fence->id, null, null], [$drawn->fresh()->estimate_line_id, $north->fresh()->estimate_line_id, $south->fresh()->estimate_line_id]);
        $this->assertSame(['none', 'extra', 'customer'], array_map(fn (DrawingLine $line) => $this->gap($line)->state(), [$drawn, $north, $south]));
        // Another name is another question, but not somebody else's.
        $edit = route('drawings.line.edit', [$visit->drawing_id, $south->id]);
        $this->switchTo('manager')->put($edit, ['name' => 'Köhnə hasarın sökülməsi', 'site_id' => $south->site_id, 'quantity' => '20', 'unit' => 'm²', 'place' => 'cənub', 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame(['changed', 'customer', true], [$this->gap($south)->state(), $this->gap($south)->last()->decision, $south->fresh()->is_apart]);
        $this->delete($edit, ['version' => $this->versionOf($edit, last: true)])->assertSessionHas('success');
        $this->assertSame([['extra'], 'extra'], [$this->gap($north)->history->pluck('decision')->all(), $this->gap($north)->state()]);
        $this->assertSame(['included', 'extra'], Difference::orderByDesc('id')->pluck('decision')->all());
    }

    public function test_a_visit_is_no_document_among_the_drawings(): void
    {
        $visit = $this->visit();
        $id = $visit->drawing_id;
        $this->switchTo('manager')->get(route('drawings', $this->project->id))->assertOk()->assertDontSee('Əraziyə baxış 23');
        foreach (['drawings.show', 'drawings.edit', 'drawings.renew', 'drawings.table', 'drawings.table.excel'] as $route) {
            $this->get(route($route, $id))->assertNotFound();
        }
        $this->put(route('drawings.edit', $id), ['name' => 'Başqa', 'kind' => 'drawing'])->assertNotFound();
        foreach (['drawings.renew', 'drawings.table', 'drawings.read'] as $route) {
            $this->post(route($route, $id), ['done' => '1'])->assertNotFound();
        }
        $this->delete(route('drawings.drop', $id))->assertNotFound();
        $this->assertSame(['visit', 1], [Drawing::sole()->kind, SiteVisit::count()]);
        // Nor can a document be called a visit.
        $drawing = $this->drawing();
        $edit = route('drawings.edit', $drawing->id);
        $this->switchTo('manager')->put($edit, ['name' => 'Baxış', 'kind' => 'visit', 'version' => $this->versionOf($edit)])->assertSessionHasErrors('kind');
        $this->post(route('drawings', $this->project->id), ['files' => [$this->upload('x.pdf', self::PDF)], 'kind' => 'visit', 'form_key' => $this->key()])->assertSessionHasErrors('kind');
    }

    public function test_a_visit_is_corrected_and_deleted_with_all_that_hangs_on_it(): void
    {
        $this->line('1', '100');
        $visit = $this->visit();
        $url = route('visits.edit', $visit->id);
        $version = $this->switchTo('manager')->versionOf($url);
        $this->put($url, [...$this->visitForm(['dated_on' => '2026-12-21', 'measurements' => '24 × 12']), 'version' => $version])->assertRedirect(route('visits.show', $visit->id));
        $this->assertSame(['Əraziyə baxış 21.12.2026', 'Əraziyə baxış 21.12.2026', '24 × 12'], [$visit->fresh()->title(), $visit->fresh()->drawing->name, $visit->fresh()->measurements]);
        $this->put($url, [...$this->visitForm(), 'version' => $version])->assertSessionHasErrors('project');
        $this->post(route('visits.photos', $visit->id), ['photos' => [$this->picture()]]);
        $photo = Attachment::sole();
        $line = $this->volume($visit->drawing, 'Köhnə boru', '3');
        $this->decideGap($this->gap($line), 'clarify', ['due_on' => '2026-12-28'])->assertSessionHasNoErrors();
        $this->assertSame(1, Notice::where('type', 'difference')->count());
        $seen = $this->switchTo('manager')->versionOf(route('visits.show', $visit->id));
        $drop = fn () => $this->delete(route('visits.drop', $visit->id), ['version' => $seen]);
        $this->assertSaidIn('baxis', 'Baxış silindi.', $drop());
        $drop()->assertRedirect(route('home'));
        $this->assertSame([0, 0, 0, 0, 0], [SiteVisit::count(), Drawing::count(), DrawingLine::count(), Difference::count(), Attachment::count()]);
        Storage::disk('local')->assertMissing($photo->path);
        $this->assertTrue(LogEntry::where('text', 'Əraziyə baxış 21.12.2026 silindi, aşkar edilmiş 1 iş ilə birlikdə')->exists());
        // Whoever was asked about it finds the check and no error.
        $this->switchTo('estimator')->followingRedirects()->get(route('gaps.show', [$this->project->id, "c{$line->id}"]))->assertOk();
    }

    public function test_who_writes_a_visit_and_who_only_reads_it(): void
    {
        $visit = $this->visit();
        foreach (['estimator', 'foreman', 'buyer', 'storekeeper', 'finance'] as $who) {
            $page = $this->page('visits.show', $visit->id, $who);
            $this->assertDoesNotMatchRegularExpression('/Düzəliş et|Baxışı sil|Foto seçin/u', $page);
            foreach ([['get', 'visits.create', $this->project->id], ['post', 'visits.create', $this->project->id], ['get', 'visits.edit', $visit->id], ['put', 'visits.edit', $visit->id], ['post', 'visits.photos', $visit->id], ['delete', 'visits.photo', [$visit->id, 1]], ['delete', 'visits.drop', $visit->id]] as [$method, $route, $id]) {
                $this->$method(route($route, $id))->assertForbidden();
            }
        }
        // The estimator works with what was found, the others do not.
        $this->assertStringContainsString('Aşkar edilən əlavə işlər', $this->page('visits.show', $visit->id, 'estimator'));
        $this->switchTo('foreman')->get(route('drawings.line', $visit->drawing_id))->assertForbidden();
        $other = $this->makeProject('Bağça');
        $this->switchTo('director')->post(route('visits.create', $other->id), $this->visitForm())->assertSessionHasNoErrors();
        $foreign = SiteVisit::where('project_id', $other->id)->sole();
        $this->switchTo('manager')->get(route('visits.show', $foreign->id))->assertNotFound();
        $this->get(route('visits.edit', $foreign->id))->assertNotFound();
        $this->put(route('visits.edit', $foreign->id), $this->visitForm())->assertNotFound();
        $this->post(route('visits.photos', $foreign->id), ['photos' => [$this->picture()]])->assertNotFound();
        $this->delete(route('visits.drop', $foreign->id))->assertNotFound();
        $this->get(route('drawings.show', $foreign->drawing_id))->assertNotFound();
        $this->get(route('visits.create', $other->id))->assertNotFound();
        $this->post(route('visits.create', $other->id), $this->visitForm())->assertNotFound();
        $this->assertSame(2, SiteVisit::count());
    }

    public function test_the_site_of_a_tender_is_only_looked_at(): void
    {
        $tender = $this->tender();
        $visit = $this->visit(project: $tender);
        $this->volume($visit->drawing, 'Köhnə boru', '3', ['site_id' => $tender->sites()->first()->id]);
        $this->assertSays(['Əraziyə baxış', '23.12.2026', '1 açıq sual'], $this->page('tenders.show', $tender->id));
        $page = $this->page('preparations', $tender->id);
        $this->assertSays(['Baxış yaz', 'Əraziyə baxış 23.12.2026'], $page);
        $this->assertStringNotContainsString('Hazırlıq işləri', $page);
        // There are no drawings, so nothing is said about them before the estimate is deleted.
        $estimate = $this->page('estimates.show', $tender->estimates()->sole()->id, 'director');
        $this->assertStringContainsString('Smetanı sil', $estimate);
        $this->assertStringNotContainsString('Cizgilərdən yazılan həcmlər', $estimate);
        // The offer warns of what was found, and does not stop anybody.
        $offer = $this->draftOffer($tender);
        $this->assertSays(['Cizgi ilə yoxlamada 1 açıq sual var.', 'Köhnə boru: Smetada yoxdur, baxışda 3 m²'], $this->page('offers.show', $offer->id));
        // Nothing is prepared before there is a contract, and whoever does not work with tenders does not find it.
        $this->switchTo('manager')->get(route('preparations.create', $tender->id))->assertNotFound();
        $this->post(route('preparations.create', $tender->id), $this->preparationForm())->assertNotFound();
        foreach (['foreman', 'storekeeper', 'finance'] as $who) {
            $this->switchTo($who)->get(route('preparations', $tender->id))->assertNotFound();
            $this->get(route('visits.show', $visit->id))->assertNotFound();
        }
        $this->assertSame(0, Preparation::count());
    }
}
