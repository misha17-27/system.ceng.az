<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\MaterialRequestLine;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /** @return array<string> what one person's line of the table says, without the name and the roles */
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
        // Friday and Saturday. Sunday is free, and Monday is not over yet.
        $this->assertSame('0 / 2', $this->numbers('Foreman', ['bas' => '2026-12-14', 'son' => '2026-12-21'])[0]);
        $this->travelTo('2026-12-22 09:00');
        $this->control()->assertSee('Hesabat verməyənlər, 21.12.2026');
        $this->assertSame('0 / 3', $this->numbers('Foreman', ['bas' => '2026-12-14', 'son' => '2026-12-31'])[0]);
    }

    public function test_reports_are_expected_only_while_a_foreman_has_a_project_in_progress(): void
    {
        $nobody = 'Həmin gün üçün hesabat gözlənilmirdi.';
        $this->travelTo('2026-12-14 09:00');
        $account = fn (array $more = []) => ['full_name' => 'Elvin', 'username' => 'elvin', 'is_active' => 1, 'roles' => ['foreman'], 'projects' => [], ...$more];
        $status = fn (string $status) => $this->switchTo('director')->put(route('projects.update', $this->project->id), ['name' => 'Məktəb', 'customer_id' => $this->project->customer_id, 'status' => $status])->assertSessionHasNoErrors();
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
        // The 16th, 17th and 18th, then the 21st and 22nd.
        $this->assertSame('0 / 5', $this->numbers('Elvin')[0]);
        $this->control()->assertSee('deaktiv')->assertDontSee('+994');
        $page = $this->get(route('control.show', [$elvin->id, 'bas' => '2026-12-01', 'son' => '2026-12-23']))->assertOk();
        $page->assertSeeInOrder(['Hesabat verib: 0 / 5', '16.12.2026', '17.12.2026', '18.12.2026', '21.12.2026', '22.12.2026', 'Vaxtında görülən tapşırıq']);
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
        $this->assertSame(['0 / 2', '1 / 2'], [$this->numbers('Manager')[0], $this->numbers('Foreman')[0]]);
        // Their own report, corrected because it was for another day, is a report for that day.
        $own = $this->report('manager', 'B02', ['work_date' => '2026-12-22']);
        $this->fill($own, [[$this->line('2', '100', 'B02'), '5']]);
        $this->post(route('reports.send', $own->id))->assertSessionHasNoErrors();
        $this->approve($own, 'director')->assertSessionHasNoErrors();
        $correct($own, 'manager', ['work_date' => '2026-12-21']);
        $this->assertSame('2 / 2', $this->numbers('Manager')[0]);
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
     * Eight days are expected, 14.12 to 22.12 without Sunday. Handed in for the 14th, 15th, 16th and 17th, the last one was sent back once.
     * Tasks: done on the last day, done early, done a day late, late and open, not due yet, cancelled.
     */
    public function test_the_summary_of_a_period_and_the_lists_behind_it(): void
    {
        $line = $this->line('1', '100');
        $this->dutiesSince('2026-12-14');
        foreach (['14', '15', '16', '17', '18'] as $day) {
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

        $this->assertSame(['4 / 8', '2', '2', '1'], $this->numbers('Foreman'));
        $this->assertSame(['3 / 3', '1', '1', '0'], $this->numbers('Foreman', ['bas' => '2026-12-14', 'son' => '2026-12-16']));
        $this->assertSame(['gözlənilmir', '0', '0', '0'], $this->numbers('Buyer'));
        $page = $this->switchTo('director')->get(route('control.show', [$this->people['foreman']->id, 'bas' => '2026-12-01', 'son' => '2026-12-23']))->assertOk();
        $page->assertSeeInOrder([
            'Hesabat verib: 4 / 8', '18.12.2026', '19.12.2026', '21.12.2026', '22.12.2026',
            'Vaxtında görülən tapşırıq: 2', 'İş: son gün', 'İş: erkən', 'Gecikən tapşırıq: 2', 'İş: gec', 'İş: açıq', 'Geri qaytarılan hesabat: 1', 'Hesabat 17.12.2026', 'Səbəb: Foto yoxdur',
        ]);
        $page->assertDontSee('İş: hələ var')->assertDontSee('İş: ləğv')->assertDontSee('20.12.2026');
        $this->control()->assertSeeInOrder(['Vaxtı keçmiş tapşırıqlar', 'İş: açıq', '1 gün gecikir', '2 gündən çox']);
        // What was open when a project closed is nobody's fault any more. What was late before stays.
        $this->project->update(['status' => 'closed']);
        $this->assertSame(['4 / 8', '2', '1', '1'], $this->numbers('Foreman'));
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
        $this->assertSame(['0 / 2', '0', '1', '0'], $this->numbers('Foreman'));
        $this->control('manager')->assertDontSee('Stranger')->assertDontSee('Hasarı boya')->assertDontSee('Bağça')->assertDontSee('Admin</a>', false)->assertDontSee('Customer</a>', false);
        $this->assertSame(['0 / 2', '0', '0', '0'], $this->numbers('Foreman', who: 'manager'));
        $this->get(route('control.show', $this->people['stranger']->id))->assertNotFound();
        $this->get(route('control.show', $this->people['admin']->id))->assertNotFound();
        $this->get(route('control.show', $this->people['foreman']->id))->assertOk()->assertDontSee('Hasarı boya')->assertDontSee('Bağça');
        $this->switchTo('director')->get(route('control.show', $this->people['stranger']->id))->assertOk()->assertSee('Hesabat verib: 0 / 2');
    }

    public function test_a_wrong_period_is_explained(): void
    {
        $this->control(period: ['bas' => '2026-12-20', 'son' => '2026-12-10'])->assertSee('Dövrün sonu əvvəlindən tez ola bilməz.')->assertSee('Hesabat verməyənlər');
        $this->get(route('control', ['bas' => 'dünən']))->assertOk()->assertSee('dünən');
        $wrong = ['bas' => '2026-12-20', 'son' => '2026-12-10'];
        $this->get(route('control.show', [$this->people['foreman']->id, ...$wrong]))->assertRedirect(route('control', $wrong));
    }
}
