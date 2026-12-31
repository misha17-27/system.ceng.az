<?php

namespace App\Support\Approval;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalRule;
use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which positions the customer has to agree to before they are bought, and how far that has come.
 * What the customer has agreed to last is in force. A newer question, whatever is said to it, does not take that agreement away.
 * The rest of a line at another price is the same material: whatever was asked and said about the line counts for it too, until the customer is asked about it alone. See ChangeLine::origins().
 */
class Clearance
{
    /** "free" stands for what nobody has to ask the customer about, "cancelled" for what the customer has answered to and that answer was taken back. */
    public const STATES = ['none' => 'Sorğu göndərilməyib', 'cancelled' => 'Sorğu ləğv edilib', 'draft' => 'Sorğu hazırlanır', 'sent' => 'Cavab gözlənilir', 'refused' => 'Rədd edilib', 'changes' => 'Düzəliş tələb olunur', 'approved' => 'Təsdiqlənib', 'used' => 'Təsdiqlənən miqdar çatmır, yeni versiya lazımdır'];

    /** In a closed project nobody prepares a question or waits for an answer any more. */
    private const OVER = ['draft' => 'Sorğu göndərilməyib', 'sent' => 'Cavab verilməyib', 'changes' => 'Düzəliş istənilib', 'used' => 'Təsdiqlənən miqdar çatmayıb'];

    /** The classes of their marks on a page. */
    public const TONES = ['none' => 'preparing', 'cancelled' => 'preparing', 'draft' => 'preparing', 'sent' => 'preparing', 'refused' => 'loss', 'changes' => 'loss', 'approved' => 'active', 'used' => 'loss'];

    private const REFUSALS = [
        'none' => 'Bunu almaq üçün əvvəlcə sifarişçinin təsdiqi lazımdır.',
        'cancelled' => 'Təsdiq sorğusu ləğv edilib. Bunu almaq üçün yeni sorğu lazımdır.',
        'draft' => 'Təsdiq sorğusu hələ sifarişçiyə göndərilməyib.',
        'sent' => 'Sifarişçi hələ cavab verməyib.',
        'refused' => 'Sifarişçi bu məhsulu rədd edib. Başqa məhsulla yeni versiya hazırlayın.',
        'changes' => 'Sifarişçi düzəliş istəyib. Yeni versiya hazırlayın.',
    ];

    /** @var array<int, string> by the line the position that it goes on with */
    private array $origins = [];

    /** @var array<int, array{whole: bool, sections: array<string, true>, refs: array<string, true>}> by project */
    private array $rules = [];

    /** @var array<int, ?string> the sections of the lines that the materials outside the estimate belong to */
    private array $sections = [];

    /** @var array<string, true> by position: what is bought for a work that the customer wants to agree to */
    private array $ofWorks = [];

    /** @var array<string, int> by position: the agreement by which it may be bought now */
    private array $inForce = [];

    /** @var array<string, object{approval_id: int, status: string}> by position: the last question, if it is newer than the agreement in force */
    private array $newer = [];

    /** @var ?Collection<int, Approval> all of those with their products, once somebody asks for more than the state */
    private ?Collection $approvals = null;

    /** @var array<string, true> by position: the customer has been asked about it, so it is not bought before the answer */
    private array $asked = [];

    /** @var Collection<int, int> */
    private readonly Collection $projectIds;

