<?php

namespace App\Support\Assistant;

use App\Models\Account;
use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\Change;
use App\Models\DailyReport;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Expense;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\Notice;
use App\Models\Performer;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\ReportLabour;
use App\Models\ReportMaterial;
use App\Models\ReportWork;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\Tender;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Change\Unagreed;
use App\Support\Control\Control;
use App\Support\Control\Duties;
use App\Support\Control\Tasks;
use App\Support\Drawing\DrawingCheck;
use App\Support\Estimate\Totals;
use App\Support\Labour\Attendance;
use App\Support\Labour\Machines;
use App\Support\Labour\Performers;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\PayList;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Settled;
use App\Support\Money\Sums;
use App\Support\Money\SupplierDebt;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Report\Progress;
use App\Support\Report\Reporting;
use App\Support\Schedule\PlannedWork;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Warning;
use App\Support\Schedule\Warnings;
use App\Support\Schedule\WorkMaterial;
use App\Support\Search\Search;
use App\Support\Summary\Expected;
use App\Support\Supply\DirectUse;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Need;
use App\Support\Supply\Purchasing;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as Eloquent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The answers of the assistant, one method for each question, see Assistant. They say what the pages show to the same person, in the same words,
 * and nothing that a page would hide. Somebody listens to them, so they are short: the page has the rest.
 */
class Answers
{
    /** How many lines of one kind an answer has, and how many things are named within a line. */
    private const LINES = 25;

    /** What is said about the people of a day, in this order. */
    private const CAME = ['Gəlməyib', 'Yarım gün', 'Məzuniyyət', 'Xəstəlik', 'Başqa layihədə', 'Qeyd yoxdur', 'Gəlib'];

    private const THINGS = 6;

    /** What people have written may be long: so many letters of it are enough to know what is meant. */
    private const WORDS = 100;

    /** How many of the last operations with money are told. */
    private const LAST = 10;

    /** With so few suppliers everything is told about each. */
    private const CLOSE = 3;

    private const UNKNOWN = 'məlum deyil';

    /** What is owed, and what was paid ahead, by the parts of ProjectMoney. */
    private const OWED = ['suppliers' => ['təchizatçılara borc', 'təchizatçılarda avans'], 'performers' => ['ustalar və texnika üzrə borc', 'ustalar və texnika üzrə avans']];

    /** @var ?Collection<int, Project> */
    private ?Collection $mine = null;

    public function __construct(private User $user) {}

    public function projects(): string
    {
        $parts = Totals::parts($this->mine()->take(self::LINES)->pluck('id')->all())->groupBy('project_id');

        return self::answer(route('home'), self::part('Layihələr', $this->mine(), function (Project $project) use ($parts) {
            $total = Totals::sum($parts->get($project->id, []));

            return self::row($project->title(), [
                Project::STATUSES[$project->status], "sifarişçi {$project->customer->name}", self::term($project), self::isOver($project) ? 'bitmə tarixi keçib' : null, self::percent(new Progress($project, $total)),
                $this->user->seesSale() ? 'satış dəyəri '.self::money($total->sale) : null,
            ]);
        }, 'Sizə hələ layihə təyin edilməyib.'));
    }

    public function project(string $project = ''): string
    {
        $found = $this->one($project)->load(['members.roles', 'sites', 'estimates', 'contract']);
        [$user, $total, $open] = [$this->user, Totals::of($found), ! $found->isClosed()];
        $works = $user->seesPreparations() && $open ? Preparation::where('project_id', $found->id)->open()->get() : collect();
        $questions = $user->checksDrawings() ? DrawingCheck::of($found)?->open()->count() : null;
        $waiting = $user->approvesReports() ? DailyReport::where('project_id', $found->id)->where('status', 'sent')->count() : 0;
        $late = $user->seesTasks() ? Task::where('project_id', $found->id)->late()->count() : 0;
        $money = $user->seesCash() || $user->seesCosts() ? new ProjectMoney($found, $sums = new Sums([$found->id])) : null;
        $unpaid = $user->seesCash() ? $this->unpaid($money->debts)->filter(fn (array $row) => $row['invoice']->due_on?->isBefore(today()))->count() : 0;
        $awaited = $user->seesPurchases() && $open ? $this->awaited(collect([$found->id]))->filter(self::isLate(...))->count() : 0;
        $schedule = $user->seesSchedule() && $open ? new Schedule($found) : null;
        $machines = $user->seesWorkers() && $open ? Machines::here($found->id) : collect();
        $progress = new Progress($found, $total);

        return self::answer(route('projects.show', $found->id), [
            self::row($found->title(), [Project::STATUSES[$found->status], self::percent($progress), ($changed = $found->contract?->lastInEstimate()) ? "smeta dəyişib: {$this->briefly($changed)}" : null]),
            self::row('Sifarişçi', [$found->customer->name, $found->address]),
            self::term($found) ? self::row('Müddət', [self::term($found), self::isOver($found) ? 'bitmə tarixi keçib' : null]) : null,
            self::row('Smetalar', [$found->estimates->count().' smeta', "{$total->count} mövqe", $user->seesSale() ? 'satış dəyəri '.self::money($total->sale) : null, $user->seesSale() && $total->unpriced ? "{$total->unpriced} mövqenin satış qiyməti hələ yoxdur və cəmə daxil deyil" : null]),
            $user->seesCosts() ? self::row('Plan', ['maya dəyəri '.self::money($total->cost), 'mənfəət '.self::money($total->profit), $total->incomplete ? "natamam: {$total->incomplete} mövqenin alış və ya işçilik qiyməti məlum deyil, onlar cəmə daxil deyil" : null]) : null,
            $user->seesContracts() && $found->contract ? self::row($found->contract->title(), [self::day($found->contract->dated_on), self::money($found->contract->sum()), 'son gün '.self::day($found->contract->endsOn())]) : null,
            ...$user->seesChanges() && $found->contract ? $this->undecided(Changes::waiting([$found->id])[$found->id] ?? null, $progress) : [],
            $user->seesCash() ? $this->paid($money) : null,
            $user->seesSettlements() ? $this->settled($found) : null,
            ...$user->seesCosts() ? $this->costs($money, (new Expected([$found->id], $sums))->of($found, $money)) : [],
            $schedule?->endsOn() ? self::row('İş qrafiki', self::pace($schedule)) : null,
            $late ? "Vaxtı keçmiş tapşırıqlar: {$late}" : null,
            $unpaid ? "Ödəniş vaxtı keçmiş invoyslar: {$unpaid}" : null,
            $awaited ? "Təchizatçıdan vaxtında gəlməyən sifarişlər: {$awaited}" : null,
            $works->isNotEmpty() ? self::row('Hazırlıq işləri', [$works->count().' açıq', ($behind = $works->filter(fn (Preparation $work) => $work->state() === 'late')->count()) ? "{$behind} vaxtı keçib" : null]) : null,
            $waiting ? "Təsdiq gözləyən gündəlik hesabatlar: {$waiting}" : null,
            $questions ? "Smeta və cizgilər üzrə açıq suallar: {$questions}" : null,
            $machines->isNotEmpty() ? self::row('Texnika ərazidə', [Text::some($machines->map(fn (Deal $deal) => $deal->machine->title())->all(), self::LINES)]) : null,
            self::row('Binalar və sahələr', [Text::some($found->sites->map(fn (Site $site) => "{$site->code} {$site->name}")->all(), self::LINES)]),
            $found->members->isNotEmpty() ? self::row('Komanda', [Text::some($found->members->sortBy('id')->map(fn (User $person) => "{$person->full_name} ({$person->roleNames()})")->values()->all(), self::LINES)]) : null,
        ]);
    }

    /** @return list<?string> what is not in the contract yet, and what was done although it is not there */
    private function undecided(?object $waiting, Progress $progress): array
    {
        return [
            $waiting ? self::row('Gözləyən müqavilə dəyişiklikləri', $this->waiting($waiting)) : null,
            ($over = Unagreed::inWords($progress, $this->user)) ? "Razılaşdırılmamış iş: {$over}" : null,
        ];
    }

    /** @return list<?string> */
    private function waiting(object $waiting): array
    {
        return [...Changes::inWords($waiting, $this->user), $waiting->counting ? "hesablanır: {$waiting->counting}" : null];
    }

    /** "dəyişiklik № 3, 01.12.2026" */
    private function briefly(Change $change): string
    {
        return Str::lcfirst($change->title()).', '.self::day($change->decided_at);
    }

    /** What is to be another one in the contract. Of one project everything is told, of several those where something waits. */
    public function changes(string $project = ''): string
    {
        $among = Eloquent::make($this->among($project)->values())->load('contract');
        if ($among->count() === 1) {
            return $this->changed($among->first());
        }
        $open = $among->filter(fn (Project $project) => $project->contract && ! $project->isClosed())->toBase();
        $ids = $open->pluck('id')->all();
        [$waiting, $over] = [Changes::waiting($ids), array_flip(Progress::exceeding($ids))];
        // First where somebody waits for a decision. Nobody asks for the percent here, so what the estimates come to is not counted.
        $told = $open->filter(fn (Project $project) => isset($waiting[$project->id]) || isset($over[$project->id]))->sortBy(fn (Project $project) => isset($waiting[$project->id]) ? 0 : 1)->values();
        $facts = fn (Project $project) => array_filter($this->undecided($waiting[$project->id] ?? null, new Progress($project, Totals::sum([]))));

        return self::answer(route('home'), self::part('Müqavilə dəyişiklikləri', $told, fn (Project $project) => $project->title().'. '.implode('. ', $facts($project)), 'Gözləyən müqavilə dəyişikliyi və razılaşdırılmamış iş yoxdur.'));
    }

