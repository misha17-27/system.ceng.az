<?php

namespace App\Support\Report;

use App\Models\Attachment;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ReportMaterial;
use App\Models\ReportWork;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Labour\Accruing;
use App\Support\Notices;
use App\Support\Photo;
use App\Support\Role;
use App\Support\Supply\Supply;
use App\Support\Supply\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The daily report: written by the foreman, approved by the manager, corrected only by a new one. */
class Reporting
{
    public function __construct(private Warehouse $warehouse) {}

    /** One report for a building, a day and a person. A second one opens the first. */
    public function start(Project $project, User $user, array $data): DailyReport
    {
        return $project->exclusively(function () use ($project, $user, $data) {
            // Whatever becomes of it, once it is done.
            Notices::reports($user->id);
            $known = DailyReport::firstWhere('form_key', $data['form_key']);
            if ($same = $this->sameDay($user->id, (int) $data['site_id'], $data['work_date'], $known ? [$known->id] : [])) {
                return $same;
            }
            if (! $known) {
                return DailyReport::create([...$data, 'project_id' => $project->id, 'user_id' => $user->id]);
            }
            // Someone went back to correct the day or the building. Once work is written, that is done on the report's own page.
            if ($known->project_id === $project->id && $known->user_id === $user->id && $known->isOpen() && $known->works()->doesntExist() && $known->materials()->doesntExist() && $known->labours()->doesntExist()) {
                $known->update($data);
            }

            return $known;
        }, warns: false);
    }

    private function sameDay(int $userId, int $siteId, string $date, array $except = []): ?DailyReport
    {
        return DailyReport::current()->where('user_id', $userId)->where('site_id', $siteId)->whereDate('work_date', $date)->whereKeyNot($except)->first();
    }

    /**
     * The report may get another day with that, and not everybody works there on it.
     *
     * @return array{works: list<string>, machines: array{gone: list<string>, anew: list<string>}} of which works somebody has to say anew who has done them, see Doers::move(), and whose time is gone, see MachineTime::move()
     */
    public function saveHead(DailyReport $report, array $data): array
    {
        return $this->change($report, function () use ($report, $data) {
            if ($this->sameDay($report->user_id, $report->site_id, $data['work_date'], array_filter([$report->id, $report->corrects_id]))) {
                throw ValidationException::withMessages(['work_date' => 'Bu tarix üçün hesabatınız artıq var. Başqa tarix seçin.']);
            }
            $report->update($data);
            Notices::reports($report->user_id);

            // The machines first: whatever is left belongs to works.
            return $report->wasChanged('work_date') ? ['machines' => MachineTime::move($report), 'works' => Doers::move($report)] : ['machines' => ['gone' => [], 'anew' => []], 'works' => []];
        });
    }

    /** The last day of these terms on which their line was accepted: most often that is the day somebody is still to be paid for. */
    public static function lastDayOf(Deal $deal): ?Carbon
    {
        $day = $deal->estimate_line_id === null ? null : DailyReport::where('project_id', $deal->project_id)->where('status', 'approved')->whereDoesntHave('corrections', fn (Builder $newer) => $newer->where('status', 'approved'))
            ->whereHas('works', fn (Builder $works) => $works->where('estimate_line_id', $deal->estimate_line_id))->where('work_date', '>=', $deal->starts_on->format('Y-m-d'))
            ->when($deal->ends_on, fn (Builder $query) => $query->where('work_date', '<', day_after($deal->ends_on->format('Y-m-d'))))->max('work_date');

        return $day === null ? null : Carbon::parse($day);
    }

    /** A report can be changed until it is sent, and again after it has been returned. */
    private function change(DailyReport $report, callable $work): mixed
    {
        return $report->project->exclusively(function () use ($report, $work) {
            if (! $report->refresh()->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu hesabat artıq göndərilib və dəyişmir.']);
            }

            return $work();
        }, warns: false);
    }

    /**
     * The same work written again replaces its volume, and whoever is said to have done it.
     *
     * @param  array<int|string, ?string>  $rows  "Bu işi kim görüb?", see Doers::read()
     * @param  array<int|string, string>  $ticked
     */
    public function putWork(DailyReport $report, EstimateLine $line, string $quantity, array $rows = [], array $ticked = []): void
    {
        $this->change($report, function () use ($report, $line, $quantity, $rows, $ticked) {
            $said = Doers::read($report, $line, BigDecimal::of($quantity), $rows, $ticked);
            Doers::write($report->works()->updateOrCreate(['estimate_line_id' => $line->id], ['quantity' => $quantity]), $said);
        });
    }