    /**
     * @param  iterable<int>  $projectIds
     * @param  iterable<EstimateLine|ExtraMaterial>  $items  what will be asked about
     */
    public function __construct(iterable $projectIds, iterable $items)
    {
        $this->projectIds = collect($projectIds)->unique()->values();
        $items = collect($items);
        if ($items->isEmpty()) {
            return;
        }
        $this->origins = ChangeLine::origins($this->projectIds);
        $rules = ApprovalRule::leftJoin('estimate_lines', 'estimate_lines.id', '=', 'approval_rules.estimate_line_id')->whereIntegerInRaw('project_id', $this->projectIds)->get(['approval_rules.*', 'kind'])->toBase();
        foreach ($rules->groupBy('project_id') as $id => $its) {
            $this->rules[$id] = [
                'whole' => $its->contains(fn (ApprovalRule $rule) => $rule->isWhole()),
                'sections' => $its->pluck('section')->filter()->mapWithKeys(fn (string $section) => [$section => true])->all(),
                'refs' => $its->filter(fn (ApprovalRule $rule) => $rule->isOfPosition())->mapWithKeys(fn (ApprovalRule $rule) => [Supply::ref($rule) => true])->all(),
            ];
        }
        $extras = $items->whereInstanceOf(ExtraMaterial::class)->whereNotNull('parent_line_id');
        if ($rules->whereNotNull('section')->isNotEmpty() && $extras->isNotEmpty()) {
            $this->sections = DB::table('estimate_lines')->whereIntegerInRaw('id', $extras->pluck('parent_line_id')->unique())->pluck('section', 'id')->all();
        }
        $this->readWorks($rules->where('kind', 'work')->pluck('estimate_line_id'), $extras);
        $this->readApprovals($items->map(fn (EstimateLine|ExtraMaterial $item) => $item->ref())->unique()->values()->all());
    }

    /** @return list<string> this position and those that it goes on with, the closest first */
    private static function way(array $origins, string $ref): array
    {
        for ($way = [$ref]; isset($origins[$ref]); $way[] = $ref) {
            $ref = $origins[$ref];
        }

        return $way;
    }

    /**
     * @param  list<string>  $refs
     * @return list<string> these positions and all that go on with them
     */
    private static function withHeirs(array $origins, array $refs): array
    {
        $heirs = array_filter(array_map(strval(...), array_keys($origins)), fn (string $ref) => array_intersect(self::way($origins, $ref), $refs));

        return array_values(array_unique([...$refs, ...$heirs]));
    }

    /**
     * Which question each of these positions goes by: its own, or that of what it goes on with.
     *
     * @param  list<string>  $refs
     * @param  array<int|string, int>  $own  the question about this very position
     * @return array<int, list<string>> by question
     */
    private static function share(array $origins, array $refs, array $own): array
    {
        $shares = [];
        foreach ($refs as $ref) {
            foreach (self::way($origins, $ref) as $one) {
                if (isset($own[$one])) {
                    $shares[$own[$one]][] = $ref;
                    break;
                }
            }
        }

        return $shares;
    }

    /** @param iterable<EstimateLine|ExtraMaterial> $items */
    public static function in(Project $project, iterable $items): self
    {
        return new self([$project->id], $items);
    }

    /** @param Collection<int, MaterialRequestLine> $lines with their requests, perhaps of many projects */
    public static function ofRequests(Collection $lines): self
    {
        return new self($lines->map(fn (MaterialRequestLine $line) => $line->request->project_id), $lines->map(fn (MaterialRequestLine $line) => $line->item()));
    }

    /**
     * What stands in open requests and has to be agreed to, while nobody has begun to ask the customer.
     *
     * @return Collection<int, object{line: MaterialRequestLine, state: string}> one line for each position, the first needed first
     */
    public static function lacking(Project $project): Collection
    {
        // Without a rule only an answer that was taken back leaves something to ask for.
        if (ApprovalRule::where('project_id', $project->id)->doesntExist() && Approval::where('project_id', $project->id)->where('status', 'cancelled')->whereNotNull('answer')->doesntExist()) {
            return collect();
        }
        $lines = MaterialRequestLine::with(['request', ...MaterialRequestLine::ITEM])->whereNotIn('status', ['cancelled', 'done'])
            ->whereIn('request_id', MaterialRequest::where('project_id', $project->id)->whereIn('status', MaterialRequest::OPEN)->select('id'))->orderBy('needed_on')->orderBy('id')->get()->toBase()
            ->unique(fn (MaterialRequestLine $line) => $line->ref());
        $clearance = self::in($project, $lines->map(fn (MaterialRequestLine $line) => $line->item()));

        return $lines->map(fn (MaterialRequestLine $line) => (object) ['line' => $line, 'state' => $clearance->state($line->item())])->filter(fn (object $row) => in_array($row->state, ['none', 'cancelled'], true))->values();
    }

