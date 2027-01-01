<?php

namespace App\Support\Schedule;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTable;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\User;
use App\Support\Control\Tasks;
use App\Support\ImportProblem;
use App\Support\Supply\Items;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection as Records;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
            if (ScheduleTask::present()->where('project_id', $project->id)->count() >= self::MOST) {
                throw ValidationException::withMessages(['project' => 'Bir qrafikdə ən çox '.self::MOST.' iş ola bilər.']);
            }
            $line->refresh();
            $this->mustFit($line, $data['quantity']);
            $task = $this->create($project, $user, $line, $data);
            journal("Qrafikə iş yazıldı: {$task->said()}", $project);

            return $task;
        }, warns: false);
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
    private function mustFit(EstimateLine $line, string $quantity, ?ScheduleTask $except = null): void
    {
        if ($line->isRemoved()) {
            throw ValidationException::withMessages(['quantity' => 'Bu mövqe smetadan çıxarılıb. Qrafikə yalnız smetada olan işi yazmaq olar.']);
        }
        $others = Schedule::distribute(ScheduleTask::present()->where('estimate_line_id', $line->id)->get(), $except)[$line->id] ?? BigDecimal::zero();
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
        }, warns: false);
    }

    /** People are only warned of the plan in force, see Warnings. What waits to be approved changes nothing for them. */
    private static function watch(ScheduleTask ...$tasks): void
    {
        if (collect($tasks)->every(fn (ScheduleTask $task) => $task->isInForce())) {
            Project::mustWarn();
        }
    }

    /**
     * @param  callable  $unchanged  refuses if someone else has saved this work in the meantime
     * @return Collection<int, ScheduleTask> works that had to move with it
     */
    public function change(ScheduleTask $task, array $data, callable $unchanged): Collection
    {
        return $this->present($task, function () use ($task, $data, $unchanged) {
            $write = fn (ScheduleTask $task) => $task->fill(array_intersect_key($data, array_flip(['title', 'responsible_id', 'executor', 'resource'])))->want($data['quantity'], $data['starts_on'], $data['ends_on']);
            if ($write(clone $task)->isDirty()) {
                $unchanged();
            }
            $this->mustFit($task->line, $data['quantity'], $task);
            $this->mustFollow($schedule = new Schedule($task->project), $task, $data['starts_on']);
            if ($write($task)->isClean()) {
                return collect();
            }
            if ($task->isDirty(['title', 'responsible_id'])) {
                self::watch($task);
            }
            $task->save();
            journal("Qrafikdə iş dəyişdirildi: {$task->said()}", $task->project);
            // The schedule was read before that.
            $schedule->tasks->get($task->id)->setRawAttributes($task->getAttributes(), true);

            return $this->arrange($schedule);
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
            throw ValidationException::withMessages(['starts_on' => "Əvvəlki iş {$last->wanted('ends_on')->format('d.m.Y')} tarixində bitir: “{$last->titleBeside($task->line->site_id)}”. Bu iş ".Workdays::day(Workdays::number($last->wanted('ends_on')) + 1)->format('d.m.Y').' və ya daha sonra başlaya bilər.']);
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
    private function arrange(Schedule $schedule): Collection
    {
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
            $this->mustFit($task->line, $task->wanted('quantity'), $task);
            $task->forceFill(['is_leaving' => false])->save();
            journal("İş qrafikdə qalır: {$task->title}", $task->project);
            $this->arrange(new Schedule($task->project));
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
                throw ValidationException::withMessages(['project' => $before->is($task) ? 'İş özündən asılı ola bilməz.' : "“{$before->titleBeside($task->line->site_id)}” özü bu işdən asılıdır. Əks asılılıq yazmaq olmaz."]);
            }
            $task->previous()->attach($before->id);
            $task->previous->push($before);
            self::watch($task, $before);
            journal("Qrafikdə asılılıq yazıldı: “{$task->title}” yalnız “{$before->titleBeside($task->line->site_id)}” bitəndən sonra başlayır", $task->project);

            return $this->arrange($schedule);
        });
    }

    public function unlink(ScheduleTask $task, ScheduleTask $before): void
    {
        $this->present($task, function () use ($task, $before) {
            if ($task->previous()->detach($before->id)) {
                self::watch($task, $before);
                journal("Qrafikdə asılılıq silindi: “{$task->title}” artıq “{$before->titleBeside($task->line->site_id)}” işini gözləmir", $task->project);
            }
        });
    }

    /**
     * The same material written again replaces what was there.
     *
     * @param  EstimateLine|ExtraMaterial|array  $item  an array describes a material outside the estimate
     * @param  array  $data  the terms, and how much of it the work needs. Null if it is the line of the work itself
     * @param  callable(?ScheduleMaterial): void  $unchanged  refuses if a colleague has written something else about it in the meantime
     */
    public function putMaterial(ScheduleTask $task, User $user, EstimateLine|ExtraMaterial|array $item, array $data, callable $unchanged): EstimateLine|ExtraMaterial
    {
        return $this->present($task, function () use ($task, $user, $item, $data, $unchanged) {
            $item = is_array($item) ? $this->described($task->project, $user, $item) : $item;
            $known = $task->materials()->ofItem($item)->first();
            $row = $known ? clone $known : new ScheduleMaterial(['task_id' => $task->id]);
            $volume = $task->wanted('quantity');
            // What stands in the form is counted for the volume of today. Whoever leaves it there has said nothing new.
            $isSame = $known && ! $known->isOwn() && $data['quantity'] !== null && $known->neededFor($volume)->isEqualTo($data['quantity']);
            $row->setItem($item)->fill($isSame ? Arr::except($data, 'quantity') : [...$data, 'work_quantity' => $data['quantity'] === null ? null : $volume]);
            if ($row->isDirty()) {
                $unchanged($known);
                $row->save();
                self::watch($task);
                journal("Qrafikdə işin materialı yazıldı: “{$task->title}”, {$item->code()} {$item->name}", $task->project);
            }

            return $item;
        });
    }

    /** Several works need the same screws, and a form may be sent twice: a building has such a material once, or it would be bought for each of its codes. */
    private function described(Project $project, User $user, array $about): ExtraMaterial
    {
        $new = new ExtraMaterial([...$about, 'project_id' => $project->id, 'user_id' => $user->id]);
        $same = ExtraMaterial::with('site')->where('project_id', $project->id)->where('site_id', $new->site_id)->orderBy('id')->get()->first(fn (ExtraMaterial $known) => $known->material() === $new->material());
        if (! $same) {
            Items::mustBeNew($project, $user, $about);
            $new->save();
            // See ExtraMaterial::dropIfUnused().
            Project::mustWarn();
        }

        return $same ?? $new;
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
            self::watch($task);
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
                $row->task->fill(array_intersect_key($row->said, array_flip(['title', 'responsible_id', 'executor'])))->want($row->said['quantity'], $row->said['starts_on'], $row->said['ends_on']);
            }
            self::saveAll($known->map(fn (PlannedRow $row) => $row->task));
            (new Records(array_map(fn (PlannedRow $row) => $row->task, $works)))->load('materials');
            $links = [];
            foreach ($works as $row) {
                $before = $row->task->wasRecentlyCreated ? [] : $row->task->previous->modelKeys();
                $after = [...array_map(fn (PlannedRow $previous) => $previous->task->id, $row->previous), ...$before ? $sheet->beside($row->task) : []];
                if (array_diff($before, $after) || array_diff($after, $before)) {
                    $links[$row->task->id] = array_unique($after);
                }
                $terms = array_map(fn (string $term) => $row->said[$term], array_combine(ScheduleMaterial::TERMS, ScheduleMaterial::TERMS));
                if ($row->line->kind !== 'work' && ($own = $this->own($row->task, $row->line, $terms))) {
                    $own->fill(['delivery_days' => $terms['delivery_days'], ...array_map(intval(...), array_diff_key($terms, ['delivery_days' => 0]))])->save();
                }
            }
            self::writeLinks($links);
            $moved = $this->arrange($schedule = new Schedule($project))->count();
            $known->each(fn (PlannedRow $row) => self::watch($row->task));
            $said = implode(', ', array_filter([$new->isEmpty() ? '' : "{$new->count()} yeni iş", $known->isEmpty() ? '' : "{$known->count()} dəyişiklik", $moved ? "{$moved} asılı işin tarixi dəyişdi" : '']));
            journal("Qrafik Excel-dən yükləndi: {$said}", $project);
            ScheduleTable::keep($project, $user, (new ScheduleSheet($schedule, $people))->memories($all));

            return (object) ['problems' => [], 'said' => $said, 'left' => $left];
        }, warns: false);
    }

    /**
     * Thousands at once: a long schedule has several for every work.
     *
     * @param  array<int, list<int>>  $links  work => all that it waits for from now on
     */
    private static function writeLinks(array $links): void
    {
        DB::table('schedule_links')->whereIntegerInRaw('task_id', array_keys($links))->delete();
        $rows = collect($links)->flatMap(fn (array $previous, int $id) => array_map(fn (int $other) => ['task_id' => $id, 'previous_id' => $other], array_values($previous)));
        $rows->chunk(1000)->each(fn (Collection $some) => DB::table('schedule_links')->insert($some->values()->all()));
    }

    /** The material that is the line of the work itself. If somebody has taken it away, it comes back only when there is something to say about it. */
    private function own(ScheduleTask $task, EstimateLine $line, array $terms): ?ScheduleMaterial
    {
        return $task->materials->firstWhere('estimate_line_id', $line->id) ?? (array_filter($terms, fn (?int $days) => $days !== null) ? (new ScheduleMaterial(['task_id' => $task->id]))->setItem($line) : null);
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
            $schedule = new Schedule($project);
            foreach ($schedule->delayed() as $work) {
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
            $moved += $this->arrange($schedule)->count();
            if ($moved) {
                journal("Qrafikin yeni tarixləri hazırlandı: {$moved} iş", $project);
            }

            return $moved;
        }, warns: false);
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
            $changes = $changed->map(fn (ScheduleTask $task) => $this->enforce($task, $settled[$task->estimate_line_id][$task->id] ?? BigDecimal::zero(), $schedule->line($task->estimate_line_id)->goesOn, $number, $schedule->works->get($task->id)?->isDone() ?? false))->values()->all();
            self::saveAll($changed);
            LineProgress::keep($schedule, $settled);

            return $this->write($project, $user, $number, $reason, $changes, $formKey);
        }, warns: false);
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
        $last = ScheduleTask::present()->where('project_id', $project->id)->whereNotNull('quantity')->whereRelation('line', 'removed_in', null)->max('ends_on');
        $version = ScheduleVersion::create(['project_id' => $project->id, 'number' => $number, 'reason' => $reason, 'changes' => $changes, 'ends_on' => $last, 'user_id' => $user->id, 'form_key' => $formKey]);
        journal("İş qrafiki təsdiqləndi: versiya {$number}, ".count($changes).' iş'.($reason === null ? '' : ". Səbəb: {$reason}"), $project);
        Project::mustWarn();

        return $version;
    }

    /** A table from Excel or a new version may change the whole schedule at once. @param Collection<int, ScheduleTask> $tasks */
    private static function saveAll(Collection $tasks): void
    {
        rewrite('schedule_tasks', $tasks->filter(fn (ScheduleTask $task) => $task->isDirty())->map(fn (ScheduleTask $task) => ['updated_at' => now()] + $task->getAttributes())->values()->all());
        // One of them may be saved once more, and then only what differs from the row as it is now is written.
        $tasks->each->syncOriginal();
    }

    /**
     * The plan of the work becomes what was wanted. All of them are saved together.
     *
     * @param  BigDecimal  $done  so much of the work is done
     * @param  int  $goesOn  the first working day of which nothing is reported yet
     * @param  bool  $wasDone  all of it was done before that already, so it is not this decision that ends the work
     * @return array{id: int, title: string, code: string, unit: string, was: ?array, now: ?array} what has changed, for the version
     */
    private function enforce(ScheduleTask $task, BigDecimal $done, int $goesOn, int $number, bool $wasDone): array
    {
        $plan = fn () => $task->isInForce() ? [(string) $task->quantity, $task->starts_on->format('Y-m-d'), $task->ends_on->format('Y-m-d')] : null;
        $change = ['id' => $task->id, 'title' => $task->title, 'code' => $task->line->code(), 'unit' => $task->line->unit, 'was' => $plan(), 'now' => null];
        $nothing = ['new_quantity' => null, 'new_starts_on' => null, 'new_ends_on' => null, 'is_leaving' => false];
        if ($task->is_leaving) {
            $task->forceFill([...$nothing, 'removed_in' => $number] + ($wasDone ? [] : ['over_at' => now()]));

            return $change;
        }
        $isFirst = ! $task->isInForce();
        $task->forceFill(array_combine(ScheduleTask::PLAN, array_map(fn (string $field) => $task->wanted($field), ScheduleTask::PLAN)))->forceFill($nothing);
        if ($isFirst) {
            $task->forceFill(['first_quantity' => $task->quantity, 'first_starts_on' => $task->starts_on, 'first_ends_on' => $task->ends_on]);
        }
        // Whoever approves new days for a work that goes on starts from what is done: the days lost before are not counted against it any more.
        $task->forceFill($done->isPositive() ? self::from($task, $done, $goesOn) : ['from_on' => $task->starts_on, 'from_quantity' => '0']);
        if ($done->isLessThan($task->quantity)) {
            $task->over_at = null;
        } elseif (! $wasDone) {
            $task->over_at = now();
        }

        return [...$change, 'now' => $plan()];
    }

    /** The rest of the plan is counted from what is done. */
    private static function from(ScheduleTask $task, BigDecimal $done, int $goesOn): array
    {
        return ['from_on' => Workdays::day(max($goesOn, Workdays::from($task->starts_on))), 'from_quantity' => (string) $done];
    }

    /**
     * The new days of a work follow from its new volume and the speed it had. Nobody has said that it makes up for what it is behind: it is behind still, and goes no faster than before.
     *
     * @return array{}|array{from_on: Carbon, from_quantity: string} from where its plan is counted. Nothing: from its first day, as it has not begun
     */
    private static function counted(PlannedWork $work, int $today): array
    {
        return match (true) {
            ! $work->hasBegun() => [],
            // All of it should have been done by now, and what is added can only be done from today on, see ChangeDays::propose().
            $today > $work->end => ['from_on' => Workdays::day($today), 'from_quantity' => (string) $work->quantity],
            default => $work->task->only(['from_on', 'from_quantity']),
        };
    }

    /**
     * What the plan in force becomes when a change of the contract is approved: its own works, and those that have to wait for them longer now. How long these take does not change. What others have written down
     * and nobody has approved yet is not part of it.
     *
     * @param  array<int, ?array{BigDecimal|string, int, int}>  $changes  by work: how much more or less, and by how many working days its first and its last day move. Null: it leaves the schedule
     * @return array<int, ?array{string, string, string}> the volume, the first and the last day, only of works that change
     */
    public static function foresee(Schedule $schedule, array $changes): array
    {
        $new = $own = [];
        foreach ($changes as $id => $change) {
            $task = $schedule->tasks->get($id);
            if (! $task?->isInForce()) {
                continue;
            }
            $new[$id] = $change ? [(string) $task->volume('quantity')->plus($change[0]), Workdays::day(Workdays::from($task->starts_on) + $change[1])->format('Y-m-d'), Workdays::day(Workdays::number($task->ends_on) + $change[2])->format('Y-m-d')] : null;
            $own[] = $task;
        }
        $follow = $schedule->dependents(...$own);
        $now = fn (ScheduleTask $task) => [(string) $task->quantity, $task->starts_on->format('Y-m-d'), $task->ends_on->format('Y-m-d')];
        $plan = function (ScheduleTask $task) use (&$new, $now) {
            return array_key_exists($task->id, $new) ? $new[$task->id] : $now($task);
        };
        $tasks = $schedule->tasks->filter(fn (ScheduleTask $task) => $task->isInForce())->all();
        foreach (Schedule::inOrder($tasks, fn (ScheduleTask $task) => $task->previous->keyBy('id')->all()) as $task) {
            if (! isset($follow[$task->id]) || ! $plan($task) || self::isFixed($schedule, $task)) {
                continue;
            }
            // A work of the change itself may wait for another one of its works.
            [$volume, $starts, $ends] = $plan($task);
            $after = $task->previous->toBase()->filter(fn (ScheduleTask $before) => isset($tasks[$before->id]) && $plan($before) && ($schedule->works->get($before->id)->isOpen() || array_key_exists($before->id, $new)))
                ->map(fn (ScheduleTask $before) => Workdays::number($plan($before)[2]))->max();
            if ($after !== null && $after >= Workdays::from($starts)) {
                $new[$task->id] = [$volume, Workdays::day($after + 1)->format('Y-m-d'), Workdays::day($after + Workdays::between($starts, $ends))->format('Y-m-d')];
            }
        }

        return array_filter($new, fn (?array $work, int $id) => $work === null || $work !== $now($tasks[$id]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Puts it into force. What waits for an approval goes on waiting, only not for the works of the change itself. Null if nothing changes in the plan in force.
     *
     * @param  array<int, ?array{BigDecimal|string, int, int}>  $changes  see foresee(). Of a line that is gone also the works that nobody has approved yet
     * @param  array<int>  $written  the works whose volume and days somebody has written down. What the others get follows from the change
     */
    public function enact(Project $project, User $user, string $reason, string $formKey, array $changes, array $written): ?ScheduleVersion
    {
        return $project->exclusively(function () use ($project, $user, $reason, $formKey, $changes, $written) {
            if ($known = ScheduleVersion::firstWhere('form_key', $formKey)) {
                return $known;
            }
            $schedule = new Schedule($project);
            // A work of a line that is gone goes too. What nobody has approved yet is no part of any version.
            $this->erase($schedule->tasks->only(array_keys(array_filter($changes, is_null(...))))->reject(fn (ScheduleTask $task) => $task->isInForce()));
            if (! $new = self::foresee($schedule, $changes)) {
                return null;
            }
            $tasks = $schedule->tasks->only(array_keys($new));
            $settled = $schedule->settle($tasks->pluck('estimate_line_id')->all(), fn (ScheduleTask $task) => array_key_exists($task->id, $new) ? ($new[$task->id] ? [$new[$task->id][0], Carbon::parse($new[$task->id][1]), Carbon::parse($new[$task->id][2])] : null)
                : ($task->isInForce() ? [$task->quantity, $task->starts_on, $task->ends_on] : null));
            $number = self::nextNumber($project);
            $said = $tasks->map(function (ScheduleTask $task) use ($schedule, $new, $settled, $changes, $written, $number) {
                $wanted = $task->isChanged() && ! array_key_exists($task->id, $changes) ? [$task->is_leaving, ...array_map($task->wanted(...), ScheduleTask::PLAN), $task->length()] : null;
                $work = $schedule->works->get($task->id);
                $wasDone = $work?->isDone() ?? false;
                $counted = $new[$task->id] === null || in_array($task->id, $written, true) ? [] : self::counted($work, $schedule->now);
                $new[$task->id] === null ? $task->forceFill(['is_leaving' => true]) : $task->forceFill(['is_leaving' => false])->want(...$new[$task->id]);
                $change = $this->enforce($task, $settled[$task->estimate_line_id][$task->id] ?? BigDecimal::zero(), $schedule->line($task->estimate_line_id)->goesOn, $number, $wasDone);
                $task->forceFill($counted);
                if ($wanted) {
                    [$isLeaving, $quantity, $starts, $ends, $length] = $wanted;
                    $first = max(Workdays::from($starts), Workdays::from($task->starts_on));
                    $task->want($quantity, Workdays::day($first), Workdays::day($first + $length - 1))->forceFill(['is_leaving' => $isLeaving]);
                }

                return $change;
            })->values()->all();
            self::saveAll($tasks);
            LineProgress::keep($schedule, $settled);
            // Works and edits that nobody has approved yet wait for these as well, see change(). What is done may belong to another work of its line now, and that one has begun.
            if ($schedule->changed()->isNotEmpty()) {
                $this->arrange(new Schedule($project));
            }

            return $this->write($project, $user, $number, $reason, $said, $formKey);
        }, warns: false);
    }

    /** Everything that waits is thrown away, and the plan in force stays as it is. */
    public function discard(Project $project, callable $unchanged): void
    {
        $project->exclusively(function () use ($project, $unchanged) {
            $schedule = new Schedule($project);
            $unchanged($schedule);
            $changed = $schedule->changed();
            [$known, $drafts] = $changed->partition(fn (ScheduleTask $task) => $task->isInForce());
            self::saveAll($known->each(fn (ScheduleTask $task) => $task->forceFill(['new_quantity' => null, 'new_starts_on' => null, 'new_ends_on' => null, 'is_leaving' => false])));
            $this->erase($drafts);
            if ($changed->isNotEmpty()) {
                journal("Qrafikin təsdiqlənməmiş dəyişiklikləri silindi: {$changed->count()} iş", $project);
            }
        }, warns: false);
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
            $task->forceFill(['quantity' => (string) $work->done, ...self::from($task, $work->done, $work->goesOn), 'new_quantity' => null, 'new_starts_on' => null, 'new_ends_on' => null, 'is_leaving' => false, 'over_at' => now()])->save();

            return $this->write($task->project, $user, self::nextNumber($task->project), "İş bitib. {$reason}", [$change], $formKey);
        });
    }

    /** The new version of the estimate does not have these lines any more, and that ends their works. @param array<int> $lines */
    public static function leftOut(Project $project, array $lines): void
    {
        $tasks = ScheduleTask::present()->where('project_id', $project->id)->whereNotNull('quantity')->whereIntegerInRaw('estimate_line_id', $lines);
        if ($lines && $tasks->exists()) {
            $open = (new Schedule($project, $lines))->works->reject(fn (PlannedWork $work) => $work->isDone())->keys();
            ScheduleTask::whereKey($open)->toBase()->update(['over_at' => now()]);
        }
    }
}
