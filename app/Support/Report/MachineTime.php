<?php

namespace App\Support\Report;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\ReportLabour;
use App\Models\Site;
use App\Support\Exact;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Texnika" in the daily report: how long each machine has worked. It asks about those that stand in the project on this day, in the building of the report or in none of them, and whoever writes nothing says that it has not worked.
 * It is written once, and the approval makes the pay out of it, see Accruing::ofReport().
 */
class MachineTime
{
    /** What a day has, by the unit. How many trips there are in one nobody can say. */
    private const MOST = ['saat' => 24, 'gün' => 1];

    /** The time of a machine belongs to no work of the report. @return Collection<int, ReportLabour> by the terms */
    private static function written(DailyReport $report): Collection
    {
        return $report->labours->toBase()->whereNull('report_work_id')->keyBy('deal_id');
    }

    /**
     * What the page of the report shows: only what somebody has written.
     *
     * @param  DailyReport  $report  with its labours, all of them or only those of machines
     * @param  bool  $isJudged  whoever reads it approves it, and has to see what is written about the same machine and day already
     * @return Collection<int, object{deal: Deal, quantity: ?string, others: list<object>}> by the terms. quantity: null if it has to be written anew, see ReportLabour; others: see others(), nothing unless it is judged
     */
    public static function in(DailyReport $report, bool $isJudged = false): Collection
    {
        $written = self::written($report);
        // Not through the rows: whoever approves the report has seen the rows, and nobody is to tell him that they have changed because a machine has left since.
        $deals = $written->isEmpty() ? collect() : Deal::with(Deal::NAMED)->findMany($written->keys())->keyBy('id');

        $others = $isJudged ? self::known($report->project_id, $report->work_date, $deals->pluck('machine_id')->all(), except: $report->corrects_id ?? $report->id) : [];

        return $written->map(fn (ReportLabour $row) => (object) ['deal' => $deals[$row->deal_id], 'quantity' => $row->quantity, 'others' => self::alike($deals[$row->deal_id], $others)]);
    }

    /**
     * What the form asks about.
     *
     * @return Collection<int, object{deal: Deal, quantity: ?string, isLost: bool, others: list<object>}> by the terms. isLost: the pay for it was cancelled by hand; others: what is written about this day somewhere else, see others()
     */
    public static function asked(DailyReport $report): Collection
    {
        $written = self::written($report->loadMissing('labours'));
        $deals = self::present($report, $written->keys()->all());
        $others = self::others($report, $deals->pluck('machine_id')->all());

        return $deals->mapWithKeys(fn (Deal $deal) => [$deal->id => (object) [
            'deal' => $deal, 'quantity' => $written->get($deal->id)?->quantity, 'isLost' => $written->has($deal->id) && $written[$deal->id]->quantity === null, 'others' => self::alike($deal, $others),
        ]]);
    }

    /** Whether there is anything to ask about on this day. */
    public static function isAsked(DailyReport $report): bool
    {
        return self::here($report)->exists();
    }

    /** @param list<int> $also terms that the report names already: the machine may have gone to another building since */
    private static function present(DailyReport $report, array $also = []): Collection
    {
        return Deal::with([...Deal::NAMED, 'site'])->where(fn (Builder $any) => $any->whereIn('id', self::here($report)->select('id'))->orWhereIntegerInRaw('id', $also))->orderBy('starts_on')->orderBy('id')->get()->toBase();
    }

    private static function here(DailyReport $report): Builder
    {
        // A report about what belongs to the whole project has only the machines that stand in no building.
        return Deal::where('project_id', $report->project_id)->whereNotNull('machine_id')->where(fn (Builder $place) => $place->whereNull('site_id')->when($report->site->code !== Site::GENERAL, fn (Builder $place) => $place->orWhere('site_id', $report->site_id)))
            ->inForce($report->work_date->format('Y-m-d'));
    }

    /**
     * What is written about these machines and this day already, outside of this report: in other reports, and by hand. What nobody has sent yet, or what was given back, counts only for whoever writes it.
     * A report and the correction that waits for its place are one: the larger number of the two is what may stand there in the end.
     *
     * @param  list<int>  $machines
     * @return array<int, list<object{unit: string, quantity: BigDecimal, where: string}>> by the machine
     */
    private static function others(DailyReport $report, array $machines): array
    {
        return self::known($report->project_id, $report->work_date, $machines, $report->user_id, $report->corrects_id ?? $report->id);
    }

    /** @param array<int, list<object>> $others as others() has them @return list<object> those of the machine of these terms that are counted in the same unit */
    private static function alike(Deal $deal, array $others): array
    {
        return array_values(array_filter($others[$deal->machine_id] ?? [], fn (object $other) => $other->unit === $deal->unit));
    }