    /**
     * A rule about a work is about everything that is bought for it: the materials that belong to it, and those that the schedule in force names.
     *
     * @param  Collection<int, int>  $works
     * @param  Collection<int, ExtraMaterial>  $extras  with something that they belong to
     */
    private function readWorks(Collection $works, Collection $extras): void
    {
        if ($works->isEmpty()) {
            return;
        }
        $works = array_map(intval(...), self::withHeirs($this->origins, $works->map(strval(...))->all()));
        $this->ofWorks = DB::table('schedule_materials')->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')->whereIntegerInRaw('schedule_tasks.estimate_line_id', $works)->whereNull('schedule_tasks.removed_in')->whereNotNull('schedule_tasks.quantity')
            ->get(['schedule_materials.estimate_line_id', 'schedule_materials.extra_material_id'])->mapWithKeys(fn (object $row) => [Supply::ref($row) => true])->all();
        foreach ($extras->whereIn('parent_line_id', $works) as $extra) {
            $this->ofWorks[$extra->ref()] = true;
        }
    }

    /** @param list<string> $refs */
    private function readApprovals(array $refs): void
    {
        $ways = array_map(fn (string $ref) => self::way($this->origins, $ref), $refs);
        $rows = DB::table('approval_items')->join('approvals', 'approvals.id', '=', 'approval_items.approval_id')->whereIntegerInRaw(aside('project_id'), $this->projectIds)
            ->tap(fn (Builder $query) => Supply::only($query, 'approval_items', array_values(array_unique(array_merge(...$ways)))))
            ->orderByRaw('case when answer is null then 0 else 1 end')->orderByDesc('decided_at')->orderByDesc('approval_id')->get(['approval_id', 'estimate_line_id', 'extra_material_id', 'status', 'answer'])->groupBy(Supply::ref(...));
        foreach ($ways as $way) {
            // What was said about it alone goes before what was said about the line that it goes on with.
            foreach (array_merge(...array_map(fn (string $one) => $rows->get($one, collect())->all(), $way)) as $question) {
                $ref = $way[0];
                // Whatever the customer has once said about it, from then on it is not bought without them. A question that was taken back before the answer asks for nothing.
                if ($question->answer !== null || $question->status === 'sent') {
                    $this->asked[$ref] = true;
                }
                if ($question->answer === 'approved') {
                    // Everything before the last agreement is over, even if that agreement has been cancelled.
                    if ($question->status === 'approved') {
                        $this->inForce[$ref] = $question->approval_id;
                    }
                    break;
                }
                if ($question->status !== 'cancelled') {
                    $this->newer[$ref] ??= $question;
                }
            }
        }
    }

    private function approval(?int $id): ?Approval
    {
        return $id === null ? null : ($this->approvals ??= Approval::with('options')->whereIntegerInRaw('id', collect($this->newer)->pluck('approval_id')->concat($this->inForce)->unique())->get()->toBase()->keyBy('id'))->get($id);
    }

    /** One of the rules says that the customer has to agree to it. */
    public function isRuled(EstimateLine|ExtraMaterial $item): bool
    {
        if (! $this->rules) {
            return false;
        }
        $isLine = $item instanceof EstimateLine;
        $rules = $this->rules[$this->projectIds->count() === 1 ? $this->projectIds[0] : ($isLine ? $item->estimate->project_id : $item->project_id)] ?? null;
        $section = $isLine ? $item->section : $this->sections[$item->parent_line_id ?? 0] ?? null;

        return $rules && ($rules['whole'] || isset($rules['sections'][$section ?? '']) || array_filter(self::way($this->origins, $item->ref()), fn (string $ref) => isset($rules['refs'][$ref]) || isset($this->ofWorks[$ref])));
    }

    public function isNeeded(EstimateLine|ExtraMaterial $item): bool
    {
        return isset($this->asked[$item->ref()]) || $this->isRuled($item);
    }

