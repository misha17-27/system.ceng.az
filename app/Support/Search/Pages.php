<?php

namespace App\Support\Search;

use App\Http\Controllers\InvoiceController;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** The sections of the site by what people call them: those of the whole company and those that each project has. A person is offered only what opens for him, and each address says itself which right it needs. */
class Pages
{
    /** What is named => its page for the whole company and its page in a project. Of several the first that is open to the person. What is not here has no page of its own and is listed. */
    private const OF = [
        'debts' => [['summary.statement'], []], 'balances' => [[], ['stock']], 'stock' => [[], ['stock']], 'changes' => [[], ['changes']],
        'invoices' => [['invoices'], []], 'unpaid' => [['invoices'], []], 'overdue' => [['invoices'], []], 'payments' => [['payments'], []], 'expenses' => [['expenses', 'summary.costs'], []], 'requests' => [[], ['requests']], 'orders' => [['purchases'], []],
        'receipts' => [[], ['stock']], 'transfers' => [[], ['transfers']], 'reports' => [[], ['reports']], 'works' => [[], ['schedule']], 'tasks' => [['tasks'], []], 'preparations' => [[], ['preparations']],
        'drawings' => [[], ['drawings']], 'offers' => [['tenders'], []], 'visits' => [[], ['preparations']], 'attendance' => [[], ['attendance']], 'salaries' => [[], ['salaries']], 'deals' => [[], ['deals']],
        'waiting' => [['tasks'], []], 'approvals' => [[], ['approvals']], 'control' => [['control', 'tasks'], []], 'summary' => [['summary'], []], 'costs' => [['summary.costs', 'expenses'], []], 'planfact' => [['summary.plan'], []],
        'statement' => [['summary.statement'], []], 'results' => [[], ['projects.result']], 'cash' => [['cash'], []], 'check' => [[], ['check']], 'extras' => [[], ['extras']],
        'settlements' => [['summary.customers'], []], 'suppliers' => [['suppliers'], []], 'customers' => [['customers', 'summary.customers'], []], 'performers' => [['performers'], ['deals']], 'machines' => [['machines'], ['deals']], 'staff' => [['users'], ['projects.show']],
        'tenders' => [['tenders'], []], 'projects' => [['home'], ['projects.show']], 'daysoff' => [['days-off'], []], 'notices' => [['notices'], []], 'guide' => [['guide'], []], 'assistant' => [['assistant'], []],
        'score' => [['tasks.score'], []], 'password' => [['password'], []], 'journal' => [['journal'], []], 'panel' => [['panel'], []],
    ];

    /** As they are called on the site. */
    private const TITLES = [
        'summary.statement' => 'Hesablaşma çıxarışı', 'summary.costs' => 'Bütün xərclər', 'summary.plan' => 'Plan və fakt', 'summary.customers' => 'Sifarişçilərlə hesablaşma', 'summary' => 'Yekun hesabatlar',
        'stock' => 'Anbar', 'changes' => 'Müqavilə dəyişiklikləri', 'invoices' => 'İnvoyslar', 'payments' => 'Ödənişlər', 'expenses' => 'Əlavə xərclər', 'requests' => 'Material sifarişləri', 'purchases' => 'Satınalma',
        'transfers' => 'Binalar arası köçürmə', 'reports' => 'Gündəlik hesabatlar', 'schedule' => 'İş qrafiki', 'tasks' => 'Tapşırıqlar', 'preparations' => 'İşlərə hazırlıq', 'drawings' => 'Cizgilər', 'tenders' => 'Tenderlər',
        'attendance' => 'Davamiyyət', 'salaries' => 'Maaşlar', 'deals' => 'Ustalar və texnika', 'approvals' => 'Sifarişçinin təsdiqi', 'control' => 'Nəzarət', 'projects.result' => 'Layihənin nəticəsi', 'cash' => 'Kassa və bank',
        'check' => 'Cizgilərlə yoxlama', 'extras' => 'Smetadan kənar materiallar', 'suppliers' => 'Təchizatçılar', 'customers' => 'Sifarişçilər', 'performers' => 'Ustalar və podratçılar', 'machines' => 'Texnika', 'users' => 'Əməkdaşlar',
        'projects.show' => 'Layihə', 'home' => 'Layihələr', 'days-off' => 'İstirahət günləri', 'notices' => 'Bildirişlər', 'guide' => 'Təlimat', 'assistant' => 'Səsli köməkçi', 'tasks.score' => 'Balım', 'password' => 'Parolu dəyişmək',
        'journal' => 'Jurnal', 'panel' => 'Panel',
    ];

    /** What is asked of the page => its filter. */
    private const FILTERS = ['unpaid' => 'borc', 'overdue' => 'gecikir'];

    /** @param Collection<int, Project> $projects the person's own, open ones first */
    public function __construct(private User $user, private Collection $projects) {}

    public static function has(string $kind): bool
    {
        return isset(self::OF[$kind]);
    }

    /** How the site calls the section. */
    public static function called(string $kind): string
    {
        return Kinds::HEADINGS[$kind] ?? self::TITLES[array_merge(...self::OF[$kind])[0]];
    }

    /**
     * @param  ?Collection<int, Project>  $of  the projects that are named; if none is, the page for the whole company or that of every open project
     * @param  ?Phrase  $said  with the day or the month that the page is to show
     * @return Collection<int, array{url: string, title: string, hint: string, value: ?string}>
     */
    public function of(string $kind, ?Collection $of = null, ?Phrase $said = null): Collection
    {
        [$common, $own] = self::OF[$kind] ?? [[], []];
        if ($of === null && ($page = $this->open($common)) !== null) {
            $filter = self::FILTERS[$kind] ?? null;

            return collect([['url' => route($page, $filter ? ['hal' => $filter] : []), 'title' => self::TITLES[$page], 'hint' => '', 'value' => $filter ? InvoiceController::FILTERS[$filter] : null]]);
        }
        $page = $this->open($own);
        $of ??= $this->projects->reject(fn (Project $project) => $project->isClosed());
        [$days, $shown] = match ($page) {
            'attendance' => [$said?->day ? ['gun' => $said->day->format('Y-m-d')] : [], $said?->day?->format('d.m.Y')],
            'salaries' => [$said?->month ? ['ay' => $said->month->format('Y-m')] : [], $said?->month?->format('m.Y')],
            default => [[], null],
        };

        return $page === null ? collect() : $of->take(Search::SHOWN + 1)->values()->toBase()->map(fn (Project $project) => [
            'url' => route($page, [$project->id, ...$days]), 'title' => self::TITLES[$page], 'hint' => $project->title(), 'value' => $shown,
        ]);
    }

    /** Whether there is a page about it that the person may open. */
    public function isOpen(string $kind): bool
    {
        return $this->open(array_merge(...self::OF[$kind] ?? [[]])) !== null;
    }

    /** @param list<string> $pages */
    private function open(array $pages): ?string
    {
        foreach ($pages as $page) {
            $rights = array_filter(Route::getRoutes()->getByName($page)->gatherMiddleware(), fn (mixed $one) => is_string($one) && str_starts_with($one, 'can:'));
            if (collect($rights)->every(fn (string $right) => Gate::forUser($this->user)->allows(Str::after($right, 'can:')))) {
                return $page;
            }
        }

        return null;
    }
}