    /** @param array<int|string, ?BigDecimal> $typed how long each machine has worked @param array<int|string, ?string> $units in what it was asked for, see MachineTime::write() */
    public function putMachines(DailyReport $report, array $typed, array $units = []): void
    {
        $this->change($report, fn () => MachineTime::write($report, $typed, $units));
    }

    public function putMaterial(DailyReport $report, EstimateLine|ExtraMaterial $item, string $owner, string $quantity): void
    {
        $this->change($report, function () use ($report, $item, $owner, $quantity) {
            $line = $report->materials()->ofItem($item)->where('owner', $owner)->first() ?? new ReportMaterial(['report_id' => $report->id, 'owner' => $owner]);
            $line->quantity = $quantity;
            $line->setItem($item)->save();
        });
    }

    public function remove(DailyReport $report, ReportWork|ReportMaterial|Attachment $line): void
    {
        $this->change($report, fn () => $line->delete());
    }

    /**
     * @param  array<array{name: string, content: string}>  $photos  already made small
     * @return int how many are new
     */
    public function addPhotos(DailyReport $report, User $user, array $photos): int
    {
        return $this->change($report, fn () => Photo::keep($report, $user, $photos, 'Hesabatda'));
    }

    /** A draft that nobody has seen can simply go away. */
    public function drop(DailyReport $report): void
    {
        $report->project->exclusively(function () use ($report) {
            if (DailyReport::whereKey($report->id)->doesntExist()) {
                return;
            }
            if ($report->refresh()->status !== 'draft') {
                throw ValidationException::withMessages(['project' => 'Göndərilmiş hesabat silinmir.']);
            }
            $report->attachments->each->delete();
            $report->delete();
            Notices::reports($report->user_id);
        }, warns: false);
    }

    public function send(DailyReport $report): void
    {
        $report->project->exclusively(function () use ($report) {
            if (! $report->refresh()->isOpen()) {
                return;
            }
            // On some days there is nothing but an excavator that digs.
            if ($report->works()->doesntExist() && blank($report->idle_reason) && $report->labours()->where('quantity', '>', 0)->doesntExist()) {
                throw ValidationException::withMessages(['works' => 'Görülən işi əlavə edin. İş olmayıbsa, «Düzəliş et» düyməsini basın və dayanmanın səbəbini yazın.']);
            }
            $this->mustStillCorrect($report);
            MachineTime::mustFit($report);
            $report->status = 'sent';
            $report->sent_at = now();
            // The score asks when it came for the first time: sending it again after a return changes nothing about that.
            $report->first_sent_at ??= $report->sent_at;
            $report->save();
            journal("{$report->title()} göndərildi", $report->project);
            Notices::settle("report:{$report->id}", 'returned');
            Notices::reports($report->user_id);
            // Nobody approves a report of their own, so another manager is looked for.
            Notices::tell('report', "report:{$report->id}", $report->project, $report->project->inCharge(Role::Manager, exceptUser: $report->user_id), "{$report->title()}, {$report->user->full_name}");
        });
    }

    public function sendBack(DailyReport $report, string $reason): void
    {
        $report->project->exclusively(function () use ($report, $reason) {
            if ($report->refresh()->status !== 'sent') {
                throw ValidationException::withMessages(['project' => 'Bu hesabat artıq təsdiqlənib və ya geri qaytarılıb.']);
            }
            $report->status = 'returned';
            $report->return_reason = $reason;
            $report->save();
            journal("{$report->title()} geri qaytarıldı: {$reason}", $report->project);
            Notices::settle("report:{$report->id}", 'report');
            Notices::tell('returned', "report:{$report->id}", $report->project, [$report->user], "{$report->title()}. Səbəb: {$reason}");
        });
    }