    public function state(EstimateLine|ExtraMaterial $item): string
    {
        $ref = $item->ref();

        return match (true) {
            ! $this->isNeeded($item) => 'free',
            isset($this->inForce[$ref]) => 'approved',
            default => $this->stateOfNewer($ref) ?? (isset($this->asked[$ref]) ? 'cancelled' : 'none'),
        };
    }

    /** Where more of it is needed than the customer has agreed to: only another answer can lead to that. */
    public function stateOfMore(EstimateLine|ExtraMaterial $item): string
    {
        return $this->stateOfNewer($item->ref()) ?? 'used';
    }

    private function stateOfNewer(string $ref): ?string
    {
        $status = $this->newer[$ref]->status ?? null;

        return in_array($status, Approval::INSIDE, true) ? 'draft' : $status;
    }

    /** "Təsdiqlənib: Kafel, Marazzi X-200", "Cavab gözlənilir, son tarix 12.01.2027" */
    public function text(EstimateLine|ExtraMaterial $item, bool $isOver = false): string
    {
        $state = $this->state($item);
        if ($isOver && isset(self::OVER[$state])) {
            return self::OVER[$state];
        }

        return self::STATES[$state].match ($state) {
            'approved' => ": {$this->inForce($item)->name()}",
            'sent' => ", son tarix {$this->newer($item)->decide_by->format('d.m.Y')}",
            default => '',
        };
    }

    public function inForce(EstimateLine|ExtraMaterial $item): ?Approval
    {
        return $this->approval($this->inForce[$item->ref()] ?? null);
    }

    /** What the goods have to be: what was agreed to when they were ordered, or, without an order, what is agreed to now. Nobody is asked about what was ordered before the customer wanted to agree to it. */
    public function ofReceipt(ReceiptLine $line): ?Approval
    {
        return $line->orderLine ? $line->orderLine->approval : $this->inForce($line->item());
    }

    /** It has come without an order, although the customer has to agree to it and has not. */
    public function lacksFor(ReceiptLine $line): bool
    {
        return $line->order_line_id === null && $this->isNeeded($line->item()) && ! $this->inForce($line->item());
    }

    /** The question that has not led to an agreement, or not yet. */
    public function newer(EstimateLine|ExtraMaterial $item): ?Approval
    {
        return $this->approval($this->newer[$item->ref()]->approval_id ?? null);
    }

    /** Where to go on with it: for what may be bought it is the agreement, and for everything else the last question. */
    public function questionId(EstimateLine|ExtraMaterial $item, string $state): ?int
    {
        [$inForce, $newer] = [$this->inForce[$item->ref()] ?? null, $this->newer[$item->ref()]->approval_id ?? null];

        return $state === 'approved' ? $inForce : $newer ?? $inForce;
    }

    /**
     * All positions that the customer has agreed to together with these.
     *
     * @param  iterable<EstimateLine|ExtraMaterial>  $items
     * @return list<string>
     */
    public function alongside(iterable $items): array
    {
        $ids = collect($items)->map(fn (EstimateLine|ExtraMaterial $item) => $this->inForce[$item->ref()] ?? null)->filter()->unique();

        return $ids->isEmpty() ? [] : self::withHeirs($this->origins, DB::table('approval_items')->whereIntegerInRaw('approval_id', $ids)->get(['estimate_line_id', 'extra_material_id'])->map(Supply::ref(...))->unique()->values()->all());
    }

    /** Where this position stands now: the last question about it. */
    public function question(EstimateLine|ExtraMaterial $item): ?Approval
    {
        return $this->newer($item) ?? $this->inForce($item);
    }

