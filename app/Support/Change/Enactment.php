<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\Contract;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Control\Tasks;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Drawings;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\Totals;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Schedule\Planning;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What the approval of a request does: the estimates get their next versions, the project its last day, the schedule its next version, and whoever has to work otherwise from now on is told.
 * All of it happens inside the operation of Changes::approve(), or nothing does. The sum and the last day of the contract need no writing: they are counted from the approved requests, see Contract::sum().
 */
class Enactment
{
    private readonly Change $change;

    private readonly Project $project;

    /** @var Collection<int, ChangeLine> */
    private readonly Collection $rows;

    public function __construct(private readonly ChangeCheck $check, private readonly User $user, private readonly Planning $planning)
    {
        [$this->change, $this->project, $this->rows] = [$check->change, $check->change->project, $check->sums->rows];
    }

    public function run(): void
    {
        $contract = $this->project->contract;
        $before = [$contract->sum(), $contract->endsOn()];
        // These are counted from the estimate and the schedule as they were.
        [$amount, $works, $surplus, $positions] = [$this->check->sums->amount(), $this->works(), $this->check->surplus(), $this->check->sums->positions()];
        $this->amend();
        $this->tie();
        Drawings::follow($this->project);
        $this->mustFit(Totals::of($this->project));
        $version = $this->planning->enact($this->project, $this->user, $this->change->title(), $this->change->form_key, $works, $this->change->tasks->pluck('task_id')->all());
        // From now on the sum is what was agreed to, whatever a row may be rounded to later.
        $this->change->forceFill([
            'status' => 'approved', 'amount' => (string) $amount, 'counted_at' => $this->change->counted_at ?? now(), 'return_reason' => null, 'decided_by' => $this->user->id, 'decided_at' => now(), 'schedule_version_id' => $version?->id,
        ])->save();
        $now = $this->project->unsetRelation('contract')->contract;
        $this->moveDay($before[1], $now->endsOn());
        $this->write($before, $now);
        $this->tell($amount, $version, $surplus, $positions);
        Project::mustWarn();
    }

    /** @return array<int, ?array{BigDecimal, int, int}> see ChangeDays::works(). With a line that is taken out go also its works that nobody has approved yet */
    private function works(): array
    {
        [$works, $gone] = [$this->check->days()->works(), $this->rows->where('what', 'remove')->pluck('estimate_line_id')->all()];
        foreach ($gone ? $this->check->days()->schedule->tasks->whereIn('estimate_line_id', $gone)->keys() : [] as $id) {
            $works[$id] = null;
        }

        return $works;
    }

    /** Every row remembers how much it was and what it cost on this day, and after that it never changes any more. */
    private function amend(): void
    {
        $made = [];
        foreach ($this->rows as $row) {
            [$line, $cost] = [$row->estimateLine, $row->priced()];
            $row->forceFill([
                // For a work nobody buys anything, and without its kind that would read as a price that is not known.
                'kind' => $cost->kind, 'purchase_price' => $cost->purchase_price, 'labor_price' => $cost->labor_price,
                'was_quantity' => $line === null || $line->isRemoved() ? '0' : $line->quantity, 'was_price' => $line?->sale_price,
            ]);
        }
        foreach ($this->rows->groupBy('estimate_id') as $its) {
            $made += Estimates::amend($its->first()->estimate, $its, $this->user, $this->change->title());
        }
        foreach ($this->rows->whereNull('estimate_line_id') as $row) {
            $row->estimate_line_id = $made[$row->id];
        }
        rewrite('change_lines', $this->rows->map(fn (ChangeLine $row) => ['updated_at' => now()] + $row->getAttributes())->values()->all());
    }

    /** What was bought outside the estimate has a line there now. It has been looked at more closely than the estimator could, so nobody has to confirm it any more. */
    private function tie(): void
    {
        $rows = $this->rows->whereNotNull('extra_material_id');
        if ($rows->isEmpty()) {
            return;
        }
        rewrite('extra_materials', $rows->map(fn (ChangeLine $row) => $row->extraMaterial->forceFill([
            'line_id' => $row->estimate_line_id, 'approved_at' => $row->extraMaterial->approved_at ?? now(), 'approved_by' => $row->extraMaterial->approved_by ?? $this->user->id,
        ])->getAttributes())->values()->all());
        Notices::extrasChecked($this->project->id);
    }

    private function mustFit(Totals $total): void
    {
        if ($total->sale->isGreaterThanOrEqualTo(Amount::LIMIT) || $total->cost->isGreaterThanOrEqualTo(Amount::LIMIT)) {
            throw ValidationException::withMessages(['project' => 'Smetaların cəmi çox böyük alınır. Miqdarları və qiymətləri yoxlayın.']);
        }
    }

    /** The project ends with the contract, as long as nobody has planned another day for it. */
    private function moveDay(CarbonInterface $was, CarbonInterface $now): void
    {
        [$day, $first] = [$this->project->ends_on, $this->project->starts_on];
        if ($this->change->days !== 0 && ($day === null || $day->isSameDay($was)) && ! $first?->isAfter($now)) {
            $this->project->forceFill(['ends_on' => $now])->save();
        }
    }

    /** @param array{BigDecimal, CarbonInterface} $before the sum and the last day */
    private function write(array $before, Contract $now): void
    {
        [$sum, $day] = [$now->sum(), $now->endsOn()];
        $what = [
            $sum->isEqualTo($before[0]) ? 'məbləğ dəyişmir' : 'məbləğ '.azn($before[0]).' → '.azn($sum).' AZN',
            $day->isSameDay($before[1]) ? 'son gün dəyişmir' : "son gün {$before[1]->format('d.m.Y')} → {$day->format('d.m.Y')}",
        ];
        journal("{$this->change->title()} təsdiqləndi. Müqavilə: ".implode(', ', $what), $this->project);
    }