    private function changed(Project $project): string
    {
        if (! $contract = $project->contract) {
            return self::answer(route('changes', $project->id), ["{$project->title()}: müqavilə hələ yazılmayıb, ona görə dəyişiklik də yoxdur."]);
        }
        $since = fn (string $what, string $now, string $first) => "{$what} {$now}".($now === $first ? '' : ", ilkin {$first}");
        [$waiting, $unagreed] = [Changes::waiting([$project->id])[$project->id] ?? null, new Unagreed($project)];
        $open = Change::open()->with(['site', 'user', 'answers'])->where('project_id', $project->id)->inOrder()->get()->each->setRelation('project', $project)->toBase();
        $last = $contract->approvedChanges->reverse()->take(self::LAST)->values()->toBase();
        $sums = $this->user->seesSale() ? ChangeSums::amounts($open->where('status', '!=', 'counting')->concat($last)) : [];
        $facts = fn (Change $change) => $change->isCounting() ? [] : [isset($sums[$change->id]) && ! $sums[$change->id]->isZero() ? ($sums[$change->id]->isPositive() ? '+' : '').self::money($sums[$change->id]) : null, $change->days ? Change::inDays($change->days) : null];
        // The other two names of a status say themselves who is waited for.
        $turn = fn (Change $change) => match ($change->status) {
            'counting' => 'növbə: '.Text::lower($change->turn()->label()), 'asked' => 'son cavab tarixi '.self::day($change->lastSheet()->answer_by).($change->lastSheet()->isOverdue() ? ', gecikir' : ''), default => null
        };

        return self::answer(route('changes', $project->id), [
            self::row("Müqavilə, {$project->title()}", [$this->user->seesSale() ? $since('məbləğ', self::money($contract->sum()), self::money($contract->amount)) : null, $since('son gün', self::day($contract->endsOn()), self::day($contract->ends_on))]),
            $waiting ? self::row('Gözləyən dəyişikliklər', $this->waiting($waiting)) : 'Gözləyən dəyişiklik yoxdur.',
        ],
            self::part('Açıq sorğular', $open, fn (Change $change) => self::row("№ {$change->number} ".Str::limit($change->what, self::WORDS), [Text::lower(Change::STATUSES[$change->status]), $turn($change), ...$facts($change), $change->place(), $change->user->full_name, self::day($change->created_at)])),
            self::part('Razılaşdırılmamış iş', $unagreed->explained($unagreed->rows->take(self::LINES)), $this->unagreed(...), all: $unagreed->rows->count()),
            self::part('Son təsdiqlənmiş dəyişikliklər', $last, fn (Change $change) => self::row("№ {$change->number} ".Str::limit($change->what, self::WORDS), [self::day($change->decided_at), ...$facts($change)]), all: $contract->approvedChanges->count()));
    }

    /** One row of Unagreed: how much of it there is, since when, and what has to be done about it. */
    private function unagreed(object $row): string
    {
        return self::row(Str::limit($row->title, self::WORDS), [
            qty($row->quantity)." {$row->unit}", $row->since ? date('d.m.Y', strtotime($row->since)).' tarixindən' : null,
            $this->user->seesSale() && isset($row->line) ? 'satış qiyməti ilə '.($row->sale === null ? self::UNKNOWN : self::money($row->sale)) : null,
            $this->user->seesCosts() && ($row->source || isset($row->gap)) ? 'maya dəyəri '.($row->cost === null ? self::UNKNOWN : self::money($row->cost).($row->isPartial ?? false ? ' (natamam)' : '')) : null,
            match (true) {
                $row->change !== null => Str::lcfirst($row->change->title()),
                $row->next !== null => "hesabat düzəldilməlidir: davamı {$row->next->code()}",
                $row->source === null => 'cizgi ilə fərq üzrə qərar lazımdır',
                default => 'sorğu hələ açılmayıb',
            },
        ]);
    }

    /** The same sums as in the report "Sifarişçilərlə hesablaşma". */
    private function settled(Project $project): string
    {
        $sums = (new Settled([$project->id]))->of($project->id);
        $rest = $sums->now === null ? null : ($sums->extra->isPositive() ? 'artıq ödəniş '.self::money($sums->extra) : 'müqavilə üzrə qalan məbləğ '.self::money($sums->rest));

        return 'Sifarişçidən gəlib: '.implode(', ', array_filter([self::money($sums->came), $rest]));
    }

    /** What the company has bought, paid and owes. Whoever may not know what masters earn hears of no sum that has it in it, as on the page of the project. */
    private function paid(ProjectMoney $money): string
    {
        [$isClosed, $parts] = [$money->isClosedTo($this->user), $money->partsFor($this->user)];
        $some = fn (string $words, string $part, string $what) => ($parts[$part]->{$what} ?? null)?->isPositive() ? "{$words} ".self::money($parts[$part]->{$what}) : null;

        return self::row('Maliyyə', [
            'invoyslar üzrə mal alınıb '.self::money($money->invoiced), 'biz ödəmişik '.self::money(Debts::sum(array_column($parts, 'paid'))), self::OWED['suppliers'][0].' '.self::money($money->owed), $some(self::OWED['performers'][0], 'performers', 'debt'),
            $some('ödənilməmiş əlavə xərclər', 'expenses', 'debt'), $some(self::OWED['suppliers'][1], 'suppliers', 'advance'), $some(self::OWED['performers'][1], 'performers', 'advance'), $isClosed ? 'bəzi məbləğlər sizə bağlıdır' : null,
        ]);
    }

    /** What it has cost so far, and as the page of the result says it: what will be left of the contract. @return list<string> */
    private function costs(ProjectMoney $money, ?object $found): array
    {
        $sum = fn (?BigDecimal $sum, int|bool $isPartial) => $sum === null ? self::UNKNOWN : self::money($sum).($isPartial ? ' (natamam)' : '');

        return [
            self::row('Faktiki', ['maya dəyəri '.$sum($money->cost(), $money->isPart()), 'qalan materialın dəyəri '.$sum($money->stockValue(), $money->stockUnknown())]),
            'Gözlənilən nəticə: '.$sum($found?->result, $found->isPart ?? false),
        ];
    }

    public function stock(string $project = '', string $material = ''): string
    {
        $words = implode(' ', Text::words($material));
        if ($project === '' && $words !== '' && $this->mine()->count() > 1) {
            return $this->everywhere($material);
        }
        $found = $this->one($project);
        $items = Items::matching(Items::moved($found), $words);
        if ($words !== '') {
            $items = $items->concat(Items::search($found, '', $words, $this->user))->unique(fn (EstimateLine|ExtraMaterial $item) => $item->ref())->values();
            if ($items->isEmpty()) {
                throw new UnclearQuestion("“{$material}” {$found->title()} layihəsində tapılmadı. Daha qısa söz və ya materialın kodunu yazın.");
            }
        }
        $told = $items->take(self::LINES);
        $kept = Kept::of($found->id, Supply::stock($found->id, $told->map->ref()->all()));
        // For one material people want to know the need too, and which building has how much. For the whole store that would be too much to listen to.
        $needs = $words === '' ? [] : Supply::needs($found, $told);

        return self::answer(route('stock', $found->id), self::part("Anbar, {$found->title()}", $items, fn (EstimateLine|ExtraMaterial $item) => $this->left($found, $item, $kept[$item->ref()] ?? new Kept(new ItemStock), $needs[$item->ref()] ?? null), "{$found->title()}: anbar boşdur."));
    }

    private function left(Project $project, EstimateLine|ExtraMaterial $item, Kept $kept, ?Need $need): string
    {
        $here = $kept->stock;
        $all = fn (string $what, ?BigDecimal $quantity) => $quantity === null ? null : "{$what} ".qty($quantity)." {$item->unit}";
        $some = fn (string $what, ?BigDecimal $quantity) => $quantity?->isPositive() ? $all($what, $quantity) : null;
        $buy = $need?->toBuy();

        return self::row("{$item->code()} {$item->name}, {$item->hint()}", [
            $all('qalıq', $here->onHand()), $kept->inWords($project->shares($item), $item->unit, $need ? $project : null), $all('sahədə', $here->at('site')), $some('o cümlədən sifarişçinin materialı', $here->onHand('customer')),
            $all('smeta üzrə', $need?->plan), $some('cizgi üzrə əlavə', $need?->beyond), $all('istifadə olunub', $need?->used), $some('yoldadır', $need?->onWay), $some('artıq sifarişlərdə', $need?->asked()), $some('başqa kodla sifariş olunub və ya alınıb', $need?->elsewhere()),
            $buy ? $all($buy->isNegative() ? 'artıqdır' : 'alınmalıdır', $buy->abs()) : null,
            $this->user->seesCosts() ? self::worth($here) : null,
            $item->isApproved() ? null : 'yoxlama gözləyir',
        ]);
    }