    /**
     * What stands in the way of an order. Only what was agreed to is bought: this product, not more of it, and not dearer than it was agreed.
     *
     * @param  Collection<int, MaterialRequestLine>  $wanted  by id
     * @param  array<int, array{quantity: string, price: ?string, former: bool, agreed?: ?int}>  $lines  by request line. "agreed": the agreement that stood on the page, 0 if there was none
     * @param  bool  $priced  whether the agreed price may be named, see User::seesAgreedPrices()
     * @return array<string, string> by the field of the form
     */
    public function objections(Project $project, Collection $wanted, array $lines, bool $priced): array
    {
        $problems = $ordered = [];
        foreach ($wanted as $id => $need) {
            $state = $this->state($item = $need->item());
            if ($state === 'free') {
                continue;
            }
            if (! $approval = $this->inForce($item)) {
                $problems["lines.{$id}.approval"] = self::REFUSALS[$state];

                continue;
            }
            if (($lines[$id]['agreed'] ?? $approval->id) !== $approval->id) {
                $problems["lines.{$id}.approval"] = "Bu səhifə açıq ikən sifarişçi cavab verib. İndi təsdiqlənmiş məhsul: {$approval->name()}. Onu alırsınızsa, yenidən “Sifariş ver” düyməsini basın.";
            }
            $ordered[$approval->id] = ($ordered[$approval->id] ?? BigDecimal::zero())->plus($lines[$id]['quantity']);
            [$agreed, $price] = [$approval->product()->price, $lines[$id]['price']];
            if ($agreed !== null && ($price === null || BigDecimal::of($price)->isGreaterThan($agreed))) {
                $problems["lines.{$id}.price"] = ($priced ? "Sifarişçi ilə 1 {$item->unit} üçün ".price($agreed).' AZN razılaşdırılıb. ' : '').match (true) {
                    $price === null => $priced ? 'Qiyməti yazın.' : 'Bu materialın qiyməti sifarişçi ilə razılaşdırılıb. Alış qiymətini yazın.',
                    $priced => 'Daha baha almaq üçün təsdiqin yeni versiyası lazımdır.',
                    default => 'Bu qiymət sifarişçi ilə razılaşdırılandan bahadır. Layihə rəhbəri ilə danışın: təsdiqin yeni versiyası lazımdır.',
                };
            }
            if ($this->newer($item)?->isWaiting() && ! $lines[$id]['former']) {
                $problems["lines.{$id}.former"] = 'Sifarişçiyə yeni versiya göndərilib, cavab hələ yoxdur. Əvvəl təsdiqlənmiş məhsulu alırsınızsa, bunu qeyd edin.';
            }
        }
        foreach (self::usage($project, collect(array_keys($ordered))->map($this->approval(...)), $this->origins) as $id => $use) {
            if ($use->left->isGreaterThanOrEqualTo($ordered[$id])) {
                continue;
            }
            $together = $wanted->filter(fn (MaterialRequestLine $need) => ($this->inForce[$need->ref()] ?? null) === $id);
            foreach ($together as $line => $need) {
                $unit = $need->item()->unit;
                $problems["lines.{$line}.quantity"] = 'Sifarişçi cəmi '.qty($use->agreed)." {$unit} təsdiqləyib, ondan ".qty(BigDecimal::max($use->left, 0))." {$unit} qalıb."
                    .($together->count() > 1 ? ' Bu sifarişdə cəmi '.qty($ordered[$id])." {$unit} yazılıb." : '').' Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.';
            }
        }

        return $problems;
    }

    /**
     * How much may still be bought of what is agreed to for these positions.
     *
     * @param  ?iterable<EstimateLine|ExtraMaterial>  $items  null for all
     * @return array<int, BigDecimal> by approval
     */
    public function left(Project $project, ?iterable $items = null): array
    {
        $inForce = $items === null ? collect($this->inForce) : collect($items)->map(fn (EstimateLine|ExtraMaterial $item) => $this->inForce[$item->ref()] ?? null)->filter();

        return array_map(fn (object $use) => BigDecimal::max($use->left, 0), self::usage($project, $inForce->unique()->values()->map($this->approval(...)), $this->origins));
    }

    /**
     * What an open question is about: its positions, and what goes on with them since a change of the contract and has no question of its own.
     *
     * @param  Collection<int, ApprovalItem>  $rows  of one or more questions
     * @return array<int, list<string>> by question
     */
    public static function meant(Project $project, Collection $rows): array
    {
        $origins = ChangeLine::origins([$project->id]);
        $own = $rows->mapWithKeys(fn (ApprovalItem $row) => [$row->ref() => $row->approval_id])->all();
        $refs = self::withHeirs($origins, $asked = array_map(strval(...), array_keys($own)));
        if ($heirs = array_values(array_diff($refs, $asked))) {
            $own += DB::table('approval_items')->whereIn('approval_id', Approval::living()->where('project_id', $project->id)->select('id'))->tap(fn (Builder $query) => Supply::only($query, 'approval_items', $heirs))
                ->get(['approval_id', 'estimate_line_id', 'extra_material_id'])->mapWithKeys(fn (object $row) => [Supply::ref($row) => $row->approval_id])->all();
        }

        return array_intersect_key(self::share($origins, $refs, $own), $rows->groupBy('approval_id')->all());
    }

