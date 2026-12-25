<?php

namespace App\Support\Approval;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalRule;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which positions the customer has to agree to before they are bought, and how far that has come.
 * What the customer has agreed to last is in force. A newer question, whatever is said to it, does not take that agreement away.
 */
class Clearance
{
    /** "free" stands for what nobody has to ask the customer about. */
    public const STATES = ['none' => 'Sorğu göndərilməyib', 'draft' => 'Sorğu hazırlanır', 'sent' => 'Cavab gözlənilir', 'refused' => 'Rədd edilib', 'changes' => 'Düzəliş tələb olunur', 'approved' => 'Təsdiqlənib'];

    /** The classes of their marks on a page. */
    public const TONES = ['none' => 'preparing', 'draft' => 'preparing', 'sent' => 'preparing', 'refused' => 'loss', 'changes' => 'loss', 'approved' => 'active'];

    private const REFUSALS = [
        'none' => 'Bunu almaq üçün əvvəlcə sifarişçinin təsdiqi lazımdır.',
        'draft' => 'Təsdiq sorğusu hələ sifarişçiyə göndərilməyib.',
        'sent' => 'Sifarişçi hələ cavab verməyib.',
        'refused' => 'Sifarişçi bu məhsulu rədd edib. Başqa məhsulla yeni versiya hazırlayın.',
        'changes' => 'Sifarişçi düzəliş istəyib. Yeni versiya hazırlayın.',
    ];

    /** From this many positions on it is quicker to read every question of the project. */
    private const MANY = 200;

    /** @var array<int, array{whole: bool, sections: array<string, true>, refs: array<string, true>}> by project */
    private array $rules = [];

    /** @var array<int, ?string> the sections of the lines that the materials outside the estimate belong to */
    private array $sections = [];

    /** @var array<string, true> by position: what is bought for a work that the customer wants to agree to */
    private array $ofWorks = [];

    /** @var array<string, Approval> by position: what may be bought now */
    private array $inForce = [];

    /** @var array<string, Approval> by position: the last question, if it is newer than the agreement in force */
    private array $newer = [];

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
        foreach (ApprovalRule::whereIntegerInRaw('project_id', $this->projectIds)->get()->toBase()->groupBy('project_id') as $id => $rules) {
            $this->rules[$id] = [
                'whole' => $rules->contains(fn (ApprovalRule $rule) => $rule->isWhole()),
                'sections' => $rules->pluck('section')->filter()->mapWithKeys(fn (string $section) => [$section => true])->all(),
                'refs' => $rules->filter(fn (ApprovalRule $rule) => $rule->isOfPosition())->mapWithKeys(fn (ApprovalRule $rule) => [Supply::ref($rule) => true])->all(),
            ];
        }
        if ($this->rules) {
            $this->readWorks($items);
        }
        $this->readApprovals($items->map(fn (EstimateLine|ExtraMaterial $item) => $item->ref())->unique()->values()->all());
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
     * @return Collection<int, MaterialRequestLine> one line for each position, the first needed first
     */
    public static function lacking(Project $project): Collection
    {
        if (ApprovalRule::where('project_id', $project->id)->doesntExist()) {
            return collect();
        }
        $lines = MaterialRequestLine::with(['request', ...MaterialRequestLine::ITEM])->whereNotIn('status', ['cancelled', 'done'])
            ->whereIn('request_id', MaterialRequest::where('project_id', $project->id)->whereIn('status', MaterialRequest::OPEN)->select('id'))->orderBy('needed_on')->orderBy('id')->get()->toBase()
            ->unique(fn (MaterialRequestLine $line) => $line->ref());
        $clearance = self::in($project, $lines->map(fn (MaterialRequestLine $line) => $line->item()));

        return $lines->filter(fn (MaterialRequestLine $line) => $clearance->state($line->item()) === 'none')->values();
    }

    /** A rule about a work is about everything that is bought for it: the materials that belong to it, and those that the schedule names. */
    private function readWorks(Collection $items): void
    {
        $extras = $items->whereInstanceOf(ExtraMaterial::class);
        $parents = $extras->pluck('parent_line_id')->filter()->unique();
        $ruled = collect($this->rules)->flatMap(fn (array $rules) => array_keys($rules['refs']))->filter(fn (int|string $ref) => ctype_digit((string) $ref));
        if ($parents->isEmpty() && $ruled->isEmpty()) {
            return;
        }
        $known = EstimateLine::whereIntegerInRaw('id', $parents->concat($ruled)->unique())->toBase()->get(['id', 'section', 'kind'])->keyBy('id');
        $this->sections = $known->map(fn (object $line) => $line->section)->all();
        $works = $ruled->filter(fn (int|string $id) => $known[$id]->kind === 'work')->map(fn (int|string $id) => (int) $id)->all();
        if ($works) {
            $this->ofWorks = DB::table('schedule_materials')->join('schedule_tasks', 'schedule_tasks.id', '=', 'schedule_materials.task_id')->whereIntegerInRaw('schedule_tasks.estimate_line_id', $works)
                ->get(['schedule_materials.estimate_line_id', 'schedule_materials.extra_material_id'])->mapWithKeys(fn (object $row) => [Supply::ref($row) => true])->all();
            foreach ($extras->whereIn('parent_line_id', $works) as $extra) {
                $this->ofWorks[$extra->ref()] = true;
            }
        }
    }

