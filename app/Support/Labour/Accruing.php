<?php

namespace App\Support\Labour;

use App\Models\Accrual;
use App\Models\AccrualShare;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\EstimateLine;
use App\Models\Performer;
use App\Models\Project;
use App\Models\ReportLabour;
use App\Models\User;
use App\Support\Exact;
use App\Support\Money\Debts;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Report\MachineTime;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What masters, crews, contractors and whoever rents out a machine earn. What was accrued never changes: it is cancelled and written anew. Salaries and day wages are confirmed for a month at once, see Salary. */
class Accruing
{
    /** No sum of a page is so large, and the database has no room for it. */
    public const MOST = '1000000000000';

    private const TOO_MUCH = 'Məbləğ həddən artıq böyük alınır. Həcmi və qiyməti yoxlayın.';

    /** Why the price was changed stands beside the price: whoever writes it writes down sums, and here everybody reads it who sees the volumes. */
    private const REPRICED = 'Qiymət düzəldilib';

    /**
     * Approving a report writes what its people and its machines have earned, at the price of its day. A correction takes the place of what the old report wrote. It happens inside the approval, and nothing here ever stands in its way.
     * A whole sum is not earned by the hour, and our own machines earn nothing: their time is only there to know it.
     *
     * @param  User  $user  whoever approves it
     */
    public static function ofReport(DailyReport $report, ?DailyReport $old, User $user): void
    {
        // More is accepted now, or less, whoever has done it.
        Project::labourChanged();
        if ($old !== null) {
            self::end(DB::table('accruals')->where('report_id', $old->id), 'Hesabat düzəldilib', $user);
        }
        $done = DB::table('report_labours')->join('deals', 'deals.id', '=', 'report_labours.deal_id')->where('report_labours.report_id', $report->id)->where('report_labours.quantity', '>', 0)->whereNotNull('deals.performer_id')->whereIn('deals.kind', Deal::COUNTED)
            ->groupBy('report_labours.deal_id')->orderBy('report_labours.deal_id')->get(['report_labours.deal_id', Exact::sum('report_labours.quantity', 'quantity')])->pluck('quantity', 'deal_id');
        $day = $report->work_date;
        // Before his first day and after his last one nobody earns anything: that volume waits for somebody to say whose it is.
        $deals = Deal::with([...Deal::NAMED, 'rates'])->findMany($done->keys())->filter(fn (Deal $deal) => $deal->isInForce($day))->values();
        if ($deals->isEmpty()) {
            return;
        }
        self::write($deals->map(fn (Deal $deal) => [
            'project_id' => $report->project_id, 'deal_id' => $deal->id, 'report_id' => $report->id, 'from_on' => $day->format('Y-m-d 00:00:00'), 'to_on' => $day->format('Y-m-d 00:00:00'), 'posted_on' => ($old === null ? $day : today())->format('Y-m-d 00:00:00'),
            'quantity' => $done[$deal->id], ...self::worth(decimal($done[$deal->id]), $deal->priceOn($day)), 'status' => 'confirmed', 'user_id' => $user->id, 'decided_by' => $user->id, 'decided_at' => now(),
        ])->all());
        journal("{$report->title()} üzrə hesablandı: ".$deals->map(fn (Deal $deal) => "{$deal->said()}, ".qty(decimal($done[$deal->id]))." {$deal->unit}")->implode('; '), $report->project);
    }

    /**
     * The copy of a report says the same about who did the work. Only of somebody whose accrual was cancelled by hand it does not know any more what he has done: he is asked about again, and until then his volume waits.
     *
     * @param  array<int, int>  $works  the works of the copy by those of the old report
     */
    public static function carry(int $from, int $to, array $works): void
    {
        $stands = DB::table('accruals')->where('report_id', $from)->whereIn('status', Accrual::LIVE)->pluck('deal_id')->flip();
        $rows = DB::table('report_labours')->join('deals', 'deals.id', '=', 'report_labours.deal_id')->where('report_labours.report_id', $from)->orderBy('report_labours.id')
            ->get(['report_labours.report_work_id', 'report_labours.deal_id', 'report_labours.quantity', 'deals.performer_id', 'deals.kind']);
        // Nothing is accrued for a zero, for our own machines and for the hours of a whole sum.
        $isLost = fn (object $row) => $row->quantity === null || $row->performer_id !== null && in_array($row->kind, Deal::COUNTED, true) && ! isset($stands[$row->deal_id]) && decimal($row->quantity)->isPositive();
        ReportLabour::insert($rows->map(fn (object $row) => [
            'report_id' => $to, 'report_work_id' => $row->report_work_id === null ? null : $works[$row->report_work_id], 'deal_id' => $row->deal_id, 'quantity' => $isLost($row) ? null : (string) decimal($row->quantity), 'created_at' => now(), 'updated_at' => now(),
        ])->all());
    }

