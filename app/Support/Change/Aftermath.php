<?php

namespace App\Support\Change;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\Deal;
use App\Models\DealRate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\ScheduleTask;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Schedule\Schedule;
use App\Support\Supply\Items;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Supply\Surplus;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Yoxlayın": what does not follow a request by itself once it is in force, and still stands as it was before. Counted from today whenever its page is opened, so a row goes as soon as somebody has put it right.
 * A row is only shown to whoever may open the page that it leads to.
 */
class Aftermath
{
    /** So many of one kind are shown. The others come up as these are put right. */
    public const ROWS = 20;

    private readonly Change $change;

    private readonly Project $project;

    /** @var Collection<int, ChangeLine> without those that only change a price: nothing else depends on that */
    private readonly Collection $rows;

    /** @var array<int, EstimateLine> what the request has changed, as it is today, by id */
    private readonly array $lines;

    private function __construct(private readonly ChangeCheck $check, private readonly User $user)
    {
        [$this->change, $this->project] = [$check->change, $check->change->project];
        $this->rows = $check->sums->rows->where('what', '!=', 'price')->values();
        $this->lines = $this->rows->mapWithKeys(fn (ChangeLine $row) => [$row->estimate_line_id => $row->estimateLine])->all();
    }

    /**
     * A new kind is one more line here and a method below. None of them may ask the database for one row after the other.
     *
     * @return Collection<string, object{total: int, rows: Collection<int, object{title: string, hint: string, url: string}>}> by the name of the kind, only what there is
     */
    public static function of(ChangeCheck $check, User $user): Collection
    {
        if ($check->change->status !== 'approved' || $check->change->project->isClosed()) {
            return collect();
        }
        $after = new self($check, $user);

        return collect([
            'Sifarişçinin təsdiqi' => $user->seesApprovals() ? $after->approvals() : [],
            'İş qrafiki' => $user->seesSchedule() ? $after->works() : [],
            'Ustalarla razılaşmalar' => $user->seesWorkers() ? $after->masters() : [],
            'Artıq qalan material' => $user->seesStock() ? $after->surplus() : [],
            'Təchizatçıya sifarişlər' => $user->seesPurchases() ? $after->orders() : [],
            'Material sifarişləri' => $user->seesRequests() ? $after->requests() : [],
            'Anbarda ayrılan material' => $user->reservesStock() ? $after->reserves() : [],
            'Binalar arası köçürmələr' => $user->seesStock() ? $after->transfers() : [],
            'Cizgilər' => $user->checksDrawings() ? $after->drawings() : [],
            'Layihənin müddəti' => $user->editsProjects() ? $after->term() : [],
        ])->filter()->map(fn (array $rows) => (object) ['total' => count($rows), 'rows' => collect($rows)->take(self::ROWS)->map(fn (array $row) => (object) array_combine(['title', 'hint', 'url'], $row))]);
    }

    private static function called(EstimateLine|ExtraMaterial $item): string
    {
        return "{$item->code()} {$item->name}";
    }

    /**
     * @param  Collection<int, ApprovalItem>  $rows
     * @param  Collection<string, EstimateLine|ExtraMaterial>  $items  what these rows are about today: a change of the contract may have given a part of it a line of its own
     * @return array{BigDecimal, BigDecimal} how much the customer was asked about, and how much of it the estimate has now
     */
    private static function volumes(Collection $rows, Collection $items): array
    {
        [$asked, $needed] = [BigDecimal::zero(), $items->whereInstanceOf(EstimateLine::class)->reduce(fn (BigDecimal $sum, EstimateLine $line) => $sum->plus($line->plan()), BigDecimal::zero())];
        foreach ($rows as $row) {
            $asked = $asked->plus($row->quantity);
            $item = $items->get($row->ref());
            // Nobody has said how much is needed of what is not in the estimate.
            if ($item instanceof ExtraMaterial && $item->line_id === null) {
                $needed = $needed->plus($row->quantity);
            }
        }

        return [$asked, $needed];
    }

