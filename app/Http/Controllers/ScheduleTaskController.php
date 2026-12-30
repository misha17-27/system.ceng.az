<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Http\Controllers\Concerns\PicksWorks;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Rules\Amount;
use App\Support\Control\Tasks;
use App\Support\Schedule\PlannedWork;
use App\Support\Schedule\Planning;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** One work of the schedule: its plan and how it goes, what has to end before it, and what it needs on the site. */
class ScheduleTaskController extends Controller
{
    use PicksItems, PicksWorks;

    /** How many works are offered at a time when a previous one is chosen. */
    private const OFFERED_WORKS = 50;

    /** The longest term that is asked for, in working days. */
    private const TERM = 'integer|min:0|max:300';

    public function __construct(private Planning $planning) {}

    /** @param bool $changes whether the work is about to change: what has left the schedule and what belongs to a closed project does not */
    private function find(Request $request, int $id, bool $changes = false): ScheduleTask
    {
        $task = ScheduleTask::visibleTo($request->user())->with(['project', 'line.site', 'line.estimate', 'responsible'])->findOrFail($id);
        if ($changes) {
            $this->mustBeOpen($task->project);
            if ($task->removed_in !== null) {
                throw new HttpResponseException(redirect()->route('schedule', $task->project_id)->with('warning', "Bu iş artıq qrafikdən çıxarılıb: {$task->title}."));
            }
        }

        return $task;
    }