    /** As on the page of the material: what belongs to the customer costs the company nothing, and a receipt without a price is said to be there. */
    private static function worth(ItemStock $here): ?string
    {
        if (! $here->onHand('company')->isPositive()) {
            return null;
        }
        $but = array_filter([
            $here->hasUnpriced() ? 'bəzi qəbulların qiyməti məlum deyil, dəyər qiyməti məlum olanların orta qiyməti ilə hesablanıb' : null,
            $here->onHand('customer')->isPositive() ? 'sifarişçinin materialı daxil deyil' : null,
        ]);

        return 'qalığın dəyəri '.($here->value() === null ? self::UNKNOWN : self::money($here->value()).($but ? ' ('.implode('; ', $but).')' : ''));
    }

    /** Nobody has said which project, so the balance is looked for in all of them, as in the search field. */
    private function everywhere(string $material): string
    {
        [$found, $notes] = Search::balances($this->user, $material);
        if ($found->isEmpty()) {
            throw new UnclearQuestion("“{$material}” heç bir layihədə tapılmadı. Daha qısa söz və ya materialın kodunu yazın.");
        }

        return self::answer(route('home'), $notes, self::looked('Bütün layihələr üzrə qalıq', $found, fn (array $row) => self::row("{$row['title']}, {$row['hint']}", ["qalıq {$row['value']}", $row['here']->inWords($row['isShared']), 'sahədə '.qty($row['here']->stock->at('site'))]), Search::SHOWN), ['Yolda olan və alınmalı miqdarı bilmək üçün layihəni də göstərin.']);
    }

    public function estimate(string $project = '', string $text = ''): string
    {
        $found = $this->one($project)->load(['estimates', 'sites']);
        $words = implode(' ', Text::words($text));
        if ($words === '') {
            return $this->estimates($found);
        }
        $lines = Items::matching(Items::works($found, $found->sites->modelKeys())->get(), $words);
        if ($lines->isEmpty()) {
            throw new UnclearQuestion("“{$text}” {$found->title()} layihəsinin smetalarında tapılmadı. Daha qısa söz və ya mövqenin kodunu yazın.");
        }
        $done = $this->user->seesReports() ? Progress::volumes($found->id, $lines->take(self::LINES)->pluck('id')->all()) : null;
        $price = fn (string $what, mixed $price) => "{$what} ".($price === null ? self::UNKNOWN : price($price).' AZN');
        $sum = fn (?BigDecimal $sum) => $sum === null ? self::UNKNOWN : self::money($sum);

        return self::answer(route('projects.show', $found->id), self::part("Smeta mövqeləri, {$found->title()}", $lines, fn (EstimateLine $line) => self::row("{$line->code()} {$line->name}, {$line->hint()}", [
            'smetada '.qty($line->plan())." {$line->unit}",
            ...$done === null ? [] : ['görülüb '.qty($done[$line->id] ?? 0)." {$line->unit}", 'qalır '.qty(BigDecimal::max($line->plan()->minus($done[$line->id] ?? 0), 0))." {$line->unit}"],
            ...$this->user->seesSale() ? ($line->sale_price === null ? ['satış qiyməti yazılmayıb'] : [$price('satış qiyməti', $line->sale_price), 'satış cəmi '.$sum($line->saleTotal())]) : [],
            ...$this->user->seesCosts() ? [$line->kind === 'work' && $line->purchase_price === null ? null : $price('alış qiyməti', $line->purchase_price), $price('işçilik', $line->labor_price), $price("1 {$line->unit} üçün maya dəyəri", $line->unitCost()), 'maya dəyəri cəmi '.$sum($line->costTotal())] : [],
        ])), [
            $done === null ? null : 'Görülən həcm təsdiqlənmiş gündəlik hesabatlara görədir.',
            $this->user->seesCosts() ? null : ($this->user->seesSale() ? 'Alış qiymətləri sizə açıq deyil.' : 'Qiymətlər sizə açıq deyil.'),
        ]);
    }

    private function estimates(Project $project): string
    {
        $parts = Totals::parts([$project->id]);
        $told = function (string $column, int $id, array $more = []) use ($parts) {
            $total = Totals::sum($parts->where($column, $id));

            return ["{$total->count} mövqe", ...$more, $this->user->seesSale() ? 'satış dəyəri '.self::money($total->sale) : null];
        };

        return self::answer(route('projects.show', $project->id),
            self::part("Smetalar, {$project->title()}", $project->estimates, fn (Estimate $estimate) => self::row("Smeta {$estimate->number}", $told('estimate_id', $estimate->id, [self::day($estimate->dated_on), $estimate->vat])), "{$project->title()}: hələ smeta yoxdur."),
            self::part('Binalar və sahələr', $project->sites, fn (Site $site) => self::row("{$site->code} {$site->name}", $told('site_id', $site->id))));
    }

    public function requests(string $project = ''): string
    {
        $all = MaterialRequest::visibleTo($this->user)->whereIn('project_id', $this->among($project)->pluck('id'));
        $found = $all->clone()->with(['project', 'user', ...self::within('lines', ['forSite', ...MaterialRequestLine::ITEM])])->orderByRaw("case when status in ('sent', 'partial') then 0 when status = 'draft' then 1 else 2 end")->orderByDesc('id')->limit(self::LINES)->get();

        $ids = $found->flatMap(fn (MaterialRequest $request) => $request->lines->modelKeys())->all();
        [$ordered, $arrived, $kept] = [Supply::ordered($ids, withDrafts: false, withSurplus: false), app(Purchasing::class)->provided($ids), Kept::ofLines($ids)];
        $given = fn (MaterialRequestLine $line) => $line->stock_quantity === null || $line->status === 'cancelled' ? '' : ' (anbardan '.qty($line->stock_quantity).', təchizatçıya sifariş '.qty($ordered[$line->id] ?? 0).', gəlib '.qty($arrived[$line->id] ?? 0).(isset($kept[$line->id]) ? ', anbarda bu sifariş üçün ayrılıb '.qty($kept[$line->id]) : '').')';

        return self::answer($project === '' ? route('home') : route('requests', $this->one($project)->id), self::part('Material sifarişləri', $found, fn (MaterialRequest $request) => self::row("{$request->title()}, {$request->project->title()}", [
            MaterialRequest::STATUSES[$request->status], $request->user->full_name, self::day($request->sent_at ?? $request->created_at),
            Text::some($request->lines->map(fn (MaterialRequestLine $line) => self::asked($line, $line->quantity).($line->forSite ? ", {$line->forSite->purpose()}" : '').', '.self::day($line->needed_on).' tarixinə'.($request->status === 'draft' ? '' : ', '.Text::lower(MaterialRequestLine::STATUSES[$line->status]).$given($line)))->all(), self::THINGS),
        ]), 'Material sifarişi yoxdur.', $all->count()));
    }

    private static function asked(MaterialRequestLine $line, BigDecimal|string $quantity): string
    {
        return "{$line->item()->name} ".qty($quantity)." {$line->item()->unit}";
    }

    /** What nobody has sent yet is told only to those who prepare it, as on the page. Without a name closed projects are left out: nobody waits there any more. */
    public function approvals(string $project = ''): string
    {
        $projects = $project === '' ? $this->mine()->reject(fn (Project $one) => $one->isClosed()) : $this->among($project);
        [$only, $edits] = [$projects->count() === 1 ? $projects->first() : null, $this->user->editsApprovals()];
        $all = Approval::visibleTo($this->user)->whereIn('project_id', $projects->pluck('id'))->newest(sent: ! $edits);
        $found = $all->clone()->with(['options', 'items.site', ...self::within('items', ApprovalItem::ITEM)])->inOrder()->limit(self::LINES)->get()->toBase();
        $lacking = $only !== null && $edits && ! $only->isClosed() ? Clearance::lacking($only) : collect();
        $isUnanswerable = $only !== null && ! $only->isClosed() && ($found->isNotEmpty() || $only->approvalRules()->exists()) && $only->representatives()->isEmpty();
        $none = $edits ? 'sifarişçi üçün sorğu yazılmayıb.' : 'sifarişçiyə sorğu göndərilməyib.';

        return self::answer($only === null ? route('home') : route('approvals', $only->id),
            $isUnanswerable ? ['Sifarişçi tərəfdən təsdiq edən şəxs seçilməyib. Cavabı yalnız kağız üzərində almaq olar.'] : [],
            self::part($edits ? 'Sifarişçi üçün sorğular' : 'Sifarişçiyə göndərilən sorğular', $found, fn (Approval $approval) => self::row("№ {$approval->number}".($approval->version > 1 ? ", versiya {$approval->version}" : '').". {$approval->name()}, {$projects[$approval->project_id]->title()}", [
                Text::lower(Approval::STATUSES[$approval->status]), ...$this->decided($approval, $projects[$approval->project_id]), $approval->places(), $approval->amount(),
            ]), $project === '' ? "Açıq layihələrdə {$none}" : Str::ucfirst($none), $all->count()),
            self::part('Sorğu hazırlanmalıdır, təsdiqsiz almaq olmaz', $lacking, fn (object $one) => self::row("{$one->line->item()->code()} {$one->line->item()->name}", [
                self::day($one->line->needed_on).' tarixinə lazımdır', $one->state === 'cancelled' ? 'sorğu ləğv edilib' : 'sorğu yoxdur',
            ])));
    }

