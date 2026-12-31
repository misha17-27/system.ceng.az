<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Rules\Amount;
use App\Support\Drawing\DrawingCheck;
use App\Support\Report\Progress;
use App\Support\Supply\Items;
use App\Support\Supply\Need;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Whether a request can go on, counted from the estimate, the reports, the stock and the schedule of today: what stands in the way, what has changed under it since it was counted,
 * and what material nobody needs after it. Nothing of it is stored.
 */
class ChangeCheck
{
    /** Nothing of a line would be left. */
    public const NOTHING = 'Yeni həcm sıfırdan böyük olmalıdır. Mövqe lazım deyilsə, onu smetadan çıxarın.';

    /** Something is done on a line that is to be taken out, or its material is used. */
    public const WORKED = 'Bu mövqe üzrə iş görülüb. Onu çıxarmayın, həcmini azaldın.';

    /** So many reasons are named in a refusal. The page has all of them. */
    private const SAID = 10;

    public readonly ChangeSums $sums;

    private ?ChangeDays $days = null;

    /** @var ?array{array<int, list<int>>, array<int, EstimateLine>, array<int, BigDecimal>} see families() */
    private ?array $families = null;

    /** @var ?list<object{row: ChangeLine, lines: list<int>, field: string, text: string}> see wrong() */
    private ?array $wrong = null;

    /** @var ?list<object{text: string, url: string, right: string, what: string}> see problems() */
    private ?array $problems = null;

    /** @var ?list<object{text: string, url: string, right: string, what: string}> see touched() */
    private ?array $touched = null;

    /** @var ?list<object{items: list<EstimateLine|ExtraMaterial>, need: Need, more: BigDecimal, row: ?ChangeLine}> see heaps() */
    private ?array $heaps = null;

    /** @var ?list<object{item: EstimateLine|ExtraMaterial, quantity: BigDecimal, own: BigDecimal, money: ?BigDecimal}> see surplus() */
    private ?array $surplus = null;

    public function __construct(public readonly Change $change)
    {
        $this->sums = new ChangeSums($change);
    }

    public function days(): ChangeDays
    {
        return $this->days ??= new ChangeDays($this->sums);
    }

    /**
     * What is done of these lines, with what went over the estimate. A report that waits for the manager is about work that is done as well.
     *
     * @param  array<int>  $lineIds
     * @return array<int, BigDecimal> by line, those of which nothing is done are missing
     */
    public static function done(Project $project, array $lineIds): array
    {
        if (! $lineIds) {
            return [];
        }
        $done = Progress::volumes($project->id, $lineIds);
        foreach (Progress::waiting($project->id, $lineIds) as $id => $volume) {
            $done[$id] = $volume->plus($done[$id] ?? 0);
        }

        return $done;
    }

    /**
     * How much of the material of these lines is used up. What was bought outside the estimate lies under the code of that material, even after a line has been made of it.
     *
     * @param  array<int>  $lineIds
     * @return array<int, BigDecimal> by line, those of which nothing is used are missing
     */
    public static function used(Project $project, array $lineIds): array
    {
        if (! $lineIds) {
            return [];
        }
        $lines = array_combine($lineIds, $lineIds) + ExtraMaterial::whereIntegerInRaw('line_id', $lineIds)->get(['id', 'line_id'])->mapWithKeys(fn (ExtraMaterial $extra) => [$extra->ref() => $extra->line_id])->all();
        $used = [];
        foreach (Supply::amounts($project->id, array_map(strval(...), array_keys($lines))) as $ref => $stock) {
            if ($stock->used()->isPositive()) {
                $used[$lines[$ref]] = $stock->used()->plus($used[$lines[$ref]] ?? 0);
            }
        }

        return $used;
    }

    /**
     * A line and what goes on with it at another price are one work: what is done of them is compared with all of them together.
     *
     * @return array{array<int, list<int>>, array<int, EstimateLine>, array<int, BigDecimal>} the lines that belong together, by the first of them and only those that the request is about; all these lines by id; what is done of each
     */
    private function families(): array
    {
        if ($this->families === null) {
            $families = [];
            $own = $this->sums->rows->map(fn (ChangeLine $row) => $row->estimate_line_id ?? $row->from_line_id)->filter()->unique();
            [$kin, $mains] = $own->isEmpty() ? [[], []] : DrawingCheck::kin($this->change->project);
            foreach ($own as $id) {
                $main = $mains[$id] ?? $id;
                $families[$main] = [$main, ...array_keys($kin[$main] ?? [])];
            }
            $lines = EstimateLine::ofProject($this->change->project, array_merge(...array_values($families)));
            $this->families = [$families, $lines, self::done($this->change->project, array_keys($lines))];
        }

        return $this->families;
    }

