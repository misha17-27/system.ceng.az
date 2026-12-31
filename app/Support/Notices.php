<?php

namespace App\Support;

use App\Models\Approval;
use App\Models\Change;
use App\Models\Deal;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\Notice;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Models\StockReserve;
use App\Models\Tender;
use App\Models\User;
use App\Support\Approval\ApprovalRules;
use App\Support\Control\Duties;
use App\Support\Control\Tasks;
use App\Support\Labour\Undone;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Money\Wages;
use App\Support\Schedule\Warning;
use App\Support\Schedule\Warnings;
use App\Support\Summary\Overspent;
use App\Support\Supply\Surplus;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tells people inside the system what waits for them. A person has one notification about one thing:
 * when the same happens again, it becomes new again. Once somebody has dealt with it, it is read for everyone.
 */
class Notices
{
    /** A payment is reminded of this many days ahead. */
    public const AHEAD = 3;

    /** So many characters of the words are shown. */
    public const ROOM = 250;

    private const PAYMENTS = ['due', 'late'];

    /** What is left to do about the masters. */
    private const LABOUR = ['terms', 'wage_price', 'accrual', 'salary', 'package', 'montage', 'wage_over'];

    public const WARNINGS = ['work_start', 'work_late', 'work_material', 'purchase', 'delivery', 'reserve', 'approval_ask', 'approval_due', 'approval_rule', 'change_ask', 'change_due', ...self::LABOUR];

    /** An offer is reminded of this many days before it has to be handed in. Each of these days makes the reminder new again. */
    private const TENDER_DAYS = [0, 1, 3, 7];

    /** A person has one notification of a kind about one thing. */
    private const UNIQUE = ['notifiable_type', 'notifiable_id', 'type', 'subject'];

    /**
     * @param  iterable<User>  $people  the one who has just done it is left out
     * @param  array  $more  what is kept with the words, see surplus()
     */
    public static function tell(string $type, string $subject, Project $project, iterable $people, string $text, array $more = []): void
    {
        self::reword($type, $subject, $text, $more);
        $rows = collect($people)->unique('id')->where('id', '!=', auth()->id())->map(fn (User $user) => self::row($type, $subject, $project->id, $user, $text, $more))->values()->all();
        self::renew($rows);
    }

    /**
     * Several things that have never been told before, all of them to the same people.
     *
     * @param  array<string, string>  $texts  by subject
     * @param  iterable<User>  $people  the one who has just done it is left out
     */
    public static function tellOf(string $type, array $texts, Project $project, iterable $people): void
    {
        $people = collect($people)->unique('id')->where('id', '!=', auth()->id());
        self::renew(collect($texts)->flatMap(fn (string $text, string $subject) => $people->map(fn (User $user) => self::row($type, $subject, $project->id, $user, $text)))->values()->all());
    }

    /**
     * The same, but everybody in their own words.
     *
     * @param  iterable<User>  $people  the one who has just done it is left out
     * @param  callable(User): string  $text
     */
    public static function tellEach(string $type, string $subject, Project $project, iterable $people, callable $text): void
    {
        self::renew(collect($people)->unique('id')->where('id', '!=', auth()->id())->map(fn (User $user) => self::row($type, $subject, $project->id, $user, $text($user)))->values()->all());
    }

