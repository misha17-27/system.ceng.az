<?php

namespace App\Support\Money;

use App\Models\Accrual;
use App\Support\Exact;
use App\Support\Labour\Salary;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What masters, crews and contractors have earned and been paid, for all projects of a page at once. Nothing here is stored.
 * Of the work that a supplier has put into an invoice already, only what is above the sum there is counted here.
 */
class Wages
{
    /** The line of the estimate that the installation in an invoice belongs to. Goods that were bought outside the estimate may have got a line of their own since, with a change of the contract. */
    public const LINE = 'case when invoice_lines.is_labour then invoice_lines.estimate_line_id else coalesce(part.estimate_line_id, invoice_lines.estimate_line_id, (select line_id from extra_materials where extra_materials.id = invoice_lines.extra_material_id)) end';

    /**
     * @var array<int, object> the terms by their id, whole, with: rates (how many prices are written), price (of today), accrued, waiting (sums), done (the quantity of both), confirmed, waits, unpriced (how many accruals), earlier (how many of the confirmed ones are older than this month),
     *                         deducted (is in an invoice already), held (nobody knows how much of an invoice it is), counted (what is left: the cost and the debt), months (that are over and not confirmed; of a day wage one for all of them), due (which months these are, see Salary::due()), never (in force on no day)
     */
    public array $deals = [];

    /** @var array<int, object> installation in posted invoices by the line of the invoice: id, project_id, invoice_id, number, line (of the estimate), volume, amount (null: nobody knows how much of the price it is), back (what of it went back to the supplier along with the goods, and is not in the amount), left (what of it is no work of a master), jobs (what was answered), holds (whose pay waits until somebody has written the amount) */
    public array $montage = [];

    /** @var array<int, object> the works that are paid by volume, by job: accepted, accrued, settled, others (the reports give it to somebody else), mounted (by a supplier), free (may still be given to somebody), left (nobody has been paid for it), over (accrued, but not accepted) */
    public array $jobs = [];

    /** @var array<string, object> by "performer.project": performer, project, deals (his terms there, out of $deals), accrued, waiting, deducted, held, unpriced (all of them together), paid, debt, advance. Whatever page shows a debt takes it from here */
    public array $debts = [];

    /** @var array<string, ?string> "deal.invoice line": both are about the same line of the estimate, and this was answered; null: nothing yet */
    public array $met = [];

    /** @var array<string, true> "deal.invoice line": nobody has said yet whether these are the same work */
    public array $asked = [];

    /** @var list<array{int, int}> the terms and the line of an invoice that are the same work, as somebody has answered */
    private array $same = [];

    /** @var array<int, array<int, BigDecimal>> how much of what is deducted is taken off which line of an invoice, by that line and by the terms */
    private array $taken = [];

    /** @var array<string, list<object>> the installation of $montage by "project.line" */
    private array $mounted = [];

    /** @var ?array<int, object> see split() */
    private ?array $split = null;

    /**
     * @param  list<int>  $projectIds
     * @param  bool  $hasDebts  false where nobody asks what is owed: the cost has nothing to do with that
     * @param  bool  $hasJobs  false where nobody asks what has been paid to nobody yet, and so whether something is missing. It takes as long as all the rest
     */
    public function __construct(private readonly array $projectIds, bool $hasDebts = true, bool $hasJobs = true)
    {
        $this->readDeals();
        $this->readMontage();
        $this->compare();
        if ($hasDebts) {
            $this->countDebts();
        }
        if ($hasJobs) {
            $this->countMonths();
            $this->countJobs();
        }
    }