    /**
     * What cannot be done to a line of the estimate, said about the row and the field where a person can put it right.
     *
     * @return list<object{row: ChangeLine, lines: list<int>, field: string, text: string}> "lines": all of the estimate that it is about; "field": what the form calls it, "quantity", "price", "out" or "section"
     */
    public function wrong(): array
    {
        if ($this->wrong !== null) {
            return $this->wrong;
        }
        $this->wrong = $said = $of = [];
        [$families, $lines, $done] = $this->families();
        $volumes = $this->sums->volumes();
        $out = $this->sums->rows->where('what', 'remove');
        $used = self::used($this->change->project, $out->pluck('estimate_line_id')->all());
        foreach ($this->sums->rows->groupBy(fn (ChangeLine $row) => $row->estimate_line_id ?? $row->from_line_id ?? "new {$row->id}") as $rows) {
            $row = $rows->first();
            $id = $row->estimate_line_id;
            $about = array_values(array_filter([$id ?? $row->from_line_id]));
            $of[$about[0] ?? 0] = $rows;
            if ($wanting = $rows->first(fn (ChangeLine $row) => $row->saleTotal() === null && ($row->isNew() || $this->change->amount === null))) {
                $this->say($wanting, $about, 'price', $wanting->isNew() ? 'Satış qiymətini yazın.' : 'Bu mövqenin satış qiyməti məlum deyil. Müqavilənin fərqini yazın.');
            }
            // What was bought outside the estimate has no section yet, and every line of an estimate has one.
            if (! $about && blank($row->section)) {
                $this->say($row, $about, 'section', 'Bölməni yazın.');
            }
            if ($row->what === 'remove') {
                if (($done[$id] ?? BigDecimal::zero())->isPositive() || isset($used[$id])) {
                    $this->say($row, $about, 'out', self::WORKED);
                    $said[$id] = true;
                }
            } elseif (! ($id === null ? BigDecimal::of($row->quantity) : $lines[$id]->plan()->plus($volumes[$id]))->isPositive()) {
                $this->say($row, $about, 'quantity', self::NOTHING);
                $said[$id] = true;
            }
        }
        foreach ($families as $family) {
            $worked = $volume = BigDecimal::zero();
            foreach ($family as $id) {
                $worked = $worked->plus($done[$id] ?? 0);
                $volume = $volume->plus($lines[$id]->plan())->plus($volumes[$id] ?? 0);
                foreach ($of[$id] ?? [] as $row) {
                    // A part that is going to have a price of its own.
                    $volume = $volume->plus($row->estimate_line_id === null ? $row->quantity : 0);
                }
            }
            // Of one of them it may be said already that it cannot be like this.
            if ($worked->isGreaterThan($volume) && ! array_intersect_key($said, array_flip($family))) {
                $row = $of[Arr::first($family, fn (int $id) => isset($of[$id]))]->first();
                $this->say($row, $family, 'quantity', 'Artıq '.qty($worked)." {$row->unit} ".(count($family) > 1 ? '(davamı ilə birlikdə) ' : '').'görülüb, bundan az ola bilməz.');
            }
        }

        return $this->wrong;
    }

    /** @param list<int> $lines */
    private function say(ChangeLine $row, array $lines, string $field, string $text): void
    {
        $this->wrong[] = (object) ['row' => $row, 'lines' => $lines, 'field' => $field, 'text' => $text];
    }

    /** Where a row is put right: by its line of the estimate, and a line that is quite new by itself. */
    public static function urlOf(ChangeLine $row): string
    {
        $line = $row->estimate_line_id ?? $row->from_line_id;

        return route('changes.line', [$row->change_id, ...$line === null ? ['setir' => $row->id] : ['movqe' => $line]]);
    }

