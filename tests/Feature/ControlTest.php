<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\MaterialRequestLine;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Who has not reported, what is late, and what each person did in a period. */
class ControlTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Wednesday.
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** As if everybody had got their roles and projects on that day. */
    private function dutiesSince(string $day): void
    {
        $now = now();
        $this->travelTo("{$day} 08:00");
        Duties::sync();
        $this->travelTo($now);
    }

    private function sendBack(DailyReport $report): void
    {
        $this->switchTo('manager')->post(route('reports.back', $report->id), ['reason' => 'Foto yoxdur'])->assertSessionHasNoErrors();
    }

    private function control(string $who = 'director', array $period = [])
    {
        return $this->switchTo($who)->get(route('control', $period))->assertOk();
    }

    /** @return array<string> what one person's line of the table says without the name and the roles: the score, then the numbers */
    private function numbers(string $name, array $period = [], string $who = 'director'): array
    {
        preg_match_all('/<tr>.*?<\/tr>/s', $this->control($who, $period)->getContent(), $rows);
        $row = collect($rows[0])->sole(fn (string $row) => str_contains($row, ">{$name}</a>"));
        preg_match_all('/<td class="n".*?<\/td>/s', $row, $cells);

        return array_map(fn (string $cell) => trim(strip_tags($cell)), $cells[0]);
    }

    public function test_the_director_sees_who_has_not_reported_yesterday(): void
    {
        $this->dutiesSince('2026-12-21');
        $this->people['foreman']->update(['phone' => '+994 50 123 45 67']);
        $this->control()->assertSeeInOrder(['Hesabat verməyənlər, 22.12.2026', 'Foreman', 'Məktəb', '+994 50 123 45 67', 'Vaxtı keçmiş tapşırıqlar']);
        $everybody = 'Həmin gün üçün hamı hesabat verib.';

        $report = $this->report(more: ['work_date' => '2026-12-22']);
        $this->control()->assertDontSee($everybody);
        $this->fill($report, [[$this->line('1', '100'), '5']]);
        $this->post(route('reports.send', $report->id));
        $this->control()->assertSee($everybody);
        // Sent back, it has been handed in all the same, and waits in a list of its own.
        $this->sendBack($report);
        $this->control()->assertSee($everybody)->assertSeeInOrder(['Geri qaytarılmış hesabatlar', 'Hesabat 22.12.2026', 'Səbəb: Foto yoxdur']);
        $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->control()->assertSee('Düzəliş gözləyən hesabat yoxdur.');
    }

    public function test_reports_are_expected_from_monday_to_saturday(): void
    {
        $this->travelTo('2026-12-21 09:00');
        $this->dutiesSince('2026-12-18');
        $this->control()->assertSee('Hesabat verməyənlər, 19.12.2026');
        // The Friday. Sunday is free, and what was done on Saturday can be sent until Monday is over.
        $this->assertSame('0 / 1', $this->numbers('Foreman', ['bas' => '2026-12-14', 'son' => '2026-12-21'])[1]);
        $this->travelTo('2026-12-22 09:00');
        $this->control()->assertSee('Hesabat verməyənlər, 21.12.2026');
        $this->assertSame('0 / 2', $this->numbers('Foreman', ['bas' => '2026-12-14', 'son' => '2026-12-31'])[1]);
    }

    public function test_reports_are_expected_only_while_a_foreman_has_a_project_in_progress(): void
    {
        $nobody = 'Həmin gün üçün hesabat gözlənilmirdi.';
        $this->travelTo('2026-12-14 09:00');
        $account = fn (array $more = []) => ['full_name' => 'Elvin', 'username' => 'elvin', 'is_active' => 1, 'roles' => ['foreman'], 'projects' => [], ...$more];
        $status = fn (string $status) => $this->saveProject(['status' => $status, 'handed_on' => $status === 'handed' ? today()->format('Y-m-d') : null])->assertSessionHas('success');
        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $status('preparing');
        $this->switchTo('admin')->post(route('users.store'), $account())->assertOk();
        $elvin = User::firstWhere('username', 'elvin');
        $save = fn (array $more = []) => $this->switchTo('admin')->put(route('users.update', $elvin), $account($more))->assertSessionHasNoErrors();

        $this->travelTo('2026-12-15 09:00');
        $save(['projects' => [$this->project->id]]);
        $this->travelTo('2026-12-16 09:00');
        $this->control()->assertSee($nobody);
        $status('active');
        $this->travelTo('2026-12-17 09:00');
        $this->control()->assertSeeInOrder(['Hesabat verməyənlər, 16.12.2026', 'Elvin']);
        // Changes back and forth within a day leave no trace.
        $status('handed');
        $status('active');
        $this->travelTo('2026-12-19 09:00');
        $save(['roles' => ['storekeeper'], 'projects' => [$this->project->id]]);
        $this->travelTo('2026-12-21 09:00');
        $this->control()->assertSee($nobody);
        $save(['projects' => [$this->project->id]]);
        $this->travelTo('2026-12-23 09:00');
        $save(['is_active' => 0, 'projects' => [$this->project->id]]);
        // The 16th and 17th, then the 21st. Neither the report about the 18th nor that about the 22nd could come until its last day was over.
        $this->assertSame(['məlumat azdır', '0 / 3', '0', '0', '0'], $this->numbers('Elvin'));
        $this->control()->assertSee('deaktiv')->assertDontSee('+994');
        $page = $this->get(route('control.show', [$elvin->id, 'bas' => '2026-12-01', 'son' => '2026-12-23']))->assertOk();
        $page->assertSeeInOrder(['Elvin', 'indi 3 var', '0 / 3', 'Balı azaldanlar', '21.12.2026', '17.12.2026', '16.12.2026', 'Vaxtında görülənlər', 'Bu dövrdə yoxdur.'])->assertDontSee('18.12.2026');
        // Without anything to show for the days that were chosen, whoever has left is not in the table.
        $this->control(period: ['bas' => '2026-12-01', 'son' => '2026-12-15'])->assertDontSee('>Elvin</a>', false)->assertSee('>Buyer</a>', false);
    }

    public function test_the_manager_is_not_asked_about_reports_of_other_projects(): void
    {
        // What the foreman does with this manager has not begun. The project that goes on is somebody else's.
        $other = $this->makeProject('Gizli obyekt');
        $other->members()->attach($this->people['foreman']);
        $this->project->update(['status' => 'preparing']);
        $this->dutiesSince('2026-12-21');
        $this->control()->assertSeeInOrder(['Hesabat verməyənlər, 22.12.2026', 'Foreman', 'Gizli obyekt', 'Vaxtı keçmiş tapşırıqlar']);
        $this->control('manager')->assertSee('Həmin gün üçün hesabat gözlənilmirdi.')->assertDontSee('Gizli obyekt');
        $this->project->update(['status' => 'active']);
        $this->control('manager')->assertSeeInOrder(['Hesabat verməyənlər, 22.12.2026', 'Foreman', 'Məktəb', 'Vaxtı keçmiş tapşırıqlar'])->assertDontSee('Gizli obyekt');
    }

    public function test_correcting_a_report_of_someone_else_is_not_writing_ones_own(): void
    {
        $this->people['manager']->setRoles([Role::Manager->value, Role::Foreman->value]);
        $this->dutiesSince('2026-12-21');
        $correct = function (DailyReport $report, string $who, array $more = []): DailyReport {
            $this->switchTo($who)->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
            $new = DailyReport::where('corrects_id', $report->id)->sole();
            if ($more) {
                $this->put(route('reports.edit', $new->id), ['site_id' => $new->site_id, 'work_date' => $new->work_date->format('Y-m-d'), 'weather' => 'clear', 'workers' => '12', 'version' => $this->versionOf(route('reports.edit', $new->id)), ...$more])->assertSessionHasNoErrors();
            }
            $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();

            return $new;
        };
        $report = $this->reported([[$this->line('1', '100'), '5']], daysAgo: 1);
        $this->approve($report)->assertSessionHasNoErrors();
        $correct($report, 'manager');
        $this->control()->assertSeeInOrder(['Hesabat verməyənlər, 22.12.2026', 'Manager', 'Vaxtı keçmiş tapşırıqlar']);
        $this->assertSame(['0 / 1', '1 / 2'], [$this->numbers('Manager')[1], $this->numbers('Foreman')[1]]);
        // Their own report, corrected because it was for another day, says that they have reported about that day too.
        $own = $this->report('manager', 'B02', ['work_date' => '2026-12-22']);
        $this->fill($own, [[$this->line('2', '100', 'B02'), '5']]);
        $this->post(route('reports.send', $own->id))->assertSessionHasNoErrors();
        $this->approve($own, 'director')->assertSessionHasNoErrors();
        $correct($own, 'manager', ['work_date' => '2026-12-21']);
        $this->assertSame('1 / 1', $this->numbers('Manager')[1]);
    }

    public function test_requests_that_wait_more_than_two_days(): void
    {
        [$first, $second, $third] = [$this->line('1', '100'), $this->line('2', '100'), $this->line('3', '100')];
        $this->travelTo('2026-12-21 10:00');
        $line = $this->ask($first, '10');
        $form = $this->requestForm($second, '5');
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form);
        $two = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->post(route('requests.line', $two->request_id), $this->requestForm($third, '6'))->assertSessionHasNoErrors();
        $this->post(route('requests.send', $two->request_id))->assertSessionHasNoErrors();
        $titles = [$line->request->title(), $two->request->title()];

        $this->travelTo('2026-12-23 10:00');
        $this->control()->assertSee('Çox gözləyən sifariş yoxdur.');
        $this->travelTo('2026-12-23 10:01');
        $this->control()->assertSeeInOrder(['2 gündən çox gözləyən material sifarişləri', ...$titles, '2 gün gözləyir']);
        // A request waits until the buyer has decided about all of it.
        $this->decide($line, '0')->assertSessionHasNoErrors();
        $this->decide($two, '0')->assertSessionHasNoErrors();
        $this->control()->assertDontSee($titles[0])->assertSee($titles[1]);
        $this->switchTo('foreman')->post(route('requests.cancel', $two->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->control()->assertSee('Çox gözləyən sifariş yoxdur.');
    }

    /**
     * Seven days count, 14.12 to 21.12 without Sunday: for the 22nd a report can still come. It came for the 14th, 15th, 16th and 17th, the last one was sent back once.
     * Tasks: done on the last day, done early, done a day late, late and open, not due yet, cancelled.
     */
    public function test_the_summary_of_a_period_and_the_lists_behind_it(): void
    {
        $line = $this->line('1', '100');
        $this->dutiesSince('2026-12-14');
        foreach (['14', '15', '16', '17', '18'] as $day) {
            $this->travelTo("2026-12-{$day} 18:00");
            $report = $this->report(more: ['work_date' => "2026-12-{$day}"]);
            if ($day !== '18') {
                $this->fill($report, [[$line, '5']]);
                $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
            }
            if ($day === '17') {
                $this->sendBack($report);
                $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
                $this->approve($report)->assertSessionHasNoErrors();
            }
        }
        $this->travelTo('2026-12-10 09:00');
        $tasks = [];
        foreach (['son gün' => '15', 'erkən' => '25', 'gec' => '15', 'açıq' => '22', 'hələ var' => '23', 'ləğv' => '20'] as $name => $day) {
            $tasks[$name] = $this->task(more: ['title' => "İş: {$name}", 'due_on' => "2026-12-{$day}"]);
        }
        foreach (['son gün' => '15', 'gec' => '16', 'erkən' => '18'] as $name => $day) {
            $this->travelTo("2026-12-{$day} 18:00");
            $this->switchTo('foreman')->post(route('tasks.move', $tasks[$name]->id), ['action' => 'done'])->assertSessionHasNoErrors();
        }
        $page = route('tasks.show', $tasks['ləğv']->id);
        $this->post(route('tasks.cancel', $tasks['ləğv']->id), ['reason' => 'x', 'version' => $this->switchTo('manager')->versionOf($page)])->assertSessionHasNoErrors();
        $this->travelTo('2026-12-23 10:00');

        // In time: three reports and a task. Half: the report sent back and the late task. Nothing: three reports and a task.
        $this->assertSame(['50', '4 / 7', '1', '2', '1'], $this->numbers('Foreman'));
        $this->assertSame(['90', '3 / 3', '1', '1', '0'], $this->numbers('Foreman', ['bas' => '2026-12-14', 'son' => '2026-12-16']));
        $this->assertSame(['məlumat azdır', 'gözlənilmir', '0', '0', '0'], $this->numbers('Buyer'));
        // Done a week early, a task still belongs to the period in which its last day lies.
        $this->assertSame(['55', '4 / 7', '2', '2', '1'], $this->numbers('Foreman', ['bas' => '2026-12-01', 'son' => '2026-12-31']));
        $page = $this->switchTo('director')->get(route('control.show', [$this->people['foreman']->id, 'bas' => '2026-12-01', 'son' => '2026-12-23']))->assertOk();
        $this->assertStringContainsString('Bal 50 Hesabat verib 4 / 7 Vaxtında görülən iş 1 Gecikən iş 2 Geri qaytarılan hesabat 1 Vaxtında görülən iş tam,', $said = $this->said($page));
        $in = fn (string $day) => "{$day}.12.2026, {$this->project->title()}";
        $this->assertSame("Balı azaldanlar İş: açıq son tarix: {$in('22')} görülməyib Gündəlik hesabat 21.12.2026 göndərilməyib Gündəlik hesabat 19.12.2026 göndərilməyib Gündəlik hesabat 18.12.2026 göndərilməyib"
            ." Gündəlik hesabat, B01 {$in('17')} geri qaytarılıb İş: gec son tarix: {$in('15')} 1 gün gec görülüb"
            ." Vaxtında görülənlər Gündəlik hesabat, B01 {$in('16')} Gündəlik hesabat, B01 {$in('15')} İş: son gün son tarix: {$in('15')} Gündəlik hesabat, B01 {$in('14')}", strstr($said, 'Balı azaldanlar'));
        $this->control()->assertSeeInOrder(['Vaxtı keçmiş tapşırıqlar', 'İş: açıq', '1 gün gecikir', '2 gündən çox']);
        $this->travelTo('2026-12-24 10:00');
        $this->assertSame(['42', '4 / 8', '1', '3', '1'], $this->numbers('Foreman'));
        // What was open when a project closed is nobody's fault any more. What was late before stays.
        $this->project->update(['status' => 'closed']);
        $this->assertSame(['50', '4 / 8', '1', '1', '1'], $this->numbers('Foreman'));
        $this->control()->assertSee('Vaxtı keçmiş tapşırıq yoxdur.');
    }

    public function test_the_manager_sees_only_people_and_matters_of_own_projects(): void
    {
        $other = $this->makeProject('Bağça');
        $this->people['stranger'] = $this->person('stranger', [Role::Foreman]);
        $other->members()->attach([$this->people['stranger']->id, $this->people['foreman']->id]);
        $this->dutiesSince('2026-12-21');
        $this->travelTo('2026-12-21 10:00');
        $form = ['title' => 'Hasarı boya', 'assignee_id' => $this->people['foreman']->id, 'due_on' => '2026-12-21', 'site_id' => $other->sites()->value('id'), 'form_key' => $this->key()];
        $this->switchTo('director')->post(route('tasks.create', $other->id), $form)->assertSessionHasNoErrors();
        $this->travelTo('2026-12-23 10:00');

        $this->control()->assertSee('Stranger')->assertSee('Hasarı boya');
        $this->assertSame($row = ['məlumat azdır', '0 / 1', '0', '1', '0'], $this->numbers('Foreman'));
        $this->control('manager')->assertDontSee('Stranger')->assertDontSee('Hasarı boya')->assertDontSee('Bağça')->assertDontSee('Admin</a>', false)->assertDontSee('Customer</a>', false);
        // The numbers do not depend on who asks, only what they are made of is not told.
        $this->assertSame($row, $this->numbers('Foreman', who: 'manager'));
        $this->get(route('control.show', $this->people['stranger']->id))->assertNotFound();
        $this->get(route('control.show', $this->people['admin']->id))->assertNotFound();
        $this->get(route('control.show', $this->people['foreman']->id))->assertOk()->assertSee('Başqa layihələr: 1')->assertDontSee('Hasarı boya')->assertDontSee('Bağça')->assertDontSee($other->code);
        $this->switchTo('director')->get(route('control.show', $this->people['stranger']->id))->assertOk()->assertSee('0 / 1')->assertDontSee('Başqa layihələr');
    }

    /** @return array<string, string> what the list of the work that nobody does any more says, by the page behind each row */
    private function abandoned(string $who = 'director'): array
    {
        $page = $this->control($who)->getContent();
        preg_match_all('/<a class="row" href="([^"]+)">(.*?)<\/a>/s', str($page)->after('Deaktiv əməkdaşlarda qalan işlər</h2>')->before('</section>'), $rows);

        return str_contains($page, 'Deaktiv əməkdaşlarda qalan işlər') ? array_combine($rows[1], array_map($this->said(...), $rows[2])) : [];
    }

    public function test_work_of_somebody_who_has_left_is_listed_until_it_is_passed_on(): void
    {
        [$roof, $wall, $floor, $door] = array_map(fn (string $name) => $this->line($name, '100', more: ['name' => $name]), ['Dam', 'Divar', 'Döşəmə', 'Qapı']);
        // The foreman has two of each to do. What is done, leaves the schedule or belongs to others waits for nobody.
        [$task, $second] = [$this->task(), $this->task(more: ['title' => 'Hasarı boya', 'due_on' => '2026-12-24'])];
        $this->task('buyer', ['title' => 'Kərpici soruş']);
        $this->switchTo('foreman')->post(route('tasks.move', $this->task(more: ['title' => 'Açarı gətir'])->id), ['action' => 'done'])->assertSessionHasNoErrors();
        [$fence, $water] = [$this->preparation(), $this->preparation(more: ['title' => 'Su çəkmək', 'area' => 'utilities', 'planned_on' => '2026-12-22'])];
        $this->finish($this->preparation(more: ['title' => 'İşıq çəkmək']))->assertSessionHasNoErrors();
        $this->inForce($floor, '10', '2026-12-21', '2026-12-26');
        $this->approve($this->reported([[$floor, '10']]))->assertSessionHasNoErrors();
        [$gone, $covering] = [$this->inForce($door, '10', '2027-01-11', '2027-01-16'), $this->inForce($roof, '100', '2026-12-28', '2027-01-09')];
        $this->post(route('schedule.leave', $gone->id), ['version' => $this->versionOf(route('schedule.show', $gone->id), last: true)])->assertSessionHasNoErrors();
        $this->assertTrue($gone->fresh()->is_leaving);
        $masonry = $this->planned($wall, '50', '2027-01-18', '2027-01-23');
        $this->assertSame([], $this->abandoned());

        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $of = fn (string $what, string $day): string => "{$what}, son tarix: {$day}, {$this->project->title()} Başqasına verin";
        $all = [
            route('preparations.edit', $water->id) => $of('Su çəkmək Foreman, hazırlıq işi', '22.12.2026'), route('tasks.edit', $second->id) => $of('Hasarı boya Foreman, tapşırıq', '24.12.2026'),
            route('tasks.edit', $task->id) => $of('Dam örtüyünü yoxla Foreman, tapşırıq', '26.12.2026'), route('preparations.edit', $fence->id) => $of('Sahənin ətrafına hasar çəkmək Foreman, hazırlıq işi', '26.12.2026'),
            route('schedule.edit', $covering->id) => $of('Dam (B01-Dam) Foreman, qrafik işi', '09.01.2027'), route('schedule.edit', $masonry->id) => $of('Divar (B01-Divar) Foreman, qrafik işi', '23.01.2027'),
        ];
        $this->assertSame([$all, $all], [$this->abandoned(), $this->abandoned('manager')]);
        // Another manager is not asked to pass on what they do not see.
        $this->people['other'] = $this->person('other', [Role::Manager]);
        $this->assertSame([], $this->abandoned('other'));

        // Behind each row stands the page where somebody else is chosen.
        $pass = function (string $url, array $form) use (&$all): void {
            $version = $this->switchTo('manager')->versionOf($url);
            $this->put($url, [...$form, 'version' => $version])->assertSessionHasNoErrors()->assertRedirect();
            unset($all[$url]);
            $this->assertSame($all, $this->abandoned());
        };
        $pass(route('tasks.edit', $second->id), $this->taskForm('buyer'));
        $pass(route('preparations.edit', $water->id), $this->preparationForm('buyer'));
        $pass(route('schedule.edit', $covering->id), $this->scheduleForm($roof, '100', '2026-12-28', '2027-01-09', ['responsible_id' => $this->people['buyer']->id]));
        // Once the building is handed over nothing of the schedule is waited for, and in a closed project nothing at all.
        $this->project->update(['status' => 'handed']);
        $this->assertSame([route('tasks.edit', $task->id), route('preparations.edit', $fence->id)], array_keys($this->abandoned()));
        $this->project->update(['status' => 'closed']);
        $this->assertSame([], $this->abandoned());
    }

    /** Two tasks and a preparation are left behind, all of them late. What was late before is not the fault of the one who takes it over. */
    public function test_late_work_of_somebody_who_has_left_is_passed_on_with_a_new_day(): void
    {
        $this->travelTo('2026-12-14 09:00');
        [$task, $second] = [$this->task(more: ['due_on' => '2026-12-21']), $this->task(more: ['title' => 'Hasarı boya', 'due_on' => '2026-12-22'])];
        $work = $this->preparation(more: ['planned_on' => '2026-12-21']);
        foreach (range(1, 5) as $number) {
            $this->switchTo('buyer')->post(route('tasks.move', $this->task('buyer', ['due_on' => '2026-12-14'])->id), ['action' => 'done'])->assertSessionHasNoErrors();
        }
        $this->travelTo('2026-12-23 10:00');
        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $this->assertSame([$first = route('tasks.edit', $task->id), $third = route('preparations.edit', $work->id), $other = route('tasks.edit', $second->id)], array_keys($this->abandoned('manager')));

        $forms = [$first => ['due_on', $this->taskForm('buyer', ['due_on' => '2026-12-21'])], $other => ['due_on', $this->taskForm('buyer', ['due_on' => '2026-12-22'])], $third => ['planned_on', $this->preparationForm('buyer', ['planned_on' => '2026-12-21'])]];
        foreach ($forms as $url => [$day, $form]) {
            $form['version'] = $this->switchTo('manager')->versionOf($url);
            $this->put($url, $form)->assertSessionHasErrors([$day => 'Son tarix keçib. Yeni əməkdaş üçün yeni tarix yazın.']);
            $this->put($url, [...$form, $day => '2026-12-24'])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertArrayNotHasKey($url, $this->abandoned('manager'));
            $this->assertSame(['100', 'gözlənilmir', '5', '0', '0'], $this->numbers('Buyer'));
        }
        $this->assertSame([], $this->abandoned('manager'));
        // From the new day on it is the buyer who is late: five of eight.
        $this->travelTo('2026-12-25 10:00');
        $this->assertSame([['63', 'gözlənilmir', '5', '3', '0'], ['məlumat azdır', 'gözlənilmir', '0', '0', '0']], [$this->numbers('Buyer'), $this->numbers('Storekeeper')]);
    }

    /** A foreman may answer for a hundred works, and below them stands what is late. */
    public function test_more_than_ten_works_of_somebody_who_has_left_are_folded(): void
    {
        foreach (range(1, 12) as $number) {
            $this->task(more: ['title' => sprintf('İş %02d', $number)]);
        }
        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $page = $this->control()->assertSeeInOrder(['Deaktiv əməkdaşlarda qalan işlər', 'İş 10', 'Digər işlər: 2', 'İş 11', 'İş 12', 'Vaxtı keçmiş tapşırıqlar'])->getContent();
        $this->assertSame([1, 1], [substr_count($page, '<details class="more">'), substr_count(str($page)->after('Digər işlər: 2')->before('Vaxtı keçmiş tapşırıqlar'), '</details>')]);
        $this->assertCount(12, $this->abandoned());
    }

    public function test_whoever_takes_somebody_out_is_told_what_is_left_behind(): void
    {
        $school = $this->project;
        $this->task();
        $this->task(more: ['title' => 'Hasarı boya']);
        $this->preparation();
        $this->inForce($this->line('1', '100'), '100', '2026-12-28', '2027-01-09');
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['manager']->id, $this->people['foreman']->id, $this->people['director']->id]);
        $this->project = $bridge;
        $this->task(more: ['title' => 'Çayı ölç']);
        $this->task('director', ['title' => 'Aktı imzala']);
        $save = function (string $person, array $more, string $who = 'admin') {
            $person = $this->people[$person]->fresh();
            $card = ['full_name' => $person->full_name, 'username' => $person->username, 'roles' => $person->roles->pluck('role')->all(), 'is_active' => 1, 'had' => $person->memberProjects()->pluck('projects.id')->implode(',')];

            return $this->switchTo($who)->put(route('users.update', $person), [...$card, ...$more])->assertSessionHasNoErrors()->assertRedirect(route('users'))->assertSessionHas('success', 'Dəyişikliklər saxlanıldı.');
        };
        $pass = 'Şirkət rəhbəri və ya layihə rəhbəri onları';

        // Out of one project: what waits in the others is still done.
        $save('foreman', ['projects' => [$school->id]])->assertSessionHas('warning', "Foreman layihəni daha görmür, amma açıq işlər onun üzərində qalıb: 1 tapşırıq. {$pass} başqa əməkdaşa verməlidir.");
        $save('foreman', ['projects' => [$school->id], 'phone' => '050 123 45 67'])->assertSessionMissing('warning');
        // Out of the company: everything waits.
        $save('foreman', ['projects' => [$school->id], 'is_active' => 0])->assertSessionHas('warning', $left = "Foreman deaktiv edilib, amma açıq işlər onun üzərində qalıb: 3 tapşırıq, 1 hazırlıq işi, 1 qrafik işi. {$pass} “Nəzarət” bölməsində başqa əməkdaşa verməlidir.");
        $this->get(route('users'))->assertSeeInOrder(['Dəyişikliklər saxlanıldı.', $left]);
        $this->get(route('control'))->assertForbidden();
        $save('foreman', ['projects' => [$school->id], 'is_active' => 0, 'phone' => '050 765 43 21'])->assertSessionMissing('warning');
        // The director sees every project, a member of it or not. Whoever had nothing to do leaves nothing behind.
        $save('director', ['projects' => []], 'director')->assertSessionMissing('warning');
        $save('storekeeper', ['is_active' => 0])->assertSessionMissing('warning');
    }

    public function test_a_late_task_says_that_its_person_has_left(): void
    {
        [$task] = [$this->task(more: ['due_on' => '2026-12-24']), $this->task('buyer', ['due_on' => '2026-12-24', 'title' => 'Kərpici soruş'])];
        $this->travelTo('2026-12-28 10:00');
        $left = fn (string $page): bool => str_contains($page, 'Foreman, deaktiv');
        $pages = fn (): array => [$left($this->said($this->control())), $left($this->said($this->get(route('tasks.show', $task->id))))];
        $this->assertSame([false, false], $pages());
        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $this->assertSame([true, true], $pages());
        $this->control()->assertSee('Foreman, deaktiv, son tarix: 24.12.2026')->assertSee('Buyer, son tarix: 24.12.2026');
    }

    public function test_a_wrong_period_is_explained(): void
    {
        $this->control(period: ['bas' => '2026-12-20', 'son' => '2026-12-10'])->assertSee('Dövrün sonu əvvəlindən tez ola bilməz.')->assertSee('Hesabat verməyənlər');
        $this->get(route('control', ['bas' => 'dünən']))->assertOk()->assertSee('dünən');
        foreach ([route('control.show', [$this->people['foreman']->id, 'bas' => '2026-12-20', 'son' => '2026-12-10']), route('tasks.score', ['bas' => '2026-12-20', 'son' => '2026-12-10'])] as $page) {
            $this->get($page)->assertOk()->assertSee('Dövrün sonu əvvəlindən tez ola bilməz.')->assertSee('value="2026-12-20"', false)->assertDontSee('Balı azaldanlar')->assertDontSee('Məlumat azdır');
        }
        $this->get(route('tasks.score', ['bas' => 'dünən']))->assertOk()->assertSee('dünən')->assertDontSee('Balı azaldanlar');
    }

    /** What the browser sends from the card of this person, with other ticks. */
    private function saveCard(string $person, array $more): TestResponse
    {
        $page = $this->switchTo('director')->get($url = route('users.edit', $this->people[$person]))->assertOk()->getContent();
        preg_match_all('/<input type="hidden" name="(had\w*)" value="([^"]*)">/', $page, $had);
        preg_match_all('/<input type="checkbox" name="(\w+)" value="1" checked>/', $page, $ticks);
        preg_match_all('/name="(roles|projects)\[\]" value="(\w+)" checked>/', $page, $lists, PREG_SET_ORDER);
        $card = ['full_name' => $this->people[$person]->full_name, 'username' => $person, ...array_combine($had[1], $had[2]), ...array_fill_keys($ticks[1], '1')];
        foreach ($lists as [, $name, $value]) {
            $card[$name][] = $value;
        }

        return $this->from($url)->put(route('users.update', $this->people[$person]), [...$card, ...$more])->assertSessionHasNoErrors()->assertRedirect(route('users'));
    }

    /** A director sees every project, a member of it or not, and as a foreman only those that are ticked. An administrator sees no works at all. */
    public function test_whoever_takes_a_role_away_is_told_what_is_left_behind(): void
    {
        $this->people['kamran'] = $this->person('kamran', [Role::Director]);
        $this->task('kamran');
        $this->task('foreman');
        $left = fn (string $name) => "{$name} layihəni daha görmür, amma açıq işlər onun üzərində qalıb: 1 tapşırıq. Şirkət rəhbəri və ya layihə rəhbəri onları başqa əməkdaşa verməlidir.";
        $this->saveCard('kamran', ['roles' => ['foreman']])->assertSessionHas('warning', $left($this->people['kamran']->full_name));
        $this->saveCard('foreman', ['roles' => ['admin']])->assertSessionHas('warning', $left($this->people['foreman']->full_name));
        // Told once. And a role that sees the same works leaves nothing behind.
        $this->saveCard('foreman', ['phone' => '050 123 45 67'])->assertSessionMissing('warning');
        $this->task('buyer');
        $this->saveCard('buyer', ['roles' => ['storekeeper']])->assertSessionMissing('warning');
    }

    /** A schedule has the same work in every building, and somebody has to give each of them to another person. */
    public function test_works_of_a_person_who_has_left_can_be_told_apart(): void
    {
        foreach (['B01', 'B02'] as $site) {
            $this->inForce($this->line('1', '10', $site), '10', '2027-03-01', '2027-03-05');
        }
        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $this->control()->assertSee('B01-001')->assertSee('B02-001');
    }
}