    private function readDeals(): void
    {
        [$zero, $none] = [Debts::sum([]), BigDecimal::zero()];
        $live = 'from deal_rates where deal_id = deals.id and replaced_at is null';
        // The first price is that of the first day, so terms that have not begun yet have one, too.
        $deals = DB::table('deals')->whereIntegerInRaw('project_id', $this->projectIds)->orderBy('id')->select('deals.*')->selectRaw("(select count(*) {$live}) as rates")
            ->selectRaw("(select price {$live} and (deal_rates.starts_on = deals.starts_on or deal_rates.starts_on < ?) order by deal_rates.starts_on desc limit 1) as price", [day_after(today()->format('Y-m-d'))])->get();
        foreach ($deals as $deal) {
            $this->deals[$deal->id] = (object) [
                ...(array) $deal, 'price' => $deal->price === null ? null : decimal($deal->price), 'accrued' => $zero, 'waiting' => $zero, 'done' => $none, 'confirmed' => 0, 'earlier' => 0, 'waits' => 0, 'unpriced' => 0,
                'deducted' => $zero, 'held' => $zero, 'counted' => $zero, 'months' => 0, 'due' => [],
                // The project was closed before their first day.
                'never' => $deal->ends_on !== null && $deal->ends_on < $deal->starts_on,
            ];
        }
        $rows = DB::table('accruals')->whereIntegerInRaw('project_id', $this->projectIds)->whereIn('status', Accrual::LIVE)->groupBy('deal_id', 'status')
            ->select(['deal_id', 'status', Exact::sum('quantity', 'quantity'), Exact::sum('amount', 'amount'), DB::raw('count(*) as entries'), DB::raw('count(amount) as priced')])
            ->selectRaw('count(case when from_on < ? then 1 end) as earlier', [today()->startOfMonth()->format('Y-m-d')])->get();
        foreach ($rows as $row) {
            $deal = $this->deals[$row->deal_id];
            $deal->done = $deal->done->plus(decimal($row->quantity));
            $deal->unpriced += $row->entries - $row->priced;
            if ($row->status === 'confirmed') {
                [$deal->accrued, $deal->confirmed, $deal->earlier] = [decimal($row->amount)->toScale(2), (int) $row->entries, (int) $row->earlier];
            } else {
                [$deal->waiting, $deal->waits] = [decimal($row->amount)->toScale(2), (int) $row->entries];
            }
        }
    }

    /** Months that nobody has confirmed although they are over, or he has left, and days of those who are paid by the day. */
    private function countMonths(): void
    {
        foreach (Salary::due($this->deals) as $id => $months) {
            [$deal, $deal->due] = [$this->deals[$id], $months];
            $deal->months = $deal->kind === 'month' ? count($months) : 1;
        }
    }

    private function readMontage(): void
    {
        $rows = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->leftJoin('invoice_line_labours as part', fn ($join) => $join->on('part.invoice_line_id', '=', 'invoice_lines.id')->whereRaw('part.id = (select max(id) from invoice_line_labours where invoice_line_id = invoice_lines.id)'))
            ->whereRaw('invoice_lines.id in (select id from invoice_lines where is_labour union select invoice_line_id from invoice_line_labours)')
            ->whereIntegerInRaw('invoice_lines.project_id', $this->projectIds)->where('invoices.status', 'posted')->orderBy('invoices.dated_on')->orderBy('invoice_lines.id')
            ->get([
                'invoice_lines.id', 'invoice_lines.project_id', 'invoice_lines.invoice_id', 'invoices.number', 'invoice_lines.is_labour', 'invoice_lines.quantity', 'invoice_lines.price', 'part.quantity as part_quantity', 'part.amount as part_amount',
                'invoices.dated_on as day', 'invoices.user_id', 'suppliers.name as supplier', 'invoice_lines.site_id', DB::raw(self::LINE.' as line'),
            ]);
        foreach ($rows as $row) {
            $row->amount = match (true) {
                (bool) $row->is_labour => decimal($row->quantity)->multipliedBy(decimal($row->price))->toScale(2, RoundingMode::HalfUp),
                $row->part_amount === null => null,
                default => decimal($row->part_amount)->toScale(2),
            };
            $row->volume = decimal($row->is_labour ? $row->quantity : $row->part_quantity ?? 0);
            [$row->day, $row->back, $row->jobs] = [substr($row->day, 0, 10), Debts::sum([]), []];
            // Zero is a mark that was taken back: there is no installation in this price.
            if ($row->is_labour || $row->amount === null || $row->amount->isPositive()) {
                $this->montage[$row->id] = $this->mounted["{$row->project_id}.{$row->line}"][] = $row;
            }
        }
        // The supplier takes returned goods off his debt at the price of the invoice, and here their installation is a part of it.
        $divided = array_filter($this->montage, fn (object $row) => ! $row->is_labour && $row->amount !== null);
        foreach ($divided === [] ? [] : array_intersect_key(Coverage::givenBack($this->projectIds), $divided) as $id => $quantity) {
            $row = $divided[$id];
            $row->back = self::share($row, $quantity);
            $row->amount = $row->amount->minus($row->back);
        }
    }

    /** The same work in an invoice and in the wages of a master is counted once. */
    private function compare(): void
    {
        $answers = $this->montage === [] ? [] : DB::table('montage_answers')->whereIntegerInRaw('invoice_line_id', array_keys($this->montage))->orderBy('id')->get(['deal_id', 'invoice_line_id', 'answer'])
            ->mapWithKeys(fn (object $row) => ["{$row->deal_id}.{$row->invoice_line_id}" => $row->answer])->all();
        [$this->met, $this->asked, $this->same, $this->taken] = self::twice($this->deals, $this->montage, $answers);
    }