    /**
     * What stands in the way of sending it further, and where it is put right.
     *
     * @return list<object{text: string, url: string, right: string, what: string}> "right": the method of User that says who can do that; "what": the same for ChangeTurn::may(), which knows as well whether it can be done now
     */
    public function problems(): array
    {
        if ($this->problems !== null) {
            return $this->problems;
        }
        $say = fn (string $text, string $url, string $right = 'countsChanges') => (object) ['text' => $text, 'url' => $url, 'right' => $right, 'what' => match (true) {
            $right === 'editsSchedule' => 'days',
            str_ends_with($url, '#artiq') => 'surplus',
            str_ends_with($url, '#mebleg') => 'amount',
            default => 'line',
        }];
        [$page, $days] = [route('changes.show', $this->change->id), route('changes.days', $this->change->id)];
        if ($this->sums->isEmpty()) {
            return $this->problems = [$say('Nə dəyişir? Mövqe əlavə edin və ya müddəti yazın.', route('changes.line', $this->change->id))];
        }
        $found = [];
        foreach ($this->wrong() as $wrong) {
            // The price of a line that is there already is not for the request to write.
            $found[] = $say("{$wrong->row->title()}. {$wrong->text}", $wrong->field === 'price' && ! $wrong->row->isNew() ? "{$page}#mebleg" : self::urlOf($wrong->row));
        }
        foreach ($this->unplanned() as [$row, $planned, $volume]) {
            $found[] = $say("{$row->title()}. Qrafikdə ".qty($planned)." {$row->unit} iş var, yeni həcm isə ".qty($volume)." {$row->unit}. İşləri bölün.", $days, 'editsSchedule');
        }
        foreach ($this->days()->impossible() as $text) {
            $found[] = $say($text, $days, 'editsSchedule');
        }
        if (blank($this->change->surplus) && $this->surplus()) {
            $found[] = $say('Artıq qalan material nə olacaq? Cavabı yazın.', "{$page}#artiq");
        }
        $contract = $this->change->project->contract;
        [$amount, $sum] = [$this->sums->amount(), $contract->sum()->plus($this->sums->amount())];
        if ($sum->isNegative()) {
            $found[] = $say('Müqavilənin məbləği sıfırdan az ola bilməz.', "{$page}#mebleg");
        } elseif (BigDecimal::max($sum, $amount->abs())->isGreaterThanOrEqualTo(Amount::LIMIT)) {
            $found[] = $say('Müqavilənin məbləği çox böyük alınır. Miqdarları və qiymətləri yoxlayın.', "{$page}#mebleg");
        }
        if ($contract->endsOn(more: $this->change->days)->isBefore($contract->starts_on)) {
            $found[] = $say('Müqavilənin son günü ilk günündən əvvəl ola bilməz.', $days, 'editsSchedule');
        }

        return $this->problems = $found;
    }

    /**
     * Lines whose works would have more than the estimate. Works that nobody has approved yet are not in force, and the page of the schedule speaks of them.
     *
     * @return list<array{ChangeLine, BigDecimal, BigDecimal}> how much the works have, and how much the line will have
     */
    private function unplanned(): array
    {
        [$found, $volumes, $lines] = [[], $this->sums->volumes(), $this->families()[1]];
        foreach ($this->days()->planned() as $id => $planned) {
            $volume = $lines[$id]->plan()->plus($volumes[$id]);
            if (! $volumes[$id]->isZero() && $volume->isPositive() && $planned->isGreaterThan($volume)) {
                $found[] = [$this->sums->rows->firstWhere('estimate_line_id', $id), $planned, $volume];
            }
        }

        return $found;
    }

