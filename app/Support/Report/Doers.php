<?php

namespace App\Support\Report;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ReportLabour;
use App\Models\ReportWork;
use App\Rules\Amount;
use App\Support\Exact;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Bu işi kim görüb?": who has done how much of a work of the daily report. It asks only about those who are paid by volume for this line on this day, and the approval makes their pay out of the answers, see Accruing::ofReport().
 * Who did the rest is not asked: that were our own people.
 */
class Doers
{
    /** Nobody shares his work: he did all of it, a part or nothing. Several write a number each. */
    private const EMPTY = 'Hər ustanın həcmini yazın, görməyibsə 0.';

    /**
     * What is asked about one work: a question for every job, and one of his own for whoever is paid by another unit than the estimate.
     *
     * @return Collection<int, object{title: ?string, deals: Collection<int, Deal>, names: array<int, string>, isCompared: bool, left: ?BigDecimal}> names: by the terms; left: only of another unit
     */
    public static function questions(DailyReport $report, EstimateLine $line): Collection
    {
        $deals = self::asked($report, $line->id);
        $left = self::left($report, $deals);
        $jobs = $deals->groupBy(self::job(...));

        // Of a single job the line itself says what it is.
        return $jobs->map(fn (Collection $job) => (object) ['title' => $jobs->count() > 1 ? $job->first()->title : null, 'deals' => $job, 'names' => self::names($job), 'isCompared' => $job->first()->isCompared(), 'left' => $left[$job->first()->id] ?? null])->values();
    }

    /** Two of the same name are told apart by what else is known about them. @param Collection<int, Deal> $deals @return array<int, string> by the terms */
    private static function names(Collection $deals): array
    {
        $same = $deals->countBy('performer.name');

        return $deals->mapWithKeys(fn (Deal $deal) => [$deal->id => $same[$deal->performer->name] > 1 ? $deal->performer->said() : $deal->performer->name])->all();
    }

    /** Whose terms this line and this day belong to. */
    private static function asked(DailyReport $report, int $line): Collection
    {
        return Deal::with('performer')->where('project_id', $report->project_id)->where('kind', 'volume')->where('estimate_line_id', $line)->whereNotNull('performer_id')->inForce($report->work_date->format('Y-m-d'))->orderBy('id')->get()->toBase();
    }

    private static function job(Deal $deal): string
    {
        return $deal->job_id === null ? "x{$deal->id}" : (string) $deal->job_id;
    }

    /**
     * How much of another unit may still be written: there is no more than was agreed. What the report that is corrected here has taken is free again.
     *
     * @param  Collection<int, Deal>  $deals
     * @return array<int, BigDecimal> only of those who are not compared with the reports
     */
    private static function left(DailyReport $report, Collection $deals): array
    {
        $others = $deals->reject(fn (Deal $deal) => $deal->isCompared());
        $done = $others->isEmpty() ? [] : DB::table('accruals')->whereIntegerInRaw('deal_id', $others->pluck('id')->all())->whereIn('status', Accrual::LIVE)->where(fn ($query) => $query->whereNull('report_id')->orWhere('report_id', '!=', $report->corrects_id ?? 0))
            ->groupBy('deal_id')->get(['deal_id', Exact::sum('quantity', 'done')])->pluck('done', 'deal_id');

        return $others->mapWithKeys(fn (Deal $deal) => [$deal->id => BigDecimal::max(decimal($deal->quantity)->minus(decimal($deal->settled_quantity))->minus(decimal($done[$deal->id] ?? 0)), 0)])->all();
    }

