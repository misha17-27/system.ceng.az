<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\Task;
use App\Support\Control\Cabinet;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** Who may do what in step 6, straight from the table in docs/TZ.md. */
class ViewingRightsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private const ROLES = ['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'];

    private const WORKS = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];

    private const GIVES = ['director', 'manager'];

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $this->task = $this->task();
    }

    public function test_pages_open_only_for_the_roles_in_the_table(): void
    {
        [$id, $task, $person] = [$this->project->id, $this->task->id, $this->people['foreman']->id];
        $pages = [
            [route('tasks'), self::WORKS], [route('tasks.show', $task), self::WORKS], [route('tasks.score'), self::WORKS], [route('notices'), [...self::WORKS, 'customer']],
            [route('tasks.create', $id), self::GIVES], [route('tasks.edit', $task), self::GIVES], [route('control'), self::GIVES], [route('control.show', $person), self::GIVES],
            [route('panel'), ['director']], [route('panel.show', [$id, 'borc']), ['director']],
            [route('cabinet.show', $id), ['director', 'manager', 'customer']], [route('cabinet'), ['director', 'manager', 'customer']], [route('cabinet.files', $id), self::GIVES],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($pages as [$url, $allowed]) {
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $this->get($url)->getStatusCode(), "{$url} for {$role}");
            }
        }
        // With one project it is not asked which.
        $this->switchTo('manager')->get(route('tasks.choose'))->assertRedirect(route('tasks.create', $id));
        $this->switchTo('foreman')->get(route('tasks.choose'))->assertForbidden();
    }

    public function test_actions_are_open_only_to_the_roles_in_the_table(): void
    {
        [$id, $task] = [$this->project->id, $this->task->id];
        $actions = [
            ['post', route('tasks.create', $id), self::GIVES], ['put', route('tasks.edit', $task), self::GIVES], ['post', route('tasks.reopen', $task), self::GIVES], ['post', route('tasks.cancel', $task), self::GIVES],
            ['post', route('tasks.move', $task), [...self::GIVES, 'foreman']], ['post', route('notices.read'), [...self::WORKS, 'customer']],
            ['post', route('cabinet.photos', $id), ['manager']], ['post', route('cabinet.upload', $id), ['manager']], ['post', route('cabinet.open', [$id, 1]), ['manager']], ['delete', route('cabinet.drop', [$id, 1]), ['manager']],
            ['post', route('cabinet.sections', $id), ['manager']], ['post', route('cabinet.shown', $id), ['manager']], ['post', route('cabinet.note', [$id, 1]), ['manager']],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($actions as [$method, $url, $allowed]) {
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
        }
        $this->assertSame('new', $this->task->fresh()->status);
    }

    public function test_other_project_does_not_exist(): void
    {
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director));
        [$id, $task, $notice] = [$this->project->id, $this->task->id, Notice::sole()->id];
        $this->switchTo($stranger);
        foreach ([
            ['get', route('tasks.show', $task)], ['post', route('tasks.move', $task)], ['get', route('tasks.edit', $task)], ['put', route('tasks.edit', $task)], ['post', route('tasks.cancel', $task)], ['post', route('tasks.reopen', $task)],
            ['get', route('tasks.create', $id)], ['post', route('tasks.create', $id)], ['get', route('control.show', $this->people['foreman']->id)], ['get', route('notices.open', $notice)],
            ['get', route('cabinet.show', $id)], ['get', route('cabinet.files', $id)], ['post', route('cabinet.photos', $id)], ['post', route('cabinet.upload', $id)], ['post', route('cabinet.open', [$id, 1])], ['delete', route('cabinet.drop', [$id, 1])],
            ['post', route('cabinet.sections', $id)], ['post', route('cabinet.shown', $id)], ['post', route('cabinet.note', [$id, 1])], ...array_map(fn (string $page) => ['get', route($page, $id)], array_values(Cabinet::PAGES)),
        ] as [$method, $url]) {
            $this->assertSame(404, $this->{$method}($url)->getStatusCode(), "{$method} {$url}");
        }
        foreach (['tasks', 'tasks.score', 'control', 'notices', 'cabinet'] as $name) {
            $this->get(route($name))->assertOk()->assertDontSee('Dam örtüyünü yoxla')->assertDontSee('Məktəb');
        }
        $this->assertSame('new', $this->task->fresh()->status);
    }

    public function test_what_people_type_is_shown_as_text(): void
    {
        $evil = '<script>alert(1)</script>';
        $task = $this->task(more: ['title' => "Bax {$evil}", 'comment' => $evil]);
        $this->switchTo('foreman');
        foreach ([route('tasks'), route('tasks.show', $task->id), route('notices')] as $url) {
            $this->get($url)->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        }
        $this->post(route('tasks.move', $task->id), ['action' => 'done', 'answer' => $evil])->assertSessionHasNoErrors();
        $this->get(route('tasks.show', $task->id))->assertDontSee($evil, false);
        $this->post(route('tasks.move', $task->id), ['action' => 'delete'])->assertSessionHasErrors('action');
        // The score names what was done, and the period stays in the field as it was typed.
        $period = ['bas' => today()->format('Y-m-d'), 'son' => $task->due_on->format('Y-m-d')];
        foreach ([['foreman', route('tasks.score', $period)], ['manager', route('control.show', [$this->people['foreman']->id, ...$period])]] as [$who, $url]) {
            $this->switchTo($who)->get($url)->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        }
        $this->get(route('tasks.score', ['bas' => $evil]))->assertOk()->assertDontSee($evil, false);
    }
}