    /**
     * How much may still be written for these terms by hand, and out of what that follows, in words. Null where there is no volume to compare with.
     *
     * @return ?object{free: BigDecimal, over: BigDecimal, settled: BigDecimal, text: string} free: never below zero; over: what was accrued, but is not accepted any more
     */
    public static function room(Deal $deal, ?Wages $wages = null): ?object
    {
        if ($deal->kind !== 'volume') {
            return null;
        }
        $wages ??= new Wages([$deal->project_id]);
        $amount = fn (BigDecimal $quantity) => qty($quantity)." {$deal->unit}";
        $ours = BigDecimal::zero();
        if (! $deal->isCompared()) {
            // Another unit than the estimate: what was agreed is the limit.
            [$agreed, $done, $settled] = [decimal($deal->quantity ?? 0), $wages->deals[$deal->id]->done, decimal($deal->settled_quantity)];
            [$free, $over] = [$agreed->minus($done)->minus($settled), BigDecimal::zero()];
            $parts = ["Razılaşılıb: {$amount($agreed)}", $done->isPositive() ? "hesablanıb: {$amount($done)}" : null, $settled->isPositive() ? "əvvəl hesablaşılıb: {$amount($settled)}" : null];
        } else {
            $job = $wages->jobs[$deal->job_id];
            [$free, $over, $settled, $ours] = [$job->free, $job->over, $job->settled, $job->free->minus($job->left)];
            $partners = array_filter($wages->deals, fn (object $other) => $other->job_id === $job->id && $other->done->isPositive());
            $names = $partners ? Performer::whereIntegerInRaw('id', array_column($partners, 'performer_id'))->pluck('name', 'id') : [];
            $parts = [
                "Hesabatlarda qəbul edilib: {$amount($job->accepted)}", $partners ? 'hesablanıb: '.implode(', ', array_map(fn (object $other) => "{$names[$other->performer_id]} {$amount($other->done)}", $partners)) : null,
                $settled->isPositive() ? "əvvəl hesablaşılıb: {$amount($settled)}" : null, $job->mounted->isPositive() ? "təchizatçı quraşdırıb: {$amount($job->mounted)}" : null,
            ];
        }

        $free = BigDecimal::max($free, 0);
        // It may still be written for a master, but the page says that nobody has been paid only for the rest.
        $left = 'Qalır: '.$amount($free).($ours->isPositive() ? " ({$amount($ours)} işi hesabatlara görə öz işçilərimiz görüb)" : '');

        return (object) ['free' => $free, 'over' => $over, 'settled' => $settled, 'text' => implode(', ', array_filter($parts)).'. '.($over->isPositive() ? 'Qəbul ediləndən çox hesablanıb: '.$amount($over) : $left).'.'];
    }

    /** Why nothing can be written by hand for these terms, in words; null if it can. @param ?object $room see room() */
    public static function obstacle(Deal $deal, ?object $room): ?string
    {
        return match (true) {
            $deal->isUnknown() => 'Əvvəlcə haqqın necə hesablandığını yazın.',
            $deal->isOwn() => 'Bu, öz texnikamızdır: haqqı hesablanmır. Vaxtı gündəlik hesabatda yazılır.',
            in_array($deal->kind, Deal::TIME, true) => 'Aylıq maaş və günlük haqq “Maaşlar” səhifəsində təsdiqlənir.',
            $deal->starts_on->isFuture() => "Bu razılaşma hələ başlamayıb: {$deal->days()}.",
            $room !== null => $room->free->isPositive() ? null : self::tooMuch($room),
            // How much of a day is left is said when the day is known.
            in_array($deal->kind, Deal::COUNTED, true) => null,
            $deal->stages()->exists() => 'Bu iş mərhələlərlə ödənilir. Bitən mərhələnin yanındakı “Bitib” düyməsini basın.',
            default => ($known = $deal->accruals()->live()->first()) ? "Bütün iş artıq hesablanıb: {$known->title()}." : null,
        };
    }