    /** @return list<?string> until when the answer is needed, or when it came and what was written beside it */
    private function decided(Approval $approval, Project $project): array
    {
        return match (true) {
            $approval->isWaiting() && $project->isClosed() => ['layihə bağlanıb, cavab lazım deyil'],
            $approval->isWaiting() => ['cavab '.self::day($approval->decide_by).' tarixinə qədər lazımdır', self::behind($approval->decide_by)],
            $approval->status === 'cancelled' => [Str::limit((string) $approval->cancel_reason, self::WORDS)],
            $approval->answer !== null => [self::day($approval->decided_on ?? $approval->decided_at), $approval->comment === null ? null : 'sifarişçi yazıb: '.Str::limit($approval->comment, self::WORDS)],
            default => ['hələ göndərilməyib'],
        };
    }

    public function purchases(string $project = ''): string
    {
        $ids = $this->among($project)->reject(fn (Project $project) => $project->isClosed())->pluck('id');
        $about = fn (MaterialRequestLine $line, BigDecimal|string $quantity, ?Kept $here = null) => self::row(self::asked($line, $quantity), [
            $line->forSite?->purpose(), self::day($line->needed_on).' tarixinə', $line->needed_on->isBefore(today()) ? 'gecikir' : null, $here ? self::forRequest($line, $here) : null, $line->item()->isApproved() ? null : 'material yoxlama gözləyir',
            $line->note ? "qeyd: {$line->note}" : null, $line->excess_reason ? "artıq sifarişin səbəbi: {$line->excess_reason}" : null, $line->request->project->title(), "sifariş № {$line->request->number}", $line->request->user->full_name,
        ]);
        $parts = [];
        if ($this->user->editsPurchases()) {
            $purchasing = app(Purchasing::class);
            $lines = $purchasing->asked($this->user)->with('request.project.sites')->whereRelation('request', fn ($query) => $query->whereIn('project_id', $ids))->orderBy('needed_on')->orderBy('id')->get();
            $toBuy = $purchasing->toOrder($lines->filter(fn (MaterialRequestLine $line) => $line->stock_quantity !== null && $line->status !== 'done')->values())->filter(fn (MaterialRequestLine $line) => $line->left->isPositive());
            $waiting = $lines->whereNull('stock_quantity');
            $kept = $waiting->take(self::LINES)->groupBy('request.project_id')->map(fn (Collection $some, int $id) => Kept::of($id, Supply::amounts($id, $some->map->ref()->unique()->all())));
            $parts = [
                self::part('Qərar gözləyən materiallar', $waiting, fn (MaterialRequestLine $line) => $about($line, $line->quantity, $kept[$line->request->project_id][$line->ref()] ?? null), 'Qərar gözləyən material yoxdur.'),
                self::part('Satın alınmalıdır', $toBuy, fn (MaterialRequestLine $line) => $about($line, $line->left), 'Sifariş verilməli material yoxdur.'),
            ];
        }

        return self::answer(route('purchases'), ...[...$parts, $this->orders('Təchizatçılardan gözlənilən sifarişlər', $this->awaited($ids), 'Təchizatçılardan gözlənilən sifariş yoxdur.')]);
    }

    /** What the store has, and how much of it the buyer may take for this request: the rest is kept for others. */
    private static function forRequest(MaterialRequestLine $line, Kept $here): ?string
    {
        [$unit, $most] = [$line->item()->unit, $here->forRequest($line->building())];
        if (! $here->total()->isPositive()) {
            return $most->isPositive() ? 'anbarda '.qty($most)." {$unit} var" : null;
        }
        $project = $line->request->project;

        return $here->inWords($project->shares($line->item()), $unit, $project).($most->isPositive() ? ', bu sifariş üçün anbardan ən çox '.qty($most)." {$unit} götürmək olar" : '');
    }

    /**
     * @param  Collection<int, int>  $projectIds
     * @return Collection<int, PurchaseOrder> what has not come in full yet, the nearest day first
     */
    private function awaited(Collection $projectIds): Collection
    {
        return PurchaseOrder::whereIn('project_id', $projectIds)->whereIn('status', PurchaseOrder::OPEN)->orderBy('id')->get()->toBase()->sortBy(fn (PurchaseOrder $order) => $order->expected_on?->format('Y-m-d') ?? '9999')->values();
    }

