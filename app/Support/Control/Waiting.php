<?php

namespace App\Support\Control;

use App\Models\Accrual;
use App\Models\Approval;
use App\Models\Change;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\ExtraMaterial;
use App\Models\MontageAnswer;
use App\Models\Offer;
use App\Models\Performer;
use App\Models\Project;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Labour\Mounting;
use App\Support\Labour\Salary;
use App\Support\Labour\Undone;
use App\Support\Role;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * What waits for the decision of this very person. It names the same people as the notifications do, see Project::inCharge():
 * what belongs to a manager waits for the director only where the project has no manager.
 */
class Waiting
{
    /** So many of one kind are shown, the most urgent first. The others come up as these are decided. */
    public const ROWS = 20;

    private function __construct(private readonly User $user, private readonly ?Project $project) {}

    /**
     * A new kind is one more line here and a method below, which asks the database once.
     *
     * @param  ?Project  $project  only what waits there
     * @return Collection<string, object{total: int, rows: Collection<int, object{title: string, hint: string, url: string}>}> by the name of the kind, only what there is
     */
    public static function of(User $user, ?Project $project = null): Collection
    {
        $waiting = new self($user, $project);

        return collect([
            'Gündəlik hesabatlar' => $user->approvesReports() ? $waiting->reports() : null,
            'Ustaların və texnikanın haqqı' => $user->approvesReports() ? $waiting->accruals() : null,
            'Maaşlar' => $user->approvesReports() ? $waiting->months() : null,
            'Sifarişçiyə göndəriləcək sorğular' => $user->sendsApprovals() ? $waiting->questions() : null,
            'Binalar arası köçürmələr' => $user->decidesTransfers() ? $waiting->transfers() : null,
            'Təchizatçının montajı' => $user->approvesReports() ? $waiting->montage() : null,
            'Qiymət təklifləri' => $user->isDirector() ? $waiting->offers() : null,
            'Müqavilə dəyişiklikləri' => $user->countsChanges() ? $waiting->changes() : null,
            'Smetadan kənar materiallar' => $user->approvesExtras() ? $waiting->extras() : null,
        ])->filter(fn (?object $kind) => $kind?->total > 0);
    }

    /** Nobody approves a report of their own, so that of the only manager waits for the director, see DailyReport::canBeApprovedBy(). */
    private function reports(): object
    {
        $reports = $this->inCharge(DailyReport::where('status', 'sent'), Role::Manager, 'daily_reports.user_id')->with(['site', 'user'])->orderBy('sent_at');

        return $this->listed($reports, fn (DailyReport $report) => [$report->title(), "{$report->user->full_name}, göndərib: {$report->sent_at->format('d.m.Y H:i')}", route('reports.show', $report->id)]);
    }

    /** Nobody confirms what they have written themselves, see Accrual::canBeDecidedBy(). There is no sum here: not everybody who decides may know it. */
    private function accruals(): object
    {
        $accruals = $this->inCharge(Accrual::where('status', 'waiting'), Role::Manager, 'accruals.user_id')->with(['stage', 'user', ...array_map(fn (string $name) => "deal.{$name}", Deal::NAMED)]);

        return $this->listed($accruals, fn (Accrual $accrual) => ["{$accrual->deal->said()}, {$accrual->what()}", "{$accrual->title()}, {$accrual->user->full_name}, yazıb: {$accrual->created_at->format('d.m.Y H:i')}", route('accruals.show', $accrual->id)]);
    }

    /**
     * A month that is over has one row in every project where a salary of it is not confirmed yet, the oldest first.
     * It is not written anywhere: Salary::due() finds it from the first and the last day of the terms and from what is confirmed.
     */
    private function months(): object
    {
        $confirmed = fn (Builder $query) => $query->where('status', 'confirmed');
        // A month without a price cannot be confirmed: that is said to whoever writes prices.
        $deals = $this->inCharge(Deal::whereIn('kind', Deal::TIME)->has('rates'), Role::Manager)->when($this->project, fn (Builder $query) => $query->where('project_id', $this->project->id))
            ->withCount(['accruals as confirmed' => $confirmed, 'accruals as earlier' => fn (Builder $query) => $confirmed($query)->where('from_on', '<', today()->startOfMonth()->format('Y-m-d'))])
            ->orderBy('id')->toBase()->get()->keyBy('id');
        [$due, $people] = [Salary::due($deals->all()), []];
        // The names stand in the same order as on the page of the masters.
        foreach ($deals->only(array_keys($due)) as $id => $deal) {
            foreach ($due[$id] as $month) {
                $people[$month][$deal->project_id][$deal->performer_id] = true;
            }
        }
        ksort($people);
        $rows = [];
        foreach ($people as $month => $projects) {
            ksort($projects);
            foreach ($projects as $project => $who) {
                $rows[] = (object) ['month' => $month, 'project' => $project, 'who' => array_keys($who)];
            }
        }
        if ($rows === []) {
            return (object) ['total' => 0, 'rows' => collect()];
        }
        $shown = collect($rows)->take(self::ROWS);
        $projects = Project::findMany($shown->pluck('project')->unique());
        $names = Performer::whereIntegerInRaw('id', $shown->flatMap->who->unique())->pluck('name', 'id');

        return (object) ['total' => count($rows), 'rows' => $shown->map(fn (object $row) => (object) [
            'title' => Undone::monthName($row->month).', '.count($row->who).' nəfər',
            'hint' => Text::some(array_map(fn (int $id) => $names[$id], $row->who), 5).", {$projects->find($row->project)->title()}",
            'url' => Route::has('salaries') ? route('salaries', [$row->project, 'ay' => $row->month]) : route('deals', $row->project),
        ])];
    }

