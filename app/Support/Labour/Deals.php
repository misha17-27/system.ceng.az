<?php

namespace App\Support\Labour;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\DealRate;
use App\Models\DealStage;
use App\Models\EstimateLine;
use App\Models\MoneyOperation;
use App\Models\Performer;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Support\Money\Debts;
use App\Support\Supply\Items;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The terms of masters, crews and contractors in a project: what each of them does, how he is paid, how much and until when. */
class Deals
{
    /** The answer that this is no work somebody else has terms for, see jobs(). */
    public const OTHER = 'other';

    /** Said beside the tick that takes the marks of somebody back who had left before them. */
    public const TAKES = 'Bəli, son gündən sonra işləməyib. Həmin günlərin qeydləri silinsin';

    public function __construct(private readonly Performers $performers) {}

    /**
     * The terms, and the card of whoever is new along with them. Somebody who was written at the gate has terms already that nobody has filled in: they get what is written here, from the day he came.
     *
     * @param  array{whom: array, kind: string, starts_on: string, site_id?: ?int, responsible_id: ?int, title?: ?string, estimate_line_id?: ?int, unit?: ?string, quantity?: ?string, settled_quantity?: ?string,
     *     month_rule?: ?string, job?: ?string, price?: ?string, stages?: array<int, array{name: string, amount?: ?string}>, form_key: string}  $data  whom: see Performers::take(); job: the number of the job he shares, or "other"; price: only of somebody who may write it
     */
    public function create(Project $project, User $user, array $data): Deal
    {
        $data['form_key'] = Labour::key($data);

        return Labour::change($project, function () use ($project, $user, $data) {
            if ($known = Deal::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $performer = $this->performers->take($user, $data['whom']);
            $gate = Deal::whereNull('kind')->where('project_id', $project->id)->where('performer_id', $performer->id)->whereNull('ends_on')->orderByDesc('id')->first();
            $deal = $gate ? clone $gate : new Deal(['project_id' => $project->id, 'user_id' => $user->id, 'starts_on' => $data['starts_on']]);
            $deal->setRelation('project', $project)->fill(['form_key' => $data['form_key']]);
            $this->write($deal, $performer, $user, [...$data, 'starts_on' => min($data['starts_on'], $deal->starts_on->format('Y-m-d'))]);
            if ($gate) {
                $this->mustCover($gate);
            }
            journal("Razılaşma yazıldı: {$deal->said()}", $project);

            return $deal;
        });
    }

    /**
     * "Eyni şərtlərlə daha biri": what create() needs to write the same with somebody else. They share the job, and nobody has said yet how much of it is his; in another unit the volume is the limit, so he gets the same one.
     *
     * @param  string  $day  his first one
     */
    public static function another(Deal $deal, User $user, string $day): array
    {
        // Stages that somebody has changed since have no sums yet, and without them the price is only half of it: both are written together.
        $copies = $user->editsPrices() && ! $deal->stages->contains('amount', null);
        $price = $deal->priceOn(Carbon::parse(max($day, $deal->starts_on->format('Y-m-d'))));

        return [
            ...$deal->only(['kind', 'site_id', 'responsible_id', 'title', 'estimate_line_id', 'unit', 'month_rule']), 'starts_on' => $day, 'quantity' => $deal->isCompared() ? null : $deal->quantity, 'job' => $deal->isCompared() ? (string) $deal->job_id : null,
            'stages' => $deal->stages->map(fn (DealStage $stage) => ['name' => $stage->name, 'amount' => $copies ? $stage->amount : null])->all(), ...$copies ? ['price' => $price === null ? null : (string) $price] : [],
        ];
    }

    /**
     * As long as nothing has been counted by these terms, or nobody has filled them in, everything can be changed. Afterwards only the volume, what was paid for before, who answers for it and the last day.
     *
     * @param  callable(): void  $unchanged  refuses if someone else has changed them in the meantime
     */
    public function update(Deal $deal, User $user, array $data, callable $unchanged): void
    {
        Labour::change($deal->project, function () use ($deal, $user, $data, $unchanged) {
            $isWritten = $this->once($deal->refresh(), $unchanged, function () use ($deal, $user, $data) {
                [$former, $performer] = [clone $deal, $deal->performer];
                if (self::isFree($deal)) {
                    // Whoever has come through the gate has his marks by now, so he stays the one he is.
                    $this->write($deal, $deal->isUnknown() || ! isset($data['whom']) ? $performer : $this->performers->take($user, $data['whom']), $user, $data);
                } else {
                    $this->correct($deal, $data);
                }
                $this->mustCover($former);
            });
            if ($isWritten) {
                journal("Razılaşma dəyişdirildi: {$deal->said()}", $deal->project);
            }
        });
    }

    /**
     * Writes something into the terms, inside a transaction. If someone else has changed them since the page was opened, all of it is taken back. The second press of a button finds everything written already, and then no colleague is to blame.
     *
     * @param  callable(): void  $unchanged  refuses if the terms are not what the person saw
     * @return bool whether anything was written
     */
    public function once(Deal $deal, callable $unchanged, callable $write): bool
    {
        [$blame, $before] = [null, self::version($deal)];
        try {
            $unchanged();
        } catch (ValidationException $refusal) {
            $blame = $refusal;
        }
        try {
            $write();
        } catch (ValidationException $refusal) {
            throw $blame ?? $refusal;
        }
        $isWritten = self::version($deal->fresh()) !== $before;
        if ($blame !== null && $isWritten) {
            throw $blame;
        }

        return $isWritten;
    }

    /** Terms that were written by mistake. @param ?string $taken see marked(): the days on which he was marked go with them, but only if somebody has said so */
    public function drop(Deal $deal, callable $unchanged, ?string $taken = null): void
    {
        Labour::change($deal->project, function () use ($deal, $unchanged, $taken) {
            $deal->refresh();
            $unchanged();
            if ($deal->machine_id === null ? self::isUsed($deal) : self::isAlive($deal)) {
                $this->refuse('project', $deal->machine_id === null ? 'Bu razılaşma üzrə hesabat, hesablama və ya ödəniş var, ona görə silinmir. İş bitibsə, son gününü yazın.'
                    : 'Bu texnikanın işlədiyi vaxt, hesablama və ya sahibinə ödəniş yazılıb, ona görə silinmir. Gedibsə, “Getdi” düyməsini basın.');
            }
            $said = $deal->loadMissing(Deal::NAMED)->said();
            $marked = self::marked($deal);
            $this->mustStay($deal, $marked?->days ?? [], 'project', 'Razılaşma silinsə, onları heç kim ödəməz.');
            if ($marked !== null && $marked->mark !== $taken) {
                throw ValidationException::withMessages(['project' => "{$deal->performer->name} ".self::onDays($marked->days).' ərazidə qeyd olunub. Razılaşma səhvən yazılıbsa, aşağıda silinmə sualında bu günlərə də işarə qoyun. İşləyibsə, razılaşmanı silməyin, düzəldin.', 'taken' => $marked->mark]);
            }
            if ($deal->machine_id !== null && Machines::isTimed($deal)) {
                // A report that was corrected and a pay that was cancelled still name it. They stay as they are, and so do these terms, but there is no day any more on which it stood here.
                DB::table('report_labours')->where('deal_id', $deal->id)->whereIn('report_id', DailyReport::whereIn('status', DailyReport::OPEN)->where('project_id', $deal->project_id)->select('id'))->delete();
                $deal->update(['ends_on' => $deal->starts_on->copy()->subDay(), 'gone_time' => $deal->came_time]);
            } else {
                $this->handOver($deal);
                $deal->forceFill(['job_id' => null])->save();
                $deal->delete();
            }
            if ($deal->machine_id === null) {
                self::uncovered($deal)->delete();
            }
            journal(($deal->machine_id === null ? 'Razılaşma' : 'Texnikanın bu layihəyə gəlişi')." silindi: {$said}".($marked === null ? '' : ". Qeyd olunan günləri də silindi: {$marked->text}"), $deal->project);
        });
    }

    /**
     * The days on which he came that belong to these terms alone. If the terms go, they go, too.
     *
     * @return ?object{days: list<string>, text: string, mark: string} mark: whoever agrees has seen just these days
     */
    public static function marked(Deal $deal): ?object
    {
        return $deal->performer_id === null || $deal->machine_id !== null ? null : self::seenDays(self::uncovered($deal, isGone: true)->where('share', '>', 0));
    }

    /** Whether the terms can go: nothing was done by them, and nobody has counted on the days on which he was here. */
    public static function canGo(Deal $deal): bool
    {
        if ($deal->machine_id !== null) {
            return ! $deal->isNever() && ! self::isAlive($deal);
        }

        return ! self::isUsed($deal) && ($deal->performer_id === null || Salary::reliedOn($deal->project_id, $deal->performer_id, self::marked($deal)?->days ?? []) === []);
    }

    /** Refuses to take marks away that the salary of another project counts on. @param list<string> $days the marks that would go @param string $rest what would come of it */
    private function mustStay(Deal $deal, array $days, string $field, string $rest): void
    {
        if ($days !== [] && $kept = Salary::reliedOn($deal->project_id, $deal->performer_id, $days)) {
            $this->refuse($field, "{$deal->performer->name} ".self::onDays($kept).' burada qeyd olunub, ona görə başqa layihədə '.(count($kept) === 1 ? 'bu günün' : 'bu günlərin')." maaşı hesablanmayıb. {$rest} Qeyd səhvdirsə, əvvəlcə orada həmin ayın maaşı ləğv edilməlidir.");
        }
    }

    private static function seenDays(Query $marks): ?object
    {
        $days = $marks->orderBy('work_date')->pluck('work_date')->map(fn (string $day) => substr($day, 0, 10))->all();

        return $days === [] ? null : (object) ['days' => $days, 'text' => SalaryRows::namedAll($days), 'mark' => seen($days)];
    }

    /** "19.12.2026 tarixində" or "19, 21 dekabr günlərində". @param list<string> $days */
    private static function onDays(array $days): string
    {
        return count($days) === 1 ? Carbon::parse($days[0])->format('d.m.Y').' tarixində' : SalaryRows::namedAll($days).' günlərində';
    }

    /** Something says what was done by these terms, a draft of a report too, or he has got money in this project. */
    public static function isUsed(Deal $deal): bool
    {
        return $deal->labours()->exists() || $deal->accruals()->exists() || self::isPaid($deal);
    }

    /** The same without what was taken back: time that a correction has left out, and pay that was cancelled or refused. */
    private static function isAlive(Deal $deal): bool
    {
        return self::reported([$deal->id])->exists() || self::accrued([$deal->id])->exists() || self::isPaid($deal);
    }

    /** Somebody who rents out a machine may work here himself. What he has got is his whole debt then, and it says nothing about the machine. */
    private static function isPaid(Deal $deal): bool
    {
        return ! ($deal->machine_id !== null && Deal::stood()->where('project_id', $deal->project_id)->where('performer_id', $deal->performer_id)->whereKeyNot($deal->id)->exists())
            && MoneyOperation::where('kind', 'performer_payment')->where('performer_id', $deal->performer_id)->whereNull('reverses_id')->doesntHave('reversal')->whereHas('allocations', fn (Builder $part) => $part->where('project_id', $deal->project_id))->exists();
    }

    /** Whether everything about these terms can still be changed. */
    public static function isFree(Deal $deal): bool
    {
        return $deal->isUnknown() || ! self::isUsed($deal);
    }

    /** A mark of what somebody saw who changes something about these terms: they themselves, their prices and their stages. */
    public static function version(Deal $deal): string
    {
        return seen([$deal->getAttributes(), $deal->rates()->toBase()->get(['id', 'starts_on', 'price']), $deal->stages()->toBase()->get(), self::isFree($deal), $deal->machine_id !== null && Machines::isTimed($deal)]);
    }

    /**
     * The jobs of a line that somebody has terms for already. Whoever comes to them either shares the accepted work or does something else there.
     *
     * @return Collection<int, Collection<int, Deal>> by the number of the job
     */
    public static function jobs(int $projectId, int $lineId, ?int $exceptDeal = null): Collection
    {
        return Deal::with(Deal::NAMED)->where('project_id', $projectId)->where('estimate_line_id', $lineId)->whereNotNull('job_id')->whereKeyNot($exceptDeal)->orderBy('id')->get()->groupBy('job_id')->toBase();
    }

    /** All of it, while nothing has been counted by it. */
    private function write(Deal $deal, Performer $performer, User $user, array $data): void
    {
        [$kind, $isVolume] = [$data['kind'], $data['kind'] === 'volume'];
        // Whoever was written at the gate is known: his form does not ask who he is, so what is wrong with that is said at the top of the page.
        $whom = $deal->exists && $deal->isUnknown() ? 'project' : 'performer_id';
        if ($kind === 'month' && ! $performer->isPerson()) {
            $this->refuse($whom, "Aylıq maaş yalnız usta üçündür: {$performer->name} siyahıda “".Performer::KINDS[$performer->kind].'” kimi yazılıb.');
        }
        $line = in_array($kind, Deal::WORK, true) && isset($data['estimate_line_id']) ? $this->line($deal, (int) $data['estimate_line_id']) : null;
        if ($isVolume && $line === null) {
            $this->refuse('project', 'Əvvəlcə smetanın mövqeyini seçin.');
        }
        $unit = $isVolume ? (Text::clean($data['unit'] ?? '') ?: $line->unit) : null;
        // So much for a metre says nothing about a month.
        $isAnother = $deal->exists && ($deal->kind !== $kind || Text::plain($deal->unit) !== Text::plain($unit));
        $isMoved = $deal->estimate_line_id !== $line?->id;
        $deal->fill([
            'performer_id' => $performer->id, 'kind' => $kind, 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null, 'responsible_id' => $data['responsible_id'], 'title' => $data['title'] ?? null, 'estimate_line_id' => $line?->id,
            // A line says itself where it is. Whoever works on what belongs to no building works in the whole project.
            'site_id' => $line !== null && $line->site->code !== Site::GENERAL ? $line->site_id : $this->building($deal, $data['site_id'] ?? null),
            'unit' => $unit, 'quantity' => $isVolume ? $data['quantity'] ?? null : null, 'settled_quantity' => $isVolume ? $data['settled_quantity'] ?? '0' : '0', 'month_rule' => $kind === 'month' ? $data['month_rule'] ?? 'workdays' : null,
        ])->setRelation('performer', $performer)->setRelation('line', $line);
        $this->mustBeInOrder($deal, $isVolume && Text::plain($unit) !== Text::plain($line->unit));
        $this->mustBeOnly($deal);
        $deal->save();
        $this->putJob($deal, $line, $data['job'] ?? null, $isMoved || $isAnother);
        $this->mustShareOnce($deal, $whom);
        $this->putPrice($deal, $user, $data, $isAnother);
        $this->putStages($deal, $user, $kind === 'fixed' ? $data['stages'] ?? [] : [], $data['price'] ?? null);
    }

    /** What still changes when something has been counted by them. */
    private function correct(Deal $deal, array $data): void
    {
        $deal->fill(['responsible_id' => $data['responsible_id'], 'ends_on' => $data['ends_on'] ?? null]);
        if ($deal->kind === 'volume') {
            $deal->fill(['quantity' => $data['quantity'] ?? null, 'settled_quantity' => $data['settled_quantity'] ?? '0']);
        }
        $this->mustBeInOrder($deal, $deal->kind === 'volume' && ! $deal->isCompared());
        if ($deal->isDirty('ends_on')) {
            $this->mustBeOnly($deal);
            $this->mustShareOnce($deal, 'ends_on');
            $this->mustBeAfterWork($deal);
        }
        $deal->save();
    }

    /** The line of a volume, or of a whole sum that belongs to one. A new version of the estimate may have left it out. */
    private function line(Deal $deal, int $id): EstimateLine
    {
        return ($deal->estimate_line_id === $id ? EstimateLine::with(['site', 'estimate'])->find($id) : Items::works($deal->project, $deal->project->sites()->pluck('id')->all())->find($id))
            ?? $this->refuse('project', 'Bu mövqe artıq smetada yoxdur. Başqa mövqe seçin.');
    }

    private function building(Deal $deal, ?int $id): ?int
    {
        return $id === null ? null : $deal->project->sites()->where('code', '!=', Site::GENERAL)->whereKey($id)->value('id');
    }

    /** @param bool $isLimit the reports know nothing of this unit, so what was agreed is all there is */
    private function mustBeInOrder(Deal $deal, bool $isLimit): void
    {
        if ($deal->ends_on !== null && $deal->ends_on->isBefore($deal->starts_on)) {
            $this->refuse('ends_on', "Son gün ilk gündən əvvəl ola bilməz: {$deal->starts_on->format('d.m.Y')}.");
        }
        if ($isLimit && $deal->quantity === null) {
            $this->refuse('quantity', 'Ölçü vahidi smetadakından fərqlidir. Həcmi yazın: bundan çox hesablanmayacaq.');
        }
        // The company's own people may have done more than was agreed with him, see Accruing::settle(). Only whoever writes one of the two numbers is asked about it.
        if ($deal->quantity !== null && $deal->isDirty(['quantity', 'settled_quantity']) && BigDecimal::of($deal->settled_quantity)->isGreaterThan($deal->quantity)) {
            $this->refuse('settled_quantity', 'Əvvəl hesablaşılan həcm razılaşılan həcmdən çoxdur: '.qty($deal->quantity)." {$deal->unit}.");
        }
        if ($isLimit && $deal->exists) {
            $done = Debts::sum($deal->accruals()->live()->pluck('quantity')->filter());
            if ($done->plus($deal->settled_quantity)->isGreaterThan($deal->quantity)) {
                $this->refuse('quantity', 'Artıq '.qty($done)." {$deal->unit} hesablanıb. Həcm bundan az ola bilməz.");
            }
        }
    }

    /** One person does not get two wages for a day. In other projects his days are counted there. */
    private function mustBeOnly(Deal $deal): void
    {
        if (! in_array($deal->kind, Deal::TIME, true)) {
            return;
        }
        // Somebody may be confirming his salary in another project, and it depends on this one.
        Salary::hold([$deal->performer_id]);
        $other = self::during(Deal::whereIn('kind', Deal::TIME), $deal)->first();
        if ($other !== null) {
            $this->refuse($deal->isDirty('ends_on') && ! $deal->isDirty('starts_on') ? 'ends_on' : 'starts_on', "Bu günlərdə onun başqa razılaşması da var: {$other->kindName()}, {$other->days()}. Bir gün üçün iki haqq yazılmır: başqa gün seçin və ya əvvəlkinin son gününü yazın.");
        }
    }

    /** Other terms of the same person in the same project that have some of the same days. */
    private static function during(Builder $others, Deal $deal): Builder
    {
        return $others->where('project_id', $deal->project_id)->where('performer_id', $deal->performer_id)->whereKeyNot($deal->id)->orderBy('id')
            ->when($deal->ends_on, fn (Builder $query) => $query->where('starts_on', '<', day_after($deal->ends_on->format('Y-m-d'))))
            ->where(fn (Builder $last) => $last->whereNull('ends_on')->orWhere(fn (Builder $end) => $end->where('ends_on', '>=', $deal->starts_on->format('Y-m-d'))->whereColumn('ends_on', '>=', 'starts_on')));
    }

    /** Those who share a job have one limit, and another job on the same line has its own. In another unit there is nothing to compare. */
    private function putJob(Deal $deal, ?EstimateLine $line, ?string $answer, bool $isMoved): void
    {
        $job = null;
        if ($deal->kind === 'volume' && Text::plain($deal->unit) === Text::plain($line->unit)) {
            $others = self::jobs($deal->project_id, $line->id, $deal->id);
            $answer ??= $isMoved || $deal->job_id === null ? null : (string) $deal->job_id;
            $job = match (true) {
                $others->has((int) $answer) => (int) $answer,
                $others->isEmpty(), $answer === self::OTHER, $answer === (string) $deal->id => $deal->id,
                default => $this->refuse('job', 'Bu mövqe üzrə artıq razılaşma var. Seçin: eyni işi bölüşürlər, yoxsa bu başqa işdir?'),
            };
        }
        // Whoever goes to another line may keep the number, but those who are left there do not go with him.
        if ($isMoved || $job !== $deal->job_id || $answer === self::OTHER) {
            $this->handOver($deal);
            $deal->forceFill(['job_id' => $job])->save();
        }
    }

    /** Whoever comes back to a job has new terms for it, but not for the same days: a report would ask about him twice. */
    private function mustShareOnce(Deal $deal, string $field): void
    {
        $other = $deal->job_id === null ? null : self::during(Deal::where('job_id', $deal->job_id), $deal)->first();
        if ($other !== null) {
            $this->refuse($field, "{$deal->performer->name}: bu iş üzrə onunla artıq razılaşma var, {$other->days()}. Günlər üst-üstə düşməməlidir.");
        }
    }

    /** A job has the number of its first terms. If they go, those who share it keep it under the number of the next ones. */
    private function handOver(Deal $deal): void
    {
        $others = Deal::where('job_id', $deal->id)->whereKeyNot($deal->id);
        if ($next = (clone $others)->min('id')) {
            $others->update(['job_id' => $next]);
        }
    }

    /** The price of the first day. Whoever does not see prices leaves it as it is, unless it was the price of something else. */
    public function putPrice(Deal $deal, User $user, array $data, bool $isAnother): void
    {
        $isWritten = array_key_exists('price', $data) && $user->editsPrices();
        if ($isAnother || $isWritten && $data['price'] === null) {
            $deal->rates()->update(['replaced_at' => now()]);
        }
        $rates = $deal->rates()->get();
        $first = $rates->last(fn (DealRate $rate) => $rate->starts_on->lessThanOrEqualTo($deal->starts_on)) ?? $rates->first();
        $deal->rates()->where('starts_on', '<', $deal->starts_on->format('Y-m-d'))->whereKeyNot($first?->id)->update(['replaced_at' => now()]);
        if ($first && ! $first->starts_on->equalTo($deal->starts_on)) {
            $first->update(['starts_on' => $deal->starts_on]);
        }
        if ($isWritten && $data['price'] !== null && ! ($first && BigDecimal::of($first->price)->isEqualTo($data['price']))) {
            $this->enter($deal, $user, $deal->starts_on, BigDecimal::of($data['price']));
        }
        $deal->unsetRelation('rates');
    }

    /** A price that takes the place of another one of the same day leaves it in the history. */
    private function enter(Deal $deal, User $user, Carbon $from, BigDecimal $price, ?string $reason = null): void
    {
        $deal->rates()->where('starts_on', '>=', $from->format('Y-m-d'))->where('starts_on', '<', day_after($from->format('Y-m-d')))->update(['replaced_at' => now()]);
        DealRate::create(['deal_id' => $deal->id, 'starts_on' => $from, 'price' => (string) $price, 'reason' => $reason, 'user_id' => $user->id]);
    }

    /** @param array<int, array{name: string, amount?: ?string}> $stages by the row of the form */
    private function putStages(Deal $deal, User $user, array $stages, ?string $price): void
    {
        $former = $deal->stages()->get();
        if ($user->editsPrices()) {
            $this->mustAddUp(array_map(fn (array $stage) => $stage['amount'] ?? null, $stages), $price);
        } elseif ($former->pluck('name')->all() === array_values(array_column($stages, 'name'))) {
            return;
        }
        // Whoever does not see the sums has changed what the stages are, so somebody else has to write anew what each of them costs.
        $rows = array_values(array_map(fn (array $stage) => ['name' => $stage['name'], 'amount' => $user->editsPrices() && isset($stage['amount']) ? (string) BigDecimal::of($stage['amount'])->toScale(2) : null], $stages));
        if ($former->map(fn (DealStage $stage) => $stage->only(['name', 'amount']))->all() !== $rows) {
            $deal->stages()->delete();
            $deal->stages()->createMany(array_map(fn (array $row, int $at) => [...$row, 'position' => $at + 1], $rows, array_keys($rows)));
        }
        $deal->unsetRelation('stages');
    }

    /** All stages together are exactly the whole sum. @param array<int, ?string> $amounts by the row of the form or by the stage */
    private function mustAddUp(array $amounts, ?string $price): void
    {
        $written = array_filter($amounts, fn (?string $amount) => $amount !== null);
        if ($written === [] && ($price === null || $amounts === [])) {
            return;
        }
        $sum = Debts::sum($written);
        if ($price === null) {
            $this->refuse('price', 'Bütün işin məbləğini də yazın. Mərhələlərin cəmi: '.azn($sum).' AZN.');
        }
        if ($lacking = array_diff_key($amounts, $written)) {
            throw ValidationException::withMessages(array_combine(array_map(fn (int $row) => "lines.{$row}.amount", array_keys($lacking)), array_fill(0, count($lacking), 'Bu mərhələnin məbləğini yazın.')));
        }
        $gap = $sum->minus($price);
        if (! $gap->isZero()) {
            $this->refuse('stages', 'Mərhələlərin cəmi '.azn($sum).' AZN, bütün iş isə '.azn($price).' AZN-dir. '.azn($gap->abs()).' AZN '.($gap->isNegative() ? 'çatmır.' : 'artıqdır.'));
        }
    }

    /**
     * A price from a day on. The first one is that of the first day, a whole sum has only one, and a new salary begins with a month. What waits for a price or for a decision gets it.
     * What was confirmed with another one is cancelled and written anew, if somebody who may do that says why.
     *
     * @param  ?Carbon  $from  not asked for the first price and for a whole sum
     * @param  array<int, string>  $stages  what each stage of a whole sum costs, by stage
     * @param  callable(): void  $unchanged  refuses if someone else has changed the terms in the meantime
     * @return int how many accruals were written anew
     */
    public function price(Deal $deal, User $user, ?Carbon $from, BigDecimal $price, array $stages, ?string $reason, callable $unchanged): int
    {
        return Labour::change($deal->project, function () use ($deal, $user, $from, $price, $stages, $reason, $unchanged) {
            $wrong = 0;
            $this->once($deal->refresh(), $unchanged, function () use ($deal, $user, $from, $price, $stages, $reason, &$wrong) {
                $wrong = $this->reprice($deal, $user, $from, $price, $stages, $reason);
            });

            return $wrong;
        });
    }

    /** The same inside the transaction. */
    private function reprice(Deal $deal, User $user, ?Carbon $from, BigDecimal $price, array $stages, ?string $reason): int
    {
        if ($deal->isUnknown() || $deal->isOwn()) {
            $this->refuse('project', $deal->isOwn() ? 'Bu, öz texnikamızdır: onun üçün haqq hesablanmır.' : 'Əvvəlcə haqqın necə hesablandığını yazın.');
        }
        $rates = $deal->rates()->get();
        $from = $rates->isEmpty() || $deal->kind === 'fixed' || $from === null ? $deal->starts_on->copy() : $from;
        $this->mustBeInTerms($deal, $from);
        $isWritten = $this->putAmounts($deal, $user, $stages, $price);
        if ($deal->priceOn($from)?->isEqualTo($price)) {
            if ($isWritten) {
                journal("Mərhələlərin məbləği yazıldı: {$deal->loadMissing(Deal::NAMED)->said()}", $deal->project);
            }

            return 0;
        }
        $next = $rates->reject(fn (DealRate $rate) => $rate->starts_on->equalTo($from))->push(new DealRate(['starts_on' => $from, 'price' => (string) $price]))->sortBy(fn (DealRate $rate) => $rate->starts_on->format('Y-m-d'))->values()->toBase();
        [$open, $wrong] = Accruing::touched($deal, $from, $next);
        if ($wrong->isNotEmpty()) {
            $this->mustSayWhy($deal, $user, $wrong, $reason);
        }
        $this->enter($deal, $user, $from, $price, $reason);
        Accruing::reprice($open, $wrong, $next, $user);
        $deal->unsetRelation('rates');
        journal("Qiymət yazıldı: {$deal->loadMissing(Deal::NAMED)->said()}, {$from->format('d.m.Y')} tarixindən".($wrong->isEmpty() ? '' : ". Yenidən yazılan hesablamalar: {$wrong->count()}"), $deal->project);

        return $wrong->count();
    }

    private function mustBeInTerms(Deal $deal, Carbon $from): void
    {
        match (true) {
            $from->isBefore($deal->starts_on) => $this->refuse('from', "Razılaşma {$deal->starts_on->format('d.m.Y')} tarixində başlayır. Bundan əvvəlki günü yazmaq olmaz."),
            $deal->ends_on !== null && ! $deal->ends_on->isBefore($deal->starts_on) && $from->isAfter($deal->ends_on) => $this->refuse('from', "Razılaşmanın son günü {$deal->ends_on->format('d.m.Y')}. Bundan sonrakı günü yazmaq olmaz."),
            $deal->kind === 'month' && $from->day !== 1 && ! $from->equalTo($deal->starts_on) => $this->refuse('from', "Yeni maaş ayın birindən başlayır. Yazın: {$from->copy()->startOfMonth()->format('d.m.Y')} və ya {$from->copy()->startOfMonth()->addMonth()->format('d.m.Y')}."),
            default => null,
        };
    }

    /** What was paid for days cannot be written anew without them, and a whole sum is one number: somebody cancels it first and sees it. What was counted can. */
    private function mustSayWhy(Deal $deal, User $user, Collection $wrong, ?string $reason): void
    {
        $many = $wrong->count();
        if (! in_array($deal->kind, Deal::COUNTED, true)) {
            $this->refuse('price', ($wrong[0]->isMonth() ? 'Əvvəl '.Text::lower($wrong[0]->about()).' hesablamasını ləğv edin' : 'Əvvəlcə bu hesablamanı ləğv edin')
                .': '.Text::some($wrong->map(fn (Accrual $accrual) => "{$accrual->title()}, {$accrual->about()}")->all(), 3).'. Sonra yeni qiyməti yazın və onu yenidən hesablayın.');
        }
        if (! $user->approvesReports()) {
            $this->refuse('price', "Bu gündən sonra artıq {$many} hesablama başqa qiymətlə yazılıb. Belə qiyməti rəhbər və ya layihə rəhbəri dəyişir.");
        }
        if (blank($reason)) {
            $this->refuse('reason', "Bu gündən sonra artıq {$many} hesablama başqa qiymətlə yazılıb. Onlar ləğv ediləcək və yeni qiymətlə yenidən yazılacaq. Səbəbi yazın.");
        }
    }

    /** What each stage of a whole sum costs. One that was accrued stays, unless it was waiting for its sum. */
    private function putAmounts(Deal $deal, User $user, array $amounts, BigDecimal $price): bool
    {
        $stages = $deal->stages()->get();
        if ($stages->isEmpty()) {
            return false;
        }
        $live = Accrual::live()->whereIntegerInRaw('stage_id', $stages->modelKeys())->get()->keyBy('stage_id');
        $new = $stages->mapWithKeys(fn (DealStage $stage) => [$stage->id => $live->get($stage->id)?->amount ?? $amounts[$stage->id] ?? null]);
        $this->mustAddUp($new->all(), (string) $price);
        $changed = $stages->filter(fn (DealStage $stage) => $stage->amount === null || ! BigDecimal::of($stage->amount)->isEqualTo($new[$stage->id]));
        foreach ($changed as $stage) {
            $stage->update(['amount' => $new[$stage->id]]);
        }
        $waiting = $live->filter(fn (Accrual $accrual) => $accrual->amount === null);
        rewrite('accruals', $waiting->map(fn (Accrual $accrual) => [...$accrual->getAttributes(), 'price' => $new[$accrual->stage_id], 'amount' => $new[$accrual->stage_id], ...Accruing::pricedNow($accrual), 'updated_at' => now()->format('Y-m-d H:i:s')])->values()->all());

        return $changed->isNotEmpty();
    }

    /**
     * "İşdən çıxıb": his last day, for all his terms in this project at once. Whoever comes back gets new ones. A machine of his stays until somebody writes that it has left, too, see Machines::go().
     *
     * @return bool false if he had left before
     */
    public function leave(Performer $performer, Project $project, Carbon $day, ?string $taken = null): bool
    {
        return Labour::change($project, function () use ($performer, $project, $day, $taken) {
            Salary::hold([$performer->id]);
            $deals = fn (): Builder => Deal::ofPeople()->where('project_id', $project->id)->where('performer_id', $performer->id);
            $open = $deals()->where(fn (Builder $last) => $last->whereNull('ends_on')->orWhere('ends_on', '>=', day_after($day->format('Y-m-d'))));
            if (! (clone $open)->exists()) {
                return false;
            }
            [$last, $why] = self::lastWork($deals()->pluck('id')->all());
            if ($last !== null && $last >= day_after($day->format('Y-m-d'))) {
                $this->refuse('day', "{$performer->name} ".Carbon::parse($last)->format('d.m.Y')." tarixində {$why}. Son gün bundan əvvəl ola bilməz.");
            }
            // Nobody was paid for these days, so they may be a mistake: he went along with the others every morning.
            $marks = DB::table('attendances')->where('project_id', $project->id)->where('performer_id', $performer->id)->where('share', '>', 0)->where('work_date', '>=', day_after($day->format('Y-m-d')));
            $came = self::seenDays(clone $marks);
            $this->mustStay($deals()->first()->setRelation('performer', $performer), $came?->days ?? [], 'day', 'Son gün bundan əvvəl ola bilməz.');
            if ($came !== null && $came->mark !== $taken) {
                throw ValidationException::withMessages(['day' => "{$performer->name} ".self::onDays($came->days).' ərazidə qeyd olunub. İşləyibsə, son günü düzəldin. İşləməyibsə, aşağıda işarə qoyun.', 'taken' => $came->mark]);
            }
            $marks->delete();
            $open->update(['ends_on' => $day]);
            journal("İşdən çıxıb: {$performer->name}, son gün {$day->format('d.m.Y')}".($came === null ? '' : ". Sonrakı günlərin qeydləri silindi: {$came->text}"), $project);

            return true;
        });
    }

    /** @param list<int> $dealIds @return array{?string, string} the last day that a report or an accrual knows of, and what it knows */
    private static function lastWork(array $dealIds): array
    {
        [$report, $accrual] = [self::reported($dealIds)->max('daily_reports.work_date'), self::accrued($dealIds)->max('to_on')];

        return $report >= $accrual ? [$report, 'hesabatda işi yazılıb'] : [$accrual, 'haqqı hesablanıb'];
    }

    /** @return array{?string, ?string} the first and the last day on which something is written about these terms */
    public static function workDays(Deal $deal): array
    {
        [$report, $accrual] = [self::reported([$deal->id])->selectRaw('min(daily_reports.work_date) as first_on, max(daily_reports.work_date) as last_on')->first(), self::accrued([$deal->id])->selectRaw('min(from_on) as first_on, max(to_on) as last_on')->first()];
        $days = array_filter([$report->first_on, $report->last_on, $accrual->first_on, $accrual->last_on]);

        return $days === [] ? [null, null] : [min($days), max($days)];
    }

    /** What the reports say about these terms, those that nobody has sent yet too. @param list<int> $dealIds */
    private static function reported(array $dealIds): Query
    {
        return DB::table('report_labours')->join('daily_reports', 'daily_reports.id', '=', 'report_labours.report_id')->whereIntegerInRaw('report_labours.deal_id', $dealIds)->where('report_labours.quantity', '>', 0)
            ->whereNotExists(fn (Query $newer) => $newer->from('daily_reports as newer')->whereColumn('newer.corrects_id', 'daily_reports.id')->where('newer.status', 'approved'));
    }

    /** @param list<int> $dealIds */
    private static function accrued(array $dealIds): Query
    {
        return DB::table('accruals')->whereIntegerInRaw('deal_id', $dealIds)->whereIn('status', Accrual::LIVE);
    }

    /** Nobody's last day is before the day he worked on, and a month that was paid up to his last day does not get longer. */
    private function mustBeAfterWork(Deal $deal): void
    {
        [$last, $why] = self::lastWork([$deal->id]);
        if ($deal->ends_on !== null && $last !== null && $last >= day_after($deal->ends_on->format('Y-m-d'))) {
            $this->refuse('ends_on', Carbon::parse($last)->format('d.m.Y')." tarixində {$why}. Son gün bundan əvvəl ola bilməz.");
        }
        $paid = $deal->accruals()->live()->whereNotNull('month_days')->get()->first(fn (Accrual $accrual) => ! $accrual->to_on->isLastOfMonth() && ($deal->ends_on === null || $deal->ends_on->isAfter($accrual->to_on)));
        if ($paid) {
            $this->refuse('ends_on', 'Əvvəl '.Text::lower($paid->about())." hesablamasını ləğv edin: {$paid->title()}. O, {$paid->to_on->format('d.m.Y')} tarixinə qədər hesablanıb.");
        }
    }

    /**
     * Every day on which he came belongs to some terms of his: otherwise nobody would ever count it. What says that he did not come goes with the terms. Nobody marks at the gate who only rents out a machine.
     *
     * @param  Deal  $former  the terms as they were before
     */
    private function mustCover(Deal $former): void
    {
        if ($former->machine_id !== null) {
            return;
        }
        $free = self::uncovered($former);
        if ($came = self::seenDays((clone $free)->where('share', '>', 0))) {
            [$day, $isOne] = [Carbon::parse($came->days[0]), count($came->days) === 1];
            $this->refuse($day->isFuture() ? 'project' : $this->moved($former, $day), "{$former->performer->name} ".self::onDays($came->days).' ərazidə qeyd olunub. '.($isOne ? 'Bu gün razılaşmanın günləri arasında qalmalıdır.' : 'Bu günlər razılaşmanın günləri arasında qalmalıdır.'));
        }
        $free->delete();
    }

    /** The marks of the days of these terms that no terms of his have among them. @param bool $isGone as if these terms were not there any more */
    private static function uncovered(Deal $former, bool $isGone = false): Query
    {
        return DB::table('attendances')->where('project_id', $former->project_id)->where('performer_id', $former->performer_id)->where('work_date', '>=', $former->starts_on->format('Y-m-d'))
            ->when($former->ends_on, fn (Query $query) => $query->where('work_date', '<', day_after($former->ends_on->format('Y-m-d'))))
            ->whereNotExists(fn (Query $terms) => $terms->from('deals')->whereNull('deals.machine_id')->whereColumn('deals.project_id', 'attendances.project_id')->whereColumn('deals.performer_id', 'attendances.performer_id')->whereColumn('deals.starts_on', '<=', 'attendances.work_date')->when($isGone, fn (Query $others) => $others->where('deals.id', '!=', $former->id))
                ->where(fn (Query $last) => $last->whereNull('deals.ends_on')->orWhereColumn('deals.ends_on', '>=', 'attendances.work_date')));
    }

    /** Which box of the form has left this day out. */
    private function moved(Deal $former, Carbon $day): string
    {
        $now = Deal::find($former->id);

        return match (true) {
            $now->performer_id !== $former->performer_id => 'performer_id',
            $now->starts_on->isAfter($day) => 'starts_on',
            default => 'ends_on',
        };
    }

    /** Whether anybody has terms here that closing the project would end, or whether a machine stands here that would leave with it, see closeAll(). */
    public static function goOn(Project $project, bool $isMachine = false): bool
    {
        return self::afterToday($project)->whereNull('machine_id', not: $isMachine)->exists();
    }

    /** @return Builder<Deal> */
    private static function afterToday(Project $project): Builder
    {
        return Deal::where('project_id', $project->id)->where(fn (Builder $last) => $last->whereNull('ends_on')->orWhere('ends_on', '>=', day_after(today()->format('Y-m-d'))));
    }

    /** From the day a project is closed nobody comes and nothing is earned there any more, and its machines may stand somewhere else. It happens inside the transaction that closes it, see Projects::close(). */
    public static function closeAll(Project $project): void
    {
        Project::labourChanged();
        // Somebody may have written that it comes a little later today.
        [$day, $time] = [today()->format('Y-m-d'), now()->format('H:i')];
        self::afterToday($project)->whereNotNull('machine_id')->update(['ends_on' => today(), 'gone_time' => DB::raw("case when starts_on >= '{$day}' and came_time > '{$time}' then came_time else '{$time}' end")]);
        self::afterToday($project)->update(['ends_on' => today()]);
    }

    /** What the estimate says about the price of such work, in words, for whoever may see it. Null where it says nothing. */
    public static function planned(?string $kind, ?EstimateLine $line, User $user): ?string
    {
        return $kind === 'volume' && $user->seesCosts() && $line?->labor_price !== null ? 'Smetada bu işin qiyməti: '.price($line->labor_price)." AZN, 1 {$line->unit} üçün." : null;
    }

    /** @param object $deal one of Wages::$deals. @return ?BigDecimal how much of the volume is still ahead; null if nobody has said how much there is */
    public static function remaining(object $deal): ?BigDecimal
    {
        return $deal->kind === 'volume' && $deal->quantity !== null ? BigDecimal::max(decimal($deal->quantity)->minus(decimal($deal->settled_quantity))->minus($deal->done), 0) : null;
    }

    /** @param object $deal one of Wages::$deals. @return ?BigDecimal what he gets for all of it: what is accrued, and the rest at the price of today. Null if nobody has said how much or for how much, and for wages, which have no end */
    public static function agreed(object $deal): ?BigDecimal
    {
        if ($deal->price === null || $deal->unpriced || ! in_array($deal->kind, ['volume', 'fixed'], true) || $deal->kind === 'volume' && $deal->quantity === null) {
            return null;
        }
        if ($deal->kind === 'fixed') {
            return $deal->price->toScale(2);
        }

        return Debts::sum([$deal->accrued, $deal->waiting, self::remaining($deal)->multipliedBy($deal->price)->toScale(2, RoundingMode::HalfUp)]);
    }

    /**
     * The same for all terms of one master in one project.
     *
     * @param  list<object>  $deals  see Wages::debt()
     * @return object{sum: ?BigDecimal, isUnknown: bool} sum: null if none of them has an end; isUnknown: there is more to it, but nobody has written the price
     */
    public static function agreedOf(array $deals): object
    {
        $whole = array_filter($deals, fn (object $deal) => $deal->kind === 'fixed' || $deal->kind === 'volume' && $deal->quantity !== null);
        $known = array_filter(array_map(self::agreed(...), $whole));

        return (object) ['sum' => $known === [] ? null : Debts::sum($known), 'isUnknown' => count($known) < count($whole)];
    }

    /** @param object $deal one of Wages::$deals. @return ?BigDecimal how much more than agreed was accrued, so never more than was accrued at all. That is no mistake, but somebody should know */
    public static function beyond(object $deal): ?BigDecimal
    {
        $more = $deal->kind === 'volume' && $deal->quantity !== null ? BigDecimal::min(decimal($deal->settled_quantity)->plus($deal->done)->minus(decimal($deal->quantity)), $deal->done) : null;

        return $more?->isPositive() ? $more : null;
    }

    private function refuse(string $field, string $text): never
    {
        throw ValidationException::withMessages([$field => $text]);
    }
}
