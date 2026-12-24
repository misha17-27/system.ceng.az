<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTable;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/** Writes the schedule. New volumes and days wait until the manager approves them; who does the work and what it depends on counts at once. */
class Planning
{
    /** How many works one schedule has at most. */
    public const MOST = 2000;

    /** @param array{title: string, quantity: string, starts_on: string, ends_on: string, responsible_id: int, executor: ?string, resource: ?string, delivery_days?: ?int, form_key: string} $data */
    public function add(Project $project, User $user, EstimateLine $line, array $data): ScheduleTask
    {
        // Somebody who goes back to the form and writes the next floor in it means another work. The same form sent twice is one.
        $data['form_key'] = Uuid::uuid5($data['form_key'], json_encode([$line->id, Arr::except($data, 'form_key')]))->toString();

        return $project->exclusively(function () use ($project, $user, $line, $data) {
            if ($known = ScheduleTask::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $schedule = new Schedule($project);
            if ($schedule->tasks->count() >= self::MOST) {
                throw ValidationException::withMessages(['project' => 'Bir qrafikdə ən çox '.self::MOST.' iş ola bilər.']);
            }
            $line->refresh();
            $this->mustFit($schedule, $line, $data['quantity']);
            $task = $this->create($project, $user, $line, $data);
            journal("Qrafikə iş yazıldı: {$task->said()}", $project);

            return $task;
        });
    }

    private function create(Project $project, User $user, EstimateLine $line, array $data): ScheduleTask
    {
        $task = new ScheduleTask([...array_intersect_key($data, array_flip(['title', 'responsible_id', 'executor', 'resource', 'form_key'])), 'project_id' => $project->id, 'estimate_line_id' => $line->id, 'user_id' => $user->id]);
        $task->setRelation('line', $line)->want($data['quantity'], $data['starts_on'], $data['ends_on'])->save();
        // A line that is a material itself, or comes with it, needs it by the first day.
        if ($line->kind !== 'work') {
            (new ScheduleMaterial(['task_id' => $task->id, 'delivery_days' => $data['delivery_days'] ?? null]))->setItem($line)->save();
        }

        return $task;
    }

    /** No more than the estimate has can be given to the works of one line. */
    private function mustFit(Schedule $schedule, EstimateLine $line, string $quantity, ?ScheduleTask $except = null): void
    {
        if ($line->isRemoved()) {
            throw ValidationException::withMessages(['quantity' => 'Bu mövqe smetadan çıxarılıb. Qrafikə yalnız smetada olan işi yazmaq olar.']);
        }
        $others = $schedule->distributed($except)[$line->id] ?? BigDecimal::zero();
        $left = BigDecimal::max($line->plan()->minus($others), 0);
        if ($left->isLessThan($quantity)) {
            throw ValidationException::withMessages(['quantity' => 'Smetada '.qty($line->plan())." {$line->unit} var".($others->isPositive() ? ', başqa işlərə '.qty($others)." {$line->unit} yazılıb" : '').'. Bu işə ən çox '.qty($left)." {$line->unit} yazmaq olar."]);
        }
    }

    /** Whatever has left the schedule does not change any more. */
    private function present(ScheduleTask $task, callable $work): mixed
    {
        return $task->project->exclusively(function () use ($task, $work) {
            if (! ScheduleTask::present()->whereKey($task->id)->exists()) {
                throw ValidationException::withMessages(['project' => 'Bu iş artıq qrafikdə yoxdur.']);
            }
            $task->refresh();

            return $work();
        });
    }

    /**
     * @param  callable  $unchanged  refuses if someone else has saved this work in the meantime
     * @return Collection<int, ScheduleTask> works that had to move with it
     */
    public function change(ScheduleTask $task, array $data, callable $unchanged): Collection
    {
        return $this->present($task, function () use ($task, $data, $unchanged) {
            $unchanged();
            $schedule = new Schedule($task->project);
            $this->mustFit($schedule, $task->line, $data['quantity'], $task);
            $this->mustFollow($schedule, $task, $data['starts_on']);
            $task->fill(array_intersect_key($data, array_flip(['title', 'responsible_id', 'executor', 'resource'])))->want($data['quantity'], $data['starts_on'], $data['ends_on']);
            if ($task->isClean()) {
                return collect();
            }
            $task->save();
            journal("Qrafikdə iş dəyişdirildi: {$task->said()}", $task->project);

            return $this->arrange($task->project);
        });
    }

    /** A work begins after what has to end before it. If it has begun already, that is of no use any more. */
    private function mustFollow(Schedule $schedule, ScheduleTask $task, string $startsOn): void
    {
        if (self::isFixed($schedule, $task)) {
            return;
        }
        $last = self::before($schedule, $task)->sortByDesc(fn (ScheduleTask $before) => $before->wanted('ends_on'))->first();
        if ($last && Workdays::from($startsOn) <= Workdays::number($last->wanted('ends_on'))) {
            throw ValidationException::withMessages(['starts_on' => "Əvvəlki iş {$last->wanted('ends_on')->format('d.m.Y')} tarixində bitir: “{$last->title}”. Bu iş ".Workdays::day(Workdays::number($last->wanted('ends_on')) + 1)->format('d.m.Y').' və ya daha sonra başlaya bilər.']);
        }
    }

    /** The reports have something about it: it has begun, whatever the plan says. */
    private static function isFixed(Schedule $schedule, ScheduleTask $task): bool
    {
        $work = $schedule->works->get($task->id);

        return $work && ($work->hasBegun() || ! $work->isOpen());
    }

    /** @return Collection<int, ScheduleTask> what still has to end before this work can begin */
    private static function before(Schedule $schedule, ScheduleTask $task): Collection
    {
        return $task->previous->toBase()->map(fn (ScheduleTask $before) => $schedule->tasks->get($before->id))
            ->filter(fn (?ScheduleTask $before) => $before && ! $before->is_leaving && ! $before->line->isRemoved() && $schedule->works->get($before->id)?->isOpen() !== false)->values();
    }

    /**
     * Works that have not begun move on if what has to end before them ends later now. How long they take does not change.
     *
     * @return Collection<int, ScheduleTask> those that have moved
     */
    private function arrange(Project $project): Collection
    {
        $schedule = new Schedule($project);

        return collect(Schedule::inOrder($schedule->tasks->all(), fn (ScheduleTask $task) => $task->previous->keyBy('id')->all()))->filter(function (ScheduleTask $task) use ($schedule) {
            $after = self::before($schedule, $task)->map(fn (ScheduleTask $before) => Workdays::number($before->wanted('ends_on')))->max();
            if ($task->is_leaving || $after === null || $after < Workdays::from($task->wanted('starts_on')) || self::isFixed($schedule, $task)) {
                return false;
            }

            return $task->want($task->wanted('quantity'), Workdays::day($after + 1), Workdays::day($after + $task->length()))->save();
        })->values();
    }

    /** It goes with the next approval. What nobody has approved yet goes at once. @param callable $unchanged refuses if it is no longer what the person saw */
    public function leave(ScheduleTask $task, callable $unchanged): void
    {
        $this->present($task, function () use ($task, $unchanged) {
            if ($task->is_leaving) {
                return;
            }
            $unchanged();
            journal("Qrafikdən iş çıxarılır: {$task->said()}", $task->project);
            $task->isInForce() ? $task->forceFill(['is_leaving' => true])->save() : $this->erase(collect([$task]));
        });
    }

    /**
     * What nobody has approved goes away with everything that was written about it. A material that stood nowhere else goes too.
     *
     * @param  Collection<int, ScheduleTask>  $drafts
     */
    private function erase(Collection $drafts): void
    {
        $ids = $drafts->pluck('id');
        $extras = ExtraMaterial::whereIn('id', ScheduleMaterial::select('extra_material_id')->whereNotNull('extra_material_id')->whereIntegerInRaw('task_id', $ids))->get();
        ScheduleTask::whereIntegerInRaw('id', $ids)->delete();
        $extras->each->dropIfUnused();
    }

    /** It stays after all. In the meantime its volume may have been given to other works. */
    public function stay(ScheduleTask $task): void
    {
        $this->present($task, function () use ($task) {
            if (! $task->is_leaving) {
                return;
            }
            $this->mustFit(new Schedule($task->project), $task->line, $task->wanted('quantity'), $task);
            $task->forceFill(['is_leaving' => false])->save();
            journal("İş qrafikdə qalır: {$task->title}", $task->project);
            $this->arrange($task->project);
        });
    }

    /** @return Collection<int, ScheduleTask> works that had to move */
    public function link(ScheduleTask $task, ScheduleTask $before): Collection
    {
        return $this->present($task, function () use ($task, $before) {
            $schedule = new Schedule($task->project);
            [$task, $before] = [$schedule->tasks->get($task->id), $schedule->tasks->get($before->id)];
            if (! $before) {
                throw ValidationException::withMessages(['project' => 'Seçdiyiniz iş artıq qrafikdə yoxdur.']);
            }
            if ($task->previous->contains($before->id)) {
                return collect();
            }
            if (isset($schedule->dependents($task)[$before->id])) {
                throw ValidationException::withMessages(['project' => $before->is($task) ? 'İş özündən asılı ola bilməz.' : "“{$before->title}” özü bu işdən asılıdır. Əks asılılıq yazmaq olmaz."]);
            }
            $task->previous()->attach($before->id);
            journal("Qrafikdə asılılıq yazıldı: “{$task->title}” yalnız “{$before->title}” bitəndən sonra başlayır", $task->project);

            return $this->arrange($task->project);
        });
    }

    public function unlink(ScheduleTask $task, ScheduleTask $before): void
    {
        $this->present($task, function () use ($task, $before) {
            if ($task->previous()->detach($before->id)) {
                journal("Qrafikdə asılılıq silindi: “{$task->title}” artıq “{$before->title}” işini gözləmir", $task->project);
            }
        });
    }

    /**
     * The same material written again replaces what was there.
     *
     * @param  array  $data  the terms, and how much of it the work needs. Null if it is the line of the work itself
     * @param  callable(?ScheduleMaterial): void  $unchanged  refuses if a colleague has written something else about it in the meantime
     */
    public function putMaterial(ScheduleTask $task, EstimateLine|ExtraMaterial $item, array $data, callable $unchanged): void
    {
        $this->present($task, function () use ($task, $item, $data, $unchanged) {
            $known = $task->materials()->ofItem($item)->first();
            $row = $known ? clone $known : new ScheduleMaterial(['task_id' => $task->id]);
            $volume = $task->wanted('quantity');
            // What stands in the form is counted for the volume of today. Whoever leaves it there has said nothing new.
            $isSame = $known && ! $known->isOwn() && $data['quantity'] !== null && $known->neededFor($volume)->isEqualTo($data['quantity']);
            $row->setItem($item)->fill($isSame ? Arr::except($data, 'quantity') : [...$data, 'work_quantity' => $data['quantity'] === null ? null : $volume]);
            if ($row->isDirty()) {
                $unchanged($known);
                $row->save();
                journal("Qrafikdə işin materialı yazıldı: “{$task->title}”, {$item->code()} {$item->name}", $task->project);
            }
        });
    }

    /** @param callable $unchanged refuses if somebody has written something else about it in the meantime */
    public function dropMaterial(ScheduleTask $task, ScheduleMaterial $row, callable $unchanged): void
    {
        $this->present($task, function () use ($task, $row, $unchanged) {
            if (! $row->newQuery()->whereKey($row->id)->exists()) {
                return;
            }
            $row->refresh();
            $unchanged();
            $row->delete();
            $row->extraMaterial?->dropIfUnused();
            journal("Qrafikdə işin materialı silindi: “{$task->title}”, {$row->item()->code()} {$row->item()->name}", $task->project);
        });
    }

    /**
     * Writes down what a table in Excel says: all of it, or nothing if something in it is wrong. Loading it once more changes nothing.
     *
     * @param  list<array{row: int, raw: array<string, mixed>, text: array<string, string>}>  $rows  see ScheduleSheet::read()
     * @return object{problems: list<array{row: int, name: string, text: string}>, said: string, left: int} what is wrong, or what has been done, and how many rows are older than their works
     */
    public function load(Project $project, User $user, array $rows): object
    {
        return $project->exclusively(function () use ($project, $user, $rows) {
            $schedule = new Schedule($project);
            $sheet = new ScheduleSheet($schedule, $people = Tasks::people($project, 'seesSchedule'));
            ['rows' => $all, 'works' => $works, 'left' => $left, 'problems' => $problems] = $sheet->understand($rows, $user);
            [$new, $known] = collect($works)->partition(fn (PlannedRow $row) => $row->task === null);
            if ($schedule->tasks->count() + $new->count() > self::MOST) {
                throw new ImportProblem('Bir qrafikdə ən çox '.self::MOST.' iş ola bilər.');
            }
            if ($problems || ! $works) {
                return (object) ['problems' => $problems, 'said' => '', 'left' => $left];
            }
            foreach ($new as $row) {
                $row->task = $this->create($project, $user, $row->line, [...$row->said, 'form_key' => (string) Str::uuid(), 'resource' => null]);
            }
            foreach ($known as $row) {
                $row->task->fill(array_intersect_key($row->said, array_flip(['title', 'responsible_id', 'executor'])))->want($row->said['quantity'], $row->said['starts_on'], $row->said['ends_on'])->save();
            }
            foreach ($works as $row) {
                $row->task->previous()->sync([...array_map(fn (PlannedRow $before) => $before->task->id, $row->previous), ...$row->task->wasRecentlyCreated ? [] : $sheet->beside($row->task)]);
                $terms = array_map(fn (string $term) => $row->said[$term], array_combine(ScheduleMaterial::TERMS, ScheduleMaterial::TERMS));
                if ($row->line->kind !== 'work' && ($own = $this->own($row->task, $row->line, $terms))) {
                    $own->fill(['delivery_days' => $terms['delivery_days'], ...array_map(intval(...), array_diff_key($terms, ['delivery_days' => 0]))])->save();
                }
            }
            $moved = $this->arrange($project)->count();
            $said = implode(', ', array_filter([$new->isEmpty() ? '' : "{$new->count()} yeni iş", $known->isEmpty() ? '' : "{$known->count()} dəyişiklik", $moved ? "{$moved} asılı işin tarixi dəyişdi" : '']));
            journal("Qrafik Excel-dən yükləndi: {$said}", $project);
            ScheduleTable::keep($project, $user, (new ScheduleSheet(new Schedule($project), $people))->memories($all));

            return (object) ['problems' => [], 'said' => $said, 'left' => $left];
        });
    }

    /** The material that is the line of the work itself. If somebody has taken it away, it comes back only when there is something to say about it. */
    private function own(ScheduleTask $task, EstimateLine $line, array $terms): ?ScheduleMaterial
    {
        return $task->materials()->ofItem($line)->first() ?? (array_filter($terms, fn (?int $days) => $days !== null) ? (new ScheduleMaterial(['task_id' => $task->id]))->setItem($line) : null);
    }

    /**
     * Writes down new days for the works that are late and for those that wait for them: as they will be if the rest goes by the plan. They wait to be approved like any others.
     *
     * @return int how many works get new days
     */
    public function prepare(Project $project): int
    {
        return $project->exclusively(function () use ($project) {
            $moved = 0;
            foreach ((new Schedule($project))->delayed() as $work) {
                $task = $work->task;
                if ($task->is_leaving) {
                    continue;
                }
                [$start, $end] = [Workdays::from($task->wanted('starts_on')), Workdays::number($task->wanted('ends_on'))];
                // Whoever has already written down a later day knows more than the system.
                [$start, $end] = $work->hasBegun() ? [$start, max($end, $work->ends)] : [max($start, $work->begins), max($end, max($start, $work->begins) + $end - $start)];
                $moved += $task->want($task->wanted('quantity'), Workdays::day($start), Workdays::day($end))->isDirty() ? 1 : 0;
                $task->save();
            }
            $moved += $this->arrange($project)->count();
            if ($moved) {
                journal("Qrafikin yeni tarixləri hazırlandı: {$moved} iş", $project);
            }

            return $moved;
        });
    }

    /**
     * From now on this is the plan. What it was before stays in the version.
     *
     * @param  callable(Schedule): void  $unchanged  refuses if the schedule is no longer what the person saw
     */
    public function approve(Project $project, User $user, ?string $reason, string $formKey, callable $unchanged): ScheduleVersion
    {
        return $project->exclusively(function () use ($project, $user, $reason, $formKey, $unchanged) {
            if ($known = ScheduleVersion::firstWhere('form_key', $formKey)) {
                return $known;
            }
            $schedule = new Schedule($project);
            $unchanged($schedule);
            $changed = $schedule->changed();
            if ($changed->isEmpty()) {
                throw ValidationException::withMessages(['project' => 'Təsdiq gözləyən dəyişiklik yoxdur.']);
            }
            if ($problems = self::problems($schedule)) {
                throw ValidationException::withMessages(['project' => array_column($problems, 'text')]);
            }
            $number = self::nextNumber($project);
            $settled = $schedule->settled();
            $changes = $changed->map(fn (ScheduleTask $task) => $this->enforce($task, $settled[$task->estimate_line_id][$task->id] ?? BigDecimal::zero(), $schedule->line($task->estimate_line_id)->goesOn, $number))->values()->all();
            LineProgress::keep($schedule, $settled);

            return $this->write($project, $user, $number, $reason, $changes, $formKey);
        });
    }

    /** @return list<object{text: string, url: string}> what the schedule has and the estimate has not, and where it is put right: with it no new version can be approved */
    public static function problems(Schedule $schedule): array
    {
        $gone = $schedule->tasks->filter(fn (ScheduleTask $task) => $task->line->isRemoved() && ! $task->is_leaving)
            ->map(fn (ScheduleTask $task) => (object) ['text' => "“{$task->title}”: {$task->line->code()} smetadan çıxarılıb. İşi qrafikdən çıxarın.", 'url' => route('schedule.show', $task->id)]);
        $excess = $schedule->excess()->map(fn (object $row) => (object) ['text' => "{$row->line->code()} {$row->line->name}: smetada ".qty($row->line->plan())." {$row->line->unit}, qrafikdə ".qty($row->planned)." {$row->line->unit}. İşlərin həcmini azaldın.",
            'url' => route('schedule', [$schedule->project->id, 'q' => $row->line->code()])]);

        return [...$gone->values(), ...$excess->values()];
    }

    private static function nextNumber(Project $project): int
    {
        return 1 + (int) ScheduleVersion::where('project_id', $project->id)->max('number');
    }

    private function write(Project $project, User $user, int $number, ?string $reason, array $changes, string $formKey): ScheduleVersion
    {
        $version = ScheduleVersion::create(['project_id' => $project->id, 'number' => $number, 'reason' => $reason, 'changes' => $changes, 'ends_on' => (new Schedule($project))->endsOn()?->format('Y-m-d'), 'user_id' => $user->id, 'form_key' => $formKey]);
        journal("İş qrafiki təsdiqləndi: versiya {$number}, ".count($changes).' iş'.($reason === null ? '' : ". Səbəb: {$reason}"), $project);

        return $version;
    }

    /**
     * @param  BigDecimal  $done  so much of the work is done
     * @param  int  $goesOn  the first working day of which nothing is reported yet
     * @return array{id: int, title: string, code: string, unit: string, was: ?array, now: ?array} what has changed, for the version
     */
    private function enforce(ScheduleTask $task, BigDecimal $done, int $goesOn, int $number): array
    {
        $plan = fn () => $task->isInForce() ? [(string) $task->quantity, $task->starts_on->format('Y-m-d'), $task->ends_on->format('Y-m-d')] : null;
        $change = ['id' => $task->id, 'title' => $task->title, 'code' => $task->line->code(), 'unit' => $task->line->unit, 'was' => $plan(), 'now' => null];
        $nothing = ['new_quantity' => null, 'new_starts_on' => null, 'new_ends_on' => null, 'is_leaving' => false];
        if ($task->is_leaving) {
            $task->forceFill([...$nothing, 'removed_in' => $number])->save();

            return $change;
        }
        $isFirst = ! $task->isInForce();
        $task->forceFill(array_combine(ScheduleTask::PLAN, array_map(fn (string $field) => $task->wanted($field), ScheduleTask::PLAN)))->forceFill($nothing);
        if ($isFirst) {
            $task->forceFill(['first_quantity' => $task->quantity, 'first_starts_on' => $task->starts_on, 'first_ends_on' => $task->ends_on]);
        }
        // Whoever approves new days for a work that goes on starts from what is done: the days lost before are not counted against it any more.
        $task->forceFill($done->isPositive() ? self::from($task, $done, $goesOn) : ['from_on' => $task->starts_on, 'from_quantity' => '0'])->save();

        return [...$change, 'now' => $plan()];
    }

    /** The rest of the plan is counted from what is done. */
    private static function from(ScheduleTask $task, BigDecimal $done, int $goesOn): array
    {
        return ['from_on' => Workdays::day(max($goesOn, Workdays::from($task->starts_on))), 'from_quantity' => (string) $done];
    }

    /** Everything that waits is thrown away, and the plan in force stays as it is. */
    public function discard(Project $project, callable $unchanged): void
    {
        $project->exclusively(function () use ($project, $unchanged) {
            $schedule = new Schedule($project);
            $unchanged($schedule);
            $changed = $schedule->changed();
            [$known, $drafts] = $changed->partition(fn (ScheduleTask $task) => $task->isInForce());
            $known->each(fn (ScheduleTask $task) => $task->forceFill(['new_quantity' => null, 'new_starts_on' => null, 'new_ends_on' => null, 'is_leaving' => false])->save());
            $this->erase($drafts);
            if ($changed->isNotEmpty()) {
                journal("Qrafikin təsdiqlənməmiş dəyişiklikləri silindi: {$changed->count()} iş", $project);
            }
        });
    }

    /**
     * The work has ended with less than was planned. The rest of the volume can be given to another work.
     *
     * @param  callable(?PlannedWork): void  $unchanged  refuses if the plan or what is done is no longer what the person saw
     */
    public function finish(ScheduleTask $task, User $user, string $reason, string $formKey, callable $unchanged): ScheduleVersion
    {
        return $this->present($task, function () use ($task, $user, $reason, $formKey, $unchanged) {
            if ($known = ScheduleVersion::firstWhere('form_key', $formKey)) {
                return $known;
            }
            $schedule = new Schedule($task->project);
            $unchanged($work = $schedule->works->get($task->id));
            // Whoever sees the button sees a work that goes on, and that has not changed.
            if ($refusal = match (true) {
                $work->isGone() => 'Bu mövqe smetadan çıxarılıb. İşi qrafikdən çıxarın.',
                $work->waiting->isPositive() => 'Bu iş üzrə təsdiq gözləyən hesabat var. Əvvəlcə hesabatı təsdiqləyin.',
                default => null,
            }) {
                throw ValidationException::withMessages(['reason' => $refusal]);
            }
            $days = [$task->starts_on->format('Y-m-d'), $task->ends_on->format('Y-m-d')];
            $change = ['id' => $task->id, 'title' => $task->title, 'code' => $task->line->code(), 'unit' => $task->line->unit, 'was' => [(string) $task->quantity, ...$days], 'now' => [(string) $work->done, ...$days]];
            LineProgress::keep($schedule, $schedule->settle([$task->estimate_line_id], fn (ScheduleTask $other) => $other->isInForce() ? [$other->is($task) ? $work->done : $other->quantity, $other->starts_on, $other->ends_on] : null));
            $task->forceFill(['quantity' => (string) $work->done, ...self::from($task, $work->done, $work->goesOn), 'new_quantity' => null, 'new_starts_on' => null, 'new_ends_on' => null, 'is_leaving' => false])->save();

            return $this->write($task->project, $user, self::nextNumber($task->project), "İş bitib. {$reason}", [$change], $formKey);
        });
    }
}