    /**
     * What of these terms a supplier has put into an invoice already, and what nobody can say that of yet: fills deducted, held and counted of the terms, and left, jobs and holds of the installation.
     *
     * @param  array<int, object>  $deals  with id, project_id, estimate_line_id, job_id, never, accrued, deducted and held
     * @param  array<int, object>  $montage  with id, project_id, line, amount and jobs, the oldest invoice first
     * @param  array<string, string>  $answers  the last ones, by "deal.invoice line"
     * @return array{array<string, ?string>, array<string, true>, list<array{int, int}>, array<int, array<int, BigDecimal>>} see $met, $asked, $same and $taken
     */
    private static function twice(array $deals, array $montage, array $answers): array
    {
        $byLine = $met = $asked = $same = $taken = $unclear = [];
        foreach (array_filter($deals, fn (object $deal) => $deal->estimate_line_id !== null && ! $deal->never) as $deal) {
            $byLine["{$deal->project_id}.{$deal->estimate_line_id}"][] = $deal;
        }
        foreach ($montage as $row) {
            [$row->left, $row->holds] = [$row->amount, []];
            foreach ($byLine["{$row->project_id}.{$row->line}"] ?? [] as $deal) {
                $answer = $met["{$deal->id}.{$row->id}"] = $answers["{$deal->id}.{$row->id}"] ?? null;
                if ($answer !== null) {
                    $row->jobs[$deal->job_id ?? 0][$answer] = true;
                } else {
                    // Asked as soon as the two meet, whichever came second: until then the metres of the supplier are not free for the master.
                    $asked["{$deal->id}.{$row->id}"] = true;
                }
                if ($row->amount === null && ! in_array($answer, ['shared', 'other'], true)) {
                    [$unclear[$deal->id], $row->holds[]] = [true, $deal->id];
                } elseif ($row->amount !== null && $answer === 'same') {
                    $same[] = [$deal->id, $row->id];
                }
            }
        }
        if ($same !== []) {
            [$rest, $left] = [array_column($deals, 'accrued', 'id'), array_column($montage, 'left', 'id')];
            self::pour($same, $rest, $left, $taken);
            foreach ($same as [$deal, $line]) {
                [$montage[$line]->left, $deals[$deal]->deducted] = [$left[$line], $deals[$deal]->accrued->minus($rest[$deal])];
            }
        }
        foreach ($deals as $deal) {
            $rest = $deal->accrued->minus($deal->deducted);
            [$deal->held, $deal->counted] = isset($unclear[$deal->id]) ? [$rest, Debts::sum([])] : [$deal->held, $rest];
        }

        return [$met, $asked, $same, $taken];
    }

    /**
     * What masters have earned goes into the invoices that are the same work, the oldest first, as much as there is room for. If somebody finds his only invoice filled by another one who has room in a second invoice, that one moves over: otherwise the same work would be counted twice.
     *
     * @param  list<array{int, int}>  $pairs  the terms and the line of an invoice
     * @param  array<int, BigDecimal>  $rest  by terms: what is in no invoice yet
     * @param  array<int, ?BigDecimal>  $left  by line: how much room there still is
     * @param  array<int, array<int, BigDecimal>>  $taken  by line and by terms, see $taken
     */
    private static function pour(array $pairs, array &$rest, array &$left, array &$taken): void
    {
        $lines = [];
        foreach ($pairs as [$deal, $line]) {
            $lines[$deal][] = $line;
            $part = BigDecimal::min($left[$line], $rest[$deal]);
            [$left[$line], $rest[$deal], $taken[$line][$deal]] = [$left[$line]->minus($part), $rest[$deal]->minus($part), $part->plus($taken[$line][$deal] ?? 0)];
        }
        foreach (array_keys($lines) as $deal) {
            while ($rest[$deal]->isPositive() && $way = self::wayOut($deal, $lines, $left, $taken)) {
                $last = $way[array_key_last($way)][1];
                // Everybody on the way but himself gives up a part of the line that the one before him goes into.
                $part = BigDecimal::min($rest[$deal], $left[$last], ...array_map(fn (int $at) => $taken[$way[$at - 1][1]][$way[$at][0]], array_slice(array_keys($way), 1)));
                foreach ($way as $at => [$who, $line]) {
                    $taken[$line][$who] = $part->plus($taken[$line][$who] ?? 0);
                    if ($at > 0) {
                        $before = $way[$at - 1][1];
                        $taken[$before][$who] = $taken[$before][$who]->minus($part);
                    }
                }
                [$rest[$deal], $left[$last]] = [$rest[$deal]->minus($part), $left[$last]->minus($part)];
            }
        }
    }