    /**
     * No sums stand in any of it. Whoever is told of the request itself is not told of his works once more.
     *
     * @param  list<object>  $surplus  see ChangeCheck::surplus()
     * @param  array<string, BigDecimal>  $positions  see ChangeSums::positions()
     */
    private function tell(BigDecimal $amount, ?ScheduleVersion $version, array $surplus, array $positions): void
    {
        [$change, $project] = [$this->change, $this->project];
        Notices::settle($change->subject(), 'change');
        $people = collect([...Changes::everybody($project, [$change->user]), ...$amount->isZero() ? [] : $project->inCharge(Role::Finance)]);
        [$left, $works] = [$this->unreported(), $this->moved($version)];
        $done = $left->isPositive() ? '. Artıq görülən iş ('.qty($left)." {$change->done_unit}) gündəlik hesabatda hələ yoxdursa, yazılmalıdır" : '';
        $mine = fn (User $person) => isset($works[$person->id]) ? '. Qrafikdə sizin işləriniz: '.implode('; ', $works[$person->id]) : '';
        Notices::tellEach('change_result', $change->subject(), $project, $people, fn (User $person) => "{$change->title()}: ".Change::STATUSES['approved'].$done.$mine($person));
        // Whoever only answers for a work does not see the request. Its page is the schedule, and every request that moves it is told of by itself.
        $workers = $works ? Tasks::people($project, 'seesSchedule')->whereIn('id', array_keys($works))->whereNotIn('id', $people->pluck('id')->push($this->user->id)->all()) : [];
        Notices::tellEach('change_work', "schedule:{$project->id}/{$change->id}", $project, $workers, fn (User $person) => "{$change->title()} təsdiqlənib, iş qrafiki dəyişib: ".implode('; ', $works[$person->id]));
        $this->tellSuppliers($surplus, $positions);
    }

    /** So much was done before anybody had agreed to it and stands in no report: until it does, nobody is paid for it. What went over the estimate has been written there already. */
    private function unreported(): BigDecimal
    {
        $change = $this->change;
        if ($change->done_quantity === null) {
            return BigDecimal::zero();
        }
        $rows = $this->rows->filter(fn (ChangeLine $row) => Text::plain($row->unit) === Text::plain($change->done_unit));
        // On the site square metres have many names. If all of the request is in one unit, it is that one which was meant.
        $rows = ($rows->isEmpty() && $this->rows->unique(fn (ChangeLine $row) => Text::plain($row->unit))->count() === 1 ? $this->rows : $rows)->unique('estimate_line_id');
        $done = ChangeCheck::done($this->project, $rows->pluck('estimate_line_id')->all());

        return $rows->reduce(fn (BigDecimal $left, ChangeLine $row) => $left->minus(BigDecimal::max(BigDecimal::of($done[$row->estimate_line_id] ?? 0)->minus($row->was_quantity), 0)), BigDecimal::of($change->done_quantity));
    }

    /** @return array<int, list<string>> by the person who answers for them the works that the schedule has otherwise from now on */
    private function moved(?ScheduleVersion $version): array
    {
        $moved = [];
        foreach ($version->changes ?? [] as $one) {
            $moved[$this->check->days()->schedule->tasks->get($one['id'])->responsible_id ?? 0][] = "“{$one['title']}” ".($one['now'] ? ScheduleTask::days(Carbon::parse($one['now'][1]), Carbon::parse($one['now'][2])) : 'qrafikdən çıxarılıb');
        }

        return $moved;
    }

    /** The buyer has to know how much is needed now, and the storekeeper what lies there for nobody. An order that brings too much has a notice of its own, see Surplus. */
    private function tellSuppliers(array $surplus, array $positions): void
    {
        $project = $this->project;
        $said = $smaller = [];
        foreach ($this->rows as $row) {
            $ref = $row->from_line_id ?? ($row->extra_material_id === null ? $row->estimate_line_id : "e{$row->extra_material_id}");
            // A part that has another price now is the same material.
            $more = $positions[$ref] ?? BigDecimal::of($row->quantity);
            if ($row->what === 'price' || $more->isZero() || isset($said[$ref]) || $row->about()->kind === 'work') {
                continue;
            }
            $line = $row->from_line_id ?? $row->estimate_line_id;
            $said[$ref] = [$line, "{$row->about()->name} ".($more->isPositive() ? '+' : '').qty($more)." {$row->unit}"];
            if ($more->isNegative()) {
                $smaller[] = $line;
            }
        }
        // First the orders: whatever somebody has not read about them yet is brought up to date. A part at another price is told of under the name of its first line, see Surplus.
        $mains = $smaller ? DrawingCheck::kin($project)[1] : [];
        Notices::surplus($project, array_values(array_unique(array_map(fn (int $id) => $mains[$id] ?? $id, $smaller))));
        if (! $said) {
            return;
        }
        $left = $surplus ? '. Artıq qalır: '.implode(', ', array_map(fn (object $one) => "{$one->item->name} ".qty($one->quantity)." {$one->item->unit}", $surplus)) : '';
        $people = [...$project->inCharge(Role::Buyer), ...$surplus ? $project->inCharge(Role::Storekeeper) : []];
        // Every request is told of by itself: somebody may not have read about the one before yet.
        $subject = "stock:{$project->id}/".(count($said) === 1 ? reset($said)[0] : '')."/{$this->change->id}";
        Notices::tellOf('change_stock', [$subject => "{$this->change->title()}: ".implode(', ', array_column($said, 1)).$left], $project, $people);
    }
}