    /** Only what the customer has agreed to is bought: so much of it, and nothing that they were not asked about. */
    private function approvals(): array
    {
        $toBuy = [];
        foreach ($this->check->heaps() as $heap) {
            foreach ($heap->need->toBuy()?->isPositive() ? $heap->items : [] as $item) {
                $toBuy[$item->ref()] = true;
            }
        }
        $lines = collect($this->lines)->filter(fn (EstimateLine $line) => $line->kind !== 'work' && ($line->isRemoved() || isset($toBuy[$line->ref()])));
        $clearance = Clearance::in($this->project, $lines);
        $lines = $lines->filter($clearance->isNeeded(...));
        if ($lines->isEmpty()) {
            return [];
        }
        $agreed = $lines->map($clearance->inForce(...))->filter()->unique('id')->values();
        // The last question matters as long as it is not answered, and also what was said to it.
        $newer = $lines->map($clearance->newer(...))->filter()->unique('id')->values();
        [$use, $asked] = [Clearance::usage($this->project, $agreed), ApprovalItem::whereIntegerInRaw('approval_id', $newer->pluck('id'))->get()->toBase()];
        $counted = array_map(fn (object $one) => $one->rows, $use) + $asked->groupBy('approval_id')->all();
        $places = array_map(fn (object $one) => $one->refs, $use) + ($asked->isEmpty() ? [] : Clearance::meant($this->project, $asked));
        $items = Items::many($this->project, collect($places)->flatten()->unique()->values()->all())->toBase()->keyBy(fn (EstimateLine|ExtraMaterial $item) => $item->ref());
        $open = Approval::visibleTo($this->user)->whereIntegerInRaw('id', [...$agreed->pluck('id'), ...$newer->pluck('id')])->pluck('id')->flip();
        $new = $this->rows->filter(fn (ChangeLine $row) => $row->isNew())->pluck('estimate_line_id')->flip();

        $found = [];
        foreach ($lines as $id => $line) {
            [$inForce, $last, $state] = [$clearance->inForce($line), $clearance->newer($line), Clearance::STATES[$clearance->state($line)]];
            $asks = $last !== null && ($last->isInside() || $last->isWaiting());
            $by = ($inForce ?? $last)?->id;
            [$has, $needs] = self::volumes($counted[$by] ?? collect(), $items->only($places[$by] ?? []));
            $why = match (true) {
                $line->isRemoved() => $asks ? 'Mövqe smetadan çıxıb, təsdiq sorğusu isə hələ açıqdır. '.Clearance::STATES[$clearance->stateOfMore($line)] : null,
                $inForce !== null => $needs->isGreaterThan($has) ? "Sifarişçi cəmi {$this->amount($has, $line)} təsdiq edib, indi {$this->amount($needs, $line)} lazımdır. Yeni versiya".($last === null ? ' lazımdır' : ': '.Text::lower(Clearance::STATES[$clearance->stateOfMore($line)])) : null,
                $asks && $needs->isGreaterThan($has) => "Sorğuda cəmi {$this->amount($has, $line)} yazılıb, indi {$this->amount($needs, $line)} lazımdır. {$state}",
                $new->has($id) => "Yeni mövqedir, sifarişçi onu hələ təsdiq etməyib. {$state}",
                default => null,
            };
            $question = collect([$last, $inForce])->filter()->first(fn (Approval $one) => $open->has($one->id));
            $url = match (true) {
                $question !== null => route('approvals.show', $question->id),
                $inForce === null && $last === null && $this->user->editsApprovals() => route('approvals.create', [$this->project->id, 'movqe' => $line->ref()]),
                default => null,
            };
            if ($why !== null && $url !== null) {
                // One question may be about several lines, and it is put right once.
                $found[$url][] = [self::called($line), "{$why}.", $url];
            }
        }

        return array_values(array_map(fn (array $same) => [$same[0][0].(count($same) > 1 ? ' və daha '.(count($same) - 1) : ''), $same[0][1], $same[0][2]], $found));
    }

    private function amount(BigDecimal $quantity, EstimateLine|ExtraMaterial $item): string
    {
        return qty($quantity)." {$item->unit}";
    }