    /** What was there before becomes new again. */
    private static function renew(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $some) {
            DB::table('notifications')->upsert($some, self::UNIQUE, ['project_id', 'data', 'read_at', 'created_at', 'updated_at']);
        }
    }

    private static function row(string $type, string $subject, int $projectId, User $user, string $text, array $more = []): array
    {
        return [
            'id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'project_id' => $projectId, 'subject' => $subject,
            'data' => self::data($text, $more), 'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private static function data(string $text, array $more = []): string
    {
        return json_encode(['text' => Str::limit($text, self::ROOM), ...$more], JSON_UNESCAPED_UNICODE);
    }

    /** Dealt with, by whoever it was. */
    public static function settle(string|array $subjects, ?string $type = null): void
    {
        if ($subjects === []) {
            return;
        }
        Notice::whereIn('subject', (array) $subjects)->when($type, fn ($query) => $query->where('type', $type))->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** Nobody can see to anything in a closed project any more. Only its debts can still be paid, and a daily report may be missing in another project, see reports(). */
    public static function close(Project $project): void
    {
        Notice::where('project_id', $project->id)->whereNotIn('type', [...self::PAYMENTS, 'wages', 'report_due'])->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** The page it is about is gone. */
    public static function forget(string $subject): void
    {
        Notice::where('subject', $subject)->delete();
    }

    /** The person has opened the page it is about, from the list or in any other way. A subject that ends with a slash means all that begin with it. */
    public static function seen(User $user, string ...$subjects): void
    {
        [$beginnings, $whole] = collect($subjects)->partition(fn (string $subject) => str_ends_with($subject, '/'));
        Notice::for($user)->where(fn (Builder $query) => $beginnings->reduce(fn (Builder $query, string $one) => $query->orWhere('subject', 'like', "{$one}%"), $query->whereIn('subject', $whole)))
            ->whereNull('read_at')->update(['read_at' => now()]);
    }

    public static function unread(User $user): int
    {
        return Notice::for($user)->whereNull('read_at')->count();
    }

    /** @param iterable<?ExtraMaterial> $materials from a document that has just been sent or posted */
    public static function extras(Project $project, iterable $materials): void
    {
        if (collect($materials)->contains(fn (?ExtraMaterial $material) => $material && ! $material->isApproved())) {
            self::tell('extra', "extras:{$project->id}", $project, $project->inCharge(Role::Estimator), self::waiting($project->id));
        }
    }

    /**
     * What lies in the store for requests has to be handed out. There is one notification for the whole project as well.
     *
     * @param  bool  $isNew  whether there is more of it than before. Otherwise nobody is told anything, but the number must be true
     */
    public static function handouts(Project $project, bool $isNew = false): void
    {
        $kept = StockReserve::where('project_id', $project->id)->where('is_claim', true)->groupBy('estimate_line_id', 'extra_material_id', 'request_line_id')->havingRaw('abs(sum(quantity)) > 0.00001')->select(['estimate_line_id', 'extra_material_id']);
        [$subject, $count] = ["handouts:{$project->id}", DB::query()->fromSub($kept, 'kept')->distinct()->get()->count()];
        $text = "{$count} material sifarişlər üçün anbarda ayrılıb";
        match (true) {
            $count === 0 => self::settle($subject),
            // Without a storekeeper in the team whoever else can do it, see User::keepsStock().
            $isNew => self::tell('handout', $subject, $project, $project->inCharge($project->lacks(Role::Storekeeper) ? Role::Estimator : Role::Storekeeper), $text),
            default => self::reword('handout', $subject, $text),
        };
    }

    /** After a material outside the estimate was confirmed, or what brought it was cancelled. */
    public static function extrasChecked(int $projectId): void
    {
        $left = self::waiting($projectId);
        $left === '' ? self::settle("extras:{$projectId}") : self::reword('extra', "extras:{$projectId}", $left);
    }

    /** There is one notification for the whole project, so it names every material that waits, the newest first. */
    private static function waiting(int $projectId): string
    {
        return ExtraMaterial::waiting()->where('project_id', $projectId)->orderByDesc('id')->pluck('name')->implode(', ');
    }

    /** What it is about has changed. For whoever knows of that already it is nothing new, but the old words must not stay. */
    public static function reword(string $type, string $subject, string $text, array $more = []): void
    {
        Notice::where('type', $type)->where('subject', $subject)->update(['data' => self::data($text, $more)]);
    }

    /**
     * What was ordered for the former estimate comes all the same, and only a person can call it off. Whoever can do that hears of it once for every order.
     * Called again after everything that can put an end to it: what somebody has not read yet is brought up to date, or rests while there is nothing to read.
     *
     * @param  array<int>  $smaller  lines of which a new version of the estimate has less
     * @param  array<int>  $again  orders that had come by mistake and are on their way again
     */
    public static function surplus(Project $project, array $smaller = [], array $again = []): void
    {
        $known = Notice::where('type', 'surplus')->where('project_id', $project->id)->get();
        $about = fn (Notice $notice) => (int) substr($notice->subject, 6);
        $isPaused = fn (Notice $notice) => $notice->data['paused'] ?? false;
        $told = $known->filter(fn (Notice $notice) => $notice->read_at === null || $isPaused($notice));
        // A new version makes the notice of an order new again. It names whatever is too much there, also what somebody has read of before.
        $found = $project->isClosed() ? [] : Surplus::of($project, [...$smaller, ...$known->flatMap(fn (Notice $notice) => array_keys($notice->data['lines']))]);
        $people = $found ? collect([...$project->inCharge(Role::Buyer), ...$project->inCharge(Role::Manager)])->unique('id') : [];
        [$rows, $changed, $subjects] = [[], [], []];
        foreach (PurchaseOrder::with('supplier')->findMany(array_keys($found)) as $order) {
            $subjects[] = $subject = "order:{$order->id}";
            $text = "Sifariş № {$order->number}, {$order->supplier->name}. ".implode('; ', array_column($found[$order->id], 'said'));
            $lines = array_map(fn (array $one) => $one['more'], $found[$order->id]);
            $more = ['lines' => $lines, 'open' => array_keys(array_filter($found[$order->id], fn (array $one) => $one['isOpen']))];
            $mine = $known->where('subject', $subject);
            $before = $mine->first()?->data;
            $grown = array_filter($lines, fn (string $now, int $id) => BigDecimal::of($now)->isGreaterThan($before['lines'][$id] ?? 0), ARRAY_FILTER_USE_BOTH);
            // What was ordered last has come, and nobody has called it off. Then it is the order before it that brings what is too much. One that was placed later was meant to.
            $isNext = $known->contains(fn (Notice $notice) => $about($notice) > $order->id && array_intersect_key($grown, $notice->data['lines']));
            // It was here when somebody was told of another order. Now it is this one that brings what was too much there.
            $isBack = in_array($order->id, $again, true) && $known->contains(fn (Notice $notice) => array_filter(array_intersect_key($notice->data['lines'], $grown),
                fn (string $was, int $id) => BigDecimal::of($was)->isGreaterThan($found[$about($notice)][$id]['more'] ?? 0), ARRAY_FILTER_USE_BOTH));
            // Until now it was only said that it may be too much.
            $isSure = array_diff(array_intersect($before['open'] ?? [], array_keys($lines)), $more['open']) !== [];
            $isNew = array_intersect(array_keys($lines), $smaller) || $isNext || $isBack || $isSure;
            // Whoever has loaded the file knows as little of the orders as everybody else.
            foreach ($isNew ? $people : [] as $user) {
                $rows[] = self::row('surplus', $subject, $project->id, $user, $text, $more);
            }
            foreach ($isNew || $told->contains('subject', $subject) ? $mine : [] as $notice) {
                $changed[] = ['data' => self::data($text, $more)] + ($isPaused($notice) ? ['read_at' => null, 'created_at' => now()] : []) + $notice->getAttributes();
            }
        }
        // A receipt that was posted by mistake is turned back, and then the goods are on their way again.
        foreach ($told->whereNull('read_at')->whereNotIn('subject', $subjects) as $notice) {
            $changed[] = ['data' => json_encode([...$notice->data, 'paused' => true], JSON_UNESCAPED_UNICODE), 'read_at' => now()] + $notice->getAttributes();
        }
        rewrite('notifications', $changed);
        self::renew($rows);
    }

    /** Kept with a notification that nobody has read before its question went away. */
    private const PAUSED = '"paused":true';

    /** @return list<string> what somebody still has to read, or would have to read if its question came back */
    public static function waitingFor(string $type, Project $project): array
    {
        return Notice::where('type', $type)->where('project_id', $project->id)->where(fn ($query) => $query->whereNull('read_at')->orWhere('data', 'like', '%'.self::PAUSED.'%'))->distinct()->pluck('subject')->all();
    }

    /** The numbers are equal now, so there is nothing to ask. A slip of the pen may have done that. */
    public static function pause(string $type, string $subject): void
    {
        foreach (Notice::where('type', $type)->where('subject', $subject)->whereNull('read_at')->get() as $notice) {
            $notice->forceFill(['read_at' => now(), 'data' => [...$notice->data, 'paused' => true]])->save();
        }
    }

    /** It is asked, perhaps again: whoever has not read of it is told anew, and everybody else finds the present numbers. */
    public static function resume(string $type, string $subject, string $text): void
    {
        Notice::where('type', $type)->where('subject', $subject)->where('data', 'like', '%'.self::PAUSED.'%')->update(['read_at' => null, 'created_at' => now()]);
        self::reword($type, $subject, $text);
    }

    /** One notification for everything that this person still has to get ready on this site, the nearest day first. */
    public static function preparations(Project $project, User $person, bool $isNew): void
    {
        $subject = "preparations:{$project->id}/{$person->id}";
        $left = Preparation::open()->where('project_id', $project->id)->where('responsible_id', $person->id)->orderBy('planned_on')->orderBy('id')->get()
            ->map(fn (Preparation $work) => "{$work->title} ({$work->planned_on->format('d.m.Y')})")->implode(', ');
        match (true) {
            $left === '' => self::settle($subject),
            $isNew => self::tell('preparation', $subject, $project, [$person], $left),
            default => self::reword('preparation', $subject, $left),
        };
    }

    /** @return array<string, callable> what a new day has to bring up to date for this person: nothing runs here at night */
    public static function daily(User $user): array
    {
        return array_filter([
            'reminded_on' => $user->editsMoney() ? fn () => Money::exclusively(fn () => self::payments()) : null,
            'tenders_on' => $user->seesTenders() ? fn () => DB::transaction(fn () => self::tenders()) : null,
            'costs_on' => $user->isDirector() ? fn () => DB::transaction(fn () => self::overspent()) : null,
            'warned_on' => $user->seesSchedule() || $user->isOutsider() ? fn () => self::ofToday($user) : null,
            'reports_on' => $user->hasRole(Role::Foreman) ? fn () => self::missingReports([$user->id]) : null,
        ]);
    }

    /**
     * Called after everything that can change it: a report was begun, sent or thrown away, or somebody has no such duty any more. Whoever has not been told yet will be with the first page of a day.
     * It is done when the rest is written and nothing is locked any more: the last of several people sees what all of them have done, and nobody who waits here keeps another one waiting.
     *
     * @param  ?int  $author  whose report it is, null for everybody
     */
    public static function reports(?int $author = null): void
    {
        DB::afterCommit(fn () => rescue(function () use ($author) {
            $day = Duties::lastWorkday();
            self::missingReports($author ? [$author] : array_keys(Duties::days($day, $day, [])), fn () => Notice::where('type', 'report_due')->when($author, fn (Builder $query) => $query->where('notifiable_id', $author))->pluck('notifiable_id')->all());
        }));
    }

    /**
     * Foremen who have not written about the last working day. One report a day is enough, whatever the project, so a person has one notification: the next day that is missing takes its place.
     * Two who look at the same person take turns, or the older answer could be written last. Nothing else may be locked before: the rows of the people are taken in the order of their numbers, and a project is never waited for with them in hand.
     *
     * @param  list<int>  $people
     * @param  ?callable(): list<int>  $told  if only those are meant who have been told already
     */
    private static function missingReports(array $people, ?callable $told = null): void
    {
        DB::transaction(function () use ($people, $told) {
            // First a write that changes nothing, see Project::exclusively(). Without a number it finds nobody, and SQLite takes its lock all the same.
            DB::table('users')->where('id', $people ? min($people) : 0)->update(['is_active' => DB::raw('is_active')]);
            if (count($people) > 1) {
                DB::table('users')->whereIntegerInRaw('id', $people)->orderBy('id')->lock('for no key update')->pluck('id');
            }
            if (! $people = $told ? $told() : $people) {
                return;
            }
            [$day, $wanted] = [Duties::lastWorkday(), []];
            $off = Duties::off($day);
            $said = fn (string $day) => date('d.m.Y', strtotime($day));
            $missing = Duties::missing($day, $people, $off);
            $drafts = Duties::drafts($day, $missing);
            foreach ($missing as $user) {
                // On a Sunday, on a holiday and while this person has leave the next working day is still to come.
                $until = ($last = Duties::until($day, $user->id, $off)) === today()->format('Y-m-d') ? 'Bu gün günün' : "{$said($last)} tarixinin";
                [$draft, $isOnly] = [$drafts[$user->id] ?? null, $user->memberProjects->count() === 1];
                $text = "{$said($day)} üçün gündəlik hesabat ".($draft
                    ? "qaralamada qalıb, hələ göndərilməyib. Onu tamamlayıb “Hesabatı göndər” düyməsini basın. {$until} sonuna qədər göndərsəniz, vaxtında sayılacaq."
                    : 'yazılmayıb. '.($isOnly ? '' : 'Layihəni açıb “Hesabat yaz” düyməsini basın və bu tarixi seçin. ')."{$until} sonuna qədər yazsanız, vaxtında sayılacaq.");
                $wanted["{$user->id} report_due reports:{$user->id}"] = self::row('report_due', "reports:{$user->id}", $draft->project_id ?? $user->memberProjects->first()->id, $user, $text, ['day' => [$day], 'isOnly' => $isOnly, 'draft' => $draft?->id]);
            }
            self::remind(Notice::where('type', 'report_due')->whereIntegerInRaw('notifiable_id', $people), $wanted);
        });
    }

    /**
     * Invoices that are to be paid within three days and those that should have been paid already. A reminder lives
     * as long as something is left to pay, and leads to a project where it is. Nothing runs here at night, so this is
     * called after every change of a debt and with the first page that a person who pays opens in a day.
     *
     * @param  ?int  $supplierId  whose debt has changed, null for a new day: after some years nearly all invoices are paid, and those of the others need not be gone through
     */
    public static function payments(?int $supplierId = null): void
    {
        $owed = $wanted = $people = [];
        foreach (Debts::open(Debts::totals(supplierId: $supplierId)) as $debt) {
            foreach (array_filter($debt->left, fn (BigDecimal $left) => $left->isPositive()) as $id => $left) {
                $owed[] = [$id, $debt->projectId];
            }
        }
        $due = DB::table('invoices')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')->whereIntegerInRaw('invoices.id', array_column($owed, 0))
            ->where('due_on', '<', day_after(today()->addDays(self::AHEAD)->format('Y-m-d')))->get(['invoices.id', 'number', 'due_on', 'suppliers.name'])->keyBy('id');
        foreach ($owed as [$id, $projectId]) {
            if (! $invoice = $due->get($id)) {
                continue;
            }
            $day = substr($invoice->due_on, 0, 10);
            $type = $day < today()->format('Y-m-d') ? 'late' : 'due';
            $text = "İnvoys № {$invoice->number}, {$invoice->name}. Son tarix: ".date('d.m.Y', strtotime($day));
            foreach ($people[$projectId] ??= Project::findOrFail($projectId)->inCharge(Role::Finance) as $user) {
                $wanted["{$user->id} {$type} invoice:{$id}"] ??= self::row($type, "invoice:{$id}", $projectId, $user, $text);
            }
        }
        $known = Notice::whereIn('type', self::PAYMENTS)->when($supplierId, fn (Builder $query) => $query->whereIn('subject', DB::table('invoices')->where('supplier_id', $supplierId)->selectRaw("'invoice:' || id")))
            ->get(['id', 'type', 'notifiable_id', 'subject', 'project_id', 'data'])->keyBy(fn (Notice $notice) => "{$notice->notifiable_id} {$notice->type} {$notice->subject}");
        if (($gone = $known->diffKeys($wanted))->isNotEmpty()) {
            Notice::whereKey($gone->pluck('id'))->delete();
        }
        DB::table('notifications')->insertOrIgnore(array_values(array_diff_key($wanted, $known->all())));
        // One invoice may be for several projects: paid in the first one, it is still owed in the second. And its supplier may be called otherwise by now.
        $known->intersectByKeys($wanted)->each(fn (Notice $notice, string $key) => $notice->forceFill(['project_id' => $wanted[$key]['project_id'], 'data' => json_decode($wanted[$key]['data'], true)])->save());
    }

    /** The directors are told once when a project has cost more than its estimates have planned, and once more if the plan has changed since. The one whose page has asked for this is among them, so tell() will not do. */
    public static function overspent(): void
    {
        $projects = Project::whereIn('status', ['preparing', 'active', 'handed'])->get()->keyBy('id');
        $directors = null;
        foreach (Overspent::among($projects) as $id => $plan) {
            $directors ??= User::where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->where('role', Role::Director->value))->get();
            self::renew($directors->map(fn (User $user) => self::row('cost', "cost:{$id}", $id, $user, $projects[$id]->title()))->all());
            $projects[$id]->forceFill(['cost_told' => (string) $plan])->save();
        }
    }

    /**
     * Offers that have to be handed in within a week, or should have been already. Called after everything that changes
     * the answer for one tender, and for all of them with the first page that somebody who sees tenders opens in a day.
     */
    public static function tenders(?Project $project = null): void
    {
        $wanted = [];
        $soon = Tender::with(['project.offers', 'project.estimates', 'responsible.roles'])->whereNull('outcome')->whereDate('due_on', '<=', today()->addDays(max(self::TENDER_DAYS)))
            ->when($project, fn ($query) => $query->where('project_id', $project->id))->get();
        foreach ($soon as $tender) {
            if (($left = $tender->daysLeft()) === null) {
                continue;
            }
            $day = collect(self::TENDER_DAYS)->first(fn (int $day) => $left <= $day);
            $text = "{$tender->project->title()}. Təklifin son tarixi".($left < 0 ? ' keçib' : '').": {$tender->due_on->format('d.m.Y')}";
            foreach ($tender->isHeldBy($tender->responsible) ? [$tender->responsible] : $tender->project->inCharge(Role::Manager) as $user) {
                $wanted["{$user->id} tender tender:{$tender->project_id}"] = self::row('tender', "tender:{$tender->project_id}", $tender->project_id, $user, $text, ['day' => $day]);
            }
        }
        self::remind(Notice::where('type', 'tender')->when($project, fn ($query) => $query->where('subject', "tender:{$project->id}")), $wanted);
    }

    /**
     * What has to be seen to in one project, see Warnings. Called after everything in the project that may change it, see Project::exclusively(), and with the first page that one of its people opens in a day.
     * For the works and for their materials a person has one notification in a project, the most urgent first: there may be many of them at a time.
     *
     * @param  bool  $withLabour  false: nothing has been done today that changes what is left to do about the masters. After some years it takes longer to count that than most of what people do
     */
    public static function warnings(Project $project, bool $withLabour = true): void
    {
        if ($project->isTender()) {
            return;
        }
        self::remind(Notice::where('project_id', $project->id)->whereIn('type', $withLabour ? self::WARNINGS : array_diff(self::WARNINGS, self::LABOUR)), self::worded($project, $project->isClosed() ? [] : self::warned($project, $withLabour)));
        if ($withLabour) {
            self::wagesPaid($project->id);
        }
        DB::table('projects')->where('id', $project->id)->update(['reminded_on' => today()->format('Y-m-d')]);
    }

    /** What is left to do about the masters, alone: neither the schedule nor the stock follows from what is written about them. */
    public static function labour(Project $project): void
    {
        $wages = new Wages([$project->id]);
        self::remind(Notice::where('project_id', $project->id)->whereIn('type', self::LABOUR), self::worded($project, self::undone($project, self::inCharge($project), $wages)));
        self::wagesPaid($project->id, $wages);
    }

    /**
     * @param  iterable<array{string, string, Warning, list<User>}>  $warned  type, subject, warning and people
     * @return array<string, array> one notification for everything of a type and a subject that a person has to see to, see remind()
     */
    private static function worded(Project $project, iterable $warned): array
    {
        $told = $wanted = [];
        foreach ($warned as [$type, $subject, $warning, $people]) {
            foreach ($people as $user) {
                $told["{$user->id} {$type} {$subject}"] ??= [$user, $type, $subject, []];
                $told["{$user->id} {$type} {$subject}"][3][$warning->key] = $warning;
            }
        }
        foreach ($told as $key => [$user, $type, $subject, $warnings]) {
            // What is not ready on the site holds back every work that begins there. Said with each of them, it would push the others out of sight.
            $shared = array_keys(array_filter(array_count_values(array_filter(array_column($warnings, 'shared'))), fn (int $times) => $times > 1));
            $texts = array_map(fn (Warning $warning) => in_array($warning->shared, $shared, true) ? str_replace(["{$warning->shared}; ", ". Hazır deyil: {$warning->shared}"], '', $warning->text()) : $warning->text(), $warnings);
            // Many works leave room for it.
            $site = implode('', array_map(fn (string $one) => '. '.Str::ucfirst($one), $shared));
            $wanted[$key] = self::row($type, $subject, $project->id, $user, Str::limit((count($texts) > 1 ? 'Cəmi '.count($texts).'. ' : '').implode('; ', $texts), max(150, 247 - mb_strlen($site))).$site, [
                'day' => array_merge(...array_values(array_map(fn (Warning $warning) => array_map(fn (string $mark) => "{$warning->key} {$mark}", explode('|', $warning->mark)), $warnings))),
            ]);
        }

        return $wanted;
    }

    /** @return callable(Role, ?int=): list<User> those who have to act on something here, see Project::inCharge(). The database is asked once for each role */
    private static function inCharge(Project $project): callable
    {
        $known = [];

        return function (Role $role, ?int $exceptUser = null) use ($project, &$known): array {
            return $known["{$role->value} {$exceptUser}"] ??= $project->inCharge($role, $exceptUser)->all();
        };
    }

    /**
     * Who is told of what. The one who answers for a work knows it first. The manager hears of it only when something is wrong.
     *
     * @return iterable<array{string, string, Warning, list<User>}> type, subject, warning and people
     */
    private static function warned(Project $project, bool $withLabour): iterable
    {
        [$warnings, $inCharge] = [Warnings::of($project), self::inCharge($project)];
        // Whoever has left the project cannot see to anything in it any more.
        $people = Tasks::people($project, 'seesSchedule')->keyBy('id');
        $responsible = fn (Warning $warning): array => ($person = $people->get($warning->work->task->responsible_id)) ? [$person] : $inCharge(Role::Manager);
        foreach ($warnings->works() as $warning) {
            yield [$warning->work->isLate() ? 'work_late' : 'work_start', "schedule:{$project->id}", $warning, [...$responsible($warning), ...$warning->isProblem ? $inCharge(Role::Manager) : []]];
        }
        foreach ($warnings->purchases() as $warning) {
            yield ['purchase', "materials:{$project->id}", $warning, [...$inCharge(Role::Buyer), ...$inCharge(Role::Manager)]];
            if ($warning->isProblem) {
                yield ['work_material', "materials:{$project->id}", $warning, $responsible($warning)];
            }
        }
        foreach ($warnings->delays() as $warning) {
            yield ['work_material', "materials:{$project->id}", $warning, $responsible($warning)];
        }
        foreach ($warnings->deliveries() as $warning) {
            yield ['delivery', "order:{$warning->order->id}", $warning, [...$inCharge(Role::Buyer), ...$inCharge(Role::Storekeeper), ...$warning->isProblem ? $inCharge(Role::Manager) : []]];
        }
        // Most projects have none of this, and one look tells.
        $has = DB::selectOne('select exists (select 1 from stock_reserves where project_id = ? and for_site_id is not null and site_id in (select id from sites where project_id = ? and code = ?)) as reserves, exists (select 1 from approvals where project_id = ? and status = ?) as questions, exists (select 1 from approval_rules where project_id = ? and section is not null) as sections, exists (select 1 from changes where project_id = ? and status = ?) as changes, exists (select 1 from deals where project_id = ?) as deals', [$project->id, $project->id, Site::GENERAL, $project->id, 'sent', $project->id, $project->id, 'asked', $project->id]);
        // Both the manager and the storekeeper can put it right. The directors only have to where there is neither.
        $keepers = null;
        foreach ($has->reserves ? $warnings->reserves() : [] as $ref => $warning) {
            yield ['reserve', "reserve:{$project->id}/{$ref}", $warning, $keepers ??= $project->inCharge([Role::Manager, Role::Storekeeper])->all()];
        }
        $representatives = null;
        foreach ($has->questions ? Approval::with(['options', 'viewer'])->where('project_id', $project->id)->where('status', 'sent')->orderBy('decide_by')->orderBy('id')->get() : [] as $approval) {
            yield ['approval_ask', $approval->subject(), Warnings::question($approval), ($representatives ??= $project->representatives())->all()];
            if ($warning = Warnings::unanswered($approval, $representatives)) {
                yield ['approval_due', "approval:{$approval->id}", $warning, $inCharge(Role::Manager)];
            }
        }
        foreach ($has->sections ? ApprovalRules::lost($project) : [] as $section) {
            yield ['approval_rule', "approval_rules:{$project->id}", Warnings::idleRule($section), $inCharge(Role::Manager)];
        }
        $agree = null;
        foreach ($has->changes ? Change::with('answers.viewer')->where('project_id', $project->id)->where('status', 'asked')->orderBy('id')->get() : [] as $change) {
            $sheet = $change->setRelation('project', $project)->lastSheet()->setRelation('change', $change);
            yield ['change_ask', $sheet->subject(), Warnings::agreement($sheet), ($agree ??= $project->representatives('may_agree'))->all()];
            if ($warning = Warnings::unagreed($sheet, $agree)) {
                yield ['change_due', $change->subject(), $warning, [...$inCharge(Role::Manager), ...$inCharge(Role::Director)]];
            }
        }
        if ($withLabour && $has->deals) {
            yield from self::undone($project, $inCharge);
        }
    }

    /**
     * What nobody has written or decided yet about the masters, see Undone: the same stands on their page. Accepted work that nobody is paid for only stands there.
     *
     * @param  callable(Role, ?int=): list<User>  $inCharge
     * @param  ?Wages  $wages  if they have been counted already
     * @return iterable<array{string, string, Warning, list<User>}> as warned()
     */
    private static function undone(Project $project, callable $inCharge, ?Wages $wages = null): iterable
    {
        foreach (Undone::of($project, $wages) as $one) {
            $people = match ($one->kind) {
                'terms', 'salary', 'montage', 'wage_over' => $inCharge(Role::Manager),
                // Nobody decides about what he has written himself.
                'accrual' => $inCharge(Role::Manager, $one->authorId()),
                // The foreman writes that a machine has come, and nobody else may know of it yet.
                'wage_price' => [...$inCharge(Role::Finance), ...$inCharge(Role::Director), ...$one->ofMachine ? $inCharge(Role::Manager) : []],
                'package' => $inCharge(Role::Finance),
                default => [],
            };
            yield [$one->kind, ($one->kind === 'salary' ? 'salaries' : 'workers').":{$project->id}", $one->warning(), $people];
        }
    }

    /**
     * The salaries of a month are confirmed, so whoever pays can pay all of them at once. Somebody may still wait from before: how many wait altogether is counted at the end of the operation, see wagesPaid().
     *
     * @param  int  $people  how many were confirmed now
     */
    public static function wages(Project $project, string $month, int $people): void
    {
        self::tell('wages', "wages:{$project->id}", $project, $project->inCharge(Role::Finance), self::unpaid($month, $people), ['month' => $month]);
    }

    private static function unpaid(string $month, int $people): string
    {
        return "{$month}. Ödəniş gözləyir: {$people} nəfər";
    }

    /** That is dealt with once nobody who is paid by the day or by the month is owed anything here, whether he was paid or what he had earned was cancelled. Until then it says how many still wait. */
    public static function wagesPaid(int $projectId, ?Wages $wages = null): void
    {
        $notice = Notice::where('type', 'wages')->where('subject', "wages:{$projectId}")->whereNull('read_at')->first();
        if ($notice === null) {
            return;
        }
        $wages ??= new Wages([$projectId]);
        $waiting = [];
        foreach ($wages->deals as $deal) {
            // Nobody is owed anything for a machine of the company itself.
            if ($deal->performer_id !== null && in_array($deal->kind, Deal::TIME, true) && $wages->debt($deal->performer_id, $projectId)->debt->isPositive()) {
                $waiting[$deal->performer_id] = true;
            }
        }
        if ($waiting === []) {
            self::settle($notice->subject);
        } elseif (($text = self::unpaid($notice->data['month'], count($waiting))) !== $notice->data['text']) {
            self::reword('wages', $notice->subject, $text, ['month' => $notice->data['month']]);
        }
    }

    /**
     * An invoice is gone, and installation in it was the work of these masters: what they have earned counts again, whether that is right or not.
     *
     * @param  Collection<int, Deal>  $linked  with everything that Deal::said() needs
     */
    public static function montageOff(Invoice $invoice, Collection $linked): void
    {
        $projects = Project::findMany($linked->pluck('project_id')->unique());
        foreach ($linked->groupBy('project_id') as $projectId => $deals) {
            $project = $projects->find($projectId);
            self::tell('montage_off', "workers:{$projectId}/{$invoice->id}", $project, $project->inCharge(Role::Manager), "{$invoice->title()}, {$invoice->supplier->name}. Bu işlər yenidən maya dəyərinə və borca yazılıb: ".$deals->map->said()->implode('; '));
        }
    }

    /**
     * What happens in a project brings its warnings up to date, a new day does not. So this is done with the first page that a person opens in a day,
     * and only for the projects that may have something to say to this person: the others wait for their own people.
     * One of the customer who has left a project may still have a warning from there.
     */
    public static function ofToday(User $user): void
    {
        Project::whereNotIn('status', ['closed', ...array_keys(Project::TENDERS)])
            ->when($user->isOutsider(), fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereIn('id', $user->visibleProjects()->select('projects.id'))
                ->orWhereIn('id', Notice::where('notifiable_id', $user->id)->whereIn('type', self::WARNINGS)->select('project_id'))))
            ->where(fn (Builder $query) => $query->whereNull('reminded_on')->orWhereDate('reminded_on', '<', today()))->orderBy('id')->get()
            ->filter(fn (Project $project) => self::isWarned($project, $user))->each(fn (Project $project) => $project->exclusively(fn () => null));
    }

    /** Whether any warning of this project can be meant for this person, see warned(), or still stands with them because they had another role. */
    private static function isWarned(Project $project, User $user): bool
    {
        return ScheduleTask::present()->where('project_id', $project->id)->where('responsible_id', $user->id)->exists()
            || collect([Role::Manager, Role::Buyer, Role::Storekeeper])->contains(fn (Role $role) => $user->hasRole($role, Role::Director) && $project->inCharge($role)->contains($user))
            || Notice::where('project_id', $project->id)->where('notifiable_id', $user->id)->whereIn('type', self::WARNINGS)->exists()
            || $user->mayApprove($project) && Approval::where('project_id', $project->id)->where('status', 'sent')->exists()
            || ($user->isDirector() || $user->mayAgree($project)) && Change::where('project_id', $project->id)->where('status', 'asked')->exists()
            // Of the masters a new day brings them only terms that begin without a price.
            || $user->hasRole(Role::Finance, Role::Director) && Deal::where('project_id', $project->id)->whereNotNull('performer_id')->when($project->reminded_on, fn (Builder $query, $day) => $query->where('starts_on', '>=', day_after(substr((string) $day, 0, 10))))->exists()
                && collect([Role::Finance, Role::Director])->contains(fn (Role $role) => $project->inCharge($role)->contains($user));
    }

    /**
     * Brings the reminders among these up to date. What is settled goes away. What was read is new again when another of its days has come, and otherwise only its words and its project change.
     *
     * @param  Builder<Notice>  $known
     * @param  array<string, array>  $wanted  by person, type and subject; "day" in the data says which of its days have come
     */
    private static function remind(Builder $known, array $wanted): void
    {
        $known = $known->get()->keyBy(fn (Notice $notice) => "{$notice->notifiable_id} {$notice->type} {$notice->subject}");
        foreach ($known->diffKeys($wanted)->pluck('id')->chunk(500) as $ids) {
            Notice::whereKey($ids)->delete();
        }
        [$new, $same] = collect($wanted)->partition(fn (array $row, string $key) => ! $known->has($key) || array_diff((array) json_decode($row['data'])->day, (array) $known[$key]->data['day']));
        // Whoever has read of it knows that already.
        rewrite('notifications', $same->filter(fn (array $row, string $key) => $row['project_id'] !== $known[$key]->project_id || json_decode($row['data'], true) !== $known[$key]->data)
            ->map(fn (array $row, string $key) => ['project_id' => $row['project_id'], 'data' => $row['data'], 'updated_at' => now()] + $known[$key]->getAttributes())->values()->all());
        self::renew($new->values()->all());
    }
}
