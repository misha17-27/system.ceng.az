<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Who may do what with the schedule, straight from the table in docs/TZ.md. */
class ScheduleRightsTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    private const ROLES = ['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'];

    private const SEES = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];

    private const RUNS = ['director', 'manager'];

    /** @return array{ScheduleTask, ScheduleTask, ScheduleMaterial} a work in force with a material, and one that waits for it and for the approval */
    private function works(): array
    {
        $first = $this->inForce($this->line('1', '100', more: ['sale_price' => '29.31', 'purchase_price' => '17.35', 'labor_price' => '6.47']), '100', '2027-03-01', '2027-03-06', ['delivery_days' => '3']);
        $second = $this->planned($this->work('2', '100', more: ['name' => 'Suvaq', 'sale_price' => '29.31', 'labor_price' => '6.47']), '100', '2027-03-08', '2027-03-10');
        $this->after($second, $first)->assertSessionHasNoErrors();

        return [$first, $second, $first->materials()->sole()];
    }

    /** @return list<array{string, string}> everything that only reads */
    private function pages(ScheduleTask $task): array
    {
        $id = $task->project_id;

        return [
            route('schedule', $id), route('schedule', [$id, 'gorunus' => 'teqvim']), route('schedule', [$id, 'gorunus' => 'diaqram']), route('schedule', [$id, 'gorunus' => 'materiallar']),
            route('schedule.versions', $id), route('schedule.show', $task->id),
        ];
    }

    /** @return list<string> the pages with a form */
    private function forms(ScheduleTask $task): array
    {
        $id = $task->project_id;

        return [
            route('schedule.create', $id), route('schedule.create', [$id, 'movqe' => $task->line->ref()]), route('schedule.review', $id), route('schedule.load', $id), route('schedule.excel', $id),
            route('schedule.edit', $task->id), route('schedule.previous', $task->id), route('schedule.material', $task->id), route('schedule.material', [$task->id, 'elave' => 1]), route('schedule.material', [$task->id, 'elave' => 1, 'esas' => 'yox']),
        ];
    }

    /** @return list<array{string, string}> everything that changes something */
    private function actions(ScheduleTask $task, ScheduleTask $before, ScheduleMaterial $row): array
    {
        $id = $task->project_id;

        return [
            ['post', route('schedule.create', $id)], ['post', route('schedule.prepare', $id)], ['post', route('schedule.review', $id)], ['delete', route('schedule.review', $id)], ['post', route('schedule.load', $id)],
            ['put', route('schedule.edit', $task->id)], ['post', route('schedule.previous', $task->id)], ['delete', route('schedule.unlink', [$task->id, $before->id])],
            ['post', route('schedule.material', $before->id)], ['delete', route('schedule.material.drop', [$before->id, $row->id])],
            ['post', route('schedule.finish', $task->id)], ['post', route('schedule.leave', $task->id)], ['post', route('schedule.stay', $task->id)],
        ];
    }

    public function test_pages_open_only_for_the_roles_in_the_table(): void
    {
        [$first, $second] = $this->works();
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ([[$this->pages($first), self::SEES], [$this->pages($second), self::SEES], [$this->forms($second), self::RUNS]] as [$urls, $allowed]) {
                foreach ($urls as $url) {
                    $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $this->get($url)->getStatusCode(), "{$url} for {$role}");
                }
            }
            // Nobody is shown a button that is of no use to them.
            $sees = in_array($role, self::SEES, true);
            $page = $this->get(route('projects.show', $this->project->id));
            $this->assertSame($sees, $page->getStatusCode() === 200 && str_contains($page->getContent(), route('schedule', $this->project->id)), "link for {$role}");
            foreach ($sees && ! in_array($role, self::RUNS, true) ? [...$this->pages($first), ...$this->pages($second)] : [] as $url) {
                $page = $this->get($url)->assertOk()->getContent();
                foreach ([...$this->forms($first), ...$this->forms($second)] as $form) {
                    $this->assertStringNotContainsString('"'.e($form).'"', $page, "{$url} for {$role}");
                }
            }
        }
    }

    public function test_actions_are_open_only_to_the_roles_in_the_table(): void
    {
        [$first, $second, $row] = $this->works();
        $before = [ScheduleTask::all()->toArray(), ScheduleMaterial::all()->toArray(), ScheduleVersion::count(), LogEntry::count()];
        foreach (array_diff(self::ROLES, self::RUNS) as $role) {
            $this->switchTo($role);
            foreach ($this->actions($second, $first, $row) as [$method, $url]) {
                $this->assertSame(403, $this->{$method}($url)->getStatusCode(), "{$method} {$url} for {$role}");
            }
        }
        $this->assertSame($before, [ScheduleTask::all()->toArray(), ScheduleMaterial::all()->toArray(), ScheduleVersion::count(), LogEntry::count()]);
        foreach (self::RUNS as $role) {
            $this->switchTo($role);
            foreach ($this->actions($second, $first, $row) as [$method, $url]) {
                $this->assertNotContains($this->{$method}($url)->getStatusCode(), [403, 500], "{$method} {$url} for {$role}");
            }
        }
    }

    public function test_other_teams_schedules_do_not_exist(): void
    {
        [$first, $second, $row] = $this->works();
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => ! in_array($role, [Role::Director, Role::Customer], true)));
        $this->switchTo($stranger->fresh());
        foreach ([...$this->pages($second), ...$this->forms($second)] as $url) {
            $this->assertSame(404, $this->get($url)->getStatusCode(), $url);
        }
        foreach ($this->actions($second, $first, $row) as [$method, $url]) {
            $this->assertSame(404, $this->{$method}($url)->getStatusCode(), "{$method} {$url}");
        }
        // Nothing of another project gets into this one, whoever sends it.
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['manager']);
        $line = $this->work('1', '100', project: $other);
        $theirs = $this->planned($line, '100', '2027-03-01', '2027-03-06', ['responsible_id' => $this->people['manager']->id]);
        $this->switchTo('manager')->post(route('schedule.previous', $second->id), ['previous' => $theirs->id])->assertNotFound();
        $this->post(route('schedule.create', $this->project->id), $this->scheduleForm($line, '1', '2027-03-01', '2027-03-06'))->assertNotFound();
        $this->get(route('schedule.create', [$this->project->id, 'movqe' => $line->ref()]))->assertNotFound();
        $this->post(route('schedule.material', $second->id), ['movqe' => $line->ref(), 'quantity' => '1'])->assertNotFound();
        $this->delete(route('schedule.unlink', [$theirs->id, $first->id]))->assertSessionHasNoErrors();
        $this->delete(route('schedule.material.drop', [$theirs->id, $row->id]))->assertSessionHasNoErrors();
        $this->put(route('schedule.edit', $theirs->id), [...$this->scheduleForm($line, '100', '2027-03-01', '2027-03-06'), 'version' => $this->versionOf(route('schedule.edit', $theirs->id))])->assertSessionHasErrors('responsible_id');
        $this->assertSame([[$first->id], 1], [$second->previous()->pluck('schedule_tasks.id')->all(), ScheduleMaterial::count()]);
        foreach (['abc', '0', '99999999999999999999', '-1'] as $wrong) {
            $this->get(url("qrafik/{$wrong}"))->assertNotFound();
        }
    }

    public function test_a_tender_has_no_schedule_and_a_closed_project_only_shows_it(): void
    {
        [$first, $second, $row] = $this->works();
        $tender = $this->tender();
        foreach ([...$this->pages($first), ...$this->forms($first)] as $url) {
            $url = str_replace("layihe/{$this->project->id}/", "layihe/{$tender->id}/", $url);
            if (str_contains($url, 'layihe/')) {
                $this->switchTo('director')->get($url)->assertNotFound();
            }
        }
        $this->project->forceFill(['status' => 'closed'])->save();
        $before = [ScheduleTask::all()->toArray(), ScheduleVersion::count()];
        $this->switchTo('manager');
        foreach ([...$this->pages($first), ...$this->pages($second)] as $url) {
            $page = $this->get($url)->assertOk();
            foreach (['schedule.create', 'schedule.review', 'schedule.load'] as $form) {
                $page->assertDontSee('"'.route($form, $this->project->id).'"', false);
            }
        }
        foreach ($this->forms($second) as $url) {
            $this->get($url)->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        }
        foreach ($this->actions($second, $first, $row) as [$method, $url]) {
            $this->{$method}($url)->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        }
        $this->assertSame($before, [ScheduleTask::all()->toArray(), ScheduleVersion::count()]);
    }

    /** There are no prices in the schedule at all: not on its pages, not in Excel, not in the notifications and not in the journal. */
    public function test_nobody_reads_a_price_in_the_schedule(): void
    {
        [$first, $second] = $this->works();
        $this->buy([[$this->decided($first->line, '40'), '40', '18.45']], ['expected_on' => '2027-02-23']);
        $this->travelTo('2027-03-03 08:00');
        $prices = ['29,31', '29.31', '17,35', '17.35', '6,47', '6.47', '18,45', '18.45', '738'];
        foreach (self::SEES as $role) {
            $this->switchTo($role);
            foreach ([...$this->pages($first), ...$this->pages($second), ...in_array($role, self::RUNS, true) ? array_diff($this->forms($second), [route('schedule.excel', $this->project->id)]) : []] as $url) {
                $page = preg_replace('/(left|width):[\d.]+%/', '', self::withoutMarks($this->get($url)->assertOk()->getContent()));
                foreach ($prices as $price) {
                    $this->assertStringNotContainsString($price, $page, "{$url} for {$role}");
                }
            }
        }
        $path = $this->tempFile();
        file_put_contents($path, $this->switchTo('manager')->get(route('schedule.excel', $this->project->id))->assertOk()->streamedContent());
        foreach (IOFactory::load($path)->getAllSheets() as $sheet) {
            foreach (array_merge(...$sheet->toArray(null, false, false)) as $value) {
                $this->assertNotContains((string) $value, $prices);
            }
        }
        $texts = [...Notice::all()->map(fn (Notice $notice) => $notice->data['text']), ...LogEntry::where('text', 'like', '%rafik%')->pluck('text')];
        $this->assertGreaterThan(5, count($texts));
        foreach ($texts as $text) {
            $this->assertDoesNotMatchRegularExpression('/29[,.]31|17[,.]35|6[,.]47|18[,.]45|738/', $text);
        }
    }

    /** What a person has typed is shown as it is and never becomes a part of the page. */
    public function test_what_is_typed_stays_a_text(): void
    {
        $bad = '<script>alert(1)</script>"\'><img src=x>';
        $task = $this->inForce($this->work('5', '100', more: ['name' => $bad]), '100', '2027-03-01', '2027-03-06', ['title' => $bad, 'executor' => $bad, 'resource' => $bad]);
        $this->change($task, ['ends_on' => '2027-03-08']);
        $this->travelTo('2027-03-03 08:00');
        foreach ([...$this->pages($task), ...array_diff($this->forms($task), [route('schedule.excel', $this->project->id)]), route('projects.show', $this->project->id), route('notices'), route('control')] as $url) {
            $page = $this->switchTo('manager')->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert', $page, $url);
            $this->assertStringNotContainsString('<img src=x', $page, $url);
        }
        $file = new UploadedFile(tap($this->tempFile(), fn ($path) => file_put_contents($path, '<?php echo 1;')), 'qrafik.xlsx', null, null, true);
        $this->post(route('schedule.load', $this->project->id), ['file' => $file])->assertSessionHasErrors('file');
    }
}
