<?php

namespace Tests;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Models\StockReserve;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Warning;
use App\Support\Schedule\Warnings;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\Kept;
use App\Support\Supply\Reserves;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;

/** A project a week before its works begin: its schedule, and what the people are told about it. */
trait ChecksSchedule
{
    use BuildsProject, MakesWorkbook;

    /** A Monday. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-22 09:00');
        $this->buildProject();
        // What goes wrong while the warnings are written must not stay unnoticed here.
        Exceptions::fake();
    }

    protected function tearDown(): void
    {
        try {
            Exceptions::throwFirstReported();
        } finally {
            parent::tearDown();
        }
    }

    /** Purchases, one order and one work count only what they ask about. Whatever has been tried here, they must say the same as the whole schedule. */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();
        $tell = fn (WorkMaterial $need) => [$need->row->id, $need->work->task->id, $need->day, $need->buyBy(), (string) $need->missing, (string) $need->needed, (string) $need->own, (string) $need->here, (string) $need->asked, $need->state(), $need->orders];
        $say = fn (?Warning $warning) => $warning ? [$warning->key, $warning->title, $warning->risk, $warning->day, $warning->mark, $warning->isProblem] : null;
        foreach (Project::all() as $project) {
            $schedule = new Schedule($project);
            [$needs, $all] = [$schedule->materials(), $schedule->toBuy()];
            foreach ($needs->map(fn (WorkMaterial $need) => $need->item())->unique(fn (EstimateLine|ExtraMaterial $item) => $item->ref()) as $item) {
                $this->assertEquals(array_map($tell, $all[$item->ref()] ?? []), array_map($tell, Schedule::firstNeeds($project, collect([$item]))[$item->ref()] ?? []), $item->code());
                if ($project->shares($item)) {
                    $lacks = $needs->filter(fn (WorkMaterial $need) => in_array($item->ref(), $need->refs, true))->groupBy(fn (WorkMaterial $need) => $need->building())
                        ->map(fn (Collection $own) => qty($own->reduce(fn (BigDecimal $sum, WorkMaterial $need) => $sum->plus($need->needed)->minus($need->own), BigDecimal::zero())));
                    $queue = Reserves::queue($project, $item, Kept::ofItem($item, $project->id))->filter(fn (object $row) => $row->first !== null);
                    $this->assertEquals($lacks->sortKeys()->all(), $queue->mapWithKeys(fn (object $row) => [$row->site->id => qty($row->lacks)])->sortKeys()->all(), $item->code());
                }
            }
            foreach ($needs->groupBy(fn (WorkMaterial $need) => $need->work->task->id) as $id => $own) {
                $found = $schedule->needsOf($own->map(fn (WorkMaterial $need) => $need->item()))->filter(fn (WorkMaterial $need) => $need->work->task->id === $id)->values();
                $this->assertEquals($own->map($tell), $found->map($tell));
            }
            $wrong = Warnings::of($project, $schedule)->reserves();
            foreach (StockReserve::with(StockReserve::ITEM)->where('project_id', $project->id)->where('is_claim', false)->get()->map(fn (StockReserve $row) => $row->item())->unique(fn (EstimateLine|ExtraMaterial $item) => $item->ref()) as $item) {
                $needs = Reserves::queue($project, $item, Kept::ofItem($item, $project->id))->flatMap(fn (object $row) => $row->needs);
                $this->assertEquals($say($wrong->get($item->ref())), $say(Warnings::ofReserve($project, $item->ref(), $needs)), $item->code());
            }
            $warnings = Warnings::of($project, $schedule)->deliveries()->keyBy(fn (Warning $warning) => $warning->order->id);
            foreach (PurchaseOrder::with(['project', 'supplier', ...array_map(fn (string $name) => "lines.requestLine.{$name}", MaterialRequestLine::ITEM)])->where('project_id', $project->id)->get() as $order) {
                $this->assertEquals($say($warnings[$order->id] ?? null), $say(Warnings::ofOrder($order)), $order->title());
            }
        }
    }

    /** A line of the estimate without any material. */
    protected function work(string $seq, string $quantity, string $site = 'B01', array $more = [], ?Project $project = null): EstimateLine
    {
        return $this->line($seq, $quantity, $site, ['kind' => 'work', ...$more], $project);
    }

    protected function page(string $route, mixed $parameters, string $who = 'manager'): string
    {
        $answer = $this->switchTo($who)->get(route($route, $parameters));
        Exceptions::throwFirstReported();

        return $this->said($answer->assertOk());
    }

    protected function schedule(string $view = 'siyahi', string $who = 'manager', array $more = []): string
    {
        return $this->page('schedule', [$this->project->id, 'gorunus' => $view, ...$more], $who);
    }

    /** @param list<string> $texts */
    protected function assertSays(array $texts, string $page): void
    {
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $page);
        }
    }

    /** What the person sees about the schedule after opening the first page of the day, by kind. What has been read is marked. */
    protected function told(string $who): array
    {
        $this->switchTo($who)->get(route('home'));

        return Notice::where('notifiable_id', $this->people[$who]->id)->whereIn('type', ['work_start', 'work_late', 'work_material', 'purchase', 'delivery', 'reserve'])->orderBy('type')->orderBy('subject')->get()
            ->map(fn (Notice $notice) => $notice->type.($notice->read_at ? ' (oxunub)' : '').': '.str_replace("\u{00A0}", ' ', $notice->data['text']))->all();
    }

    /** Everything that this person was told is read now. */
    protected function reads(string $who): void
    {
        Notice::where('notifiable_id', $this->people[$who]->id)->update(['read_at' => now()]);
    }

    /** Opens the form of the work and sends it with something else in it. */
    protected function change(ScheduleTask $task, array $more = [], string $who = 'manager'): TestResponse
    {
        $task->refresh();
        $version = $this->switchTo($who)->versionOf($url = route('schedule.edit', $task->id));

        return $this->put($url, [
            ...$this->scheduleForm($task->line()->sole(), box($task->wanted('quantity')), $task->wanted('starts_on')->format('Y-m-d'), $task->wanted('ends_on')->format('Y-m-d')),
            'title' => $task->title, 'responsible_id' => $task->responsible_id, 'version' => $version, ...$more,
        ]);
    }

    /** What a button on the page of a work was pressed with: the work as the person has seen it. @param string $form "cixar", "bitib" or "material5" */
    protected function markOf(ScheduleTask $task, string $form, string $who = 'manager'): ?string
    {
        preg_match('/id="'.$form.'".*?name="version" value="(\w+)"/s', $this->switchTo($who)->get(route('schedule.show', $task->id))->getContent(), $found);

        return $found[1] ?? null;
    }

    /** Opens the form of a material of this work and sends it. */
    protected function putMaterial(ScheduleTask $task, EstimateLine|ExtraMaterial $item, array $more = [], string $who = 'manager'): TestResponse
    {
        $version = $this->switchTo($who)->versionOf(route('schedule.material', [$task->id, 'movqe' => $item->ref()]));

        return $this->post(route('schedule.material', $task->id), ['movqe' => $item->ref(), 'version' => $version, ...$more]);
    }

    protected function leave(ScheduleTask $task, string $who = 'manager'): TestResponse
    {
        $mark = $this->markOf($task, 'cixar', $who);

        return $this->post(route('schedule.leave', $task->id), ['version' => $mark]);
    }

    /** "İş bitib": no more will be done than is done. */
    protected function closeWork(ScheduleTask $task, string $reason = 'Qalanı lazım deyil', string $who = 'manager'): TestResponse
    {
        $mark = $this->markOf($task, 'bitib', $who);

        return $this->post(route('schedule.finish', $task->id), ['reason' => $reason, 'form_key' => $this->key(), 'version' => $mark]);
    }

    protected function dropMaterial(ScheduleTask $task, ScheduleMaterial $row, string $who = 'manager'): TestResponse
    {
        $mark = $this->markOf($task, "material{$row->id}", $who);

        return $this->delete(route('schedule.material.drop', [$task->id, $row->id]), ['version' => $mark]);
    }

    /** @return array{?string, ?string} the first and the last day. @param string $which "", "first_" or "new_" */
    protected function days(ScheduleTask $task, string $which = ''): array
    {
        $task->refresh();

        return [$task->{"{$which}starts_on"}?->format('d.m'), $task->{"{$which}ends_on"}?->format('d.m')];
    }
}
