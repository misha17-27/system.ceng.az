<?php

namespace App\Support\Labour;

use App\Models\Accrual;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\User;
use App\Support\Exact;
use App\Support\Money\Wages;
use App\Support\Schedule\Warning;
use App\Support\Text;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Something about the masters and the machines of a project that is not known or not decided yet, and the page where it is put right. "Nə etmək lazımdır" on the page of the masters, the reasons beside "natamam",
 * the notifications and the question before closing a project all come from here. Whatever leaves something out of the cost, see Wages::of(), has to have a row here.
 */
readonly class Undone
{
    /** What is wrong, in the order in which it is put right: without terms there is no price, and without a price no sum. */
    public const KINDS = [
        'terms' => 'Şərtlər yazılmayıb', 'wage_price' => 'Qiymət yazılmayıb', 'accrual' => 'Hesablama təsdiq gözləyir', 'salary' => 'Ay təsdiqlənməyib', 'left' => 'İş haqqı hesablanmayıb',
        'package' => 'Paket bölünməyib', 'montage' => 'Eyni işdir? Cavab yazılmayıb', 'wage_over' => 'Qəbul ediləndən çox hesablanıb',
    ];

    /** What to do about it, see advice(). */
    private const ADVICE = [
        'terms' => 'Haqqının necə hesablandığını və qiymətini yazın.',
        'wage_price' => 'Razılaşdığınız qiyməti yazın. O vaxta qədər məbləğ məlum deyil.',
        'accrual' => 'Yoxlayın və təsdiqləyin. Düz deyilsə, səbəbini yazıb rədd edin.',
        'salary' => 'Günləri yoxlayın və ayı təsdiqləyin.',
        'left' => 'İş qəbul edilib, amma haqqı heç kimə yazılmayıb. Ustaya hesablayın və ya öz işçilərinizin gördüyünü yazın.',
        'package' => 'İnvoysdakı qiymətin nə qədəri montajdır? Yazılana qədər ustanın haqqı sayılmır.',
        'montage' => 'Bu işin montajı təchizatçının invoysunda da var. Ustanın gördüyü həmin işdirsə, iki dəfə sayılmamalıdır.',
        'wage_over' => 'Artıq hesablamanı ləğv edin və ya “Əvvəl hesablaşılıb” həcmini azaldın.',
    ];

    /** The same for whoever cannot do it himself: whom it waits for. What is not here anybody can do who closes a project. */
    public const OTHERS = [
        'wage_price' => 'Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazır.',
        'accrual' => 'Özünüz yazdığınızı başqa layihə rəhbəri və ya şirkət rəhbəri təsdiqləyir.',
        'package' => 'Montajın məbləğini maliyyə əməkdaşı və ya şirkət rəhbəri yazır.',
    ];

    /** Who puts it right, see User. About a single accrual the accrual itself knows it. */
    private const RIGHTS = [
        'terms' => 'editsTerms', 'wage_price' => 'editsPrices', 'salary' => 'approvesReports', 'left' => 'editsTerms', 'package' => 'editsMoney', 'montage' => 'approvesReports', 'wage_over' => 'approvesReports',
    ];

    /** These are counted all the same, and perhaps too much. The others leave something out. */
    private const COUNTED = ['montage', 'wage_over'];

    /**
     * @param  string  $key  the same for as long as it is about the same thing
     * @param  string  $name  who or what it is about. Neither here nor in the hint is there ever a sum
     * @param  string  $url  where it is put right
     * @param  string  $page  where everybody can read about it who sees the masters
     * @param  string  $mark  whoever has read of it is told again when this changes. Several things stand between "|", and then only a new one of them is told
     * @param  bool  $ofMachine  the terms are those of a machine, and the manager may still say how it is paid: it stands there before anybody has said so, and once its time is written that changes no more
     */
    private function __construct(
        public string $kind,
        public string $key,
        public string $name,
        public string $hint,
        private string $url,
        private string $page,
        private bool $isOpen,
        private string $mark = '',
        private ?Accrual $accrual = null,
        public bool $ofMachine = false,
    ) {}

    /**
     * @param  ?Wages  $wages  if the page has counted them already
     * @return Collection<int, self> in the order of KINDS, and within a kind the oldest first
     */
    public static function of(Project $project, ?Wages $wages = null): Collection
    {
        $wages ??= new Wages([$project->id]);
        $here = fn (array $rows) => array_filter($rows, fn (object $row) => $row->project_id === $project->id);
        [$rows, $montage, $asked, $months, $found] = [$here($wages->deals), $here($wages->montage), [], [], []];
        $jobs = array_filter($here($wages->jobs), fn (object $job) => $job->left->isPositive() || $job->over->isPositive());
        foreach (array_keys($wages->asked) as $pair) {
            [$deal, $line] = explode('.', $pair);
            if (isset($rows[$deal])) {
                $asked[$deal][] = Invoice::called($montage[$line]->number);
            }
        }
        $isNamed = fn (object $row) => Wages::lacksPrice($row) || $row->unpriced || $row->waits || $row->due !== [] || $row->held->isPositive() || isset($asked[$row->id]) || $row->job_id !== null && isset($jobs[$row->job_id]);
        $deals = ($ids = array_keys(array_filter($rows, $isNamed))) === [] ? collect() : Deal::with(Deal::NAMED)->whereIntegerInRaw('id', $ids)->orderBy('id')->get()->keyBy('id');
        if ($deals->isEmpty()) {
            return collect();
        }
        // In five years a project has thousands of terms, so nothing is looked for among all of them again and again.
        [$people, $byJob] = [$deals->map(fn (Deal $deal) => $deal->performer->name)->all(), $deals->toBase()->groupBy('job_id')];
        // Two men may have one name.
        $names = fn (array $ids): array => array_values(array_combine(array_map(fn (int $id) => $rows[$id]->performer_id, $ids), array_map(fn (int $id) => $people[$id], $ids)));
        // Not every page of the masters is there yet, and then the nearest one is.
        $to = fn (string $route, mixed $what, string $else): string => Route::has($route) ? route($route, $what) : $else;
        $add = function (string $kind, int|string $id, string $name, string $hint, string $page, ?string $url = null, string $mark = '', ?Accrual $accrual = null, bool $ofMachine = false) use ($project, &$found): void {
            $found[$kind][] = new self($kind, "{$kind}:{$id}", $name, $hint, $url ?? $page, $page, ! $project->isClosed(), $mark, $accrual, $ofMachine);
        };

        // Paid by the hour is what the system writes at the gate, so whoever knows better has not said it yet.
        $unsaid = $deals->filter(fn (Deal $deal, int $id) => $deal->machine_id !== null && $deal->kind === 'hour' && Wages::lacksPrice($rows[$id]))->keys()->all();
        $unsaid = array_flip(array_diff($unsaid, Machines::timed($unsaid)));

        foreach (array_intersect_key($rows, $deals->all()) as $id => $row) {
            [$deal, $page] = [$deals[$id], route('deals.show', $id)];
            if (Wages::lacksPrice($row) && $deal->isUnknown()) {
                $add('terms', $id, $deal->performer->name, $deal->days(), $page, route('deals.edit', $id));
            } elseif (Wages::lacksPrice($row) || $row->unpriced) {
                $add('wage_price', $id, $deal->said(), $row->rates ? 'bəzi hesablamaların məbləği məlum deyil' : $deal->days(), "{$page}#qiymet", mark: $row->rates ? 'some' : '', ofMachine: isset($unsaid[$id]));
            }
            if (isset($asked[$id])) {
                $add('montage', $id, $deal->said(), implode(', ', $asked[$id]), "{$page}#montaj");
            }
            // Without a price a month cannot be confirmed: that is said above, to whoever writes it.
            foreach (Wages::lacksPrice($row) ? [] : $row->due as $month) {
                $months[$month][] = $id;
            }
        }
        if (array_sum(array_column($rows, 'waits'))) {
            foreach (Accrual::with(['stage', 'user'])->where('project_id', $project->id)->where('status', 'waiting')->orderBy('id')->get() as $accrual) {
                $deal = $deals[$accrual->deal_id];
                $what = $accrual->quantity === null ? $accrual->about() : qty($accrual->quantity)." {$deal->unit}, {$accrual->about()}";
                $add('accrual', $accrual->id, $deal->said(), "{$what}, yazıb: {$accrual->user->full_name}", $to('accruals.show', $accrual->id, route('deals.show', $deal->id).'#hesablamalar'), accrual: $accrual);
            }
        }
        ksort($months);
        foreach ($months as $month => $ids) {
            // Somebody has left and is paid at once. When the month is over it is everybody's turn, and that has to be said again.
            $isOver = $month < today()->format('Y-m');
            $left = array_unique(array_map(fn (int $id) => "left{$rows[$id]->performer_id}", $ids));
            $add('salary', $month, self::monthName($month), count($who = $names($ids)).' nəfər: '.Text::some($who, 5), $to('salaries', [$project->id, 'ay' => $month], route('deals', $project->id)), mark: $isOver ? 'over' : implode('|', $left));
        }
        foreach ($jobs as $job) {
            $partners = $byJob[$job->id];
            $who = implode(', ', $names($partners->pluck('id')->all()));
            if ($job->left->isPositive()) {
                // Whoever works there today is asked first, and otherwise the last one who did. For somebody who has not begun yet nothing can be written.
                $deal = $partners->first(fn (Deal $deal) => $deal->isInForce(today())) ?? $partners->sortBy(fn (Deal $deal) => [! $deal->starts_on->isFuture(), $deal->starts_on])->last();
                $add('left', $job->id, qty($job->left)." {$job->unit}, {$deal->work()}", $who, route('deals.show', $deal->id));
            }
            if ($job->over->isPositive()) {
                $most = $partners->reduce(fn (?Deal $most, Deal $deal) => $most !== null && $rows[$most->id]->done->isGreaterThanOrEqualTo($rows[$deal->id]->done) ? $most : $deal);
                $add('wage_over', $job->id, qty($job->over)." {$job->unit}, {$most->work()}", $who, route('deals.show', $most->id).'#hesablamalar');
            }
        }
        foreach ($montage as $line => $row) {
            // It is divided for the sake of whoever has earned something: for nobody else does it make a difference.
            if ($ids = array_values(array_filter($row->holds, fn (int $id) => $rows[$id]->held->isPositive()))) {
                $add('package', $line, Invoice::called($row->number).", {$deals[$ids[0]]->work()}", 'haqqı gözləyir: '.implode(', ', $names($ids)), route('deals.show', $ids[0]).'#montaj', $to('invoices.split', [$row->invoice_id, $line], route('invoices.show', $row->invoice_id)));
            }
        }

        return collect(array_keys(self::KINDS))->flatMap(fn (string $kind) => $found[$kind] ?? []);
    }

    /** Whether this very person has something to do about it. Of a machine the foreman has only said that it is there: whoever writes the terms says how it is paid, and then somebody else what it costs. */
    public function isFor(User $user): bool
    {
        return $this->isDoneBy($user) || $this->ofMachine && $user->editsTerms();
    }

    /** Whether nobody else is needed to put it right. */
    public function isDoneBy(User $user): bool
    {
        return $this->accrual === null ? $user->{self::RIGHTS[$this->kind]}() : $this->accrual->canBeDecidedBy($user);
    }

    /** What this person has to do about it: whoever has no box for a price is not asked for one. */
    public function advice(User $user): string
    {
        return match (true) {
            $user->editsPrices() => self::ADVICE[$this->kind],
            $this->ofMachine => 'Haqqı saatla hesablanmırsa, bunu texnikanın səhifəsində dəyişin. '.self::OTHERS['wage_price'],
            $this->kind === 'terms' => 'Haqqının necə hesablandığını yazın.',
            default => self::ADVICE[$this->kind],
        };
    }

    /** Who has written down what waits for a decision. Null where nothing does. */
    public function authorId(): ?int
    {
        return $this->accrual?->user_id;
    }

    /** Where this person puts it right, or at least reads about it. In a closed project nothing changes any more. */
    public function url(User $user): string
    {
        return $this->isOpen && $this->isFor($user) ? $this->url : $this->page;
    }

    /** Something is left out of the cost because of it. */
    public function isPart(): bool
    {
        return ! in_array($this->kind, self::COUNTED, true);
    }

    /** The same for a notification. */
    public function warning(): Warning
    {
        return new Warning($this->key, $this->name, $this->hint, today(), $this->mark, true);
    }

    /**
     * Accepted work that nobody had terms for on that day, since the first terms of a master in the project. Our own people may have done it, so nothing is missing in the cost because of it, and it is only shown.
     *
     * @return Builder by lines of the estimate, what was done last first: id, volume, from_on, to_on
     */
    public static function unwritten(int $projectId): Builder
    {
        return DB::table('daily_reports')->join('report_works', 'report_works.report_id', '=', 'daily_reports.id')
            ->where('daily_reports.project_id', $projectId)->where('daily_reports.status', 'approved')
            ->where('daily_reports.work_date', '>=', fn (Builder $first) => $first->selectRaw('min(starts_on)')->from('deals')->where('project_id', $projectId)->whereNull('machine_id'))
            ->whereNotExists(fn (Builder $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->whereNotExists(fn (Builder $terms) => $terms->from('deals')->where('deals.project_id', $projectId)->whereColumn('deals.estimate_line_id', 'report_works.estimate_line_id')->whereColumn('deals.starts_on', '<=', 'daily_reports.work_date')
                ->where(fn (Builder $end) => $end->whereNull('deals.ends_on')->orWhereColumn('deals.ends_on', '>=', 'daily_reports.work_date')))
            ->groupBy('report_works.estimate_line_id')->orderByDesc('to_on')->orderBy('report_works.estimate_line_id')
            ->select(['report_works.estimate_line_id as id', Exact::sum('report_works.quantity + report_works.extra_quantity', 'volume'), DB::raw('min(daily_reports.work_date) as from_on'), DB::raw('max(daily_reports.work_date) as to_on')]);
    }

    /** "Dekabr 2026" out of "2026-12" */
    public static function monthName(string $month): string
    {
        return Accrual::monthName((int) substr($month, 5), (int) substr($month, 0, 4));
    }
}