    /**
     * What somebody has answered. Inside the operation that writes it: the terms may have changed since the page was opened.
     *
     * @param  array<int|string, ?string>  $rows  the numbers that were typed, by the terms. Whoever is missing here was not asked about
     * @param  array<int|string, string>  $ticked  of whoever has the job for himself: whether he did it, "1" or "0"
     * @return array<int, ?string> how much everybody has done, by the terms; null: he has to be asked again, see ReportLabour
     */
    public static function read(DailyReport $report, EstimateLine $line, BigDecimal $volume, array $rows, array $ticked): array
    {
        $deals = self::asked($report, $line->id);
        $typed = array_filter(array_map(Amount::parse(...), $rows), fn (?BigDecimal $quantity) => $quantity !== null);
        foreach (array_diff_key($typed + $ticked, $deals->keyBy('id')->all()) as $id => $answer) {
            // Whoever has done nothing is not missed.
            if (isset($typed[$id]) ? $typed[$id]->isPositive() : $answer === '1') {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən bu işin razılaşması dəyişib. Aşağıda yoxlayın və yenidən yazın.']);
            }
        }
        $deals = $deals->filter(fn (Deal $deal) => array_key_exists($deal->id, $rows) || isset($ticked[$deal->id]));
        [$left, $again, $said] = [self::left($report, $deals), $report->labours()->whereNull('quantity')->pluck('id', 'deal_id'), []];
        foreach ($deals->groupBy(self::job(...)) as $job) {
            $parts = [];
            foreach ($job as $deal) {
                $parts[$deal->id] = $typed[$deal->id] ?? (($ticked[$deal->id] ?? '') === '1' ? $volume : null);
            }
            $first = $job->first();
            if (! $first->isCompared()) {
                if ($parts[$first->id]?->isGreaterThan($left[$first->id])) {
                    // How much is left stands under the box.
                    self::refuse($first, 'Qalandan çox yazılıb. Həqiqətən çox görülübsə, layihə rəhbəri əvvəlcə razılaşmanı dəyişməlidir.');
                }
                $said += array_filter($parts, fn (?BigDecimal $part) => $part !== null);

                continue;
            }
            $written = array_filter($parts, fn (?BigDecimal $part) => $part !== null);
            if ($written === [] && ! isset($ticked[$first->id])) {
                self::refuse($first, self::EMPTY);
            }
            $sum = array_reduce($written, fn (BigDecimal $sum, BigDecimal $part) => $sum->plus($part), BigDecimal::zero());
            if ($sum->isGreaterThan($volume)) {
                $last = $job->last(fn (Deal $deal) => ($written[$deal->id] ?? null)?->isPositive());
                self::refuse($last, 'Görülən həcm '.qty($volume)." {$line->unit}, ustalara isə ".qty($sum)." {$line->unit} yazılıb. ".qty($sum->minus($volume))." {$line->unit} azaldın.");
            }
            foreach ($parts as $id => $part) {
                // Whose accrual was cancelled is not said to have done nothing only because nobody has written anything beside him.
                $said[$id] = $part ?? ($again->has($id) ? null : BigDecimal::zero());
            }
        }

        return array_map(fn (?BigDecimal $part) => $part === null ? null : (string) $part, $said);
    }

    /** "Razılaşılıb: 120 nöqtə, qalır: 20 nöqtə." */
    public static function agreed(Deal $deal, BigDecimal $left): string
    {
        return 'Razılaşılıb: '.qty($deal->quantity)." {$deal->unit}, qalır: ".qty($left)." {$deal->unit}.";
    }

    private static function refuse(Deal $deal, string $text): never
    {
        throw ValidationException::withMessages(["rows.{$deal->id}" => $text]);
    }

    /** Takes the place of whatever was said about this work before. @param array<int, ?string> $said see read() */
    public static function write(ReportWork $work, array $said): void
    {
        $work->labours()->delete();
        $rows = [];
        foreach ($said as $deal => $quantity) {
            $rows[] = ['report_id' => $work->report_id, 'report_work_id' => $work->id, 'deal_id' => $deal, 'quantity' => $quantity, 'created_at' => now(), 'updated_at' => now()];
        }
        ReportLabour::insert($rows);
    }