    /** @param object $room see room() */
    private static function tooMuch(object $room): string
    {
        return $room->text.($room->over->isPositive() ? ' '.self::lessen($room, 'Əvvəlcə çox yazılan hesablamanı ləğv edin') : ' Bundan çox hesablamaq olmaz.');
    }

    /** What to do about more than was accepted. A number that somebody has written down as settled before the system may be the wrong one, too. @param object $room see room() */
    public static function lessen(object $room, string $first): string
    {
        return $first.($room->settled->isPositive() ? ' və ya razılaşmanın düzəlişində “Əvvəl hesablaşılan həcm” rəqəmini azaldın' : '').'.';
    }

    /**
     * What nobody has written in a report, or what the reports know nothing of: the time of a machine, volume in another unit, a whole sum. Accepted volume counts at once if the manager writes it, the rest waits for the director.
     *
     * @param  array{quantity?: ?string, day: string, note?: ?string, way?: ?string, form_key: string}  $data  with a key that was used already the accrual of that key comes back, whatever else has been changed: whoever corrects a number does not want both
     *     way: see way(), as it was when the page was opened
     */
    public function byHand(Deal $deal, User $user, array $data): Accrual
    {
        if ($deal->machine_id !== null && isset($data['quantity'])) {
            // The time of a machine is written day by day: whoever goes back to the form and writes another day means that one, too.
            $data['form_key'] = Labour::key(Arr::only($data, ['form_key', 'day']));
        }

        return Labour::change($deal->project, function () use ($deal, $user, $data) {
            if ($known = Accrual::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $deal->refresh()->load('rates');
            if (($data['way'] ?? self::way($deal)) !== self::way($deal)) {
                $this->refuse('project', 'Siz yazarkən haqqın necə hesablandığı dəyişib. Aşağıda yoxlayın və yenidən yazın.');
            }
            $day = Carbon::parse($data['day']);
            $isCounted = in_array($deal->kind, Deal::COUNTED, true);
            match (true) {
                (! $isCounted || $deal->isOwn()) && ($why = self::obstacle($deal, null)) !== null => $this->refuse('project', $why),
                $day->isAfter(today()) => $this->refuse('day', 'Bu gün hələ gəlməyib. İşin görüldüyü günü yazın.'),
                ! $deal->isInForce($day) => $this->refuse('day', $deal->machine_id === null ? "Razılaşma bu gün qüvvədə deyil: {$deal->days()}." : 'Texnika bu gün ərazidə olmayıb: gəlib '.$deal->came().($deal->gone() === null ? '.' : ", gedib {$deal->gone()}.")),
                default => null,
            };
            $quantity = $isCounted ? BigDecimal::of($data['quantity']) : null;
            if ($isCounted && ($room = self::room($deal)) !== null && $quantity->isGreaterThan($room->free)) {
                $this->refuse('quantity', self::tooMuch($room));
            }
            if ($isCounted && $deal->machine_id !== null && ($why = MachineTime::refusal($deal, $day, $quantity)) !== null) {
                $this->refuse('quantity', $why);
            }

            return $this->enter($deal, $user, $day, ['quantity' => $quantity === null ? null : (string) $quantity, ...$this->sum($quantity ?? BigDecimal::one(), $deal->priceOn($day)), 'note' => $data['note'] ?? null, 'form_key' => $data['form_key']], isAccepted: $deal->isCompared());
        });
    }

    /** What a page asks for by these terms. Eight hours are neither eight trips nor the whole sum. */
    public static function way(Deal $deal): string
    {
        return trim("{$deal->kind} {$deal->unit}");
    }

    /** "Bitib". Whoever marks a stage does not confirm it, except the director. Each stage counts once. */
    public function finishStage(DealStage $stage, User $user, string $key): Accrual
    {
        $deal = $stage->deal;

        return Labour::change($deal->project, function () use ($deal, $stage, $user, $key) {
            $known = Accrual::firstWhere('form_key', $key) ?? Accrual::live()->firstWhere('stage_id', $stage->id);
            if ($known !== null) {
                return $known;
            }
            $stage = $stage->fresh() ?? $this->refuse('project', "Razılaşma dəyişdirilib, bu mərhələ artıq yoxdur: {$stage->name}. Səhifəni yeniləyin.");
            if ($deal->refresh()->starts_on->isFuture()) {
                $this->refuse('project', "Bu razılaşma hələ başlamayıb: {$deal->days()}.");
            }
            if ($deal->ends_on?->isBefore($deal->starts_on)) {
                $this->refuse('project', 'Razılaşmanın son günü ilk günündən əvvəldir. Əvvəlcə son günü düzəldin.');
            }
            $day = $deal->ends_on === null || $deal->ends_on->isFuture() ? today() : $deal->ends_on;
            $amount = $stage->amount === null ? null : (string) $stage->amount;

            return $this->enter($deal, $user, $day, ['stage_id' => $stage->id, 'price' => $amount, 'amount' => $amount, 'form_key' => $key]);
        });
    }

    /** @param bool $isAccepted it is work that the reports have accepted, so the manager needs nobody else for it */
    private function enter(Deal $deal, User $user, Carbon $day, array $data, bool $isAccepted = false): Accrual
    {
        $accrual = new Accrual([...$data, 'project_id' => $deal->project_id, 'deal_id' => $deal->id, 'from_on' => $day, 'to_on' => $day, 'posted_on' => $day, 'status' => 'waiting', 'user_id' => $user->id]);
        if ($user->isDirector() || $isAccepted && $user->approvesReports()) {
            $accrual->forceFill(['status' => 'confirmed', 'decided_by' => $user->id, 'decided_at' => now()]);
        }
        $accrual->save();
        // What was refused before is written anew. The time of a machine is written day by day, and another day says nothing about this one.
        $refused = Accrual::where('deal_id', $deal->id)->where('stage_id', $accrual->stage_id)->where('status', 'refused')
            ->when($deal->machine_id !== null && $accrual->quantity !== null, fn ($same) => $same->where('from_on', '>=', $day->format('Y-m-d'))->where('from_on', '<', day_after($day->format('Y-m-d'))));
        Notices::settle($refused->pluck('id')->map(fn (int $id) => "accrual:{$id}")->all(), 'accrual_back');
        $deal->loadMissing(Deal::NAMED);
        journal("{$accrual->title()} yazıldı: {$deal->said()}".match (true) {
            $accrual->stage_id !== null => ", mərhələ “{$accrual->stage->name}”",
            $accrual->quantity !== null => ', '.qty($accrual->quantity)." {$deal->unit}",
            default => '',
        }.($accrual->status === 'waiting' ? ', təsdiq gözləyir' : ''), $deal->project);

        return $accrual;
    }

    /**
     * Whether this person may decide it at all, see Accrual::canBeDecidedBy(), is asked before.
     *
     * @param  ?string  $version  see version(): somebody may have written another price since the page was opened
     */
    public function decide(Accrual $accrual, User $user, bool $isConfirmed, ?string $reason = null, ?string $version = null): void
    {
        $this->waiting($accrual, function () use ($accrual, $user, $isConfirmed, $reason, $version) {
            if ($version !== null && self::version($accrual) !== $version) {
                $this->refuse('project', 'Siz baxarkən bu hesablama dəyişib. Yoxlayın və yenidən basın.');
            }
            if (! $isConfirmed && blank($reason)) {
                $this->refuse('reason', 'Səbəbi yazın.');
            }
            $accrual->forceFill(['status' => $isConfirmed ? 'confirmed' : 'refused', 'decided_by' => $user->id, 'decided_at' => now(), 'decide_reason' => $isConfirmed ? null : $reason])->save();
            journal("{$accrual->title()} ".($isConfirmed ? 'təsdiqləndi' : 'rədd edildi').": {$accrual->deal->said()}".($isConfirmed ? '' : ". Səbəb: {$reason}"), $accrual->project);
            if (! $isConfirmed) {
                // Not why: whoever refuses it writes what it should have been, and its author may not see sums.
                $accrual->loadMissing(['user', 'stage']);
                Notices::tell('accrual_back', "accrual:{$accrual->id}", $accrual->project, [$accrual->user], "{$accrual->deal->said()}, {$accrual->about()}. Səbəbi hesablamanın səhifəsində yazılıb");
            }
        });
    }

    /** Its author takes it back while nobody has decided. */
    public function withdraw(Accrual $accrual): void
    {
        $this->waiting($accrual, function () use ($accrual) {
            $accrual->forceFill(['status' => 'withdrawn'])->save();
            journal("{$accrual->title()} geri götürüldü: {$accrual->deal->said()}", $accrual->project);
        });
    }

    private function waiting(Accrual $accrual, callable $work): void
    {
        Labour::change($accrual->project, function () use ($accrual, $work) {
            if ($accrual->refresh()->status !== 'waiting') {
                $this->refuse('project', "{$accrual->title()}: artıq “".Accrual::STATUSES[$accrual->status].'” vəziyyətindədir.');
            }
            $accrual->load(array_map(fn (string $name) => "deal.{$name}", Deal::NAMED));
            $work();
        });
    }

    /** What was confirmed, by whatever way it came. The volume is free again, the days of a wage can be marked again, and what was paid for it becomes an advance. */
    public function cancel(Accrual $accrual, User $user, string $reason): void
    {
        Labour::change($accrual->project, function () use ($accrual, $user, $reason) {
            if ($accrual->refresh()->status !== 'confirmed') {
                $this->refuse('project', "{$accrual->title()}: “".Accrual::STATUSES[$accrual->status].'” vəziyyətindədir, onu ləğv etmək olmaz.');
            }
            self::end(DB::table('accruals')->where('id', $accrual->id), $reason, $user);
            DB::table('attendances')->where('accrual_id', $accrual->id)->update(['accrual_id' => null]);
            $accrual->load(array_map(fn (string $name) => "deal.{$name}", Deal::NAMED));
            journal("{$accrual->title()} ləğv edildi: {$accrual->deal->said()}. Səbəb: {$reason}", $accrual->project);
            $accrual->refresh();
        });
    }

    /**
     * "Öz işçilərimiz görüb": this much of the accepted work was done by people on salary, so nobody waits for a pay for it.
     *
     * @param  callable(): void  $unchanged  refuses if somebody has changed the terms in the meantime. The second press comes here, too
     */
    public function settle(Deal $deal, BigDecimal $quantity, callable $unchanged): void
    {
        Labour::change($deal->project, function () use ($deal, $quantity, $unchanged) {
            $deal->refresh();
            $unchanged();
            if (! $deal->isCompared()) {
                $this->refuse('project', 'Bu razılaşma hesabatlarla tutuşdurulmur.');
            }
            $room = self::room($deal);
            if ($quantity->isGreaterThan($room->free)) {
                $this->refuse('quantity', $room->text);
            }
            $deal->update(['settled_quantity' => (string) decimal($deal->settled_quantity)->plus($quantity)]);
            journal("{$deal->loadMissing(Deal::NAMED)->said()}: ".qty($quantity)." {$deal->unit} öz işçilərimiz görüb", $deal->project);
        });
    }

    /** A mark of what an accrual is worth and how it is divided. Whoever confirms it or divides it anew has seen this. */
    public static function version(Accrual $accrual): string
    {
        return seen([$accrual->status, $accrual->amount, $accrual->shares()->get(['estimate_line_id', 'site_id', 'amount'])->toArray()]);
    }

    /** How the pay of these terms was divided the last time: whoever divides the next one finds it in the boxes. @return Collection<int, AccrualShare> */
    public static function former(Accrual $accrual): Collection
    {
        $last = AccrualShare::whereNull('replaced_at')->whereIn('accrual_id', Accrual::live()->where('deal_id', $accrual->deal_id)->whereKeyNot($accrual->id)->select('id'))->max('accrual_id');

        return $last === null ? collect() : AccrualShare::with(['line.site', 'site'])->where('accrual_id', $last)->whereNull('replaced_at')->orderBy('id')->get()->toBase();
    }

    /** Why a pay cannot be divided, in words; null if it can. */
    public static function undividable(Accrual $accrual): ?string
    {
        return match (true) {
            ! $accrual->isLive() => "{$accrual->title()}: “".Accrual::STATUSES[$accrual->status].'” vəziyyətindədir, onu bölmək olmaz.',
            $accrual->deal->estimate_line_id !== null => "Bu hesablama bütövlükdə bir işə aiddir: {$accrual->deal->work()}.",
            $accrual->amount === null => 'Məbləğ hələ məlum deyil. Əvvəlcə qiyməti yazın.',
            default => null,
        };
    }

    /**
     * Which works and buildings a pay belongs to. Nobody has to say it, and what is left stands as not divided. The same again writes nothing.
     *
     * @param  array<int|string, array{estimate_line_id?: ?int, site_id?: ?int, amount: string}>  $rows  by the row of the form; without a line it is the building
     * @param  string  $version  see version()
     */
    public function divide(Accrual $accrual, User $user, array $rows, string $version): void
    {
        Labour::change($accrual->project, function () use ($accrual, $user, $rows, $version) {
            $accrual->refresh()->load(array_map(fn (string $name) => "deal.{$name}", Deal::NAMED));
            $say = fn (array|AccrualShare $row) => [$row['estimate_line_id'] ?? null, ($row['estimate_line_id'] ?? null) === null ? $row['site_id'] ?? null : null, (string) BigDecimal::of($row['amount'])->toScale(2)];
            if (array_map($say, array_values($rows)) === $accrual->shares()->get()->map($say)->all()) {
                return;
            }
            if (self::version($accrual) !== $version) {
                $this->refuse('project', 'Siz yazarkən başqa əməkdaş bu hesablamanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.');
            }
            if ($why = self::undividable($accrual)) {
                $this->refuse('project', $why);
            }
            $this->mustBeOurs($accrual, $rows);
            [$sum, $amount] = [Debts::sum(array_column($rows, 'amount')), BigDecimal::of($accrual->amount)];
            if ($sum->isGreaterThan($amount)) {
                $this->refuse('rows', 'Cəmi '.azn($sum).' AZN bölünüb, hesablama isə '.azn($amount).' AZN-dir. '.azn($sum->minus($amount)).' AZN azaldın.');
            }
            $accrual->shares()->update(['replaced_at' => now()]);
            foreach ($rows as $row) {
                [$line, $site, $part] = $say($row);
                $accrual->shares()->create(['estimate_line_id' => $line, 'site_id' => $site, 'amount' => $part, 'user_id' => $user->id]);
            }
            journal("{$accrual->title()} smeta sətirlərinə bölündü: {$accrual->deal->said()}", $accrual->project);
        });
    }

    /** Lines and buildings of this very project, and none of them twice. */
    private function mustBeOurs(Accrual $accrual, array $rows): void
    {
        $lines = EstimateLine::whereIntegerInRaw('id', array_filter(array_column($rows, 'estimate_line_id')))->whereIn('estimate_id', $accrual->project->estimates()->select('id'))->pluck('id')->flip();
        $sites = $accrual->project->sites()->pluck('id')->flip();
        $met = [];
        foreach ($rows as $key => $row) {
            [$line, $site] = [$row['estimate_line_id'] ?? null, $row['site_id'] ?? null];
            $place = $line === null ? "site{$site}" : "line{$line}";
            if ($line === null ? ! isset($sites[$site ?? 0]) : ! isset($lines[$line])) {
                $this->refuse("rows.{$key}", 'Smeta sətrini və ya binanı seçin.');
            }
            if (isset($met[$place])) {
                $this->refuse("rows.{$key}", 'Bu sətir artıq yuxarıda var. Məbləği orada yazın.');
            }
            $met[$place] = true;
        }
    }

    /**
     * What a new price means for what was accrued from that day on. What waits for a price or for a decision is still open. What was confirmed with another price is wrong now.
     *
     * @param  Collection<int, \App\Models\DealRate>  $rates  the prices as they will be, the first day first
     * @return array{Collection<int, Accrual>, Collection<int, Accrual>} the open ones, and the wrong ones
     */
    public static function touched(Deal $deal, Carbon $from, Collection $rates): array
    {
        return $deal->accruals()->live()->where('to_on', '>=', $from->format('Y-m-d'))->whereNull('stage_id')->reorder('id')->get()
            ->filter(fn (Accrual $accrual) => $accrual->price === null || ! BigDecimal::of($accrual->price)->isEqualTo(self::priceOf($rates, $accrual->to_on) ?? -1))
            ->partition(fn (Accrual $accrual) => $accrual->amount === null || $accrual->status === 'waiting')->map->values()->all();
    }

    private static function priceOf(Collection $rates, Carbon $day): ?string
    {
        return $rates->last(fn ($rate) => $rate->starts_on->lessThanOrEqualTo($day))?->price;
    }

    /**
     * What is open gets the price. What was confirmed with another one is cancelled and written anew, all in one operation.
     *
     * @param  Collection<int, Accrual>  $open  see touched()
     * @param  Collection<int, Accrual>  $wrong
     */
    public static function reprice(Collection $open, Collection $wrong, Collection $rates, User $user): void
    {
        // Of a whole sum there is no quantity: it is worth its price.
        $worth = fn (Accrual $accrual) => self::sum(BigDecimal::of($accrual->quantity ?? 1), ($price = self::priceOf($rates, $accrual->to_on)) === null ? null : BigDecimal::of($price));
        rewrite('accruals', $open->map(fn (Accrual $accrual) => [...$accrual->getAttributes(), ...$worth($accrual), ...self::pricedNow($accrual), 'updated_at' => now()->format('Y-m-d H:i:s')])->values()->all());
        // Whoever has divided it did so with the former sum. The parts are never more than the whole, so then it has to be divided again.
        $parts = $open->isEmpty() ? collect() : AccrualShare::whereNull('replaced_at')->whereIntegerInRaw('accrual_id', $open->modelKeys())->toBase()->get(['accrual_id', 'amount'])->groupBy('accrual_id');
        $tooMuch = $parts->isEmpty() ? collect() : $open->filter(fn (Accrual $accrual) => $parts->has($accrual->id) && Debts::sum($parts[$accrual->id]->map(fn (object $part) => decimal($part->amount)))->isGreaterThan($worth($accrual)['amount'] ?? 0));
        if ($tooMuch->isNotEmpty()) {
            AccrualShare::whereNull('replaced_at')->whereIntegerInRaw('accrual_id', $tooMuch->pluck('id'))->update(['replaced_at' => now()]);
        }
        self::end(DB::table('accruals')->whereIntegerInRaw('id', $wrong->modelKeys()), self::REPRICED, $user);
        self::write($wrong->map(fn (Accrual $accrual) => [
            ...array_diff_key($accrual->getAttributes(), ['id' => 1, 'form_key' => 1, 'created_at' => 1, 'updated_at' => 1]), ...$worth($accrual), 'posted_on' => today()->format('Y-m-d 00:00:00'),
            'user_id' => $user->id, 'decided_by' => $user->id, 'decided_at' => now(),
        ])->values()->all());
    }

    /** The day on which its sum became known: until then it has taken nothing from the invoice that it shares with others, see Wages::deductions(). @return array{priced_on: ?string} */
    public static function pricedNow(Accrual $accrual): array
    {
        return ['priced_on' => $accrual->amount === null ? today()->format('Y-m-d 00:00:00') : $accrual->getAttributes()['priced_on']];
    }

    /** @return array{price: ?string, amount: ?string} nothing is known without a price, and that is not zero */
    private static function worth(BigDecimal $quantity, ?BigDecimal $price): array
    {
        $amount = $price === null ? null : $quantity->multipliedBy($price)->toScale(2, RoundingMode::HalfUp);

        return $amount === null || $amount->isGreaterThanOrEqualTo(self::MOST) ? ['price' => null, 'amount' => null] : ['price' => (string) $price, 'amount' => (string) $amount];
    }

    /** The same where somebody has just typed one of the two and can put it right. */
    private static function sum(BigDecimal $quantity, ?BigDecimal $price): array
    {
        $worth = self::worth($quantity, $price);
        if ($price !== null && $worth['amount'] === null) {
            throw ValidationException::withMessages(['project' => self::TOO_MUCH]);
        }

        return $worth;
    }

    private static function end(Builder $accruals, string $reason, User $user): void
    {
        $accruals->whereIn('status', Accrual::LIVE)->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 300), 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'updated_at' => now()]);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function write(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $some) {
            DB::table('accruals')->insert(array_map(fn (array $row) => [...$row, 'created_at' => now(), 'updated_at' => now()], $some));
        }
    }

    private function refuse(string $field, string $text): never
    {
        throw ValidationException::withMessages([$field => $text]);
    }
}