    /**
     * Whoever cancels the pay for a time says that it was another one, so from then on the report knows nothing about it, see Accruing::carry(). Our own machines and whole sums are not paid by their time.
     *
     * @param  Query  $rows  of report_labours with daily_reports and deals
     */
    private static function counting(Query $rows): void
    {
        $rows->where(fn (Query $any) => $any->where('daily_reports.status', '!=', 'approved')->orWhereNull('deals.performer_id')->orWhereNotIn('deals.kind', Deal::COUNTED)
            ->orWhereExists(fn (Query $pay) => $pay->from('accruals')->whereColumn('accruals.report_id', 'daily_reports.id')->whereColumn('accruals.deal_id', 'deals.id')->whereIn('accruals.status', Accrual::LIVE)));
    }

    /** @param ?int $except the report, or the one that is corrected @param ?int $accrual a time that was written by hand and is not to be found beside itself */
    private static function known(int $projectId, Carbon $day, array $machines, ?int $author = null, ?int $except = null, ?int $accrual = null): array
    {
        if ($machines === []) {
            return [];
        }
        [$from, $to] = [$day->format('Y-m-d'), day_after($day->format('Y-m-d'))];
        $rows = DB::table('report_labours')->join('daily_reports', 'daily_reports.id', '=', 'report_labours.report_id')->join('deals', 'deals.id', '=', 'report_labours.deal_id')->join('sites', 'sites.id', '=', 'daily_reports.site_id')
            ->where('daily_reports.project_id', $projectId)->where('daily_reports.work_date', '>=', $from)->where('daily_reports.work_date', '<', $to)->whereIntegerInRaw('deals.machine_id', $machines)->where('report_labours.quantity', '>', 0)
            ->where(fn (Query $seen) => $seen->whereNotIn('daily_reports.status', DailyReport::OPEN)->when($author, fn (Query $seen) => $seen->orWhere('daily_reports.user_id', $author)))
            ->whereNotExists(fn (Query $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->tap(self::counting(...))->orderBy('daily_reports.id')->get(['daily_reports.id', 'daily_reports.status', 'daily_reports.corrects_id', 'deals.machine_id', 'deals.unit', 'report_labours.quantity', 'sites.code']);
        $sums = [];
        foreach ($rows as $row) {
            $place = $row->status === 'approved' ? $row->id : $row->corrects_id ?? $row->id;
            if ($place !== $except) {
                $known = $sums["{$row->machine_id} {$row->unit} {$place}"][$row->id] ??= (object) ['machine' => $row->machine_id, 'unit' => $row->unit, 'quantity' => BigDecimal::zero(), 'where' => $row->code];
                $known->quantity = $known->quantity->plus(decimal($row->quantity));
            }
        }
        $found = [];
        foreach ($sums as $versions) {
            $most = array_reduce($versions, fn (?object $most, object $one) => $most !== null && $most->quantity->isGreaterThanOrEqualTo($one->quantity) ? $most : $one);
            $found[$most->machine][] = $most;
        }
        $byHand = DB::table('accruals')->join('deals', 'deals.id', '=', 'accruals.deal_id')->where('accruals.project_id', $projectId)->whereNull('accruals.report_id')->whereIn('accruals.status', Accrual::LIVE)->where('accruals.from_on', '>=', $from)->where('accruals.from_on', '<', $to)
            ->whereIntegerInRaw('deals.machine_id', $machines)->whereNotNull('accruals.quantity')->when($accrual, fn (Query $others) => $others->where('accruals.id', '!=', $accrual))->groupBy('deals.machine_id', 'deals.unit')->get(['deals.machine_id', 'deals.unit', Exact::sum('accruals.quantity', 'quantity')]);
        foreach ($byHand as $row) {
            $found[$row->machine_id][] = (object) ['machine' => $row->machine_id, 'unit' => $row->unit, 'quantity' => decimal($row->quantity), 'where' => 'hesabatsız'];
        }

        return $found;
    }

    /** "4 saat, B02; 2 saat, B03" @param list<object> $others */
    public static function said(array $others): string
    {
        return implode('; ', array_map(fn (object $other) => qty($other->quantity)." {$other->unit}, {$other->where}", $others));
    }

    /**
     * Takes the place of what the report said about the machines before. It happens inside the operation that writes the report: a machine may have left since the page was opened.
     *
     * @param  array<int|string, ?BigDecimal>  $typed  by the terms; null and zero: it has not worked
     * @param  array<int|string, ?string>  $units  in what each of them was asked for when the page was opened: how a machine is paid may have changed since, and eight hours are not eight trips
     */
    public static function write(DailyReport $report, array $typed, array $units = []): void
    {
        $asked = self::asked($report->unsetRelation('labours'));
        $typed = array_filter($typed, fn (?BigDecimal $quantity) => $quantity?->isPositive() === true);
        if (array_diff_key($typed, $asked->all()) !== []) {
            throw ValidationException::withMessages(['project' => 'Siz yazarkən texnikanın siyahısı dəyişib. Aşağıda yoxlayın və yenidən yazın.']);
        }
        $done = [];
        foreach ($asked->intersectByKeys($typed) as $id => $row) {
            if (($units[$id] ?? $row->deal->unit) !== $row->deal->unit) {
                throw ValidationException::withMessages(["rows.{$id}" => "Siz yazarkən razılaşma dəyişib: indi burada “{$row->deal->unit}” yazılır. Rəqəmi yoxlayın."]);
            }
            $sum = $done["{$row->deal->machine_id} {$row->deal->unit}"] = ($done["{$row->deal->machine_id} {$row->deal->unit}"] ?? BigDecimal::zero())->plus($typed[$id]);
            if ($wrong = self::wrong($row->deal->unit, $typed[$id], $sum, $row->others)) {
                throw ValidationException::withMessages(["rows.{$id}" => $wrong]);
            }
        }
        $report->labours()->whereNull('report_work_id')->delete();
        ReportLabour::insert(array_map(fn (int $id) => ['report_id' => $report->id, 'report_work_id' => null, 'deal_id' => $id, 'quantity' => (string) $typed[$id], 'created_at' => now(), 'updated_at' => now()], array_keys($typed)));
        $report->unsetRelation('labours');
    }

    /** Somebody else may have written about the same machine since, so that only one of the two reports can be sent. */
    public static function mustFit(DailyReport $report): void
    {
        $done = [];
        foreach (self::asked($report->unsetRelation('labours'))->whereNotNull('quantity') as $row) {
            $sum = $done["{$row->deal->machine_id} {$row->deal->unit}"] = ($done["{$row->deal->machine_id} {$row->deal->unit}"] ?? BigDecimal::zero())->plus($row->quantity);
            if ($wrong = self::wrong($row->deal->unit, decimal($row->quantity), $sum, $row->others)) {
                throw ValidationException::withMessages(['project' => "{$row->deal->work()}: {$wrong} “Texnika” bölməsində düzəldin."]);
            }
        }
    }

    /** The same for a time that is written by hand, without a report. @return ?string what is wrong with it, see wrong() */
    public static function refusal(Deal $deal, Carbon $day, BigDecimal $quantity): ?string
    {
        return self::wrong($deal->unit, $quantity, $quantity, self::alike($deal, self::known($deal->project_id, $day, [$deal->machine_id])));
    }

    /** What else is written about the machine and the day of a time that was written by hand: whoever confirms it has to see that it may be the same. @return list<object> see others() */
    public static function beside(Accrual $accrual): array
    {
        $deal = $accrual->deal;

        return $deal->machine_id === null || $accrual->report_id !== null || $accrual->quantity === null ? [] : self::alike($deal, self::known($accrual->project_id, $accrual->from_on, [$deal->machine_id], accrual: $accrual->id));
    }

    /** The machines that stand in other buildings on this day: whoever sees one of them here has to know where its time belongs. @return list<string> "Ekskavator, 10-AB-123 (B02)" */
    public static function elsewhere(DailyReport $report): array
    {
        return Deal::with(['machine', 'site'])->where('project_id', $report->project_id)->whereNotNull('machine_id')->whereNotNull('site_id')->where('site_id', '!=', $report->site_id)->inForce($report->work_date->format('Y-m-d'))
            ->orderBy('starts_on')->orderBy('id')->get()->toBase()->map(fn (Deal $deal) => "{$deal->machine->title()} ({$deal->site->code})")->all();
    }

    /**
     * @param  BigDecimal  $sum  what is written here about the machine, this quantity too
     * @param  list<object>  $others  see others()
     * @return ?string what is wrong, in words; null if nothing is
     */
    private static function wrong(string $unit, BigDecimal $quantity, BigDecimal $sum, array $others): ?string
    {
        if ($unit === 'reys') {
            return $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down)) ? null : 'Reyslərin sayını tam rəqəmlə yazın. Məsələn: 3';
        }
        $all = array_reduce($others, fn (BigDecimal $all, object $other) => $all->plus($other->quantity), $sum);
        if ($all->isLessThanOrEqualTo(self::MOST[$unit])) {
            return null;
        }

        return ($others === [] ? '' : 'Bu gün artıq yazılıb: '.self::said($others).'. Birlikdə '.qty($all)." {$unit} olur. ").($unit === 'gün' ? 'Bir gündən çox ola bilməz.'.($others === [] ? ' Yarım gün üçün 0,5 yazın.' : '') : 'Gündə 24 saatdan çox ola bilməz.');
    }