    private static function isLate(PurchaseOrder $order): bool
    {
        return (bool) $order->expected_on?->isBefore(today());
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @return list<?string>
     */
    private function orders(string $heading, Collection $orders, ?string $none = null): array
    {
        $told = Eloquent::make($orders->take(self::LINES))->load(['project', 'supplier', ...self::within('lines.requestLine', MaterialRequestLine::ITEM)]);
        $come = Supply::received($told->flatMap(fn (PurchaseOrder $order) => $order->lines->modelKeys())->all());

        return self::part($heading, $told->toBase(), fn (PurchaseOrder $order) => self::row("Sifariş № {$order->number}, {$order->supplier->name}, {$order->project->title()}", [
            PurchaseOrder::STATUSES[$order->status], $order->expected_on ? 'gözlənilir '.self::day($order->expected_on).(self::isLate($order) ? ', gecikir' : '') : null, $this->user->seesOrderPrices() ? $order->totalText() : null,
            Text::some($order->lines->map(fn (PurchaseOrderLine $line) => self::asked($line->requestLine, $line->quantity).(($come[$line->id] ?? null)?->isPositive() ? ', gəlib '.qty($come[$line->id]) : ''))->all(), self::THINGS),
        ]), $none, $orders->count());
    }

    public function suppliers(string $supplier = ''): string
    {
        $found = $this->sellers($supplier);
        $isClose = $found->count() <= self::CLOSE;

        return self::answer($found->count() === 1 ? route('suppliers.show', $found->first()->id) : route('suppliers'), self::part('Təchizatçılar', $found, fn (Supplier $one) => self::row($one->name, [
            $one->categories, $one->contact ? "əlaqə şəxsi {$one->contact}" : null, $one->phone ? "telefon {$one->phone}" : ($isClose ? 'telefon yazılmayıb' : null),
            ...$isClose ? [$one->email ? "e-poçt {$one->email}" : null, $one->address ? "ünvan {$one->address}" : null, $one->voen ? "VÖEN {$one->voen}" : null, $one->payment_days === null ? null : "ödəniş müddəti {$one->payment_days} gün", $one->note ? "qeyd: {$one->note}" : null] : [],
        ]), 'Hələ təchizatçı yoxdur.'));
    }

    /** @return Collection<int, Supplier> */
    private function sellers(string $said): Collection
    {
        $found = Supplier::matching(implode(' ', Text::words($said)))->get()->toBase();
        if ($said !== '' && $found->isEmpty()) {
            throw new UnclearQuestion("“{$said}” adlı təchizatçı tapılmadı. Daha qısa söz yazın.");
        }

        return $found;
    }

    /** Whoever rents out a machine is among them. @return Collection<int, Performer> */
    private function masters(string $said): Collection
    {
        $found = Performer::matching(implode(' ', Text::words($said)))->get()->toBase();
        if ($said !== '' && $found->isEmpty()) {
            throw new UnclearQuestion("“{$said}” adlı usta, podratçı və ya texnika sahibi tapılmadı. Daha qısa söz yazın.");
        }

        return $found;
    }

    /** Suppliers and masters stand apart. If one of them is named, nothing is said about the others, nor about the expenses: nobody knows whose those are. */
    public function debts(string $project = '', string $supplier = '', string $performer = ''): string
    {
        $mine = $this->among($project);
        [$ids, $only, $page, $parts] = [$mine->pluck('id')->all(), $project === '' ? null : $mine->first(), route('invoices'), []];
        if ($supplier !== '' || $performer === '') {
            $found = $this->sellers($supplier)->keyBy('id');
            $totals = Debts::totals($ids, $supplier === '' ? null : $found->keys()->all());
            $debts = array_map(fn (SupplierDebt $debt) => (object) ['whom' => $debt->supplierId, 'name' => $found[$debt->supplierId]->name, 'project' => $debt->projectId, 'debt' => $debt->debt(), 'advance' => $debt->advance], array_values($totals));
            $parts = [...$this->owed('suppliers', collect($debts), $supplier === '' ? null : $found, $only), ...$this->toPay($totals)];
        }
        if (($performer !== '' || $supplier === '') && $this->user->seesWages()) {
            $found = $this->masters($performer)->keyBy('id');
            $debts = collect((new Wages($ids))->debts)->filter(fn (object $sums) => $found->has($sums->performer))->values()
                ->map(fn (object $sums) => (object) [...(array) $sums, 'whom' => $sums->performer, 'name' => collect([$found[$sums->performer]->name, $found[$sums->performer]->speciality])->filter()->implode(', ')]);
            $parts = [...$parts, ...$performer === '' && $debts->isEmpty() ? [] : $this->owed('performers', $debts, $performer === '' ? null : $found, $only, self::beside(...))];
            $page = $performer === '' || $supplier !== '' ? $page : ($found->count() === 1 ? route('performers.show', $found->first()->id) : route('performers'));
        }

        return self::answer($page, ...$parts, ...$supplier.$performer === '' ? [$this->expenses($mine->pluck('id'))] : []);
    }

    /**
     * A heading with the whole sum, and a line for everybody who is owed something or has been paid ahead, the greatest debt first.
     *
     * @param  string  $people  see OWED
     * @param  Collection<int, object{whom: int, name: string, project: int, debt: BigDecimal, advance: BigDecimal}>  $debts  of every project apart
     * @param  ?Collection<int, Supplier|Performer>  $asked  who was asked about; null: everybody
     * @param  ?Project  $only  null: all projects
     * @param  ?callable(Collection): list<?string>  $beside  what else is to be said of somebody
     * @return list<list<?string>>
     */
    private function owed(string $people, Collection $debts, ?Collection $asked, ?Project $only, ?callable $beside = null): array
    {
        $rows = $debts->sort(fn (object $one, object $other) => $other->debt->compareTo($one->debt) ?: $one->project <=> $other->project)->groupBy('whom')
            ->map(fn (Collection $own) => ['name' => $own[0]->name, 'debt' => Debts::sum($own->pluck('debt')), 'advance' => Debts::sum($own->pluck('advance')), 'beside' => array_filter($beside ? $beside($own) : []), 'own' => $own->filter(fn (object $debt) => $debt->debt->isPositive())])
            ->filter(fn (array $row) => $row['debt']->isPositive() || $row['advance']->isPositive() || $row['beside'])->sort(fn (array $one, array $other) => $other['debt']->compareTo($one['debt']) ?: $other['advance']->compareTo($one['advance']) ?: $one['name'] <=> $other['name'])->values();
        [$given, [$owed, $ahead]] = [Debts::sum($debts->pluck('advance')), self::OWED[$people]];

        return [
            [self::row($asked ? 'Borc, '.Text::some($asked->pluck('name')->all(), self::THINGS) : Str::ucfirst($owed), [
                $only ? $only->title() : 'bütün layihələr', 'cəmi '.self::money(Debts::sum($debts->pluck('debt'))), $given->isPositive() ? ($asked ? 'avans' : $ahead).' '.self::money($given) : null,
            ])],
            self::part(ProjectMoney::PARTS[$people].' üzrə', $rows, fn (array $row) => self::row($row['name'], [
                $row['debt']->isPositive() ? 'borc '.self::money($row['debt']) : null, $row['advance']->isPositive() ? 'avans '.self::money($row['advance']) : null, ...$row['beside'],
                $only ? null : Text::some($row['own']->map(fn (object $debt) => "{$this->mine()[$debt->project]->title()} ".self::money($debt->debt))->values()->all(), self::THINGS),
            ])),
        ];
    }

    /** @param Collection<int, object> $sums  of Wages::$debts. @return list<?string> why a master may say that more is owed to him, see PayList::beside() */
    private static function beside(Collection $sums): array
    {
        [$waiting, $held] = [Debts::sum($sums->pluck('waiting')), Debts::sum($sums->pluck('held'))];

        return [
            $waiting->isPositive() ? 'təsdiq gözləyir '.self::money($waiting) : null,
            $sums->contains(fn (object $sums) => PayList::beside($sums)['unpriced'] !== null) ? 'işinin qiyməti yazılmayıb' : null,
            $held->isPositive() ? 'invoysda montajın qiyməti ayrıca yazılmayıb, ona görə borca daxil deyil '.self::money($held) : null,
        ];
    }

    /**
     * @param  array<string, SupplierDebt>  $totals  see Debts::totals()
     * @return Collection<int, array{invoice: Invoice, left: BigDecimal}> those with a day to pay by come first
     */
    private function unpaid(array $totals): Collection
    {
        $left = [];
        foreach (Debts::open($totals) as $debt) {
            foreach ($debt->left as $invoice => $rest) {
                $left[$invoice] = ($left[$invoice] ?? BigDecimal::zero())->plus($rest);
            }
        }

        return Invoice::visibleTo($this->user)->with('supplier')->orderByRaw('case when due_on is null then 1 else 0 end')->orderBy('due_on')->orderBy('id')->findMany(array_keys(array_filter($left, fn (BigDecimal $rest) => $rest->isPositive())))->toBase()
            ->map(fn (Invoice $invoice) => ['invoice' => $invoice, 'left' => $left[$invoice->id]]);
    }

    /**
     * @param  array<string, SupplierDebt>  $totals  see Debts::totals()
     * @return list<list<?string>> first what cannot wait, then the rest
     */
    private function toPay(array $totals): array
    {
        [$soon, $others] = $this->unpaid($totals)->partition(fn (array $row) => $row['invoice']->due_on && $row['invoice']->due_on->lessThanOrEqualTo(today()->addWeek()));
        $about = fn (array $row) => self::row("{$row['invoice']->title()}, {$row['invoice']->supplier->name}", ['qalıb '.self::money($row['left']), ...$row['invoice']->due_on ? ['son ödəniş '.self::day($row['invoice']->due_on), self::behind($row['invoice']->due_on)] : ['ödəniş tarixi yazılmayıb']]);

        return [self::part('Vaxtı keçmiş və bir həftə ərzində ödənilməli invoyslar', $soon, $about), self::part('Digər ödənilməmiş invoyslar', $others, $about, most: self::THINGS)];
    }

    /** @return list<?string> wages, rent and the like: nobody has sent an invoice for them, but they are to be paid as well */
    private function expenses(Collection $projectIds): array
    {
        $paid = Debts::paidExpenses($projectIds->all());
        $all = Expense::visibleTo($this->user)->whereIn('project_id', $projectIds)->whereNull('cancelled_at')->orderBy('spent_on')->orderBy('id');
        $left = $all->toBase()->pluck('amount', 'id')->map(fn (mixed $amount, int $id) => decimal($amount)->minus($paid[$id] ?? 0))->filter(fn (BigDecimal $left) => $left->isPositive());
        $told = $all->with(['project', 'category'])->whereKey($left->keys()->take(self::THINGS))->get()->toBase();

        return self::part('Ödənilməmiş əlavə xərclər', $told, fn (Expense $expense) => self::row("{$expense->title()}, {$expense->category->name}", ['qalıb '.self::money($left[$expense->id]), $expense->payee, self::day($expense->spent_on), $expense->project->title()]), all: $left->count(), most: self::THINGS);
    }

    public function cash(): string
    {
        $balances = Cash::balances();
        $about = ['project', 'supplier', 'performer', 'allocations.expense', 'allocations.project'];
        $last = MoneyOperation::with([...$about, 'fromAccount', 'toAccount', 'reversal', ...array_map(fn (string $name) => "reverses.{$name}", $about)])->orderByDesc('happened_on')->orderByDesc('id')->limit(self::LAST)->get();

        return self::answer(route('cash'), self::part('Kassa və bank', $accounts = Account::orderBy('id')->get(), fn (Account $account) => "{$account->name} (".Account::KINDS[$account->kind].'): '.self::money($balances[$account->id]), 'Hələ hesab yoxdur.'),
            [$accounts->count() > 1 ? 'Cəmi: '.self::money(Debts::sum($balances)) : null], self::part('Son əməliyyatlar', $last, $this->moved(...)));
    }

    private function moved(MoneyOperation $operation): string
    {
        $first = $operation->reverses ?? $operation;
        $isMine = $first->isHiddenFrom($this->user) || $first->isWithin($this->mine()->keys()->all());

        return self::row(self::day($operation->happened_on).', '.($operation->reverses_id ? 'geri alındı: ' : '').$operation->kindFor($this->user), [
            self::money($operation->amount), $isMine ? $first->about($this->user) : 'başqa layihə', implode(' → ', array_filter([$operation->fromAccount?->name, $operation->toAccount?->name])), $operation->reversal ? 'sonra geri alınıb' : null,
        ]);
    }

    public function tasks(string $project = '', string $person = '', bool $late = false): string
    {
        [$mine, $words] = [$this->among($project), Text::words($person)];
        $ids = $mine->pluck('id');
        $of = fn (string $model, string $who, string $day) => $model::visibleTo($this->user)->{$late ? 'late' : 'open'}()->with(['project', $who, ...$model === Task::class ? ['site'] : []])->whereIn('project_id', $ids)->orderBy($day)->orderBy('id')->get()->toBase()
            ->filter(fn (Task|Preparation $work) => self::has($words, $work->$who->full_name));
        $task = fn (Task $task) => self::row($task->title, [$task->assignee->full_name, 'son tarix '.self::day($task->due_on), self::behind($task->due_on), $task->status === 'new' ? null : Text::lower(Task::STATUSES[$task->status]), $task->project->title(), $task->site->code]);
        $work = fn (Preparation $work) => self::row($work->title, [$work->responsible->full_name, 'hazır olmalıdır '.self::day($work->planned_on), self::behind($work->planned_on), $work->status === 'new' ? null : Text::lower(Preparation::STATUSES[$work->status]), $work->project->title()]);
        [$tasks, $works, $kind] = [$of(Task::class, 'assignee', 'due_on'), $of(Preparation::class, 'responsible', 'planned_on'), $late ? 'vaxtı keçmiş' : 'açıq'];
        if ($words) {
            if ($tasks->isEmpty() && $works->isEmpty()) {
                $this->mustBeKnown($words, $person, $mine);
            }

            return self::answer(route('tasks'), self::part("Tapşırıqlar, {$kind}", $tasks, $task, "“{$person}” üzrə {$kind} tapşırıq yoxdur."), self::part("Hazırlıq işləri, {$kind}", $works, $work));
        }
        [$own, $others] = $tasks->partition(fn (Task $task) => $task->assignee_id === $this->user->id);
        [$ownWorks, $otherWorks] = $works->partition(fn (Preparation $work) => $work->responsible_id === $this->user->id);

        return self::answer(route('tasks'), self::part("Sizə verilən tapşırıqlar, {$kind}", $own, $task, "Sizə verilən {$kind} tapşırıq yoxdur."),
            self::part("Sizin hazırlıq işləriniz, {$kind}", $ownWorks, $work), $late ? [] : self::part('Sizin bitirmədiyiniz sənədlər', $this->unfinished($ids), fn (string $paper) => $paper),
            self::part("Başqa əməkdaşlara verilən tapşırıqlar, {$kind}", $others, $task, "Başqa əməkdaşlara verilən {$kind} tapşırıq yoxdur."),
            self::part("Başqa əməkdaşların hazırlıq işləri, {$kind}", $otherWorks, $work));
    }

    /** A name can be heard or written in another way. That is not the same as having nothing to do. */
    private function mustBeKnown(array $words, string $person, Collection $projects): void
    {
        $team = Tasks::people($projects);
        if (! $team->contains(fn (User $one) => self::has($words, $one->full_name))) {
            throw new UnclearQuestion("“{$person}” adlı əməkdaş tapılmadı. Əməkdaşlar: ".Text::some($team->pluck('full_name')->all(), self::LINES));
        }
    }

    /**
     * What the person has begun to write and nobody else has seen yet, or has got back.
     *
     * @param  Collection<int, int>  $projectIds
     * @return Collection<int, string>
     */
    private function unfinished(Collection $projectIds): Collection
    {
        $own = fn (string $model) => $model::visibleTo($this->user)->with('project')->where('user_id', $this->user->id)->whereIn('project_id', $projectIds)->whereRelation('project', 'status', '!=', 'closed')->orderBy('id');
        $reports = $this->user->seesReports() ? $own(DailyReport::class)->with('site')->whereIn('status', DailyReport::OPEN)->get() : collect();
        $requests = $this->user->seesRequests() ? $own(MaterialRequest::class)->where('status', 'draft')->get() : collect();

        return $reports->toBase()->map(fn (DailyReport $report) => self::row($report->title(), [$report->status === 'returned' ? "geri qaytarılıb, səbəb: {$report->return_reason}" : 'göndərilməyib', $report->project->title()]))
            ->concat($requests->map(fn (MaterialRequest $request) => self::row($request->title(), ['göndərilməyib', $request->project->title()])));
    }

    /** How the works go by the plan. Without a text it says what is behind, what goes on and what comes next, with one it says all about the works and materials that it fits. */
    public function schedule(string $project = '', string $text = '', bool $late = false): string
    {
        $schedule = new Schedule($found = $this->one($project));
        if ($schedule->tasks->isEmpty()) {
            return self::answer(route('schedule', $found->id), ["{$found->title()}: hələ iş qrafiki yoxdur."]);
        }
        $words = Text::words($text);
        $tasks = $schedule->tasks->filter(fn (ScheduleTask $task) => self::has($words, "{$task->title} {$task->line->code()} {$task->line->name} {$task->line->site->name} {$task->executor} {$task->responsible->full_name}"));
        $needs = $schedule->materials()->filter(fn (WorkMaterial $need) => self::has($words, "{$need->item()->name} {$need->item()->spec} {$need->item()->code()}") || $tasks->count() <= self::CLOSE && $tasks->has($need->work->task->id));
        if ($words && $tasks->isEmpty() && $needs->isEmpty()) {
            throw new UnclearQuestion("“{$text}” {$found->title()} qrafikində tapılmadı. Daha qısa söz və ya işin kodunu yazın.");
        }
        $warnings = Warnings::of($found, $schedule)->works()->keyBy(fn (Warning $warning) => $warning->work->task->id);
        $row = fn (ScheduleTask $task) => self::planned($task, $schedule->works->get($task->id), $warnings->get($task->id));
        // In the order of the plan, and what is not approved yet after it.
        $of = fn (string ...$states) => $schedule->works->filter(fn (PlannedWork $work) => $tasks->has($work->task->id) && in_array($work->state(), $states, true))->map(fn (PlannedWork $work) => $work->task);
        $behind = $of('unbegun', 'behind', 'late');
        $toBuy = $needs->filter(fn (WorkMaterial $need) => in_array($need->state(), $late ? ['missed', 'delayed'] : ['missed', 'short', 'delayed'], true));

        $drafts = $tasks->diffKeys($schedule->works);

        return self::answer(route('schedule', $late ? [$found->id, 'natamam' => 1] : $found->id), [
            self::row("İş qrafiki, {$found->title()}", $schedule->works->isEmpty() ? ['hələ təsdiqlənməyib'] : self::pace($schedule)), ($changed = $schedule->changed()->count()) ? "{$changed} işin yeni həcmi və ya tarixi təsdiq gözləyir." : null,
        ], ...match (true) {
            $late => [self::part('Plandan geri qalan işlər', $behind, $row, 'Plandan geri qalan iş yoxdur.'), self::part('Alınmalı və ya gecikən materiallar', $toBuy, self::needed(...))],
            $words !== [] => [self::part('İşlər', $of(...array_keys(ScheduleTask::STATES))->concat($drafts), $row), self::part('Materiallar', $needs, self::needed(...))],
            default => [
                self::part('Plandan geri qalan işlər', $behind, $row, $schedule->works->isEmpty() ? null : 'Plandan geri qalan iş yoxdur.'), self::part('İcrada olan işlər', $of('working'), $row), self::part('Tamamlanmayan işlər', $of('left'), $row),
                self::part('Növbəti işlər', $of('new'), $row, most: self::LAST), self::part('Hələ təsdiqlənməmiş işlər', $drafts, $row, most: self::LAST),
                self::part('Alınmalı və ya gecikən materiallar', $toBuy, self::needed(...)),
            ],
        });
    }

    /** @return list<?string> when everything will end, by the plan and really */
    private static function pace(Schedule $schedule): array
    {
        return ['plan üzrə son gün '.self::day($schedule->endsOn()), ($delay = $schedule->delay()) ? 'gözlənilən son gün '.self::day($schedule->expectedOn()).", {$delay} iş günü gec" : null,
            'bitmiş iş '.$schedule->works->filter->isDone()->count()." / {$schedule->works->count()}", ($late = $schedule->late()->count()) ? "{$late} iş plandan geri qalır" : null];
    }

    /** @param ?PlannedWork $work null while it waits to be approved */
    private static function planned(ScheduleTask $task, ?PlannedWork $work, ?Warning $warning): string
    {
        $unit = $task->line->unit;

        return self::row("{$task->title} ({$task->line->code()})", [
            Text::lower(ScheduleTask::STATES[$work?->state() ?? 'draft']), $work ? $task::days($task->starts_on, $task->ends_on) : $task::days($task->wanted('starts_on'), $task->wanted('ends_on')),
            qty($work ? $task->quantity : $task->wanted('quantity'))." {$unit}", $work?->done->isPositive() && ! $work->isDone() ? 'görülüb '.qty($work->done)." {$unit} (".qty($work->progress()).'%)' : null,
            "məsul {$task->responsible->full_name}", $task->executor ? "icraçı {$task->executor}" : null, $work?->delay() && ! $work->isLate() ? 'gözlənilən bitmə '.self::day($work->endsOn()) : null, $warning?->risk,
        ]);
    }

    private static function needed(WorkMaterial $need): string
    {
        $volume = fn (BigDecimal $volume, string $about) => $volume->isPositive() ? qty($volume)." {$need->item()->unit} {$about}" : null;

        return self::row("{$need->item()->name} ({$need->item()->code()})", [
            $volume($need->missing, 'alınmalıdır, son alış günü '.self::day($need->buyBy()).($need->state() === 'missed' ? ' keçib' : '').($need->lacksTerm() ? ', çatdırılma müddəti yazılmayıb' : '')), $need->asked->isPositive() ? 'sifariş yazılıb, hələ təchizatçıya verilməyib' : null,
            $volume($need->delayed, $need->isOverdue() ? 'gecikir' : 'gec gələcək'), $volume($need->coming, 'yoldadır'), $volume($need->here, 'yerindədir'),
            "iş: {$need->work->task->titleBeside($need->item()->site_id)}", self::day($need->neededOn()).' tarixinə sahədə olmalıdır',
        ]);
    }

    public function reports(string $project = '', string $day = ''): string
    {
        $all = DailyReport::visibleTo($this->user)->current()->whereIn('project_id', $this->among($project)->pluck('id'));
        $last = $day === '' ? $all->clone()->where('status', '!=', 'draft')->max('work_date') : $day;
        if ($last === null) {
            return self::answer(route('home'), ['Hələ göndərilmiş gündəlik hesabat yoxdur.']);
        }
        $date = Carbon::parse($last);
        $found = $all->clone()->where('work_date', '>=', $date->format('Y-m-d'))->where('work_date', '<', day_after($last))->with(['project', 'site', 'user', 'corrects', 'works.line.site', ...self::within('materials', ReportMaterial::ITEM), 'labours' => fn ($time) => $time->whereNull('report_work_id')->where('quantity', '>', 0), 'labours.deal.machine'])->orderByDesc('project_id')->orderBy('site_id')->orderBy('id')->get();

        $direct = DirectUse::of($found);
        // What was too much when a report was approved may stand in the estimate by now.
        $beyond = [];
        foreach ($found->where('status', 'approved')->groupBy('project_id') as $id => $reports) {
            $lines = $reports->flatMap->works->filter(fn (ReportWork $work) => $work->over(null)->isPositive())->pluck('estimate_line_id')->unique()->values()->all();
            $beyond += $lines ? Progress::over($id, $lines) : [];
        }

        return self::answer($project === '' ? route('home') : route('reports', $this->one($project)->id), self::part('Gündəlik hesabatlar, '.self::day($date), $found, fn (DailyReport $report) => self::row("{$report->site->code} {$report->site->name}, {$report->project->title()}", [
            $report->user->full_name, Text::lower(DailyReport::STATUSES[$report->status]).match ($report->status) {
                'sent' => ', hələ təsdiqlənməyib', 'returned' => ", səbəb: {$report->return_reason}", default => ''
            }, $report->corrects_id ? 'düzəliş'.($report->status === 'approved' ? '' : ', təsdiqlənsə, əvvəlki hesabatı əvəz edəcək') : null, Text::lower(DailyReport::WEATHER[$report->weather]), "{$report->workers} işçi",
            $report->works->isEmpty() ? null : 'görülən işlər: '.Text::some($this->done($report, $beyond), self::THINGS),
            $report->labours->isEmpty() ? null : 'texnika işləyib: '.Text::some($report->labours->map(fn (ReportLabour $time) => "{$time->deal->work()}, ".qty($time->quantity)." {$time->deal->unit}")->all(), self::THINGS),
            isset($direct[$report->site_id]) ? 'birbaşa istifadə: '.Text::some(array_map(fn (DirectUse $use) => "{$use->item->name} {$use->amount()}", $direct[$report->site_id]), self::THINGS) : null,
            $report->materials->isEmpty() ? null : 'istifadə olunan material: '.Text::some($this->used($report), self::THINGS),
            $report->idle_reason ? "iş dayanıb: {$report->idle_reason}" : null, $report->lost_hours ? 'itirilən saat '.qty($report->lost_hours) : null, $report->plan_tomorrow ? "sabah üçün plan: {$report->plan_tomorrow}" : null,
        ]), self::day($date).' üçün gündəlik hesabat yoxdur.'));
    }

    /**
     * @param  array<int, BigDecimal>  $beyond  what is beyond the estimate now, by line, see Progress::over()
     * @return list<string>
     */
    private function done(DailyReport $report, array $beyond): array
    {
        $before = $report->status === 'approved' ? null : Progress::volumes($report->project_id, $report->works->pluck('estimate_line_id')->all(), except: $report->corrects_id);

        return $report->works->map(function (ReportWork $work) use ($before, $beyond) {
            $over = $work->over($before === null ? null : $before[$work->estimate_line_id] ?? 0);
            $isAgreed = $before === null && ! isset($beyond[$work->estimate_line_id]);

            return "{$work->line->name} ".qty($work->whole())." {$work->line->unit}".($over->isPositive() ? ' (smetadan artıq '.qty($over)." {$work->line->unit}, ".($isAgreed ? 'indi smetanın həcminə sığır' : 'icra faizinə daxil deyil').')' : '');
        })->all();
    }

    /** @return list<string> */
    private function used(DailyReport $report): array
    {
        $here = $report->status === 'approved' ? null : Reporting::onSite($report, $report->materials->map->ref()->all());

        return $report->materials->map(fn (ReportMaterial $line) => "{$line->item()->name} ".qty($line->quantity)." {$line->item()->unit}"
            .($here !== null && ($here["{$line->ref()}.{$line->owner}"] ?? BigDecimal::zero())->isLessThan($line->quantity) ? ' (sahədə bu qədər yoxdur)' : ''))->all();
    }

    /** In the words of the page "Kim gəlib?". Whoever did not come is named first, and beside a mark stands what the page shows there: leave, illness, another project. */
    public function attendance(string $project = '', string $day = ''): string
    {
        [$project, $day] = [$this->one($project), $day === '' ? today() : Carbon::parse($day)];
        if ($day->isFuture()) {
            throw new UnclearQuestion('Bu tarix hələ gəlməyib.');
        }
        $sheet = Attendance::sheet($project, $day);
        $groups = $sheet->rows->groupBy(fn (object $row) => match (true) {
            $row->mark !== null && $row->counts => $row->mark->people > 0 ? 'Gəlib' : 'Gəlməyib',
            $row->mark !== null => Attendance::said($row, Attendance::answer($row)),
            $row->off !== null => DayOff::KINDS[$row->off->kind],
            $row->elsewhere !== null => 'Başqa layihədə',
            default => 'Qeyd yoxdur',
        })->sortBy(fn (Collection $rows, string $said) => array_search($said, self::CAME, true));
        $names = Performers::apart($sheet->rows->pluck('performer'));
        $who = function (object $row) use ($names): string {
            $half = $row->elsewhere?->isLessThan(1) ? 'yarım gün' : '';
            $beside = array_filter([
                $row->off === null ? '' : trim(($row->mark === null ? '' : Text::lower(DayOff::KINDS[$row->off->kind])).' '.$row->off->period()),
                match (true) {
                    $row->elsewhere === null => '',
                    $row->mark === null && $row->off === null => $half,
                    default => Text::clean("başqa layihədə {$half} qeyd olunub"),
                },
                $row->mark === null ? rtrim(lcfirst((string) $row->closed), '.') : '',
            ]);

            return $names[$row->performer->id].($row->mark?->people > 0 ? ", {$row->mark->people} nəfər" : '').($beside === [] ? '' : ' ('.implode(', ', $beside).')');
        };

        return self::answer(route('attendance', [$project->id, 'gun' => $day->format('Y-m-d')]),
            ["{$project->title()}, ".($day->isToday() ? 'bu gün, ' : '').self::day($day).': '
                .($sheet->rows->isEmpty() ? 'siyahıda heç kim yoxdur.' : trim("{$sheet->rest} ".($sheet->count === null ? 'Hələ heç kim qeyd olunmayıb.' : "{$sheet->count} nəfər gəlib.")))],
            $groups->map(fn (Collection $rows, string $said) => "{$said}: ".Text::some($rows->map($who)->values()->all(), self::LINES))->values()->all());
    }

    public function control(): string
    {
        [$expected, $missing] = Control::reportsOn($this->user, $last = Duties::lastWorkday());
        $day = self::day(Carbon::parse($last));
        $awaited = $this->user->seesPurchases() ? $this->awaited($this->mine()->reject(fn (Project $project) => $project->isClosed())->pluck('id'))->filter(self::isLate(...))->values() : collect();

        return self::answer(route('control'),
            self::part("Hesabat verməyənlər, {$day}, bu gün hələ sayılmır", $missing, fn (User $person) => self::row($person->full_name, [$person->memberProjects->map->title()->implode(', '), $person->phone]), ($expected ? "{$day} üçün hamı hesabat verib." : "{$day} üçün hesabat gözlənilmirdi.").' Bu gün hələ sayılmır.'),
            self::part('Plandan geri qalan işlər', Control::lateSchedules($this->user), fn (Schedule $schedule) => self::row($schedule->project->title(), [...self::pace($schedule), 'məsul '.Text::some($schedule->late()->map(fn (PlannedWork $work) => $work->task->responsible->full_name)->unique()->sort()->values()->all(), self::THINGS)])),
            self::part('Vaxtı keçmiş tapşırıqlar', Control::lateTasks($this->user), fn (Task $task) => self::row($task->title, [$task->assignee->full_name, 'son tarix '.self::day($task->due_on), self::behind($task->due_on), $task->project->title()]), 'Vaxtı keçmiş tapşırıq yoxdur.'),
            self::part('Vaxtı keçmiş hazırlıq işləri', Control::latePreparations($this->user), fn (Preparation $work) => self::row($work->title, [$work->responsible->full_name, 'hazır olmalı idi '.self::day($work->planned_on), self::behind($work->planned_on), $work->project->title()])),
            self::part(Control::WAITING.' gündən çox gözləyən material sifarişləri', Control::waitingRequests($this->user), fn (MaterialRequest $request) => self::row($request->title(), [$request->user->full_name, 'göndərib '.self::day($request->sent_at), $request->project->title()]), 'Çox gözləyən material sifarişi yoxdur.'),
            self::part('Geri qaytarılmış hesabatlar', Control::returnedReports($this->user), fn (DailyReport $report) => self::row($report->title(), [$report->user->full_name, $report->project->title(), "səbəb: {$report->return_reason}"])),
            $this->orders('Təchizatçıdan vaxtında gəlməyən sifarişlər', $awaited), $this->user->seesCash() ? $this->toPay(Debts::totals($this->mine()->keys()->all()))[0] : []);
    }

    public function tenders(): string
    {
        $found = Tender::whereIn('project_id', $this->user->visibleProjects(tenders: true)->where('projects.status', 'tender')->select('projects.id'))
            ->with(['project.customer', 'project.offers', 'project.estimates', 'responsible'])->orderByDesc('project_id')->get()->toBase()->sortBy(fn (Tender $tender) => [$tender->daysLeft() === null, $tender->due_on?->format('Y-m-d') ?? '9999'])->values();

        return self::answer(route('tenders'), self::part('Davam edən tenderlər', $found, fn (Tender $tender) => self::row($tender->project->title(), [
            Tender::STATUSES[$tender->state()], $tender->project->customer->name, $tender->number ? "№ {$tender->number}" : null, "cavabdeh {$tender->responsible->full_name}",
            $tender->daysLeft() === null ? null : 'son tarix '.self::day($tender->due_on).", {$tender->leftName()}",
        ]), 'Davam edən tender yoxdur.'));
    }

    public function notifications(): string
    {
        // On the site the first page of a day does this, and nobody may have opened one yet. What happens later in the day brings its own reminders up to date.
        foreach (Notices::daily($this->user) as $mark => $remind) {
            rescue(fn () => Cache::remember("{$mark} {$this->user->id}", today()->addDay(), fn () => $remind() ?? true));
        }
        $new = Notice::for($this->user)->with('project')->whereNull('read_at')->orderByDesc('created_at')->orderBy('id')->limit(self::LINES)->get()->toBase();

        return self::answer(route('notices'), self::part('Yeni bildirişlər', $new, fn (Notice $notice) => self::row(Notice::TYPES[$notice->type], [$notice->data['text'], $notice->project->title(), $notice->created_at->format('d.m.Y H:i')]), 'Yeni bildiriş yoxdur.', Notices::unread($this->user)));
    }

    public function search(string $text): string
    {
        $search = new Search($this->user, $text);
        if ($search->groups === []) {
            throw new UnclearQuestion("“{$text}” üzrə heç nə tapılmadı. ".($search->isClosed ? 'Bu bölmə bu əməkdaşa açıq deyil.' : ($search->isEmpty ? 'Bu bölmədə hələ heç nə yoxdur.' : 'Daha qısa söz yazın.')));
        }
        $row = fn (array $row) => self::row($row['title'], [$row['hint'], ($row['isPlan'] ?? false ? 'smetada ' : '').$row['value'], $row['kept'] ?? null, $row['url']]);

        return self::answer(route('search', ['q' => $text]), $search->notes, ...array_map(fn (string $kind, Collection $rows) => self::looked(Search::heading($kind), $rows, $row, self::THINGS), array_keys($search->groups), $search->groups));
    }

    /** @return Collection<int, Project> by id: open ones first, then the newest */
    private function mine(): Collection
    {
        return $this->mine ??= $this->user->visibleProjects()->with('customer')->orderByRaw("case when projects.status = 'closed' then 1 else 0 end")->orderByDesc('projects.id')->get()->keyBy('id')->toBase();
    }

    /** @return Collection<int, Project> the one that is named, or all of them */
    private function among(string $said): Collection
    {
        return $said === '' ? $this->mine() : collect([$this->one($said)])->keyBy('id');
    }

    /** The project that is meant. If nobody has named it, that is clear only when there is no other one. */
    private function one(string $said): Project
    {
        $open = $this->mine()->reject(fn (Project $project) => $project->isClosed());
        $found = $said === '' ? ($open->isEmpty() ? $this->mine() : $open) : self::named($said, $this->mine());
        $titles = fn (Collection $projects) => Text::some($projects->map(fn (Project $project) => $project->title())->values()->all(), self::LINES);

        return $found->count() === 1 ? $found->first() : throw new UnclearQuestion(match (true) {
            $this->mine()->isEmpty() => 'Sizə hələ layihə təyin edilməyib.',
            $said === '' => "Hansı layihə? {$titles($found)}",
            $found->isEmpty() => $this->tender($said) ?? "“{$said}” adlı layihə tapılmadı. Layihələr: {$titles($this->mine())}",
            default => "“{$said}” bir neçə layihəyə uyğundur: {$titles($found)}",
        });
    }

    /** Whoever sees tenders is not told that there is no such thing. It just has not become a project yet. */
    private function tender(string $said): ?string
    {
        $found = $this->user->seesTenders() ? self::named($said, $this->user->visibleProjects(tenders: true)->whereIn('projects.status', array_keys(Project::TENDERS))->with(['tender', 'offers', 'estimates'])->orderByDesc('projects.id')->get()->toBase()) : collect();

        return $found->isEmpty() ? null : 'Bu hələ layihə deyil, tenderdir: '.Text::some($found->map(fn (Project $project) => $project->title().', '.Text::lower(Tender::STATUSES[$project->tender->state()]))->values()->all(), self::THINGS).'.';
    }

    /**
     * By the code, however it is said: "L-001", "L001" or "l 001". Otherwise by the words of the title.
     *
     * @param  Collection<int, Project>  $among
     */
    private static function named(string $said, Collection $among): Collection
    {
        $bare = fn (string $text) => preg_replace('/[^\p{L}\p{N}]+/u', '', Text::fold($text));
        $exact = $among->filter(fn (Project $project) => $bare($project->code) === $bare($said));
        $words = Text::words($said);

        return $exact->isNotEmpty() ? $exact : $among->filter(fn (Project $project) => $words && self::has($words, $project->title()));
    }

    private static function has(array $words, string $text): bool
    {
        $text = Text::fold($text);

        return collect($words)->every(fn (string $word) => str_contains($text, $word));
    }

    /** @return list<string> */
    private static function within(string $relation, array $names): array
    {
        return array_map(fn (string $name) => "{$relation}.{$name}", $names);
    }

    private static function percent(Progress $progress): string
    {
        $percent = $progress->percent();

        return $percent === null ? 'icra faizi hesablanmır' : 'icra faizi '.qty($percent).'%';
    }

    private static function term(Project $project): ?string
    {
        return $project->starts_on ? self::day($project->starts_on).($project->ends_on ? ' – '.self::day($project->ends_on) : '') : null;
    }

    /** The last day of the works has passed, and nobody has said that they are over. */
    private static function isOver(Project $project): bool
    {
        return ! $project->isClosed() && $project->status !== 'handed' && $project->ends_on?->isBefore(today());
    }

    private static function money(BigDecimal|string $sum): string
    {
        return azn($sum).' AZN';
    }

    private static function day(?CarbonInterface $day): ?string
    {
        return $day?->format('d.m.Y');
    }

    private static function behind(CarbonInterface $day): ?string
    {
        return $day->isBefore(today()) ? (int) $day->copy()->startOfDay()->diffInDays(today()).' gün gecikir' : null;
    }

    /** @param array<?string> $facts */
    private static function row(string $name, array $facts): string
    {
        return "{$name}: ".implode(', ', array_filter($facts, filled(...)));
    }

    /**
     * A heading and a line for each thing that was found.
     *
     * @param  ?string  $none  what to say if there is nothing
     * @param  ?int  $all  how many there are, if not all of them have been read
     * @return list<?string>
     */
    private static function part(string $heading, Collection $found, callable $text, ?string $none = null, ?int $all = null, int $most = self::LINES): array
    {
        if ($found->isEmpty()) {
            return [$none];
        }
        $left = ($all ?? $found->count()) - min($most, $found->count());

        return ["{$heading}:", ...$found->take($most)->map(fn (mixed $one) => '- '.$text($one))->values()->all(), $left > 0 ? "və daha {$left}" : null];
    }

    /** @return list<?string> what the search has found: it stops after so many, and then nobody has counted the rest */
    private static function looked(string $heading, Collection $found, callable $text, int $most): array
    {
        return $found->count() > Search::SHOWN ? [...self::part($heading, $found->take($most), $text), 'Hamısı göstərilmir. Daha dəqiq söz yazın.'] : self::part($heading, $found, $text, most: $most);
    }

    /** @param list<?string> ...$parts by lines. What people have typed never starts a line of its own, and has nothing in it that a person would not see. */
    private static function answer(string $page, array ...$parts): string
    {
        $parts = array_map(fn (array $lines) => implode("\n", array_map(Text::visible(...), array_filter($lines, filled(...)))), [...$parts, ["Səhifə: {$page}"]]);

        return implode("\n\n", array_filter($parts, filled(...)));
    }
}