    /** @return ?list<array{int, int}> who goes into which line, himself first, so that the last of them finds room; null: there is none */
    private static function wayOut(int $deal, array $lines, array $left, array $taken): ?array
    {
        [$ways, $met] = [[$deal => []], []];
        for ($queue = [$deal]; $queue !== [];) {
            $who = array_shift($queue);
            foreach ($lines[$who] ?? [] as $line) {
                if (isset($met[$line])) {
                    continue;
                }
                [$met[$line], $way] = [true, [...$ways[$who], [$who, $line]]];
                if ($left[$line]->isPositive()) {
                    return $way;
                }
                foreach ($taken[$line] ?? [] as $other => $part) {
                    if ($part->isPositive() && ! isset($ways[$other])) {
                        [$ways[$other], $queue[]] = [$way, $other];
                    }
                }
            }
        }

        return null;
    }

    /**
     * On which days the invoices of suppliers have changed what this person is owed: somebody has answered that it is the same work, has written or corrected how much of a price is installation, has cancelled the invoice, or the goods went back and their installation with them.
     * Every day is counted from what was written until then, so a day that is over stays as it was.
     *
     * @param  list<int>  $projectIds
     * @return list<object{day: string, project_id: int, amount: BigDecimal, invoices: list<string>}> "amount" is what the debt to him has changed by, "invoices" are those that have changed it, the oldest day first
     */
    public static function deductions(array $projectIds, int $performerId): array
    {
        $lines = DB::table('deals')->where('performer_id', $performerId)->whereIntegerInRaw('project_id', $projectIds)->whereNotNull('estimate_line_id')->distinct()->pluck('estimate_line_id')->all();
        // Also what was cancelled since, and every mark that was ever written: the next one may have been about another line.
        $montage = $lines === [] ? collect() : DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->leftJoin('invoice_line_labours as part', 'part.invoice_line_id', '=', 'invoice_lines.id')
            ->whereIntegerInRaw('invoice_lines.project_id', $projectIds)->whereNotNull('invoices.posted_at')->where(fn (Builder $some) => $some->where('is_labour', true)->orWhereNotNull('part.id'))
            ->where(fn (Builder $some) => $some->whereIntegerInRaw('invoice_lines.estimate_line_id', $lines)->orWhereIn('invoice_lines.id', fn (Builder $marks) => $marks->select('invoice_line_id')->from('invoice_line_labours')->whereIntegerInRaw('estimate_line_id', $lines))
                ->orWhereIn('invoice_lines.extra_material_id', fn (Builder $extras) => $extras->select('id')->from('extra_materials')->whereIntegerInRaw('line_id', $lines)))->orderBy('invoices.dated_on')->orderBy('invoice_lines.id')->orderBy('part.id')
            ->get([
                'invoice_lines.id', 'invoice_lines.project_id', 'invoice_lines.estimate_line_id', 'invoice_lines.extra_material_id', 'invoices.supplier_id', 'invoices.number', 'is_labour', 'invoice_lines.quantity', 'invoice_lines.price',
                'part.amount as part_amount', 'part.created_at as marked_at', 'invoices.posted_at', 'invoices.cancelled_at', DB::raw(self::LINE.' as line'),
            ]);
        if ($montage->isEmpty()) {
            return [];
        }
        $answers = DB::table('montage_answers')->whereIntegerInRaw('invoice_line_id', $montage->pluck('id')->unique()->all())->orderBy('id')->get();
        // Whoever else works on the same line: an invoice covers the work of all of them together, one after another.
        $deals = DB::table('deals')->whereIntegerInRaw('project_id', $projectIds)->whereIntegerInRaw('estimate_line_id', $lines)->orderBy('id')->get()->keyBy('id');
        $accruals = DB::table('accruals')->whereIntegerInRaw('deal_id', $deals->keys()->all())->whereNotNull('decided_at')->whereIn('status', ['confirmed', 'cancelled'])->whereNotNull('amount')->get(['deal_id', 'amount', 'posted_on', 'priced_on', 'cancelled_at'])
            // What had no price yet has taken nothing from anybody. In his own account it stands on the day of the work, and says there that its sum is not known.
            ->each(fn (object $row) => $row->known_on = max($row->posted_on, $row->priced_on));
        $divided = $montage->reject(fn (object $row) => $row->is_labour);
        $back = $divided->isEmpty() ? [] : Coverage::returnedByDay($projectIds, $divided->pluck('supplier_id')->unique()->values()->all(), $divided->map(Supply::ref(...))->unique()->values()->all());
        $day = fn (?string $time) => $time === null ? null : substr($time, 0, 10);
        $days = [...$montage->map(fn (object $row) => $day($row->posted_at)), ...$montage->map(fn (object $row) => $day($row->cancelled_at)), ...$montage->map(fn (object $row) => $day($row->marked_at)), ...$answers->map(fn (object $row) => $day($row->created_at)),
            ...$accruals->map(fn (object $row) => $day($row->known_on)), ...$accruals->map(fn (object $row) => $day($row->cancelled_at)), ...array_merge([], ...array_map(array_keys(...), array_values($back)))];
        [$days, $found, $before, $parts] = [array_unique(array_filter($days)), [], [], []];
        sort($days);
        foreach ($days as $today) {
            $here = fn (?string $from, ?string $until) => $day($from) <= $today && ($until === null || $day($until) > $today);
            $rows = $terms = $said = [];
            foreach ($montage as $row) {
                if ($here($row->posted_at, $row->cancelled_at) && ($row->marked_at === null || $day($row->marked_at) <= $today)) {
                    $amount = $row->is_labour ? decimal($row->quantity)->multipliedBy(decimal($row->price))->toScale(2, RoundingMode::HalfUp) : ($row->part_amount === null ? null : decimal($row->part_amount)->toScale(2));
                    $rows[$row->id] = (object) ['id' => $row->id, 'project_id' => $row->project_id, 'line' => $row->line, 'quantity' => $row->quantity, 'amount' => $amount, 'jobs' => []];
                }
            }
            // Zero is a mark that was taken back.
            $rows = array_filter($rows, fn (object $row) => $row->amount === null || $row->amount->isPositive());
            foreach (array_intersect_key($rows, $back) as $id => $row) {
                $gone = array_filter($back[$id], fn (string $until) => $until <= $today, ARRAY_FILTER_USE_KEY);
                $row->amount = $gone === [] ? $row->amount : $row->amount?->minus(self::share($row, end($gone)));
            }
            foreach ($answers as $row) {
                if ($day($row->created_at) <= $today) {
                    $said["{$row->deal_id}.{$row->invoice_line_id}"] = $row->answer;
                }
            }
            foreach ($deals as $id => $deal) {
                $terms[$id] = (object) [...(array) $deal, 'never' => $deal->ends_on !== null && $deal->ends_on < $deal->starts_on, 'accrued' => Debts::sum([]), 'deducted' => Debts::sum([]), 'held' => Debts::sum([]), 'counted' => Debts::sum([])];
            }
            foreach ($accruals as $row) {
                if ($here($row->known_on, $row->cancelled_at)) {
                    $terms[$row->deal_id]->accrued = $terms[$row->deal_id]->accrued->plus(decimal($row->amount)->toScale(2));
                }
            }
            [, , , $taken] = self::twice($terms, $rows, $said);
            foreach ($projectIds as $project) {
                $his = array_filter($terms, fn (object $deal) => $deal->project_id === $project && $deal->performer_id === $performerId);
                $off = Debts::sum(array_map(fn (object $deal) => $deal->accrued->minus($deal->counted), $his));
                $change = ($before[$project] ?? Debts::sum([]))->minus($off);
                if ($change->isZero()) {
                    continue;
                }
                // What each line of an invoice takes off for him. If nobody knows how much of it is installation, everything he has earned waits for that line.
                $now = array_filter(array_map(fn (object $row) => array_intersect_key(array_flip($row->holds), $his) !== [] ? 'held' : (string) Debts::sum(array_intersect_key($taken[$row->id] ?? [], $his)), $rows), fn (string $part) => $part !== '0.00');
                $about = array_filter($now + ($parts[$project] ?? []), fn (string $part, int $line) => $part === 'held' || $part !== ($parts[$project][$line] ?? null) || ! isset($now[$line]), ARRAY_FILTER_USE_BOTH);
                $found[] = (object) ['day' => $today, 'project_id' => $project, 'amount' => $change, 'invoices' => $montage->whereIn('id', array_keys($about))->pluck('number')->unique()->values()->all()];
                [$before[$project], $parts[$project]] = [$off, $now];
            }
        }

        return $found;
    }