    /**
     * The report has got another day. A machine that left and came back may have stood there by its other stay, and then its time goes over to that one.
     *
     * @return array{gone: list<string>, anew: list<string>} the machines whose time is lost with that: those that were not there on this day, and those whose time is counted in another way on it
     */
    public static function move(DailyReport $report): array
    {
        [$stay, $moved] = $report->labours()->whereNull('report_work_id')->with(array_map(fn (string $name) => "deal.{$name}", Deal::NAMED))->get()->toBase()->partition(fn (ReportLabour $row) => $row->deal->isInForce($report->work_date));
        $lost = ['gone' => [], 'anew' => []];
        if ($moved->isEmpty()) {
            return $lost;
        }
        $there = Deal::where('project_id', $report->project_id)->whereIntegerInRaw('machine_id', $moved->map(fn (ReportLabour $row) => $row->deal->machine_id)->all())->inForce($report->work_date->format('Y-m-d'))->orderBy('id')->get()->toBase()->keyBy('machine_id');
        [$taken, $rows] = [$stay->pluck('deal_id', 'deal_id')->all(), []];
        foreach ($moved as $row) {
            $other = $there->get($row->deal->machine_id);
            if ($other !== null && $other->unit === $row->deal->unit && ! isset($taken[$other->id])) {
                $rows[] = [...$row->getAttributes(), 'deal_id' => $taken[$other->id] = $other->id];
            } else {
                $lost[$other === null ? 'gone' : 'anew'][$row->id] = $row->deal->work();
            }
        }
        rewrite('report_labours', $rows);
        ReportLabour::whereIntegerInRaw('id', array_keys($lost['gone'] + $lost['anew']))->delete();

        return array_map(array_values(...), $lost);
    }