    /** Whoever presses a button says yes to what the page showed. @return callable refuses if that has changed since then */
    private function unchanged(Request $request, Model $record): callable
    {
        return function () use ($request, $record) {
            if ($request->input('version') !== self::version($record->withoutRelations())) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən bu iş dəyişib. Heç nə edilmədi: baxın və lazımdırsa, düyməni yenidən basın.']);
            }
        };
    }

    /** The plan of a work, and how much of it is done. */
    private static function progress(ScheduleTask $task, ?PlannedWork $work): string
    {
        return seen([self::version($task->withoutRelations()), (string) $work?->done]);
    }

    public function show(Request $request, int $id)
    {
        $found = $this->find($request, $id);
        $schedule = new Schedule($found->project);
        // Whatever a new version has left out is still in the history.
        $task = $schedule->tasks->get($id) ?? $found;
        $work = $schedule->works->get($id);
        $open = $request->user()->editsSchedule() && ! $found->project->isClosed() && $task->removed_in === null;
        $materials = $task->materials()->with(ScheduleMaterial::ITEM)->get();
        $needs = $work?->isOpen() ? $schedule->needsOf($materials->toBase()->map(fn (ScheduleMaterial $row) => $row->item()))->filter(fn (WorkMaterial $need) => $need->work === $work)->keyBy('row.id') : collect();
        // What of the general material is kept for others this work does not get, although it lies in the store.
        $shared = $needs->map(fn (WorkMaterial $need) => $need->item())->filter(fn (EstimateLine|ExtraMaterial $item) => $found->project->shares($item))->map->ref()->values()->all();

        return view('schedule.show', [
            'task' => $task, 'work' => $work, 'project' => $found->project, 'schedule' => $schedule, 'edits' => $open, 'mark' => self::version($task->withoutRelations()), 'done' => self::progress($task, $work),
            'before' => $task->previous->map(fn (ScheduleTask $before) => $schedule->tasks->get($before->id))->filter(), 'after' => $schedule->tasks->filter(fn (ScheduleTask $other) => $other->previous->contains($id)),
            'materials' => $materials, 'needs' => $needs, 'kept' => $shared ? array_filter(Kept::of($found->project_id, Supply::amounts($found->project_id, $shared)), fn (Kept $kept) => $kept->total()->isPositive()) : [],
            'asks' => $request->user()->editsRequests() && ! $found->project->isClosed(),
            'history' => ScheduleVersion::with('user')->where('project_id', $found->project_id)->orderByDesc('number')->get()->toBase()
                ->map(fn (ScheduleVersion $version) => ['version' => $version, 'change' => collect($version->changes)->firstWhere('id', $id)])->whereNotNull('change')->values(),
        ]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $given = ($schedule = new Schedule($project))->distributed();
        $left = fn (EstimateLine $line) => BigDecimal::max($line->plan()->minus($given[$line->id] ?? 0), 0);
        if ($this->word($request, 'movqe') === '') {
            return $this->pickWork($request, $project, ['title' => 'Qrafikə iş əlavə et', 'intro' => 'İş smetanın hansı mövqeyidir? Üzərinə basın. Bir mövqeni bir neçə işə bölmək olar.', 'back' => route('schedule', $id), 'backText' => 'İş qrafiki'],
                fn (EstimateLine $line) => $left($line)->isPositive() ? 'qalıb: '.qty($left($line))." {$line->unit}" : 'hamısı qrafikdədir');
        }
        $line = $this->lineOf($project, $this->word($request, 'movqe'));

        return $this->form($schedule, (new ScheduleTask)->setRelation('line', $line), $left($line));
    }

    public function edit(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $given = ($schedule = new Schedule($task->project))->distributed($task);

        return $this->form($schedule, $task, BigDecimal::max($task->line->plan()->minus($given[$task->estimate_line_id] ?? 0), 0));
    }

    /** The line that somebody has chosen for a work. A new version of the estimate may have left it out in the meantime. */
    private function lineOf(Project $project, mixed $ref): EstimateLine
    {
        $gone = is_string($ref) && preg_match('/^[0-9]{1,15}$/', $ref) ? EstimateLine::whereNotNull('removed_in')->whereRelation('estimate', 'project_id', $project->id)->find((int) $ref) : null;
        if ($gone) {
            throw new HttpResponseException(redirect()->route('schedule.create', $project->id)->with('warning', "Bu mövqe smetanın yeni versiyasında yoxdur: {$gone->name}. Başqa mövqe seçin."));
        }

        return $this->workOf($project, $ref);
    }

    /** @param BigDecimal $left how much of the line can be given to this work */
    private function form(Schedule $schedule, ScheduleTask $task, BigDecimal $left)
    {
        return view('schedule.form', ['project' => $project = $schedule->project, 'task' => $task, 'line' => $task->line, 'left' => $left, 'done' => $schedule->line($task->line->id)->loose(), 'people' => Tasks::people($project, 'seesSchedule'), 'version' => $task->exists ? self::version($task->withoutRelations()) : null]);
    }

    private function validated(Request $request, Project $project, EstimateLine $line): array
    {
        $workday = fn (string $attribute, mixed $value, Closure $fail) => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value) && strtotime($value) && ! Workdays::isWorkday($value) ? $fail('Bazar günü iş günü deyil. Başqa gün seçin.') : null;
        $data = $request->validate([
            'title' => 'required|string|max:300', 'quantity' => ['required', new Amount],
            'starts_on' => ['required', ...explode('|', self::DAY), 'before:2100-01-01', $workday], 'ends_on' => ['required', ...explode('|', self::DAY), 'before:2100-01-01', 'after_or_equal:starts_on', $workday],
            'responsible_id' => ['required', 'integer', Rule::in(Tasks::people($project, 'seesSchedule')->pluck('id'))],
            'executor' => 'nullable|string|max:150', 'resource' => 'nullable|string|max:300', 'delivery_days' => 'nullable|'.self::TERM,
        ], [
            'title.required' => 'İşin adını yazın.', 'starts_on.required' => 'İş nə vaxt başlayır? Yazın.', 'ends_on.required' => 'İş nə vaxt bitir? Yazın.', 'ends_on.after_or_equal' => 'İş başlamazdan əvvəl bitə bilməz.',
            '*.before' => 'İli düzgün yazın.', 'responsible_id.required' => 'Kim cavab verəcək? Əməkdaşı seçin.', ...array_fill_keys(['responsible_id.in', 'responsible_id.integer'], 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.'), ...self::termTexts(),
        ]);

        return [
            ...$data, 'title' => Text::clean($data['title']), 'quantity' => (string) Amount::parse($data['quantity']), 'responsible_id' => (int) $data['responsible_id'],
            'executor' => $data['executor'] ?? null, 'resource' => $data['resource'] ?? null, 'delivery_days' => isset($data['delivery_days']) ? (int) $data['delivery_days'] : null,
        ];
    }

    private static function termTexts(): array
    {
        return ['*.integer' => 'Gün sayını tam rəqəmlə yazın.', '*.min' => 'Gün sayı mənfi ola bilməz.', '*.max' => 'Ən çox 300 gün yazmaq olar.'];
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $line = $this->lineOf($project, $request->input('movqe'));
        $data = [...$this->validated($request, $project, $line), ...$request->validate(['form_key' => 'required|uuid'])];
        $task = $this->planning->add($project, $request->user(), $line, $data);

        return $task->wasRecentlyCreated ? $this->said($task, 'Qrafikə yazıldı. Tarixlər qrafik təsdiqlənəndə qüvvəyə minəcək.') : $this->to($task)->with('warning', 'Bu iş artıq yazılıb, təkrar yazılmadı.');
    }

    public function update(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $wasChanged = $task->isChanged();
        $moved = $this->planning->change($task, $this->validated($request, $task->project, $task->line), fn () => $this->guardVersion($request, $task->withoutRelations()));

        return $this->said($task, $task->isChanged() && ! $wasChanged ? 'Saxlanıldı. Yeni həcm və tarixlər qrafik təsdiqlənəndə qüvvəyə minəcək.' : 'Saxlanıldı.', $moved);
    }

    private function to(ScheduleTask $task): RedirectResponse
    {
        return redirect()->route('schedule.show', $task->id);
    }

    /** @param ?Collection<int, ScheduleTask> $moved works that had to move with it */
    private function said(ScheduleTask $task, string $text, ?Collection $moved = null): RedirectResponse
    {
        return $this->to($task)->with('success', $text.($moved?->isNotEmpty() ? ' Tarixi dəyişən işlər: '.$moved->take(5)->map(fn (ScheduleTask $other) => "“{$other->titleBeside($task->line->site_id)}”")->implode(', ').($moved->count() > 5 ? ' və daha '.($moved->count() - 5).' iş' : '').'.' : ''));
    }

    /** Which work has to end before this one. Those that wait for this one are not offered. */
    public function previous(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $schedule = new Schedule($task->project);
        $words = Text::words($text = $this->word($request, 'q'));
        $taken = $schedule->dependents($task) + $task->previous->keyBy('id')->all();
        $found = $schedule->tasks->reject(fn (ScheduleTask $other) => isset($taken[$other->id]) || $other->is_leaving)
            ->filter(fn (ScheduleTask $other) => collect($words)->every(fn (string $word) => str_contains(Text::fold("{$other->title} {$other->line->code()} {$other->line->name}"), $word)))
            ->sortBy(fn (ScheduleTask $other) => [$other->wanted('ends_on')->format('Y-m-d'), $other->id]);

        return view('schedule.previous', ['task' => $task, 'project' => $task->project, 'found' => $found->take(self::OFFERED_WORKS), 'total' => $found->count(), 'query' => $text]);
    }

    public function link(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $before = ScheduleTask::where('project_id', $task->project_id)->findOrFail((int) $request->validate(['previous' => 'required|integer|digits_between:1,15'])['previous']);
        $moved = $this->planning->link($task, $before);

        return $this->said($task, "Yazıldı: bu iş “{$before->titleBeside($task->line->site_id)}” bitəndən sonra başlayır.", $moved);
    }

    public function unlink(Request $request, int $id, int $line)
    {
        $task = $this->find($request, $id, changes: true);
        if ($before = $task->previous->find($line)) {
            $this->planning->unlink($task, $before);
        }

        return $this->said($task, 'Asılılıq silindi.');
    }

    /** A material that has to be there when the work begins: found in the estimate or described, then how much of it and how long it takes to get it. */
    public function material(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $row = $task->materials()->with(ScheduleMaterial::ITEM)->get()->first(fn (ScheduleMaterial $row) => $row->ref() === $this->word($request, 'movqe'));

        return $this->pick($request, $task->project, ['title' => 'İşin materialı', 'back' => route('schedule.show', $id), 'backText' => $task->title, 'fields' => 'schedule.terms', 'task' => $task, 'row' => $row, 'mark' => self::written($task, $row), 'preset' => ['site_id' => $task->line->site_id]]);
    }

    /** What somebody sees who writes about a material of a work: what is written about it already, and how big the work is. */
    private static function written(ScheduleTask $task, ?ScheduleMaterial $row): string
    {
        return seen([$row ? self::version($row->withoutRelations()) : null, $task->wanted('quantity')]);
    }

    public function saveMaterial(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $isOwn = $request->input('movqe') === $task->line->ref();
        [$item, $data] = $this->chosen($request, $task->project, [
            ...$isOwn ? [] : ['quantity' => ['required', new Amount]],
            ...array_fill_keys(['days_before', ...ScheduleMaterial::TERMS], 'nullable|'.self::TERM),
        ], self::termTexts());
        // How long the delivery takes is unknown until somebody has said it. The rest is nothing.
        $days = collect(['days_before', ...ScheduleMaterial::TERMS])->mapWithKeys(fn (string $term) => [$term => isset($data[$term]) ? (int) $data[$term] : ($term === 'delivery_days' ? null : 0)]);
        $item = $this->planning->putMaterial($task, $request->user(), $item, [...$days, 'quantity' => $isOwn ? null : (string) Amount::parse($data['quantity'])], function (?ScheduleMaterial $row) use ($request, $task) {
            // On the form of a new material nobody sees what is written about it already.
            if ($row && ! $request->filled('movqe')) {
                throw ValidationException::withMessages(['name' => 'Bu material bu işə artıq yazılıb. Miqdarını və ya müddətlərini dəyişmək üçün işin səhifəsində onun “Müddətləri dəyiş” düyməsini basın.']);
            }
            if ($request->input('version') !== self::written($task, $row)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən bu işin həcmi və ya materialı dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });

        return $this->toPart(route('schedule.show', $id), 'materiallar')->with('success', "Yazıldı: {$item->name}.");
    }

    public function dropMaterial(Request $request, int $id, int $line)
    {
        $task = $this->find($request, $id, changes: true);
        // Pressing the button twice is no mistake.
        if ($row = $task->materials()->with(ScheduleMaterial::ITEM)->find($line)) {
            $this->planning->dropMaterial($task, $row, $this->unchanged($request, $row));
        }

        return $this->toPart(route('schedule.show', $id), 'materiallar')->with('success', 'Material bu işdən çıxarıldı.');
    }

    public function finish(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $reason = $this->reason($request, 'bitib');
        $this->inBag('bitib', fn () => $this->planning->finish($task, $request->user(), Text::clean($reason), $request->validate(['form_key' => 'required|uuid'])['form_key'], function (?PlannedWork $work) use ($request, $task) {
            if ($request->input('version') !== self::progress($task, $work)) {
                throw ValidationException::withMessages(['reason' => 'Siz yazarkən bu işin planı və ya görülən həcmi dəyişib. İndiki rəqəmlərə baxın və lazımdırsa, yenidən basın.']);
            }
        }));

        return $this->said($task, 'İş bağlandı: planı görülən həcmə bərabər oldu. Qalan həcmi başqa işə yazmaq olar.');
    }

    public function leave(Request $request, int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        if (ScheduleTask::whereKey($id)->doesntExist()) {
            return redirect()->route('schedule', $this->project($request, (int) $request->input('layihe'))->id)->with('success', 'İş qrafikdən çıxarıldı.');
        }
        $task = $this->find($request, $id, changes: true);
        $this->planning->leave($task, $this->unchanged($request, $task));

        return $task->isInForce() ? $this->said($task, 'İş qrafik təsdiqlənəndə çıxarılacaq.') : redirect()->route('schedule', $task->project_id)->with('success', "Qrafikdən çıxarıldı: {$task->title}.");
    }

    public function stay(Request $request, int $id)
    {
        $task = $this->find($request, $id, changes: true);
        $this->inBag('qalsin', fn () => $this->planning->stay($task));

        return $this->said($task, 'İş qrafikdə qalır.');
    }
}