    /** What has been bought for the places of this question or is on its way there already, whatever it is. The customer has to know: only the rest will be the product in question. */
    public static function already(Approval $approval): BigDecimal
    {
        $refs = $approval->items->map(fn (ApprovalItem $row) => $row->ref())->all();

        return collect([Supply::bought($approval->project_id, $refs), Supply::onWay($approval->project_id, $refs)])->flatten(1)->reduce(fn (BigDecimal $sum, BigDecimal $some) => $sum->plus($some), BigDecimal::zero());
    }

    /** The customer has agreed to it, and later to something else for every one of its places. */
    public static function isReplaced(Approval $approval): bool
    {
        return $approval->status === 'approved' && self::usage($approval->project, collect([$approval]))[$approval->id]->agreed->isZero();
    }

    /**
     * How much of what was agreed to is bought and is on the way. All positions of one agreement are counted together,
     * but not those that the customer has agreed to something else for since then.
     *
     * @param  Collection<int, Approval>  $approvals  of this project
     * @param  ?array<int, string>  $origins  see ChangeLine::origins(), if they have been read already
     * @return array<int, object{agreed: BigDecimal, bought: BigDecimal, coming: BigDecimal, left: BigDecimal, rows: Collection<int, ApprovalItem>, refs: list<string>}> by approval. "rows": the positions that count, "refs": the same and what goes on with them
     */
    public static function usage(Project $project, Collection $approvals, ?array $origins = null): array
    {
        if ($approvals->isEmpty()) {
            return [];
        }
        $origins ??= ChangeLine::origins([$project->id]);
        $rows = ApprovalItem::whereIntegerInRaw('approval_id', $approvals->pluck('id'))->get()->toBase();
        $refs = self::withHeirs($origins, $rows->map(fn (ApprovalItem $row) => $row->ref())->unique()->values()->all());
        $last = DB::table('approval_items')->join('approvals', 'approvals.id', '=', 'approval_items.approval_id')->where(aside('project_id'), $project->id)->where('answer', 'approved')
            ->tap(fn (Builder $query) => Supply::only($query, 'approval_items', $refs))
            ->orderBy('decided_at')->orderBy('approval_id')->get(['approval_id', 'estimate_line_id', 'extra_material_id'])->mapWithKeys(fn (object $row) => [Supply::ref($row) => $row->approval_id]);
        $rows = $rows->filter(fn (ApprovalItem $row) => $last->get($row->ref()) === $row->approval_id)->groupBy('approval_id');
        $places = array_intersect_key(self::share($origins, $refs, $last->all()), $rows->all());
        [$bought, $coming] = [Supply::bought($project->id, $refs = array_merge(...array_values($places))), Supply::onWay($project->id, $refs)];
        $use = [];
        foreach ($approvals as $approval) {
            $sum = fn (array $of) => array_reduce($places[$approval->id] ?? [], fn (BigDecimal $sum, string $ref) => $sum->plus($of[$ref] ?? 0), BigDecimal::zero());
            [$its, $came, $comes] = [$rows->get($approval->id, collect()), $sum($bought), $sum($coming)];
            $agreed = $its->reduce(fn (BigDecimal $sum, ApprovalItem $row) => $sum->plus($row->quantity), BigDecimal::zero());
            $use[$approval->id] = (object) ['agreed' => $agreed, 'bought' => $came, 'coming' => $comes, 'left' => $agreed->minus($came)->minus($comes), 'rows' => $its, 'refs' => $places[$approval->id] ?? []];
        }

        return $use;
    }
}
