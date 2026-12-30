<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\Task;
use App\Support\Control\Mark;
use App\Support\Control\Score;
use App\Support\Notices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** Tasks, from the manager's order to the foreman's answer. */
class TasksTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function move(Task $task, string $action, string $who = 'foreman', ?string $answer = null)
    {
        return $this->switchTo($who)->post(route('tasks.move', $task->id), ['action' => $action, 'answer' => $answer]);
    }

    public function test_the_manager_gives_a_task_and_the_foreman_does_it(): void
    {
        $task = $this->task(more: ['comment' => 'Açar anbardadır']);
        $this->assertSame('new', $task->status);
        $this->switchTo('foreman')->get(route('tasks'))->assertSeeInOrder(['Mənə verilən', 'Dam örtüyünü yoxla', 'Yeni', 'Başqa əməkdaşlara verilən'])->assertDontSee('Yeni tapşırıq');
        $this->get(route('tasks.show', $task->id))->assertSee('Açar anbardadır')->assertSee('İşə başladım')->assertSee('İşi bitirdim')->assertDontSee('Düzəliş et');
        $this->move($task, 'start')->assertRedirect(route('tasks.show', $task->id));
        $this->get(route('tasks.show', $task->id))->assertSee('İcrada')->assertDontSee('İşə başladım')->assertSee('İşi bitirdim');
        $this->move($task, 'done', answer: 'İki vərəq dəyişdirildi');
        $task->refresh();
        $this->assertSame(['done', true, 'İki vərəq dəyişdirildi'], [$task->status, $task->done_at->isToday(), $task->answer]);
        $this->get(route('tasks.show', $task->id))->assertSee('Yerinə yetirilib')->assertSee('İki vərəq dəyişdirildi')->assertDontSee('İşi bitirdim');
        $this->switchTo('manager')->get(route('tasks'))->assertSeeInOrder(['Bağlanmış', 'Dam örtüyünü yoxla', 'Yerinə yetirilib']);
        $this->assertSame(1, LogEntry::where('text', 'like', 'Tapşırıq verildi: Dam örtüyünü yoxla. Foreman%')->count());
        $this->assertSame(1, LogEntry::where('text', 'Tapşırıq yerinə yetirildi: Dam örtüyünü yoxla')->count());
    }

    public function test_a_task_is_late_from_the_day_after_its_last_day(): void
    {
        $this->travelTo('2026-12-23 09:00');
        [$first, $second] = [$this->task(more: ['due_on' => '2026-12-23']), $this->task(more: ['due_on' => '2026-12-23', 'title' => 'Boyanı sifariş et'])];
        $this->travelTo('2026-12-23 23:50');
        $this->assertSame('new', $first->fresh()->state());
        $this->move($first, 'done');
        $this->travelTo('2026-12-24 00:10');
        $this->assertSame(['done', 'late'], [$first->fresh()->state(), $second->fresh()->state()]);
        $this->switchTo('foreman')->get(route('tasks'))->assertSeeInOrder(['Boyanı sifariş et', 'Vaxtı keçib']);
        $this->get(route('projects.show', $this->project->id))->assertSee('1 vaxtı keçib');
        $this->move($second, 'done');
        $score = Score::of([$this->people['foreman']->id], '2026-12-23', '2026-12-23')[$this->people['foreman']->id];
        $this->assertSame([[$first->id, ''], [$second->id, '1 gün gec görülüb']], array_map(fn (Mark $mark) => [$mark->id, $mark->why], $score->marks));
    }

    public function test_only_people_who_work_in_the_project_can_be_chosen(): void
    {
        $this->people['stranger'] = $this->person('stranger', [\App\Support\Role::Foreman]);
        $this->people['foreman']->forceFill(['is_active' => false])->save();
        $page = $this->switchTo('manager')->get(route('tasks.create', $this->project->id))->assertOk();
        foreach (['Stranger', 'Admin,', 'Customer,', 'Foreman,'] as $name) {
            $page->assertDontSee($name);
        }
        $page->assertSee('Director, Şirkət rəhbəri')->assertSee('Buyer, Satınalma mütəxəssisi');
        foreach (['stranger', 'admin', 'customer', 'foreman'] as $who) {
            $this->post(route('tasks.create', $this->project->id), $this->taskForm($who))->assertSessionHasErrors(['assignee_id' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.']);
        }
        $other = $this->makeProject('Bağça');
        $this->post(route('tasks.create', $this->project->id), $this->taskForm('buyer', ['site_id' => $other->sites()->value('id')]))->assertSessionHasErrors('site_id');
        $this->post(route('tasks.create', $this->project->id), ['form_key' => $this->key()])->assertSessionHasErrors(['title' => 'Nə etmək lazımdır? Yazın.', 'assignee_id' => 'Kim edəcək? Əməkdaşı seçin.', 'due_on' => 'Son tarixi yazın.']);
        $this->assertSame(0, Task::count());
        // The director sees every project without being in its team.
        $this->project->members()->detach($this->people['director']);
        $this->post(route('tasks.create', $this->project->id), $this->taskForm('director'))->assertSessionHasNoErrors();
    }

    public function test_the_last_day_is_not_set_in_the_past(): void
    {
        $this->travelTo('2026-12-23 09:00');
        $refusal = ['due_on' => 'Son tarix bugündən əvvəl ola bilməz.'];
        $this->switchTo('manager')->post(route('tasks.create', $this->project->id), $this->taskForm(more: ['due_on' => '2026-12-22']))->assertSessionHasErrors($refusal);
        $task = $this->task(more: ['due_on' => '2026-12-24']);
        $this->travelTo('2026-12-28 09:00');
        $save = fn (array $more) => $this->switchTo('manager')->put(route('tasks.edit', $task->id), [...$this->taskForm(more: ['due_on' => '2026-12-24', ...$more]), 'version' => $this->versionOf(route('tasks.edit', $task->id))]);
        $save(['title' => 'Damı təmir et'])->assertSessionHasNoErrors();
        $save(['due_on' => '2026-12-26'])->assertSessionHasErrors($refusal);
        $save(['due_on' => '2026-12-30'])->assertSessionHasNoErrors();
        $this->assertSame(['Dam örtüyünü yoxla', '30.12.2026', 'new'], [$task->refresh()->title, $task->due_on->format('d.m.Y'), $task->state()]);
    }

    /** The one who had it is late with it, whoever gets it now is not. */
    public function test_whoever_takes_over_a_late_task_gets_a_new_day(): void
    {
        $this->travelTo('2026-12-23 09:00');
        $task = $this->task(more: ['due_on' => '2026-12-24']);
        $this->travelTo('2026-12-28 09:00');
        $page = route('tasks.edit', $task->id);
        $form = fn (string $who, string $day, array $more = []) => [...$this->taskForm($who, ['due_on' => $day, ...$more]), 'version' => $this->switchTo('manager')->versionOf($page)];
        $now = fn () => [$task->refresh()->assignee_id, $task->due_on->format('Y-m-d')];
        // With the same person the day stays, whatever else is put right.
        $this->put($page, $form('foreman', '2026-12-24', ['title' => 'Damı təmir et']))->assertSessionHasNoErrors();
        $said = 'Son tarix keçib. Yeni əməkdaş üçün yeni tarix yazın.';
        $this->put($page, $form('storekeeper', '2026-12-24'))->assertSessionHasErrors(['due_on' => $said]);
        $this->put($page, $form('storekeeper', '2026-12-27'))->assertSessionHasErrors(['due_on' => 'Son tarix bugündən əvvəl ola bilməz.']);
        $this->assertSame([$this->people['foreman']->id, '2026-12-24'], $now());
        // It is said at the day, and what was typed stays.
        $typed = $form('storekeeper', '2026-12-24', ['title' => 'Damı yoxla', 'comment' => 'Açar anbardadır']);
        $html = $this->followingRedirects()->from($page)->put($page, $typed)->assertOk()->getContent();
        $this->assertStringContainsString($said, str($html)->after('name="due_on"')->before('</div>'));
        foreach (['value="Damı yoxla"', 'value="2026-12-24"', '>Açar anbardadır</textarea>', "<option value=\"{$this->people['storekeeper']->id}\" selected"] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }
        $this->put($page, [...$typed, 'due_on' => '2026-12-28'])->assertSessionHasNoErrors();
        $this->assertSame([$this->people['storekeeper']->id, '2026-12-28'], $now());
    }

    public function test_the_same_form_sent_twice_gives_one_task(): void
    {
        $form = $this->taskForm();
        $this->switchTo('manager')->post(route('tasks.create', $this->project->id), $form)->assertSessionHas('success', 'Tapşırıq verildi: Foreman.');
        $this->post(route('tasks.create', $this->project->id), $form)->assertSessionHas('warning')->assertRedirect(route('tasks.show', Task::sole()->id));
        $this->move(Task::sole(), 'done', answer: 'Hazırdır');
        $this->move(Task::sole(), 'done', answer: 'Hazırdır')->assertSessionHas('success', 'Tapşırıq yerinə yetirildi.')->assertSessionMissing('warning');
        $this->move(Task::sole(), 'done', answer: 'Başqa söz')->assertSessionHasNoErrors();
        $this->assertSame('Hazırdır', Task::sole()->answer);
        $this->assertSame(1, LogEntry::where('text', 'like', 'Tapşırıq yerinə yetirildi%')->count());
    }

    public function test_the_answer_of_the_second_one_is_not_lost_without_a_word(): void
    {
        // Both have the task open. The manager closes it, then the foreman writes what was done.
        $task = $this->task();
        $this->move($task, 'done', 'manager')->assertSessionHas('success', 'Tapşırıq yerinə yetirildi.');
        $this->move($task, 'done', answer: 'İki vərəq <çatmır>, sifariş verin')->assertSessionMissing('success')->assertRedirect(route('tasks.show', $task->id));
        $this->get(route('tasks.show', $task->id))->assertSee('Bu tapşırıq artıq bağlanıb, cavabınız yazılmadı: “İki vərəq <çatmır>, sifariş verin”');
        $this->assertNull($task->fresh()->answer);
    }

    public function test_another_day_or_other_words_are_told_again(): void
    {
        $this->travelTo('2026-12-23 09:00');
        $task = $this->task(more: ['due_on' => '2026-12-30']);
        $save = fn (array $more, ?Task $other = null) => $this->switchTo('manager')->put($page = route('tasks.edit', $other ?? $task), [...$this->taskForm(more: $more), 'version' => $this->versionOf($page)])->assertSessionHasNoErrors();
        $this->switchTo('foreman')->get(route('tasks.show', $task->id));
        $this->assertSame(0, Notices::unread($this->people['foreman']));

        $save(['due_on' => '2026-12-24']);
        $this->assertSame(1, Notices::unread($this->people['foreman']));
        $this->switchTo('foreman')->get(route('notices'))->assertSee('Dam örtüyünü yoxla. Yeni son tarix: 24.12.2026')->assertDontSee('30.12.2026');
        $save(['due_on' => '2026-12-24', 'title' => 'Damı təmir et']);
        $this->switchTo('foreman')->get(route('notices'))->assertSee('Damı təmir et. Son tarix: 24.12.2026')->assertDontSee('Dam örtüyünü yoxla');
        // Where neither has changed, nobody is called.
        $this->post(route('notices.read'));
        $save(['due_on' => '2026-12-24', 'title' => 'Damı təmir et', 'comment' => 'Açar anbardadır']);
        $this->assertSame(0, Notices::unread($this->people['foreman']));

        // Whoever moves the day of a task of their own knows it, and finds no other day in the list.
        $own = $this->taskForm('manager', ['due_on' => '2026-12-28']);
        $this->switchTo('director')->post(route('tasks.create', $this->project->id), $own)->assertSessionHasNoErrors();
        $task = Task::where('form_key', $own['form_key'])->sole();
        $this->switchTo('manager')->get(route('tasks.show', $task->id));
        $save(['due_on' => '2026-12-29', 'assignee_id' => $this->people['manager']->id], $task);
        $this->assertSame(0, Notices::unread($this->people['manager']));
        $this->get(route('notices'))->assertSee('29.12.2026')->assertDontSee('28.12.2026');
    }

    public function test_others_look_but_do_not_touch(): void
    {
        $task = $this->task();
        foreach (['estimator', 'buyer', 'storekeeper', 'finance'] as $who) {
            $this->switchTo($who)->get(route('tasks.show', $task->id))->assertOk()->assertDontSee('İşi bitirdim')->assertDontSee('Ləğv et');
            $this->move($task, 'done', $who)->assertForbidden();
        }
        $this->switchTo('foreman');
        $this->put(route('tasks.edit', $task->id), $this->taskForm())->assertForbidden();
        $this->post(route('tasks.cancel', $task->id), ['reason' => 'x'])->assertForbidden();
        $this->assertSame('new', $task->fresh()->status);
        // The manager may say it for a foreman who has no telephone at hand.
        $this->switchTo('manager')->get(route('tasks.show', $task->id))->assertSee('İş görülüb')->assertDontSee('İşi bitirdim')->assertDontSee('İşə başladım');
        $this->move($task, 'done', 'manager')->assertSessionHasNoErrors();
        $this->assertSame('done', $task->fresh()->status);
    }

    public function test_a_task_given_to_someone_else_leaves_the_first_one(): void
    {
        $task = $this->task();
        $this->move($task, 'start');
        $this->switchTo('manager')->put(route('tasks.edit', $task->id), [...$this->taskForm('storekeeper'), 'version' => $this->versionOf(route('tasks.edit', $task->id))])->assertSessionHasNoErrors();
        $this->assertSame([$this->people['storekeeper']->id, 'new'], [$task->refresh()->assignee_id, $task->status]);
        $this->assertSame([0, 1], [Notices::unread($this->people['foreman']), Notices::unread($this->people['storekeeper'])]);
        $this->move($task, 'done')->assertForbidden();
        $this->switchTo('foreman')->get(route('tasks'))->assertSeeInOrder(['Sizə verilən açıq tapşırıq yoxdur', 'Dam örtüyünü yoxla', 'Storekeeper']);
    }

    /** Given to somebody else in the very moment when the former one says that it is done. */
    public function test_the_former_one_does_not_finish_what_is_somebody_elses_now(): void
    {
        $task = $this->task();
        foreach (['start', 'done'] as $action) {
            $this->switchTo('foreman');
            $this->meanwhile(fn () => Task::whereKey($task->id)->update(['assignee_id' => $this->people['storekeeper']->id]));
            $this->post(route('tasks.move', $task->id), ['action' => $action])->assertSessionHasErrors(['project' => 'Bu tapşırıq artıq başqa əməkdaşa verilib.']);
        }
        $this->assertSame('new', $task->fresh()->status);
    }

    /** Opened again and done again since the page was opened: the new answer does not get lost. */
    public function test_an_old_page_does_not_take_back_a_new_answer(): void
    {
        $task = $this->task();
        $this->move($task, 'done', answer: 'Bitdi');
        $old = $this->reason('Qapı bağlanmır', $task);
        $this->switchTo('director')->post(route('tasks.reopen', $task->id), $this->reason('Boya qalıb', $task))->assertSessionHasNoErrors();
        $this->move($task, 'done', answer: 'İndi hamısı bitdi');
        $this->switchTo('manager')->post(route('tasks.reopen', $task->id), $old)->assertSessionHasErrorsIn('ac', 'reason');
        $this->assertSame(['done', 'İndi hamısı bitdi'], [$task->fresh()->status, $task->fresh()->answer]);
        // Nor is a task cancelled that has become another one.
        $other = $this->task(more: ['title' => 'Qapını düzəlt']);
        $old = $this->reason('Lazım deyil', $other);
        $this->move($other, 'start');
        $this->switchTo('manager')->post(route('tasks.cancel', $other->id), $old)->assertSessionHasErrorsIn('legv', 'reason');
        $this->assertSame('working', $other->fresh()->status);
    }

    /** What the question under this task sends, as it looks to the manager now. */
    private function reason(string $reason, Task $task): array
    {
        return ['reason' => $reason, 'version' => $this->switchTo('manager')->versionOf(route('tasks.show', $task->id))];
    }

    public function test_cancelling_and_opening_again_need_a_reason(): void
    {
        [$first, $second] = [$this->task(), $this->task(more: ['title' => 'Qapını düzəlt'])];
        $this->switchTo('manager')->post(route('tasks.cancel', $first->id))->assertSessionHasErrorsIn('legv', ['reason' => 'Səbəbi yazın.']);
        $this->post(route('tasks.cancel', $first->id), $this->reason('Artıq lazım deyil', $first))->assertSessionHasNoErrors();
        $this->get(route('tasks.show', $first->id))->assertSee('Səbəb: Artıq lazım deyil')->assertDontSee('Yenidən aç')->assertDontSee('Düzəliş et');
        // What is closed does not change any more.
        $this->move($first, 'done')->assertSessionHasErrors(['project' => 'Bu tapşırıq ləğv edilib.']);
        $this->move($first, 'start')->assertSessionHasErrors('project');
        $this->switchTo('manager')->post(route('tasks.cancel', $first->id), ['reason' => 'x'])->assertSessionHasErrors('project');
        $this->get(route('tasks.edit', $first->id))->assertRedirect(route('tasks.show', $first->id));

        $this->move($second, 'done', answer: 'Bitdi');
        $this->assertSame(0, Notices::unread($this->people['foreman']));
        $this->switchTo('manager')->post(route('tasks.reopen', $second->id))->assertSessionHasErrorsIn('ac', 'reason');
        $this->post(route('tasks.reopen', $second->id), $this->reason('Qapı bağlanmır', $second))->assertSessionHasNoErrors();
        $second->refresh();
        $this->assertSame(['new', null, null], [$second->status, $second->done_at, $second->answer]);
        $this->switchTo('foreman')->get(route('notices'))->assertSee('Yenidən açılıb: Qapı bağlanmır');
        $this->switchTo('manager')->post(route('tasks.reopen', $second->id), ['reason' => 'x'])->assertSessionHasErrors('project');
    }

    public function test_a_task_that_was_opened_again_says_why_to_everybody(): void
    {
        $task = $this->task();
        $reads = fn (string $who, string $words) => str_contains($this->switchTo($who)->get(route('tasks.show', $task->id))->assertOk()->getContent(), $words);
        foreach (['Qapı bağlanmır', 'Açar yoxdur'] as $reason) {
            $this->move($task, 'done', answer: 'Bitdi')->assertSessionHasNoErrors();
            $this->assertFalse($reads('manager', 'Yenidən açılıb'), 'the reason is over once the work has been done');
            $form = $this->reason($reason, $task);
            $this->post(route('tasks.reopen', $task->id), $form)->assertSessionHasNoErrors();
            $this->assertSame([true, true, true], array_map(fn (string $who) => $reads($who, "Yenidən açılıb. Səbəb: {$reason}"), ['foreman', 'manager', 'estimator']));
        }
        // A task that is cancelled has a reason of its own.
        $form = $this->reason('Artıq lazım deyil', $task);
        $this->post(route('tasks.cancel', $task->id), $form)->assertSessionHasNoErrors();
        $this->assertSame([true, false], [$reads('foreman', 'Ləğv edilib. Səbəb: Artıq lazım deyil'), $reads('foreman', 'Yenidən açılıb')]);
    }

    public function test_an_old_page_does_not_overwrite_a_colleague(): void
    {
        $task = $this->task();
        $version = $this->switchTo('manager')->versionOf(route('tasks.edit', $task->id));
        $this->switchTo('director')->put(route('tasks.edit', $task->id), [...$this->taskForm(more: ['title' => 'Rəhbərin sözü']), 'version' => $this->versionOf(route('tasks.edit', $task->id))])->assertSessionHasNoErrors();
        $this->switchTo('manager')->from(route('tasks.edit', $task->id))->followingRedirects()->put(route('tasks.edit', $task->id), [...$this->taskForm(more: ['title' => 'Köhnə səhifə']), 'version' => $version])
            ->assertSee('başqa əməkdaş bu məlumatı dəyişib')->assertSee('Köhnə səhifə');
        $this->assertSame('Rəhbərin sözü', $task->fresh()->title);
    }

    public function test_in_a_closed_project_tasks_are_only_read(): void
    {
        $this->travelTo('2026-12-23 09:00');
        [$task, $form] = [$this->task(more: ['due_on' => '2026-12-23']), $this->taskForm()];
        $this->project->update(['status' => 'closed']);
        $this->travelTo('2026-12-30 09:00');
        $this->switchTo('manager')->get(route('tasks'))->assertSeeInOrder(['Bağlanmış', 'Dam örtüyünü yoxla']);
        $this->get(route('tasks.show', $task->id))->assertOk()->assertDontSee('İşi bitirdim')->assertDontSee('Ləğv et');
        $this->get(route('tasks.choose'))->assertSee('Açıq layihə yoxdur');
        foreach ([['get', route('tasks.create', $this->project->id)], ['post', route('tasks.create', $this->project->id)], ['get', route('tasks.edit', $task->id)], ['put', route('tasks.edit', $task->id)], ['post', route('tasks.move', $task->id)], ['post', route('tasks.cancel', $task->id)], ['post', route('tasks.reopen', $task->id)]] as [$method, $url]) {
            $this->{$method}($url, [...$form, 'action' => 'done', 'reason' => 'x'])->assertRedirect(route('projects.show', $this->project->id));
        }
        $this->assertSame([1, 'new', 0], [Task::count(), $task->fresh()->status, Task::late()->count()]);
    }

    public function test_the_list_can_show_one_project(): void
    {
        $this->task();
        $other = $this->makeProject('Bağça');
        $other->members()->attach([$this->people['manager']->id, $this->people['foreman']->id]);
        $this->post(route('tasks.create', $other->id), $this->taskForm(more: ['title' => 'Hasarı boya', 'site_id' => $other->sites()->value('id')]))->assertSessionHasNoErrors();
        $this->get(route('tasks'))->assertSee('Dam örtüyünü yoxla')->assertSee('Hasarı boya');
        $this->get(route('tasks', ['layihe' => $other->id]))->assertDontSee('Dam örtüyünü yoxla')->assertSee('Hasarı boya')->assertSee(route('tasks.create', $other->id));
        // With one project there is nothing to choose from.
        $this->get(route('tasks.choose'))->assertSee('Hansı layihə üzrə?');
        $other->members()->detach($this->people['manager']);
        $this->switchTo('manager')->get(route('tasks.choose'))->assertRedirect(route('tasks.create', $this->project->id));
        $this->get(route('tasks', ['layihe' => $other->id]))->assertDontSee('Hasarı boya')->assertDontSee('Bağça');
    }
}