    /**
     * The report has got another day, and somebody has no terms on it: what was said about him cannot stay. If he had done something, the others of his job have to be asked about again as well, because his part would look like that of our own people.
     *
     * @return list<string> the works that somebody has to answer for once more
     */
    public static function move(DailyReport $report): array
    {
        $rows = $report->labours()->with(['deal', 'work.line'])->get()->toBase();
        $gone = $rows->reject(fn (ReportLabour $row) => $row->deal->isInForce($report->work_date));
        $job = fn (ReportLabour $row) => "{$row->report_work_id} ".self::job($row->deal);
        $open = $gone->filter(fn (ReportLabour $row) => $row->quantity === null || decimal($row->quantity)->isPositive())->keyBy($job);
        ReportLabour::whereIntegerInRaw('id', $rows->filter(fn (ReportLabour $row) => $gone->contains($row) || $open->has($job($row)))->pluck('id'))->delete();

        return $open->map(fn (ReportLabour $row) => $row->work?->line->name)->filter()->unique()->values()->all();
    }

    /**
     * What the page of the report says about it. Of a work that nobody is paid for by volume there is nothing.
     *
     * @param  DailyReport  $report  with its works and their answers
     * @return array<int, list<object{title: ?string, deal: Deal, done: array<int, string>, names: array<int, string>, own: ?string, unsaid: ?string}>> by the work, one for every job. deal: whoever was not asked, or the first one; done: who did how much, by the terms; own: what our own people did; unsaid: how much nobody has been asked about, '' for all of it
     */
    public static function in(DailyReport $report): array
    {
        $answers = $report->works->flatMap(fn (ReportWork $work) => $work->labours);
        $deals = $report->works->isEmpty() ? collect() : Deal::with('performer')->where('project_id', $report->project_id)->where('kind', 'volume')->whereNotNull('performer_id')->whereIntegerInRaw('estimate_line_id', $report->works->pluck('estimate_line_id'))
            ->where(fn (Builder $query) => $query->inForce($report->work_date->format('Y-m-d'))->orWhereIntegerInRaw('id', $answers->pluck('deal_id')))->orderBy('id')->get()->toBase()->groupBy('estimate_line_id');
        $said = [];
        foreach ($report->works as $work) {
            $known = $work->labours->toBase()->pluck('quantity', 'deal_id');
            $jobs = $deals->get($work->estimate_line_id, collect())->groupBy(self::job(...));
            foreach ($jobs as $job) {
                $about = self::about($work, $job, $known);
                if ($about->done || $about->own !== null || $about->unsaid !== null) {
                    $said[$work->id][] = (object) ['title' => $jobs->count() > 1 ? $job->first()->title : null, ...(array) $about];
                }
            }
        }

        return $said;
    }

    /** One job of one work. @param Collection<int, ?string> $known by the terms */
    private static function about(ReportWork $work, Collection $job, Collection $known): object
    {
        $first = $job->first();
        $amount = fn (BigDecimal $quantity) => qty($quantity)." {$first->unit}";
        $volumes = $job->mapWithKeys(fn (Deal $deal) => [$deal->id => ($known[$deal->id] ?? null) === null ? null : decimal($known[$deal->id])]);
        $rest = $volumes->filter()->reduce(fn (BigDecimal $rest, BigDecimal $volume) => $rest->minus($volume), $work->whole());
        $done = $volumes->filter(fn (?BigDecimal $volume) => $volume?->isPositive())->map($amount)->all();
        // Of another unit nobody can say what is left, and of a job somebody was not asked about nobody knows whose it is.
        $left = $first->isCompared() && $rest->isPositive() ? $amount($rest) : null;
        // Whoever was not asked is most likely the one who has to be paid for it.
        $missed = $job->first(fn (Deal $deal) => $volumes[$deal->id] === null);
        $isOpen = $missed !== null;

        return (object) ['deal' => $missed ?? $first, 'done' => $done, 'names' => self::names($job), 'own' => $isOpen ? null : $left, 'unsaid' => $isOpen && $left !== null ? ($done ? $left : '') : null];
    }
}