    /**
     * Counts the work, splits off what went over the estimate, takes the used material from the site and writes down what the masters have earned.
     *
     * @param  ?callable  $unchanged  refuses if the report is no longer what the person saw
     * @param  array{}|array{visible_to_customer: bool, customer_note: ?string}  $told  what the customer reads, if whoever approves was asked about it
     */
    public function approve(DailyReport $report, User $user, ?callable $unchanged = null, array $told = []): void
    {
        $report->project->exclusively(function () use ($report, $user, $unchanged, $told) {
            if ($report->refresh()->status === 'approved') {
                return;
            }
            if ($report->status !== 'sent') {
                throw ValidationException::withMessages(['project' => 'Bu hesabat geri qaytarılıb. Müəllif onu yenidən göndərməlidir.']);
            }
            $unchanged && $unchanged();
            $this->mustStillCorrect($report);
            if ($old = $report->corrects) {
                $this->warehouse->unspend($old, 'Hesabat düzəldildi: '.$report->correction_reason, $user);
            }
            $works = $report->works()->with('line')->get();
            $before = Progress::volumes($report->project_id, $works->pluck('estimate_line_id')->all(), except: $old?->id);
            foreach ($works as $work) {
                $left = BigDecimal::max($work->line->plan()->minus($before[$work->estimate_line_id] ?? 0), 0);
                $over = BigDecimal::max($work->whole()->minus($left), 0);
                $work->update(['quantity' => (string) $work->whole()->minus($over), 'extra_quantity' => (string) $over]);
            }
            $this->warehouse->spend($report, $user);
            $report->status = 'approved';
            $report->approved_by = $user->id;
            $report->approved_at = now();
            // Until now the old report has said what the customer sees. Whoever was not asked leaves it as it stands there today, not as it was when the correction was begun.
            $report->fill($told ?: ($old?->only(['visible_to_customer', 'customer_note']) ?? []))->save();
            journal("{$report->title()} təsdiqləndi".($report->visible_to_customer ? ', sifarişçi görür' : ''), $report->project);
            Accruing::ofReport($report, $old, $user);
            Notices::settle("report:{$report->id}");
        });
    }

    /**
     * What there is to use. For a correction, what the old report took is back on the site already.
     *
     * @param  ?array<string>  $refs  null for the whole project
     * @return array<string, BigDecimal> by "position.owner"
     */
    public static function onSite(DailyReport $report, ?array $refs = null): array
    {
        $here = [];
        $old = $report->corrects?->materials()->get() ?? collect();
        foreach (Supply::amounts($report->project_id, $refs === null ? null : [...$refs, ...$old->map->ref()]) as $ref => $stock) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                $here["{$ref}.{$owner}"] = $stock->at('site', $owner);
            }
        }
        foreach ($old as $line) {
            $key = "{$line->ref()}.{$line->owner}";
            $here[$key] = ($here[$key] ?? BigDecimal::zero())->plus($line->quantity);
        }

        return $here;
    }

    /** Someone else's correction may have replaced the same report meanwhile. */
    private function mustStillCorrect(DailyReport $report): void
    {
        if ($report->corrects?->isReplaced()) {
            throw ValidationException::withMessages(['project' => 'Köhnə hesabat artıq başqa düzəlişlə əvəz olunub. Bu düzəliş lazım deyil.']);
        }
    }

    /** The approved report stays as it is. Its copy is written anew and takes its place once approved. */
    public function correct(DailyReport $report, User $user, string $reason): DailyReport
    {
        return $report->project->exclusively(function () use ($report, $user, $reason) {
            foreach ($report->corrections()->with('user')->get() as $known) {
                if ($known->user_id === $user->id && $known->status !== 'approved') {
                    return $known;
                }
                if ($known->status !== 'draft') {
                    throw ValidationException::withMessages(['project' => "Bu hesabata düzəlişi artıq {$known->user->full_name} yazıb."]);
                }
            }
            $new = DailyReport::create([
                ...$report->only(['project_id', 'site_id', 'work_date', 'weather', 'workers', 'idle_reason', 'lost_hours', 'plan_tomorrow']),
                'user_id' => $user->id, 'corrects_id' => $report->id, 'correction_reason' => $reason, 'form_key' => (string) Str::uuid(),
            ]);
            $works = [];
            foreach ($report->works as $work) {
                $works[$work->id] = $new->works()->create(['estimate_line_id' => $work->estimate_line_id, 'quantity' => (string) $work->whole()])->id;
            }
            Accruing::carry($report->id, $new->id, $works);
            foreach ($report->materials()->with(ReportMaterial::ITEM)->get() as $line) {
                (new ReportMaterial(['report_id' => $new->id, 'owner' => $line->owner, 'quantity' => $line->quantity]))->setItem($line->item())->save();
            }

            return $new;
        }, warns: false);
    }
}