    /** What of the installation in a line of an invoice went back along with so much of its goods. */
    private static function share(object $row, BigDecimal $quantity): BigDecimal
    {
        return $row->amount->multipliedBy($quantity)->dividedBy(decimal($row->quantity), 2, RoundingMode::HalfUp);
    }

    /** How much of a job was accepted in the days of its terms, and how much of that somebody has been paid for. */
    private function countJobs(): void
    {
        foreach ($this->deals as $deal) {
            if ($deal->job_id !== null) {
                $job = $this->jobs[$deal->job_id] ??= (object) ['id' => $deal->job_id, 'project_id' => $deal->project_id, 'line' => $deal->estimate_line_id, 'unit' => $deal->unit, 'accrued' => BigDecimal::zero(), 'settled' => BigDecimal::zero()];
                [$job->accrued, $job->settled] = [$job->accrued->plus($deal->done), $job->settled->plus(decimal($deal->settled_quantity))];
            }
        }
        if ($this->jobs === []) {
            return;
        }
        $shared = fn () => DB::table('deals')->whereIntegerInRaw('deals.project_id', $this->projectIds)->whereNotNull('deals.job_id');
        $inForce = fn (string $terms, string $day) => fn (Builder $query) => $query->whereColumn("{$terms}.starts_on", '<=', $day)->where(fn (Builder $end) => $end->whereNull("{$terms}.ends_on")->orWhereColumn("{$terms}.ends_on", '>=', $day));
        $current = fn (Builder $query) => $query->where('daily_reports.status', 'approved')
            ->whereNotExists(fn (Builder $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'));
        $whole = 'report_works.quantity + report_works.extra_quantity';
        // Terms on one line may follow each other for years, and each of them would read all the reports of the line again. So first how much of it was accepted on which day, and then whose days they were.
        $days = DB::table('report_works')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->whereIn('report_works.estimate_line_id', $shared()->select('deals.estimate_line_id'))->where($current)
            ->groupBy('report_works.estimate_line_id', 'daily_reports.work_date')->select(['report_works.estimate_line_id', 'daily_reports.work_date', DB::raw("sum({$whole}) as volume")]);
        // A day on which two share the job is still one day. The terms come first: looked for by the line, each day would go through all of them.
        $theirs = $shared()->joinSub($days, 'days', 'days.estimate_line_id', '=', aside('deals.estimate_line_id'))->where($inForce('deals', 'days.work_date'))->distinct()->select(['deals.job_id', 'days.work_date', 'days.volume']);
        $accepted = DB::query()->fromSub($theirs, 'theirs')->groupBy('job_id')->get(['job_id', Exact::sum('volume', 'volume')])->pluck('volume', 'job_id');
        // Whoever wrote the report has said who did the work: the rest of that volume was done by people on salary or by the supplier. It is known only if all of them have been asked: not if somebody has to be asked again, see ReportLabour, or if his terms were written after the report. Then the rest waits.
        // He may have been asked about a day that is not his any more, because somebody has written an earlier last day since. If the days of nobody else who shares the job have it, it was not accepted for them either.
        $his = fn (string $terms) => "{$terms}.starts_on <= daily_reports.work_date and ({$terms}.ends_on is null or {$terms}.ends_on >= daily_reports.work_date)";
        $said = $shared()->join('report_labours', 'report_labours.deal_id', '=', 'deals.id')->join('report_works', 'report_works.id', '=', 'report_labours.report_work_id')->join('daily_reports', 'daily_reports.id', '=', 'report_works.report_id')->where($current)
            ->groupBy('deals.job_id', 'report_works.id', 'report_works.quantity', 'report_works.extra_quantity', 'daily_reports.work_date')->select(['deals.job_id', DB::raw("{$whole} - sum(report_labours.quantity) as others")])
            ->havingRaw("count(*) = count(report_labours.quantity) and count(case when {$his('deals')} then 1 end) > 0 and count(case when {$his('deals')} then 1 end) = (select count(*) from deals as other where other.job_id = deals.job_id and {$his('other')})");
        $others = DB::query()->fromSub($said, 'said')->groupBy('job_id')->get(['job_id', Exact::sum('others', 'others')])->pluck('others', 'job_id');
        foreach ($this->jobs as $job) {
            [$job->accepted, $job->others] = [decimal($accepted[$job->id] ?? 0), decimal($others[$job->id] ?? 0)];
            $this->leave($job);
        }
    }

    /** What is left of a job when everybody has taken his part. */
    private function leave(object $job): void
    {
        $shared = $unknown = BigDecimal::zero();
        foreach ($this->mounted["{$job->project_id}.{$job->line}"] ?? [] as $row) {
            $said = $row->jobs[$job->id] ?? [];
            if (! isset($said['same']) && ! isset($said['other'])) {
                $said === [] ? $unknown = $unknown->plus($row->volume) : $shared = $shared->plus($row->volume);
            }
        }
        $job->mounted = $shared->plus($unknown);
        $rest = $job->accepted->minus($job->accrued)->minus($job->settled);
        $job->free = $rest->minus($job->mounted);
        // What the supplier has installed is among what the reports give to others, if they say so at all.
        $job->left = BigDecimal::max($rest->minus(BigDecimal::max($job->others, $job->mounted)), 0);
        // Whether the metres of an invoice are the same is asked first: before the answer nobody has taken too much. What was paid for earlier may be written before the reports know of it, and then nobody has taken too much either.
        $job->over = BigDecimal::max(BigDecimal::min($shared->minus($rest), $job->accrued), 0);
    }

    /** Every master and every project apart: money given for one of them does not cover the debt of another. */
    private function countDebts(): void
    {
        $terms = [];
        foreach ($this->deals as $deal) {
            if ($deal->performer_id !== null) {
                $terms["{$deal->performer_id}.{$deal->project_id}"][] = $deal;
            }
        }
        $paid = Debts::performersPaid($this->projectIds);
        foreach (array_keys($terms + $paid) as $key) {
            [$performer, $project] = array_map(intval(...), explode('.', $key));
            $this->debts[$key] = self::settle($performer, $project, $terms[$key] ?? [], $paid[$key] ?? Debts::sum([]));
        }
    }

    /** @param list<object> $deals */
    private static function settle(int $performer, int $project, array $deals, BigDecimal $paid): object
    {
        $all = fn (string $what) => Debts::sum(array_column($deals, $what));
        $rest = $all('counted')->minus($paid);

        return (object) [
            'performer' => $performer, 'project' => $project, 'deals' => $deals, 'accrued' => $all('accrued'), 'waiting' => $all('waiting'), 'deducted' => $all('deducted'), 'held' => $all('held'), 'unpriced' => array_sum(array_column($deals, 'unpriced')),
            'paid' => $paid, 'debt' => BigDecimal::max($rest, Debts::sum([])), 'advance' => BigDecimal::max($rest->negated(), Debts::sum([])),
        ];
    }

    /** One master in one project, see $debts; zeros if there is nothing between them yet. */
    public function debt(int $performerId, int $projectId): object
    {
        return $this->debts["{$performerId}.{$projectId}"] ?? self::settle($performerId, $projectId, [], Debts::sum([]));
    }

    /**
     * One project. The cost is its material, its expenses, "accrued" and "montage"; a payment does not change it.
     *
     * @return object{accrued: BigDecimal, montage: BigDecimal, paid: BigDecimal, debt: BigDecimal, advance: BigDecimal, twice: BigDecimal, isPart: bool} "twice" may be counted two times until somebody has answered; "isPart": some of it is not known yet
     */
    public function of(int $projectId): object
    {
        $here = fn (array $rows, string $key = 'project_id') => array_filter($rows, fn (object $row) => $row->{$key} === $projectId);
        [$deals, $montage, $jobs, $debts] = [$here($this->deals), $here($this->montage), $here($this->jobs), $here($this->debts, 'project')];
        // So much less would be counted if all that is asked about were the same work: no more than somebody has earned, and no more than the invoice has.
        [$earned, $left] = [array_column($deals, 'counted', 'id'), array_column($montage, 'left', 'id')];
        $pairs = array_filter([...$this->same, ...array_map(fn (string $pair) => array_map(intval(...), explode('.', $pair)), array_keys($this->asked))], fn (array $pair) => isset($earned[$pair[0]], $left[$pair[1]]));
        [$rest, $taken] = [$earned, $this->taken];
        self::pour($pairs, $rest, $left, $taken);
        $twice = Debts::sum($earned)->minus(Debts::sum($rest));

        return (object) [
            'accrued' => Debts::sum(array_column($deals, 'counted')), 'montage' => Debts::sum(array_filter(array_column($montage, 'amount'))),
            'paid' => Debts::sum(array_column($debts, 'paid')), 'debt' => Debts::sum(array_column($debts, 'debt')), 'advance' => Debts::sum(array_column($debts, 'advance')), 'twice' => $twice,
            'isPart' => array_filter($deals, $this->isPart(...)) !== [] || array_filter($jobs, fn (object $job) => $job->left->isPositive()) !== [],
        ];
    }

    /**
     * Where the cost of work belongs: all of it is "accrued" and "montage" of of(), to the last qəpik.
     *
     * @return object{lines: array<int, BigDecimal>, ahead: array<int, list<object{volume: BigDecimal, amount: BigDecimal}>>, people: BigDecimal, machines: BigDecimal, unknown: array<int|string, true>} "lines": by the line of the estimate, installation of suppliers included;
     *     "ahead": for how much of the line some of that stands, where it is not the reports that say so (installation in an invoice, a finished stage); "people" and "machines": what belongs to no line;
     *     "unknown": the lines, "people" or "machines" where the price of some of it is not known, so there it is more than that
     */
    public function split(int $projectId): object
    {
        $this->split ??= $this->divide();

        return $this->split[$projectId];
    }

    private function divide(): array
    {
        $zero = Debts::sum([]);
        $split = array_map(fn () => (object) ['lines' => [], 'ahead' => [], 'people' => $zero, 'machines' => $zero, 'unknown' => []], array_flip($this->projectIds));
        $add = function (int $project, int $line, BigDecimal $amount) use ($split): void {
            $split[$project]->lines[$line] = $amount->plus($split[$project]->lines[$line] ?? 0);
        };
        // Only terms without a line of their own can be shared out, see Accruing::divide().
        $shares = DB::table('accrual_shares')->join('accruals', 'accruals.id', '=', 'accrual_shares.accrual_id')->whereIntegerInRaw('accruals.project_id', $this->projectIds)->where('accruals.status', 'confirmed')
            ->whereNull('accrual_shares.replaced_at')->whereNotNull('accrual_shares.estimate_line_id')->groupBy('accruals.deal_id', 'accrual_shares.estimate_line_id')->get(['accruals.deal_id', 'accrual_shares.estimate_line_id', Exact::sum('accrual_shares.amount', 'amount')]);
        $shared = [];
        foreach ($shares as $row) {
            $amount = decimal($row->amount)->toScale(2);
            $shared[$row->deal_id] = $amount->plus($shared[$row->deal_id] ?? 0);
            $add($this->deals[$row->deal_id]->project_id, $row->estimate_line_id, $amount);
        }
        foreach ($this->deals as $deal) {
            $whose = $deal->machine_id === null ? 'people' : 'machines';
            if ($deal->unpriced) {
                $split[$deal->project_id]->unknown[$deal->estimate_line_id ?? $whose] = true;
            }
            if ($deal->estimate_line_id !== null) {
                $add($deal->project_id, $deal->estimate_line_id, $deal->counted);
            } else {
                $split[$deal->project_id]->{$whose} = $split[$deal->project_id]->{$whose}->plus($deal->counted)->minus($shared[$deal->id] ?? 0);
            }
        }
        $mounted = [];
        foreach ($this->montage as $row) {
            if ($row->amount === null) {
                $split[$row->project_id]->unknown[$row->line ?? 'people'] = true;
            }
            if ($row->line === null) {
                // Installation of something that was never in the estimate, and nobody has said which work it is.
                $split[$row->project_id]->people = $split[$row->project_id]->people->plus($row->amount ?? 0);

                continue;
            }
            $add($row->project_id, $row->line, $row->amount ?? $zero);
            $one = $mounted[$row->project_id][$row->line] ??= (object) ['volume' => BigDecimal::zero(), 'amount' => $zero];
            [$one->volume, $one->amount] = [$one->volume->plus($row->volume), $one->amount->plus($row->amount ?? 0)];
        }
        foreach ($mounted as $project => $lines) {
            foreach ($lines as $line => $one) {
                $split[$project]->ahead[$line][] = $one;
            }
        }
        foreach ($this->finished() as $row) {
            $split[$row->project_id]->ahead[$row->line][] = $row;
        }

        return $split;
    }

    /** @return iterable<object> for how much of its line the finished part of a whole sum stands */
    private function finished(): iterable
    {
        $whole = array_filter($this->deals, fn (object $deal) => $deal->kind === 'fixed' && $deal->estimate_line_id !== null && $deal->accrued->isPositive());
        $agreed = $whole === [] ? [] : DB::table('deals')->join('estimate_lines', 'estimate_lines.id', '=', 'deals.estimate_line_id')->whereIntegerInRaw('deals.id', array_keys($whole))
            ->get(['deals.id', 'deals.unit', 'estimate_lines.unit as line_unit', 'estimate_lines.quantity', DB::raw('(select sum(amount) from deal_stages where deal_id = deals.id) as stages'), DB::raw('(select count(*) from deal_stages where deal_id = deals.id and amount is null) as unknown')]);
        foreach ($agreed as $row) {
            $deal = $whole[$row->id];
            $sum = $row->stages === null ? $deal->price : decimal($row->stages);
            // Nobody has said what the whole of it is worth: then nobody knows how much of it is done either.
            if ($sum !== null && $sum->isPositive() && ! $row->unknown) {
                $volume = $deal->quantity !== null && $row->unit === $row->line_unit ? decimal($deal->quantity) : decimal($row->quantity);
                yield (object) ['project_id' => $deal->project_id, 'line' => $deal->estimate_line_id, 'amount' => $deal->counted, 'volume' => BigDecimal::min($deal->accrued->multipliedBy($volume)->dividedBy($sum, 4, RoundingMode::HalfUp), $volume)];
            }
        }
    }

    /** Something about these terms is not known or not decided yet, so the cost of the project is not all of it. */
    private function isPart(object $deal): bool
    {
        return $deal->waits || $deal->unpriced || $deal->months || $deal->held->isPositive() || self::lacksPrice($deal);
    }

    /** They have begun, and nobody has written what he is paid. A machine that has left without having earned anything by the hour waits for no price: once its time is approved, it does. */
    public static function lacksPrice(object $deal): bool
    {
        $isOver = $deal->machine_id !== null && $deal->ends_on !== null && $deal->kind !== 'fixed' && ! $deal->confirmed && ! $deal->waits;

        return ! $deal->rates && ! $deal->never && ! $isOver && $deal->performer_id !== null && $deal->starts_on < day_after(today()->format('Y-m-d'));
    }
}