    /**
     * What is not any more as it was when the request was counted, and matters for it. Other requests, reports, purchase prices and versions of the schedule do not stand in its way as long as they leave its own lines and works alone.
     *
     * @return list<object{text: string, url: string, right: string, what: string}> see problems()
     */
    public function touched(): array
    {
        if ($this->touched !== null) {
            return $this->touched;
        }
        $this->touched = [];
        [$volumes, $done] = [$this->sums->volumes(), $this->families()[2]];
        $isSame = fn (?string $one, ?string $other) => $one === null || $other === null ? $one === $other : BigDecimal::of($one)->isEqualTo($other);
        foreach ($this->sums->rows as $row) {
            $line = $row->estimateLine ?? $row->fromLine;
            $why = match (true) {
                $line === null => $row->extra_material_id !== null && $row->extraMaterial->line_id !== null ? 'bu material artıq smetadadır' : null,
                $row->isNew() && $row->estimate_line_id !== null => $line->isRemoved() ? null : 'mövqe artıq smetaya qaytarılıb',
                $line->isRemoved() => 'mövqe smetadan çıxarılıb',
                $row->isNew() => null,
                ! $isSame($line->sale_price, $row->what === 'price' ? $row->was_price : $row->sale_price) => 'satış qiyməti dəyişib',
                // These two are about all of the line, whatever it has.
                $row->what === 'price' && ! $line->plan()->plus($volumes[$line->id])->isEqualTo($row->quantity), $row->what === 'remove' && ! $line->plan()->plus($row->quantity)->isZero() => 'həcmi dəyişib, indi '.qty($line->plan())." {$line->unit}",
                $row->what === 'price' && isset($done[$line->id]) && $done[$line->id]->isPositive() => 'artıq '.qty($done[$line->id])." {$line->unit} görülüb, onun qiyməti dəyişmir",
                default => null,
            };
            if ($why !== null) {
                $this->touched[] = (object) ['text' => "{$row->title()}: {$why}", 'url' => self::urlOf($row), 'right' => 'countsChanges', 'what' => 'line'];
            }
        }
        $written = $this->change->tasks->pluck('task_id');
        $gone = $written->isEmpty() ? $written : $written->diff($this->days()->schedule->tasks->filter(fn (ScheduleTask $task) => $task->isInForce())->keys());
        foreach ($gone->isEmpty() ? [] : ScheduleTask::findMany($gone, ['id', 'title']) as $task) {
            $this->touched[] = (object) ['text' => "“{$task->title}” işi qrafikdən çıxarılıb", 'url' => route('changes.days', $this->change->id), 'right' => 'editsSchedule', 'what' => 'days'];
        }

        return $this->touched;
    }

    /** Its own lines are not what they were, or cannot become what it says: only whoever counts it can put that right. */
    public function mustRecount(): bool
    {
        return $this->touched() !== [] || $this->wrong() !== [];
    }

    /**
     * It goes no further as long as something stands in the way.
     *
     * @param  ?string  $right  only what this person can put right, see problems()
     */
    public function mustHold(?string $right = null): void
    {
        $texts = array_column(array_filter([...$this->touched(), ...$this->problems()], fn (object $problem) => $right === null || $problem->right === $right), 'text');
        if ($texts) {
            throw ValidationException::withMessages(['project' => count($texts) > self::SAID ? [...array_slice($texts, 0, self::SAID), 'və daha '.(count($texts) - self::SAID)] : $texts]);
        }
    }

    /**
     * The materials that the request is about. A line and its part at another price are one heap, and so is a line with what was bought before there was one.
     *
     * @return list<object{items: list<EstimateLine|ExtraMaterial>, need: Need, more: BigDecimal, row: ?ChangeLine}> "items": what the request names of it; "need": as it is today; "more": by how much the need changes; "row": what makes a line out of something that was bought outside the estimate
     */
    public function heaps(): array
    {
        if ($this->heaps !== null) {
            return $this->heaps;
        }
        [$heaps, $more, $project] = [[], $this->sums->positions(), $this->change->project];
        $outside = $this->sums->rows->whereNotNull('extra_material_id')->mapWithKeys(fn (ChangeLine $row) => [$this->change->status === 'approved' ? $row->estimate_line_id : "e{$row->extra_material_id}" => $row]);
        $items = $more ? Items::many($project, array_keys($more))->reject(fn (EstimateLine|ExtraMaterial $item) => $item instanceof EstimateLine && $item->kind === 'work')->values() : collect();
        $needs = $items->isEmpty() ? [] : Supply::needs($project, $items);
        foreach ($items as $item) {
            // Two lines of the request may be about one heap.
            $codes = [$ref = $item->ref(), ...array_map(strval(...), array_keys($needs[$ref]->others))];
            sort($codes, SORT_STRING);
            $heap = $heaps[$codes[0]] ??= (object) ['items' => [], 'need' => $needs[$ref], 'more' => BigDecimal::zero(), 'row' => $outside[$ref] ?? null];
            [$heap->items[], $heap->more] = [$item, $heap->more->plus($more[$ref])];
        }

        return $this->heaps = array_values($heaps);
    }

