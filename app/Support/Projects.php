<?php

namespace App\Support;

use App\Models\Change;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\Notice;
use App\Models\Performer;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\Task;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Change\Changes;
use App\Support\Change\Unagreed;
use App\Support\Control\Duties;
use App\Support\Estimate\Estimates;
use App\Support\Labour\Deals;
use App\Support\Labour\Machines;
use App\Support\Labour\Salary;
use App\Support\Labour\Undone;
use App\Support\Money\Coverage;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** The card of a project: from the day it is opened until it is closed, and opened again. */
class Projects
{
    /** Pressing the button twice makes one project. */
    public function open(User $user, array $data): Project
    {
        // Two projects made at the same moment would get the same code, so the second one tries again.
        return retry(3, fn () => DB::transaction(function () use ($user, $data) {
            // First a write that changes nothing: SQLite refuses one that comes after reading if somebody else has written since.
            DB::table('users')->where('id', $user->id)->update(['username' => DB::raw('username')]);
            if ($known = isset($data['form_key']) ? Project::firstWhere('form_key', $data['form_key']) : null) {
                return $known;
            }
            $project = Project::create($data);
            $project->members()->attach($user);
            Duties::sync();
            journal('Layihə yaradıldı', $project);

            return $project;
        }), 100, fn (Throwable $error) => $error instanceof UniqueConstraintViolationException);
    }

    /** @param callable(): void $unchanged refuses if someone else has saved this card in the meantime */
    public function save(Project $project, array $data, callable $unchanged): void
    {
        $project->exclusively(function () use ($project, $data, $unchanged) {
            $project->refresh();
            $unchanged();
            $was = self::stage($project);
            $project->update($data);
            if (! $project->wasChanged()) {
                return;
            }
            if ($project->wasChanged('status')) {
                Duties::sync();
                Project::mustWarn();
            }
            $now = self::stage($project);
            journal('Layihə dəyişdirildi'.($now === $was ? '' : ". Status: {$now}. Əvvəl: {$was}"), $project);
        }, warns: false);
    }

    /** The status and, if it is known, the day of the handover. */
    private static function stage(Project $project): string
    {
        return Project::STATUSES[$project->status].($project->handed_on ? ", {$project->handed_on->format('d.m.Y')}" : '');
    }

    /** @param array{code: string, name: string} $data */
    public function addSite(Project $project, array $data): Site
    {
        return Estimates::open($project, function () use ($project, $data) {
            if ($known = $project->sites()->firstWhere('code', $data['code'])) {
                // The second press finds it there.
                return $known->name === $data['name'] ? $known : throw ValidationException::withMessages(['code' => 'Bu kod başqa binanındır: '.$known->name.'. Başqa kod yazın.']);
            }
            journal("Bina əlavə edildi: {$data['code']}", $project);
            [$only, $site] = [$project->onlySite(), $project->sites()->create($data)];
            // General material was for this one or for all of the project, and nobody had to ask. From now on it is shared.
            if ($only !== null && $project->unsetRelation('sites')->onlySite() === null) {
                Project::mustWarn();
            }

            return $site;
        }, warns: false);
    }

    /**
     * The code stands in the number of every line and stays. The former name is in the journal, because older papers still say it.
     *
     * @param  callable(): void  $unchanged  refuses if someone else has renamed it in the meantime
     */
    public function renameSite(Project $project, Site $site, string $name, callable $unchanged): void
    {
        Estimates::open($project, function () use ($project, $site, $name, $unchanged) {
            // The second press finds it done.
            if (($former = $site->refresh()->name) === $name) {
                return;
            }
            $unchanged();
            $site->update(['name' => $name]);
            // This is the only reminder that calls a building by its name.
            if (Notice::where('project_id', $project->id)->where('type', 'reserve')->exists()) {
                Project::mustWarn();
            }
            journal("Binanın adı dəyişdirildi: {$site->code} {$former} → {$name}", $project);
        }, warns: false);
    }