    /** @param list<string> $refs */
    private function readApprovals(array $refs): void
    {
        $rows = ApprovalItem::whereIn('approval_id', Approval::whereIntegerInRaw('project_id', $this->projectIds)->select('id'))
            ->tap(fn ($query) => Supply::only($query->getQuery(), 'approval_items', count($refs) > self::MANY ? null : $refs))->orderByDesc('approval_id')->get()->toBase();
        if ($rows->isEmpty()) {
            return;
        }
        $approvals = Approval::with('options')->whereIntegerInRaw('id', $rows->pluck('approval_id')->unique())->get()->keyBy('id');
        foreach ($rows->groupBy(fn (ApprovalItem $row) => $row->ref()) as $ref => $questions) {
            foreach ($questions as $row) {
                $approval = $approvals[$row->approval_id];
                // Whatever the customer has once said about it, from then on it is not bought without them. A question that was taken back before the answer asks for nothing.
                if ($approval->answer !== null || $approval->isWaiting()) {
                    $this->asked[$ref] = true;
                }
                if ($approval->answer === 'approved') {
                    // Everything before the last agreement is over, even if that agreement has been cancelled.
                    if ($approval->status === 'approved') {
                        $this->inForce[$ref] = $approval;
                    }
                    break;
                }
                if ($approval->status !== 'cancelled') {
                    $this->newer[$ref] ??= $approval;
                }
            }
        }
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

        return $rules && ($rules['whole'] || isset($rules['sections'][$section ?? '']) || isset($rules['refs'][$item->ref()]) || isset($this->ofWorks[$item->ref()]));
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
            isset($this->newer[$ref]) => $this->newer[$ref]->isInside() ? 'draft' : $this->newer[$ref]->status,
            default => 'none',
        };
    }

    /** "Təsdiqlənib: Kafel, Marazzi X-200", "Cavab gözlənilir, son tarix 12.01.2027" */
    public function text(EstimateLine|ExtraMaterial $item): string
    {
        $state = $this->state($item);

        return self::STATES[$state].match ($state) {
            'approved' => ": {$this->inForce($item)->name()}",
            'sent' => ", son tarix {$this->newer($item)->decide_by->format('d.m.Y')}",
            default => '',
        };
    }

    public function inForce(EstimateLine|ExtraMaterial $item): ?Approval
    {
        return $this->inForce[$item->ref()] ?? null;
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
        return $this->newer[$item->ref()] ?? null;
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
     * @param  array<int, array{quantity: string, price: ?string, former: bool}>  $lines  by request line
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
        $approvals = collect($this->inForce)->unique('id')->whereIn('id', array_keys($ordered));
        foreach (self::usage($project, $approvals) as $id => $use) {
            if ($use->left->isGreaterThanOrEqualTo($ordered[$id])) {
                continue;
            }
            foreach ($wanted as $line => $need) {
                if ($this->inForce($need->item())?->id === $id) {
                    $unit = $need->item()->unit;
                    $problems["lines.{$line}.quantity"] = 'Sifarişçi cəmi '.qty($use->agreed)." {$unit} təsdiqləyib, ondan ".qty(BigDecimal::max($use->left, 0))." {$unit} qalıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.";
                }
            }
        }

        return $problems;
    }

    /** @return array<int, BigDecimal> how much may still be bought of what is agreed to for these positions, by approval */
    public function left(Project $project): array
    {
        return array_map(fn (object $use) => BigDecimal::max($use->left, 0), self::usage($project, collect($this->inForce)->unique('id')->values()));
    }

    /** What has been bought for the places of this question or is on its way there already, whatever it is. The customer has to know: only the rest will be the product in question. */
    public static function already(Approval $approval): BigDecimal
    {
        $refs = $approval->items->map(fn (ApprovalItem $row) => $row->ref())->all();

        return collect([Supply::bought($approval->project_id, $refs), Supply::onWay($approval->project_id, $refs)])->flatten(1)->reduce(fn (BigDecimal $sum, BigDecimal $some) => $sum->plus($some), BigDecimal::zero());
    }

    /**
     * How much of what was agreed to is bought and is on the way. All positions of one agreement are counted together,
     * but not those that the customer has agreed to something else for since then.
     *
     * @param  Collection<int, Approval>  $approvals  of this project
     * @return array<int, object{agreed: BigDecimal, bought: BigDecimal, coming: BigDecimal, left: BigDecimal}> by approval
     */
    public static function usage(Project $project, Collection $approvals): array
    {
        if ($approvals->isEmpty()) {
            return [];
        }
        $rows = ApprovalItem::whereIntegerInRaw('approval_id', $approvals->pluck('id'))->get()->toBase();
        $later = ApprovalItem::whereIn('approval_id', Approval::where('project_id', $project->id)->where('id', '>', $approvals->min('id'))->where('answer', 'approved')->select('id'))->get()->toBase()
            ->groupBy(fn (ApprovalItem $row) => $row->ref())->map(fn (Collection $rows) => $rows->max('approval_id'));
        $rows = $rows->reject(fn (ApprovalItem $row) => $later->get($row->ref(), 0) > $row->approval_id);
        $refs = $rows->map(fn (ApprovalItem $row) => $row->ref())->unique()->values()->all();
        [$bought, $coming] = [Supply::bought($project->id, $refs), Supply::onWay($project->id, $refs)];
        $use = [];
        foreach ($approvals as $approval) {
            [$agreed, $came, $comes] = array_fill(0, 3, BigDecimal::zero());
            foreach ($rows->where('approval_id', $approval->id) as $row) {
                [$agreed, $came, $comes] = [$agreed->plus($row->quantity), $came->plus($bought[$row->ref()] ?? 0), $comes->plus($coming[$row->ref()] ?? 0)];
            }
            $use[$approval->id] = (object) ['agreed' => $agreed, 'bought' => $came, 'coming' => $comes, 'left' => $agreed->minus($came)->minus($comes)];
        }

        return $use;
    }
}