    /** What has no work in the schedule yet, or a work that was left as it was. The works of what has left the estimate are gone by themselves, and as long as nobody has written a schedule there is nothing to put right in it. */
    private function works(): array
    {
        $tasks = ScheduleTask::present()->where('project_id', $this->project->id)->whereIntegerInRaw('estimate_line_id', array_keys($this->lines))->orderBy('id')->get()->toBase();
        if ($tasks->isEmpty() && ScheduleTask::present()->where('project_id', $this->project->id)->doesntExist()) {
            return [];
        }
        [$planned, $tasks] = [Schedule::distribute($tasks), $tasks->reject(fn (ScheduleTask $task) => $task->is_leaving)->groupBy('estimate_line_id')];
        $new = $this->rows->filter(fn (ChangeLine $row) => $row->isNew())->keyBy('estimate_line_id');
        // What is done needs no days any more.
        [$done, $more, $found] = [ChangeCheck::done($this->project, array_keys($this->lines)), $this->check->sums->volumes(), []];
        foreach ($this->lines as $id => $line) {
            [$has, $plan, $row] = [$planned[$id] ?? BigDecimal::zero(), $line->plan(), $new->get($id)];
            $lacks = $plan->isGreaterThan(BigDecimal::max($has, $done[$id] ?? 0));
            if ($has->isGreaterThan($plan) || $lacks && $has->isPositive() && $more[$id]->isPositive()) {
                $found[] = [self::called($line), "Qrafikdə {$this->amount($has, $line)} iş var, smetada isə {$this->amount($plan, $line)}.", route('schedule.show', $tasks[$id]->first()->id)];
            } elseif ($lacks && $has->isZero() && $row && $this->user->editsSchedule()) {
                // A line without a work before the request was left out by somebody on purpose. Nobody has thought about a new one yet.
                $isTaken = $row->fromLine && ($more[$row->from_line_id] ?? BigDecimal::zero())->isNegative() && isset($planned[$row->from_line_id]);
                $found[] = [self::called($line), "Qrafikdə yoxdur: {$this->amount($plan, $line)}.".($isTaken ? " Bu həcm {$row->fromLine->code()} mövqeyinin işindən çıxıb." : ''), route('schedule.create', [$this->project->id, 'movqe' => $line->ref()])];
            }
        }

        return $found;
    }

    /**
     * What was agreed with the masters about a line. Terms for a volume speak of so much of it, and terms go on although the line is gone, or a part of the work has another code now.
     * What cannot be compared, another unit or one sum for all of it, is named until somebody has written something there. Whoever is paid for whatever is accepted needs nothing.
     */
    private function masters(): array
    {
        $deals = Deal::with([...Deal::NAMED, 'rates'])->where('project_id', $this->project->id)->whereIntegerInRaw('estimate_line_id', array_keys($this->lines))->orderBy('id')->get()->toBase();
        [$known, $more, $decided, $found] = [$deals->pluck('estimate_line_id')->flip(), $this->check->sums->volumes(), $this->change->decided_at, []];
        // Those who share a job share its volume, too.
        foreach ($deals->groupBy(fn (Deal $deal) => $deal->job_id ?? "d{$deal->id}") as $all) {
            $its = $all->reject(fn (Deal $deal) => $deal->hasEnded())->values();
            if ($its->isEmpty()) {
                continue;
            }
            [$line, $said] = [$this->lines[$its[0]->estimate_line_id], []];
            [$plan, $agreed] = [$line->plan(), $its->reduce(fn (BigDecimal $sum, Deal $deal) => $sum->plus($deal->quantity ?? 0), BigDecimal::zero())];
            $was = $plan->minus($more[$line->id]);
            if ($line->isRemoved()) {
                $said[] = 'Mövqe smetadan çıxıb, razılaşma isə davam edir.';
            } elseif ($its[0]->isCompared() && $its->count() === $all->count()) {
                // Less than the whole line was agreed with them before, and the rest is done by others: more of it is theirs as well.
                if (! $its->contains('quantity', null) && ($agreed->isGreaterThan($plan) || $agreed->isLessThan($plan) && $agreed->isGreaterThanOrEqualTo($was))) {
                    $said[] = ($its->count() > 1 ? 'Razılaşmalarda cəmi ' : 'Razılaşmada ')."{$this->amount($agreed, $line)} yazılıb, smetada isə indi {$this->amount($plan, $line)} var.";
                }
            } elseif (! $all->contains(fn (Deal $deal) => $deal->updated_at->isAfter($decided) || $deal->rates->contains(fn (DealRate $rate) => $rate->created_at->isAfter($decided)))) {
                $said[] = "Smetada həcm dəyişib: {$this->amount($was, $line)} → {$this->amount($plan, $line)}. Razılaşma əvvəlki kimi qalıb.";
            }
            foreach ($this->rows as $row) {
                if ($row->isNew() && $row->from_line_id === $line->id && ! $known->has($row->estimate_line_id) && ! $row->estimateLine->isRemoved()) {
                    $said[] = "İşin qalanı {$row->estimateLine->code()} mövqeyinə keçib, onun üçün razılaşma yazılmayıb.";
                }
            }
            if ($said) {
                $found[] = [$its->map(fn (Deal $deal) => $deal->performer->name)->unique()->implode(', ').", {$its[0]->work()}", implode(' ', $said), route('deals.show', $its[0]->id)];
            }
        }

        return $found;
    }

