<?php

namespace App\Support\Labour;

use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\Machine;
use App\Models\Performer;
use App\Models\Project;
use App\Models\User;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The machines: their cards, and when each of them comes to a project and leaves it again. What is paid for one stands in its terms, like that of a master, see Deals. */
class Machines
{
    /** What somebody writes about a machine in a project besides whose it is and how it is paid. */
    private const BOXES = ['site_id', 'responsible_id', 'starts_on', 'came_time', 'ends_on', 'gone_time', 'operator', 'with_fuel', 'with_operator', 'with_transport'];

    /** What an old page is told about a machine whose arrival was written by mistake, see Deals::drop(). */
    public const DROPPED = 'Bu texnikanın gəlişi səhvən yazılmışdı və silinib. Texnika buradadırsa, “Texnika gəldi” ilə yenidən yazın.';

    /** Whoever rents out a machine and stands in no list yet gets such a card. */
    private const OWNER = ['kind' => 'company', 'speciality' => 'texnika sahibi'];

    public function __construct(private readonly Deals $deals, private readonly Performers $performers) {}

    /**
     * "Texnika gəldi": a machine stands at the gate. Its card comes along with it if nobody has written it down before. It is paid by the hour until somebody says something else, and what an hour costs is written later.
     *
     * @param  array{machine_id?: ?int, kind?: ?string, number?: ?string, whom: ?array, site_id: ?int, responsible_id: ?int, starts_on: string, came_time: string, operator: ?string, with_fuel: bool, with_operator: bool, with_transport: bool, elsewhere?: ?string, form_key: string}  $data
     *     whom: whose it is, see Performers::take(), or null if it is ours; elsewhere: the answer to the question whether it stands in two places, see mustBeAlone()
     */
    public function arrive(Project $project, User $user, array $data): Deal
    {
        $data['form_key'] = Labour::key($data);

        return Labour::change($project, function () use ($project, $user, $data) {
            if ($known = Deal::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $owner = $this->owner($user, $data['whom']);
            $machine = $this->take($user, $data, $owner === null);
            $deal = new Deal([...Arr::only($data, self::BOXES), 'project_id' => $project->id, 'performer_id' => $owner?->id, 'machine_id' => $machine->id, 'kind' => 'hour', 'unit' => Deal::OF_MACHINES['hour'], 'user_id' => $user->id, 'form_key' => $data['form_key']]);
            $deal->setRelation('project', $project)->setRelation('performer', $owner)->setRelation('machine', $machine);
            $this->mustBeAlone($deal, $user, $data['elsewhere'] ?? null, isset($data['machine_id']) ? 'project' : 'number');
            $deal->save();
            journal("Texnika gəldi: {$deal->said()}, {$deal->came()}", $project);

            return $deal;
        });
    }

    private function owner(User $user, ?array $whom): ?Performer
    {
        return $whom === null ? null : $this->performers->take($user, [...$whom, ...self::OWNER]);
    }

    /** One out of the list, the one that has this number already, or a new one. Until the end of the operation nobody else writes where it stands. */
    private function take(User $user, array $data, bool $isOwn): Machine
    {
        if ($id = $data['machine_id'] ?? null) {
            $machine = self::hold($id) ?? $this->refuse('project', 'Bu texnika artıq siyahıda yoxdur. Yenidən seçin.');
        } else {
            self::alone();
            $machine = ($known = Machine::numbered($data['number'] ?? null)) ? self::hold($known->id) : $this->create($user, [...Arr::only($data, ['kind', 'number', 'form_key']), 'is_own' => $isOwn]);
        }
        if ($machine->is_own !== $isOwn) {
            $this->refuse('whose', $isOwn ? "{$machine->title()} siyahıda başqasının texnikası kimi yazılıb: sahibini seçin. İndi bizimdirsə, əvvəlcə onun kartını düzəldin."
                : "{$machine->title()} siyahıda bizim texnika kimi yazılıb: “Bizimdir” seçin. İndi başqasınındırsa, əvvəlcə onun kartını düzəldin.");
        }

        return $machine;
    }

    private function create(User $user, array $data): Machine
    {
        $machine = Machine::create([...$data, 'kind' => Text::clean($data['kind']), 'number' => Text::clean($data['number'] ?? '') ?: null, 'user_id' => $user->id]);
        journal("Texnika siyahıya yazıldı: {$machine->title()}");

        return $machine;
    }

    /**
     * What stands about a machine in one project. How it is paid changes only as long as nobody has written its time: hours do not turn into trips. Whose it is stays, too, once the owner has got money here. The days can always be put right, if the written time stays between them.
     *
     * @param  array  $data  as in arrive(), with kind, ends_on and gone_time. whom: false if the page did not ask whose it is; kind: null if it did not ask how it is paid
     * @param  callable(): void  $unchanged  refuses if someone else has changed it in the meantime
     */
    public function update(Deal $deal, User $user, array $data, callable $unchanged): void
    {
        Labour::change($deal->project, function () use ($deal, $user, $data, $unchanged) {
            if ($deal->refresh()->isNever()) {
                $this->refuse('project', self::DROPPED);
            }
            $isWritten = $this->deals->once($deal, $unchanged, function () use ($deal, $user, $data, $unchanged) {
                $kind = $data['kind'] ?? $deal->kind;
                $isAsked = $data['whom'] !== false && ! ($isUsed = Deals::isUsed($deal));
                $isTimed = self::isTimed($deal);
                if ($isTimed && $kind !== $deal->kind || ($isUsed ?? false) && ! self::isOf($deal, $data['whom'])) {
                    // The page is older than the first hours, and asked for more than can be changed now. Nobody is told that it was written.
                    $unchanged();
                    $kind = $isTimed ? $deal->kind : $kind;
                }
                $owner = $isAsked ? $this->owner($user, $data['whom']) : $deal->performer;
                // An hour costs something else than a trip, and our own machine costs nothing at all.
                $isAnother = $kind !== $deal->kind || $owner === null;
                if ($isGiven = ($owner === null) !== $deal->isOwn()) {
                    // The card changes along with it, and whoever writes on a card has the whole list first.
                    self::alone();
                }
                $deal->setRelation('machine', self::hold($deal->machine_id))->setRelation('performer', $owner);
                if ($isGiven) {
                    $this->giveTo($deal, $owner === null);
                }
                $deal->fill([...Arr::only($data, self::BOXES), 'kind' => $kind, 'unit' => Deal::OF_MACHINES[$kind], 'performer_id' => $owner?->id]);
                $this->mustBeInOrder($deal);
                if ($deal->isDirty(['starts_on', 'came_time', 'ends_on', 'gone_time'])) {
                    $this->mustBeAlone($deal, $user, $data['elsewhere'] ?? null, 'came_on');
                }
                $deal->save();
                $this->deals->putPrice($deal, $user, [], $isAnother);
            });
            if ($isWritten) {
                journal("Texnikanın şərtləri dəyişdirildi: {$deal->said()}", $deal->project);
            }
        });
    }

    /** Whoever wrote it at the gate had the wrong answer to whose it is, and the card has it from there. */
    private function giveTo(Deal $deal, bool $isOwn): void
    {
        if (Deal::where('machine_id', $deal->machine_id)->whereKeyNot($deal->id)->whereNull('ends_on')->exists()) {
            $this->refuse('whose', 'Bu texnika başqa yerdə də yazılıb və hələ getməyib. Əvvəlcə orada “Getdi” yazılmalıdır.');
        }
        $deal->machine->update(['is_own' => $isOwn, 'owner' => null]);
    }

    /** Whether what an old page says about the owner is what stands here. @param ?array $whom as in arrive() */
    private static function isOf(Deal $deal, ?array $whom): bool
    {
        return match (true) {
            $whom === null || $deal->performer === null => $whom === null && $deal->performer === null,
            isset($whom['performer_id']) => $whom['performer_id'] === $deal->performer_id,
            default => Text::plain((string) $whom['name']) === Text::plain($deal->performer->name),
        };
    }

    /** Somebody has written how long it worked, a draft of a report too, or what is paid for it. What was taken back since counts, too: old papers name it with this owner and this way of paying. */
    public static function isTimed(Deal $deal): bool
    {
        return self::timed([$deal->id]) !== [];
    }

    /** Those of these terms of which isTimed() is true. @param list<int> $deals @return list<int> */
    public static function timed(array $deals): array
    {
        return $deals === [] ? [] : DB::table('report_labours')->select('deal_id')->whereIntegerInRaw('deal_id', $deals)->union(DB::table('accruals')->select('deal_id')->whereIntegerInRaw('deal_id', $deals))->pluck('deal_id')->all();
    }

    /** How a machine comes into the list, for whoever reads that there is none, see Performers::begin(). */
    public static function begin(User $user): string
    {
        return $user->marksWorkers() ? 'Layihədə “Texnika gəldi” düyməsini basın.' : 'Texnika gələndə onu iş icraçısı yazır.';
    }

    /** Those that stand in a project now, whoever has come first at the top. @return Collection<int, Deal> */
    public static function here(int $projectId): Collection
    {
        return Deal::with([...Deal::NAMED, 'site'])->where('project_id', $projectId)->whereNotNull('machine_id')->whereNull('ends_on')->orderBy('starts_on')->orderBy('id')->get()->toBase();
    }

    /** Whose the machines of these terms are, in a list. Two owners of one name are told apart, see Performers::apart(). @param iterable<Deal> $deals @return array<int, string> by the terms */
    public static function owners(iterable $deals): array
    {
        // A page of a list is no collection.
        $deals = collect([...$deals]);
        $names = Performers::apart($deals->pluck('performer')->filter());

        return $deals->mapWithKeys(fn (Deal $deal) => [$deal->id => $names[$deal->performer_id] ?? 'Bizimdir'])->all();
    }

    /** The same for a list of cards: whoever has rented it out last, in whatever project that was. @param iterable<Machine> $machines @return array<int, string> by the machine */
    public static function whose(iterable $machines): array
    {
        $machines = collect([...$machines])->keyBy('id');
        $last = Machine::lastStays($machines->keys()->all())->whereNotNull('performer_id');
        $owners = self::owners($last);

        return $machines->map(fn (Machine $machine) => $machine->is_own ? 'Bizimdir' : ($last->has($machine->id) ? $owners[$last[$machine->id]->id] : $machine->owner ?? 'İcarə'))->all();
    }

    /**
     * Those that have left only because the project was closed, see Deals::closeAll(). As long as it is closed nobody writes anything about them, so nothing of theirs is younger than the closing.
     *
     * @return Collection<int, Deal>
     */
    public static function leftWith(Project $closed): Collection
    {
        return Deal::with('machine')->where('project_id', $closed->id)->whereNotNull('machine_id')->where('updated_at', '>=', $closed->updated_at)->orderBy('starts_on')->orderBy('id')->get()->toBase();
    }

    /**
     * "Getdi".
     *
     * @return bool false if it had left before
     */
    public function go(Deal $deal, Carbon $day, string $time): bool
    {
        return Labour::change($deal->project, function () use ($deal, $day, $time) {
            if ($deal->refresh()->ends_on !== null) {
                return false;
            }
            $deal->fill(['ends_on' => $day, 'gone_time' => $time]);
            $this->mustBeInOrder($deal);
            $deal->save();
            journal("Texnika getdi: {$deal->loadMissing(Deal::NAMED)->said()}, {$deal->gone()}", $deal->project);

            return true;
        });
    }

    /** It leaves after it has come, and whatever is written about its work happened between the two. */
    private function mustBeInOrder(Deal $deal): void
    {
        if ($deal->ends_on !== null && "{$deal->ends_on->format('Y-m-d')} {$deal->gone_time}" < "{$deal->starts_on->format('Y-m-d')} {$deal->came_time}") {
            $this->refuse('gone_on', "Texnika {$deal->came()} gəlib. Getdiyi vaxt bundan əvvəl ola bilməz.");
        }
        [$first, $last] = Deals::workDays($deal);
        if ($first !== null && $first < $deal->starts_on->format('Y-m-d')) {
            $this->refuse('came_on', 'Onun '.Carbon::parse($first)->format('d.m.Y').' tarixində işlədiyi yazılıb. Gəldiyi gün bundan sonra ola bilməz.'.self::unsent($deal, $first));
        }
        if ($last !== null && $deal->ends_on !== null && $last >= day_after($deal->ends_on->format('Y-m-d'))) {
            $this->refuse('gone_on', 'Onun '.Carbon::parse($last)->format('d.m.Y').' tarixində işlədiyi yazılıb. Getdiyi gün bundan əvvəl ola bilməz.'.self::unsent($deal, $last));
        }
    }

    /** That day may stand only in a report that nobody has sent yet, and nobody but its author finds it. @param string $day as the database has it */
    private static function unsent(Deal $deal, string $day): string
    {
        $day = substr($day, 0, 10);
        $reports = DailyReport::with('user')->where('project_id', $deal->project_id)->where('work_date', '>=', $day)->where('work_date', '<', day_after($day))->whereHas('labours', fn (Builder $rows) => $rows->where('deal_id', $deal->id)->where('quantity', '>', 0))->get();

        return $reports->isEmpty() || $reports->contains(fn (DailyReport $report) => ! $report->isOpen()) ? '' : ' Bu vaxt hələ göndərilməyən hesabatdadır, onu müəllifi düzəldir: '.$reports->map(fn (DailyReport $report) => $report->user->full_name)->unique()->implode(', ').'.';
    }

    /**
     * One machine does not stand in two places. Twice in one project is a mistake. In another project most likely nobody has written that it has left, and whoever writes it here cannot do anything about that: he is asked, and says that he means it.
     *
     * @param  ?string  $answer  see mark()
     * @param  string  $field  where it is said that this project has it already
     */
    private function mustBeAlone(Deal $deal, User $user, ?string $answer, string $field): void
    {
        $others = self::others($deal);
        if ($here = $others->firstWhere('project_id', $deal->project_id)) {
            $this->refuse($field, "{$deal->machine->title()} bu vaxt artıq bu layihədədir: gəlib {$here->came()}, ".($here->gone() === null ? 'hələ getməyib.' : "gedib {$here->gone()}."));
        }
        if ($others->isNotEmpty() && $answer !== self::mark($others)) {
            $this->refuse('elsewhere', self::question($others, $user));
        }
    }

    /** Where else it is said to stand at the same time. @return Collection<int, Deal> */
    public static function others(Deal $deal): Collection
    {
        return Deal::with('project')->where('machine_id', $deal->machine_id)->whereKeyNot($deal->id)->when($deal->ends_on, fn (Builder $query) => $query->where('starts_on', '<', day_after($deal->ends_on->format('Y-m-d'))))
            ->where(fn (Builder $last) => $last->whereNull('ends_on')->orWhere('ends_on', '>=', $deal->starts_on->format('Y-m-d')))->orderBy('id')->get()->toBase()->filter($deal->meets(...))->values();
    }

    /** What the answer "it is here" belongs to. If it stands in yet another place in the meantime, somebody has to say it once more. @param Collection<int, Deal> $others */
    public static function mark(Collection $others): string
    {
        return seen($others->map(fn (Deal $deal) => [$deal->id, $deal->came(), $deal->gone()])->all());
    }

    /** A project of others is not named, and what stands there about the machine is not said either. */
    private static function question(Collection $others, User $user): string
    {
        $seen = $user->visibleProjects()->whereIntegerInRaw('projects.id', $others->pluck('project_id'))->pluck('projects.id');
        $mine = $others->whereIn('project_id', $seen);
        $places = $mine->map(fn (Deal $deal) => "“{$deal->project->title()}” layihəsində (gəlib {$deal->came()}".($deal->gone() === null ? ', hələ getməyib)' : ", gedib {$deal->gone()})"))->when($mine->count() < $others->count(), fn (Collection $places) => $places->push('başqa layihədə'));

        return "Bu texnika həmin vaxt {$places->implode(', ')} yazılıb. Oradan gedibsə, orada “Getdi” yazılmalıdır. Texnika həqiqətən buradadırsa, bunu təsdiqləyin.";
    }

    /**
     * Fuel, the operator or the transport may be in the price of a rented machine already, see Deal::INCLUDED. An expense for the same on a day on which it stands here is most likely the same money, so it is asked about.
     *
     * @param  ?string  $covers  what the expense is about, see ExpenseCategory::COVERS
     * @return ?object{text: string, mark: string} the question, and what the tick beside it says yes to; null if there is nothing to ask
     */
    public static function included(Project $project, ?string $covers, string $day): ?object
    {
        $deals = isset(Deal::INCLUDED[$covers]) ? Deal::with('machine')->where('project_id', $project->id)->whereNotNull('machine_id')->whereNotNull('performer_id')->where("with_{$covers}", true)->inForce($day)->orderBy('id')->get()->toBase() : collect();

        return $deals->isEmpty() ? null : (object) [
            'text' => Deal::INCLUDED[$covers].($deals->count() === 1 ? ' bu texnikanın' : ' bu texnikaların').' qiymətinə daxildir: '.Text::some($deals->map(fn (Deal $deal) => $deal->machine->title())->all(), 5).'. Xərc bunun üçündürsə, onu yazmayın: pul iki dəfə sayılar. Başqa şey üçündürsə, bunu təsdiqləyin.',
            'mark' => seen([$covers, $day, $deals->pluck('id')->all()]),
        ];
    }

    /**
     * @param  array{kind: string, number: ?string, is_own: bool, owner: ?string, note: ?string}  $data
     * @param  callable(array): void  $unchanged  refuses if someone else has saved this card in the meantime, unless it says already what is about to be written
     */
    public function rewrite(Machine $machine, array $data, callable $unchanged): void
    {
        $data = [...$data, 'kind' => Text::clean($data['kind']), 'number' => Text::clean($data['number'] ?? '') ?: null, 'owner' => $data['is_own'] ? null : $data['owner']];
        $this->change($machine, function () use ($machine, $data, $unchanged) {
            $unchanged($data);
            if ($other = Machine::numbered($data['number'], $machine->id)) {
                $this->refuse('number', "Bu nömrə ilə siyahıda başqa texnika var: {$other->title()}. Nömrəni yoxlayın.");
            }
            if ($data['is_own'] !== $machine->is_own && $machine->deals()->whereNull('ends_on')->exists()) {
                $this->refuse('is_own', 'Texnika indi layihədədir. Kimin olduğunu oradakı səhifəsində, “Düzəliş et” ilə dəyişin.');
            }
            $former = $machine->title();
            $machine->update($data);
            if ($machine->wasChanged()) {
                journal("Texnikanın kartı dəyişdirildi: {$machine->title()}".($former === $machine->title() ? '' : ". Əvvəl: {$former}"));
            }
            if ($machine->title() !== $former) {
                // The notifications about a price that nobody has written name it.
                Labour::recount(Deal::where('machine_id', $machine->id)->distinct()->pluck('project_id'));
            }
        });
    }

    /** A card that was written by mistake. One that has stood in a project stays: reports name it. */
    public function drop(Machine $machine): void
    {
        $this->change($machine, function () use ($machine) {
            if ($machine->deals()->exists()) {
                $this->refuse('project', 'Bu texnika layihədə yazılıb, ona görə kart silinmir.');
            }
            $machine->delete();
            journal("Texnikanın kartı silindi: {$machine->title()}");
        });
    }

    /** The card as it is now, until the end of the operation. */
    private function change(Machine $machine, callable $work): void
    {
        all_or_nothing(function () use ($machine, $work) {
            self::alone();
            if (DB::table('machines')->where('id', $machine->id)->update(['kind' => DB::raw('kind')])) {
                $machine->refresh();
                $work();
            }
        });
    }

    private static function hold(int $id): ?Machine
    {
        return Machine::lockForUpdate()->find($id);
    }

    /** Two foremen may write down the same new number at one moment: the second one waits here and finds the card, see Performers::alone(). */
    private static function alone(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('lock table machines in share row exclusive mode');
        }
    }

    private function refuse(string $field, string $text): never
    {
        throw ValidationException::withMessages([$field => $text]);
    }
}