    /**
     * What the question before the closing names: most of it cannot be done in a closed project any more. In a big project it takes a while to find out.
     *
     * @return list<string|array{string, string}> with the page where it is put right, if it is a single one
     */
    public function unfinished(Project $project, User $user): array
    {
        $unbilled = array_filter(Coverage::load([$project->id]), fn (Coverage $goods) => collect($goods->open)->contains(fn (BigDecimal $rest) => $rest->isPositive()));
        $stock = Supply::amounts($project->id);
        $counts = array_filter([
            // The defects that were found before the handover are tasks as well.
            'Bitməyib: %d tapşırıq' => Task::open()->where('project_id', $project->id)->count(),
            // Two suppliers may have brought the same material.
            'Gəlib, amma invoysu yoxdur: %d material' => collect($unbilled)->keys()->unique(fn (string $key) => Str::afterLast($key, '.'))->count(),
            // Unlike the rest of this list they do not wait until the project is opened again, see Changes::close().
            'Qərar verilməyib: %d dəyişiklik sorğusu. Layihə bağlananda geri götürüləcək' => Change::open()->where('project_id', $project->id)->count(),
            'Razılaşdırılmamış iş və material: %d mövqe' => $project->contract ? (new Unagreed($project))->rows->count() : 0,
            'Təsdiq gözləyir: %d hesabat' => DailyReport::where('project_id', $project->id)->where('status', 'sent')->count(),
            'Təsdiq gözləyir: %d material köçürməsi' => Transfer::where('project_id', $project->id)->where('status', 'waiting')->count(),
            'Təchizatçıdan hələ tam gəlməyib: %d sifariş' => PurchaseOrder::where('project_id', $project->id)->whereIn('status', PurchaseOrder::OPEN)->count(),
            // Whoever has asked for it still waits. What is only put aside for a building waits for nobody.
            'Sifarişlər üçün ayrılıb, hələ sahəyə verilməyib: %d material' => count(array_filter(Kept::of($project->id, $stock, isWhole: true), fn (Kept $item) => $item->claims() !== [])),
            'Anbarda və sahədə qalıb: %d material' => count(array_filter($stock, fn (ItemStock $item) => $item->onHand()->isPositive())),
        ]);
        $sums = new Sums([$project->id]);
        $undone = Undone::of($project, $sums->wages())->groupBy('kind')->map(fn (Collection $some, string $kind) => self::undone($project, $user, $kind, $some));

        return [...array_map('sprintf', array_keys($counts), $counts), ...$undone->values(), ...self::unpaidDays($project), ...self::machines($project), ...self::owed(new ProjectMoney($project, $sums), $user)];
    }

    /**
     * "Nə etmək lazımdır" on the page of the masters shows only what this person can put right himself. Of the rest the question says whose it is, and leads to where he can read about it.
     *
     * @param  Collection<int, Undone>  $some  all of one kind
     * @return array{string, string}
     */
    private static function undone(Project $project, User $user, string $kind, Collection $some): array
    {
        $mine = $some->filter(fn (Undone $one) => $one->isFor($user));
        $others = $mine->count() < $some->count() && isset(Undone::OTHERS[$kind]) ? '. '.Undone::OTHERS[$kind] : '';

        return [Undone::KINDS[$kind].': '.Text::some($some->pluck('name')->all(), 5).$others, $mine->isEmpty() ? $some[0]->url($user) : route('deals', $project->id).'#ne-etmeli'];
    }