    /** The approved days on which a machine has worked, the last one first. */
    public static function days(Deal $deal): Builder
    {
        return ReportLabour::select('report_labours.*')->join('daily_reports', 'daily_reports.id', '=', 'report_labours.report_id')->with('report.site')->where('report_labours.deal_id', $deal->id)->where('report_labours.quantity', '>', 0)
            ->where('daily_reports.status', 'approved')->whereNotExists(fn (Query $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            ->orderByDesc('daily_reports.work_date')->orderByDesc('report_labours.id');
    }

    /**
     * How long machines have worked, by their terms: what was approved and what was written by hand, and apart from that what somebody still has to approve.
     *
     * @param  list<int>  $deals
     * @return array<int, object{done: BigDecimal, waiting: BigDecimal}>
     */
    public static function totals(array $deals): array
    {
        $sums = array_fill_keys($deals, null);
        foreach ($sums as $id => $nothing) {
            $sums[$id] = (object) ['done' => BigDecimal::zero(), 'waiting' => BigDecimal::zero()];
        }
        if ($deals === []) {
            return [];
        }
        $reports = DB::table('report_labours')->join('daily_reports', 'daily_reports.id', '=', 'report_labours.report_id')->join('deals', 'deals.id', '=', 'report_labours.deal_id')->whereIntegerInRaw('report_labours.deal_id', $deals)->whereNull('report_labours.report_work_id')->where('report_labours.quantity', '>', 0)
            ->whereIn('daily_reports.status', ['sent', 'approved'])->whereNotExists(fn (Query $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'))
            // Of a correction that waits the old report still counts.
            ->where(fn (Query $first) => $first->where('daily_reports.status', 'approved')->orWhereNull('daily_reports.corrects_id'))
            ->tap(self::counting(...))->groupBy('report_labours.deal_id', 'daily_reports.status')->get(['report_labours.deal_id', 'daily_reports.status', Exact::sum('report_labours.quantity', 'quantity')]);
        foreach ($reports as $row) {
            $sums[$row->deal_id]->{$row->status === 'approved' ? 'done' : 'waiting'} = decimal($row->quantity);
        }
        $byHand = DB::table('accruals')->whereIntegerInRaw('deal_id', $deals)->whereNull('report_id')->whereNotNull('quantity')->whereIn('status', Accrual::LIVE)->groupBy('deal_id', 'status')->get(['deal_id', 'status', Exact::sum('quantity', 'quantity')]);
        foreach ($byHand as $row) {
            $what = $row->status === 'confirmed' ? 'done' : 'waiting';
            $sums[$row->deal_id]->$what = $sums[$row->deal_id]->$what->plus(decimal($row->quantity));
        }

        return $sums;
    }
}