    /** The customer gets them only after somebody inside has looked at them. */
    private function questions(): object
    {
        $questions = $this->inCharge(Approval::where('status', 'check'), Role::Manager)->with(['options', 'user'])->orderBy('decide_by');

        return $this->listed($questions, fn (Approval $question) => [$question->name(), "{$question->title()}, {$question->user->full_name}, qərar üçün son tarix: {$question->decide_by->format('d.m.Y')}", route('approvals.show', $question->id)]);
    }

    private function transfers(): object
    {
        $transfers = $this->inCharge(Transfer::where('status', 'waiting'), Role::Manager)->with([...Transfer::PLACES, 'user']);

        return $this->listed($transfers, fn (Transfer $transfer) => ["{$transfer->item()->name}, {$transfer->amount()}, {$transfer->way()}", "{$transfer->title()}, {$transfer->user->full_name}, yazıb: {$transfer->created_at->format('d.m.Y H:i')}", route('transfers.show', $transfer->id)]);
    }

    /** A master is paid for a line of the estimate, and a supplier has its installation in his invoice. */
    private function montage(): object
    {
        $deals = $this->inCharge(Mounting::unanswered(), Role::Manager)->with(Deal::NAMED);

        return $this->listed($deals, fn (Deal $deal) => [$deal->said(), MontageAnswer::QUESTION.' Bu işin montajı təchizatçının invoysunda da var', route('deals.show', $deal->id).'#montaj']);
    }

    /** Every director may approve one, as long as the customer has not decided about the tender. */
    private function offers(): object
    {
        $tenders = $this->user->visibleProjects(tenders: true)->where('projects.status', 'tender')->whereHas('tender', fn (Builder $query) => $query->whereNull('outcome'));
        $offers = Offer::where('status', 'sent')->whereIn('project_id', $tenders->select('projects.id'))->with('user')->orderBy('sent_at');

        return $this->listed($offers, fn (Offer $offer) => [$offer->title(), "{$offer->user->full_name}, göndərib: {$offer->sent_at->format('d.m.Y H:i')}", route('offers.show', $offer->id)]);
    }

    /** Whoever has the next step with it, and not everybody who may do something there: see Change::turn(). */
    private function changes(): object
    {
        $changes = Change::visibleTo($this->user)->whereTurnOf($this->user)->with('user');
        $step = fn (Change $change) => match (true) {
            $change->status === 'deciding' => 'qərar gözlənilir',
            $change->counted_at !== null => 'hesab hazırdır',
            default => ($change->return_reason === null ? '' : 'yenidən ').'hesablanmalıdır',
        };

        return $this->listed($changes, fn (Change $change) => [Str::limit($change->what, 140), "{$change->title()}, {$step($change)}, {$change->user->full_name}, yazıb: {$change->created_at->format('d.m.Y H:i')}", route('changes.show', $change->id)]);
    }

    private function extras(): object
    {
        $extras = $this->inCharge(ExtraMaterial::waiting(), Role::Estimator)->with(['site', 'user']);

        return $this->listed($extras, fn (ExtraMaterial $extra) => ["{$extra->code()} {$extra->name}", "{$extra->user->full_name}, yazıb: {$extra->created_at->format('d.m.Y H:i')}", route('stock.item', [$extra->project_id, $extra->ref()])]);
    }

    /**
     * In the projects where the work of this role is up to this person. In a closed one nothing is decided any more.
     *
     * @param  ?string  $exceptUser  the column with whoever may not decide although the role is theirs
     */
    private function inCharge(Builder $query, Role $role, ?string $exceptUser = null): Builder
    {
        return $query->whereIn('project_id', $this->user->visibleProjects()->where('projects.status', '!=', 'closed')->select('projects.id'))
            ->whereHas('project', fn (Builder $projects) => $projects->whereInCharge($this->user, $role, $exceptUser));
    }

    /**
     * The first rows and, with the same question, how many there are in all.
     *
     * @param  callable(Model): array{string, string, string}  $row  what it is, whose it is, and the page where it is decided
     */
    private function listed(Builder $query, callable $row): object
    {
        $found = $query->when($this->project, fn (Builder $query) => $query->where('project_id', $this->project->id))->with('project')
            ->select($query->qualifyColumn('*'))->selectRaw('count(*) over () as in_all')->orderBy('id')->limit(self::ROWS)->get()->toBase();

        return (object) ['total' => (int) $found->first()?->in_all, 'rows' => $found->map(function (Model $one) use ($row) {
            [$title, $hint, $url] = $row($one);

            return (object) ['title' => $title, 'hint' => "{$hint}, {$one->project->title()}", 'url' => $url];
        })];
    }
}