    private function surplus(): array
    {
        $worth = fn (object $one) => match (true) {
            $one->own->isZero() => ', hamısını sifarişçi gətirib',
            ! $this->user->seesCosts() || $one->money === null => '',
            $one->own->isLessThan($one->quantity) => ", şirkətin payı ən çoxu {$this->amount($one->own, $one->item)}, alış qiyməti ilə ".azn($one->money).' AZN',
            default => ', alış qiyməti ilə '.azn($one->money).' AZN',
        };

        return array_map(fn (object $one) => [self::called($one->item), $this->amount($one->quantity, $one->item).' artıqdır'.$worth($one), route('stock.item', [$this->project->id, $one->item->ref()])], $this->check->surplus());
    }

    /** What a supplier still has to bring of it. */
    private function orders(): array
    {
        $found = Surplus::of($this->project, collect($this->check->surplus())->map(fn (object $one) => $one->item)->whereInstanceOf(EstimateLine::class)->map(fn (EstimateLine $line) => $line->id)->all());

        return PurchaseOrder::whereIntegerInRaw('id', array_keys($found))->orderByDesc('id')->get(['id', 'number'])->map(fn (PurchaseOrder $order) => [$order->title(), implode('; ', array_column($found[$order->id], 'said')), route('orders.show', $order->id)])->all();
    }

    /** @return list<object> those of ChangeCheck::heaps() of which less is needed now, and what was bought outside the estimate: there it may have been more */
    private function smaller(): array
    {
        return array_values(array_filter($this->check->heaps(), fn (object $heap) => $heap->more->isNegative() || $heap->row));
    }

    /** @return list<string> every code that this material lies under */
    private static function codes(object $heap): array
    {
        return array_values(array_unique([...array_map(fn (EstimateLine|ExtraMaterial $item) => $item->ref(), $heap->items), ...array_map(strval(...), array_keys($heap->need->others))]));
    }

    /** What is asked for and nobody has ordered yet, although there will be enough without it. What was asked for last is the easiest to call off. */
    private function requests(): array
    {
        $heaps = array_filter($this->smaller(), fn (object $heap) => $heap->need->asked()->isPositive() && $heap->need->covered()->isGreaterThan($heap->need->total() ?? 0));
        $asked = Supply::asking($this->project->id, array_merge(...array_map(self::codes(...), array_values($heaps))))->filter(fn (object $row) => $row->left->isPositive())->sortByDesc('id')->groupBy(Supply::ref(...));
        $said = [];
        foreach ($heaps as $heap) {
            $rest = $heap->need->covered()->minus($heap->need->total() ?? 0);
            foreach (collect(self::codes($heap))->flatMap(fn (string $ref) => $asked[$ref] ?? [])->sortByDesc('id') as $row) {
                $part = BigDecimal::min($rest, $row->left);
                if ($part->isPositive()) {
                    [$rest, $said[$row->id]] = [$rest->minus($part), Surplus::said($heap->items[0], $part, $heap->need)];
                }
            }
        }
        $lines = $said ? MaterialRequestLine::with('request')->whereIntegerInRaw('id', array_keys($said))->get()->sortByDesc('request_id')->groupBy('request_id') : collect();

        return $lines->map(fn (Collection $its) => [$its[0]->request->title(), $its->map(fn (MaterialRequestLine $line) => $said[$line->id])->implode('; '), route('requests.show', $its[0]->request_id)])->values()->all();
    }