    /**
     * Whoever is paid by the month or by the day and still works there today. Closing the project ends his work as well, and then nobody can confirm the days of this month any more.
     *
     * @return list<array{string, string}>
     */
    private static function unpaidDays(Project $project): array
    {
        $today = today()->format('Y-m-d');
        // Whoever has left before has a month that is over, see Undone.
        $rows = array_filter(Salary::of($project->id, today()), fn (object $row) => $row->accrual === null && $row->days->isPositive() && $row->from <= $today && ($row->deal->ends_on === null || substr($row->deal->ends_on, 0, 10) >= $today));
        $names = $rows === [] ? [] : Performer::whereIntegerInRaw('id', array_map(fn (object $row) => $row->deal->performer_id, $rows))->orderBy('id')->pluck('name', 'id')->all();
        // Whose last day is today has left already: his days can be confirmed at once.
        [$leaving, $working] = collect($rows)->partition(fn (object $row) => $row->deal->ends_on !== null && substr($row->deal->ends_on, 0, 10) === $today)->map(fn (Collection $some) => array_values(array_intersect_key($names, $some->keyBy(fn (object $row) => $row->deal->performer_id)->all())));
        $say = fn (array $names, string $what) => 'Bu ayın maaşı hələ təsdiqlənməyib: '.Text::some($names, 5).". {$what}";

        return array_values(array_filter([
            $leaving === [] ? null : [$say($leaving, 'Günlərini təsdiqləyin.'), route('salaries', [$project->id, 'ay' => substr($today, 0, 7)])],
            $working === [] ? null : [$say($working, 'Əvvəlcə “İşdən çıxıb” yazın və günlərini təsdiqləyin.'), route('deals', $project->id)],
        ]));
    }

    /**
     * The machines that nobody has written off yet. They leave with the closing, see Deals::closeAll(), and whatever they have worked since the last report is lost.
     *
     * @return list<array{string, string}>
     */
    private static function machines(Project $project): array
    {
        $here = Machines::here($project->id)->map(fn (Deal $deal) => $deal->machine->title())->all();

        return $here === [] ? [] : [['Texnika hələ ərazidədir: '.Text::some($here, 5).'. Layihə bağlananda getmiş sayılacaq', route('deals', $project->id).'#texnika']];
    }

    /** @return list<string> whom the money is owed to, and how much for whoever may know it */
    private static function owed(ProjectMoney $money, User $user): array
    {
        $whom = ['suppliers' => 'təchizatçılara', 'performers' => 'ustalar və texnika üzrə', 'expenses' => 'əlavə xərclər üzrə'];
        $parts = array_filter(array_map(fn (string $part) => $money->parts[$part]->debt, array_combine(array_keys($whom), array_keys($whom))), fn (BigDecimal $debt) => $debt->isPositive());
        if ($parts === []) {
            return [];
        }
        // Whoever may not know what masters earn could count it out of the other sums.
        $sees = $user->seesCash() && ! $money->isClosedTo($user);
        $named = array_map(fn (string $part) => $whom[$part].($sees && count($parts) > 1 ? ' '.azn($parts[$part]) : ''), array_keys($parts));

        return ['Ödənilməmiş borc'.($sees ? ': '.azn($money->debt).' AZN' : ' var').' ('.implode($sees ? '; ' : ', ', $named).'). Borc ödənilənə qədər layihəni “Təhvil verilib” statusunda saxlamaq daha yaxşıdır.'];
    }

    /** Nothing can be written in it any more, see Project::exclusively(), but debts can still be paid. */
    public function close(Project $project): void
    {
        $project->exclusively(function () use ($project) {
            $was = self::stage($project->refresh());
            $project->update(['status' => 'closed']);
            Duties::sync();
            Deals::closeAll($project);
            Notices::close($project);
            journal("Layihə bağlandı. Əvvəl: {$was}", $project);
            Changes::close($project);
        });
    }

    /** With a day of the handover it goes back to handed over, and otherwise to work. Pressing the button twice opens it once. */
    public function reopen(Project $project, string $reason): bool
    {
        return all_or_nothing(function () use ($project, $reason) {
            if (! Project::whereKey($project->id)->where('status', 'closed')->update(['status' => DB::raw("case when handed_on is null then 'active' else 'handed' end")])) {
                return false;
            }
            // From here on it is open, so the rest is done like everything else in a project, and the warnings are counted at the end of it.
            $project->refresh()->exclusively(function () use ($project, $reason) {
                Project::labourChanged();
                Duties::sync();
                journal('Layihə yenidən açıldı. Status: '.self::stage($project).". Səbəb: {$reason}", $project);
            });

            return true;
        });
    }
}