    /**
     * Material that is used, here or on its way, and that nobody needs once the request is in force. What somebody has decided to provide beyond the estimate is counted anew then, see Need::$beyond.
     * Of a request that is in force already it is what is still too much today.
     *
     * @return list<object{item: EstimateLine|ExtraMaterial, quantity: BigDecimal, own: BigDecimal, money: ?BigDecimal}> "own": how much of it the company itself can have bought at most, the rest is the customer's. "money": what that is worth by the purchase price of the estimate, only for those with User::seesCosts(). Null: the price is not known
     */
    public function surplus(): array
    {
        if ($this->surplus !== null) {
            return $this->surplus;
        }
        [$this->surplus, $isInForce] = [[], $this->change->status === 'approved'];
        foreach ($this->heaps() as $heap) {
            // What was too much before is not made by a request that needs more of it. What was bought outside the estimate was never needed for anything else.
            [$item, $need] = [$heap->items[0], $heap->need];
            if (! $heap->row && ! $heap->more->isNegative()) {
                continue;
            }
            $needed = $isInForce ? $need->total() ?? BigDecimal::zero() : ($need->plan ?? BigDecimal::zero())->plus($heap->more);
            $left = $need->provided()->plus($need->elsewhere())->minus(BigDecimal::max($needed, 0));
            if ($left->isPositive()) {
                $this->surplus[] = (object) ['item' => $item, 'quantity' => $left, 'need' => $need, 'price' => $item instanceof EstimateLine ? $item->purchase_price : $heap->row?->purchase_price];
            }
        }

        return $this->surplus = $this->valued($this->surplus);
    }

    /**
     * The company has paid nothing for what the customer has brought.
     *
     * @param  list<object{item: EstimateLine|ExtraMaterial, quantity: BigDecimal, need: Need, price: ?string}>  $left
     */
    private function valued(array $left): array
    {
        $codes = fn (object $one) => [$one->item->ref(), ...array_map(strval(...), array_keys($one->need->others))];
        $stock = $left ? Supply::amounts($this->change->project_id, array_values(array_unique(array_merge(...array_map($codes, $left))))) : [];

        return array_map(function (object $one) use ($codes, $stock) {
            $customers = array_reduce($codes($one), fn (BigDecimal $sum, string $ref) => isset($stock[$ref]) ? $sum->plus($stock[$ref]->used('customer'))->plus($stock[$ref]->onHand('customer')) : $sum, BigDecimal::zero());
            $own = BigDecimal::min($one->quantity, BigDecimal::max($one->need->provided()->plus($one->need->elsewhere())->minus($customers), 0));

            return (object) ['item' => $one->item, 'quantity' => $one->quantity, 'own' => $own, 'money' => $one->price === null ? null : $own->multipliedBy($one->price)->toScale(2, RoundingMode::HalfUp)];
        }, $left);
    }

    /** What the page shows to whoever decides. When something of it has changed, they have to look again before they press. */
    public function mark(): string
    {
        [$change, $contract] = [$this->change, $this->change->project->contract];

        return seen([
            $change->only(['status', 'what', 'asked_by', 'site_id', 'done_quantity', 'done_unit', 'amount_reason', 'days', 'days_reason', 'surplus', 'note']), $this->sums->amount(), $this->sums->sheet(), $change->answers->map(fn (ChangeAnswer $sheet) => [$sheet->id, $sheet->answer])->all(), $contract->sum(), $contract->vat, $contract->endsOn()->format('Y-m-d'),
            $this->sums->costs(), array_map(fn (object $one) => [$one->item->ref(), $one->quantity], $this->surplus()), $this->days()->foreseen(), array_column($this->touched(), 'text'), array_column($this->problems(), 'text'),
            $this->days()->dropped()->map(fn (ScheduleTask $task) => [$task->id, $task->is_leaving, (string) $task->wantedVolume(), $task->wantedDay('starts_on'), $task->wantedDay('ends_on')])->values()->all(),
        ]);
    }
}