    /**
     * What is kept in the store for somebody, if all of that is more than is needed now. Which of the buildings needs less the system does not know:
     * what people have put aside for them is named as long as nobody has decided about it once more.
     */
    private function reserves(): array
    {
        $owners = [];
        foreach ($this->smaller() as $heap) {
            foreach (self::codes($heap) as $ref) {
                $owners[$ref] = $heap;
            }
        }
        $refs = array_map(strval(...), array_keys($owners));
        $kept = $refs ? array_filter(Kept::of($this->project->id, Supply::amounts($this->project->id, $refs)), fn (Kept $one) => $one->total()->isPositive()) : [];
        if ($kept === []) {
            return [];
        }
        $decided = Supply::only(DB::table('stock_reserves')->where('project_id', $this->project->id)->where('is_claim', false)->whereNull('movement_id')->whereNull('request_line_id'), 'stock_reserves', array_map(strval(...), array_keys($kept)))
            ->groupBy('estimate_line_id', 'extra_material_id')->get(['estimate_line_id', 'extra_material_id', DB::raw('max(created_at) as last')])->mapWithKeys(fn (object $row) => [Supply::ref($row) => $row->last]);

        return Items::many($this->project, array_keys($kept))->map(function (EstimateLine|ExtraMaterial $item) use ($owners, $kept, $decided) {
            [$heap, $isShared, $last] = [$owners[$ref = $item->ref()], $this->project->shares($item), $decided->get($item->ref())];
            $all = array_reduce(self::codes($heap), fn (BigDecimal $sum, string $code) => $sum->plus(isset($kept[$code]) ? $kept[$code]->total() : 0), BigDecimal::zero());
            if (! $all->isGreaterThan($heap->need->left() ?? 0) && ! ($isShared && $last !== null && $last <= $this->change->decided_at->format('Y-m-d H:i:s'))) {
                return null;
            }

            return [
                self::called($item), Str::ucfirst($kept[$ref]->inWords($isShared, $item->unit, $this->project)).". İndi cəmi {$this->amount($heap->need->total() ?? BigDecimal::zero(), $item)} lazımdır.",
                route($isShared ? 'stock.reserve' : 'stock.item', [$this->project->id, $ref]),
            ];
        })->filter()->values()->all();
    }

    /** Between two buildings, as long as nobody has decided about it: one of them may not need it any more, or may need it itself. */
    private function transfers(): array
    {
        $lines = [];
        foreach ($this->check->heaps() as $heap) {
            foreach ($heap->more->isZero() ? [] : $heap->items as $item) {
                $lines[$item->id] = [$item, $heap->need];
            }
        }
        $transfers = Transfer::where('project_id', $this->project->id)->where('status', 'waiting')->where(fn (Builder $query) => $query->whereIntegerInRaw('estimate_line_id', array_keys($lines))->orWhereIntegerInRaw('to_line_id', array_keys($lines)))
            ->with(Transfer::PLACES)->orderByDesc('number')->get()->toBase();

        return $transfers->map(function (Transfer $transfer) use ($lines) {
            [$line, $need] = $lines[$transfer->to_line_id] ?? $lines[$transfer->estimate_line_id];
            $why = $line->isRemoved() ? "{$line->code()} smetadan çıxıb." : "{$line->code()}: indi cəmi {$this->amount($need->total(), $line)} lazımdır.";

            return [$transfer->goods(), "{$transfer->title()} təsdiq gözləyir. {$why}", route('transfers.show', $transfer->id)];
        })->all();
    }

    /** The drawings say how much of it there is, and the estimate says something else now. Parts at another price are one volume there. */
    private function drawings(): array
    {
        $mains = DrawingCheck::kin($this->project)[1];
        $more = [];
        foreach ($this->check->sums->volumes() as $id => $volume) {
            $more[$mains[$id] ?? $id] = $volume->plus($more[$mains[$id] ?? $id] ?? 0);
        }
        // A new line takes the volume of its name by itself, but not one of two that are called the same.
        $names = $this->rows->filter(fn (ChangeLine $row) => $row->isNew() && ! $row->estimateLine->isRemoved())->flatMap(fn (ChangeLine $row) => array_map(fn (string $name) => "{$name}\n".Text::plain($row->unit), EstimateLine::calls($row->estimateLine)))->flip();
        $gaps = DrawingCheck::of($this->project)?->open() ?? collect();

        return $gaps->filter(fn (Gap $gap) => $gap->isOutside() ? $gap->kind === 'missing' && $names->hasAny($gap->names()) : ! ($more[$gap->line->id] ?? BigDecimal::zero())->isZero())
            ->map(fn (Gap $gap) => [$gap->title(), $gap->isOutside() ? 'Smetaya bu adla yeni mövqe daxil olub. Cizgidəki iş odursa, açılan səhifədə həmin mövqeni seçin.' : $gap->summary(), route('gaps.show', [$this->project->id, $gap->ref])])->values()->all();
    }

    /** The contract moves the last day of the project only if it was the same day. */
    private function term(): array
    {
        [$ends, $signed] = [$this->project->ends_on, $this->project->contract->endsOn()];
        if ($this->change->days === 0 || $ends === null || $ends->isSameDay($signed)) {
            return [];
        }

        return [["Layihənin son günü {$ends->format('d.m.Y')}", "Müqavilə indi {$signed->format('d.m.Y')} tarixində bitir, layihənin son günü isə dəyişməyib.", route('projects.edit', $this->project->id)]];
    }
}
