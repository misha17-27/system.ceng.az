<?php

namespace App\Support\Summary;

use App\Models\EstimateLine;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\Site;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Report\Progress;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * One project line by line, always as it stands today: what is done of the estimate, what that should have cost, what it has cost and what it brings.
 * With the rows below, which belong to no line, all of it is the actual cost of the project.
 */
class PlanFact
{
    /** What belongs to no line of the estimate. */
    public const BELOW = ['outside' => 'Smetadan kənar material', 'people' => 'Bölünməyib', 'machines' => 'Texnika', 'other' => 'Mövqesiz xərclər', 'beside' => 'Çatdırılma və endirim'];

    /** What is added up under the table. A sum that is not known for some lines is that of the others, and "unknown" says how many are missing. */
    private const SUMS = ['plan', 'planned', 'material', 'work', 'other', 'fact', 'ahead', 'difference', 'sale', 'sold', 'result'];

    /** @var ?list<object> */
    private ?array $rows = null;

    /** @var ?array<int, object> see Spent::lines() */
    private ?array $spent = null;

    /** @var array<int, EstimateLine> what is not in the estimate any more and has cost something */
    private array $removed = [];

    /** @var list<string> of BELOW, where the price of some of it is not known */
    public array $lacking = [];

    /**
     * @param  ?Sums  $sums  null: for somebody who may not see what it costs. Then nothing of that is counted at all
     * @param  string  $text  words of the code, the name or the mark
     * @param  ?int  $responsible  only the lines whose works this person answers for
     */
    public function __construct(private readonly Project $project, private readonly ?Sums $sums, private readonly ?Site $site = null, private readonly string $text = '', private readonly ?int $responsible = null) {}

    /** Whether it is the whole project: only then the rows below belong to it, and the total is the cost of the project. */
    public function isWhole(): bool
    {
        return $this->site === null && $this->text === '' && $this->responsible === null;
    }

    /**
     * In the order of the estimates. What nobody knows is null: a plan without a price, and what follows from it.
     *
     * @return list<object{line: EstimateLine, done: BigDecimal, isUsed: bool, plan: ?BigDecimal, planned: ?BigDecimal, material: BigDecimal, work: BigDecimal, other: BigDecimal, fact: BigDecimal, isPart: bool, ahead: BigDecimal, difference: ?BigDecimal, sale: ?BigDecimal, sold: ?BigDecimal, result: ?BigDecimal, bought: ?BigDecimal, note: ?string}>
     *     isUsed: no report speaks of this material, so what was used up is done; ahead: paid for work that is not done yet, neither the difference nor the result has it; bought: the average price of what was bought
     */
    public function rows(): array
    {
        return $this->rows ??= $this->read();
    }

    private function read(): array
    {
        $zero = Debts::sum([]);
        $done = Progress::volumes($this->project->id);
        $stock = $this->sums?->materials($this->project->id) ?? Supply::amounts($this->project->id);
        $became = ($this->sums ?? new Sums([$this->project->id]))->became($this->project->id);
        $used = [];
        foreach ($stock as $ref => $item) {
            $line = $became[$ref] ?? $ref;
            $used[$line] = $item->used()->plus($used[$line] ?? 0);
        }
        $this->spent = $this->sums === null ? [] : (new Spent($this->project->id, $this->sums))->lines();
        $ahead = $this->sums?->work()->split($this->project->id)->ahead ?? [];
        $rows = [];
        foreach ($this->lines() as $id => $line) {
            if ($line->isRemoved()) {
                $this->removed[$id] = $line;

                continue;
            }
            $volume = $line->plan();
            $isUsed = ! isset($done[$id]) && $line->kind === 'material' && isset($used[$id]);
            $whole = $done[$id] ?? ($isUsed ? $used[$id] : BigDecimal::zero());
            $part = BigDecimal::max(BigDecimal::min($whole, $volume), 0);
            $row = $rows[] = (object) ['line' => $line, 'done' => $part, 'isUsed' => $isUsed, 'sale' => $line->saleTotal(), 'sold' => $line->saleOf($part)];
            if ($this->sums === null) {
                continue;
            }
            $cost = $this->spent[$id] ?? null;
            [$row->plan, $row->planned] = [$line->costTotal(), $line->costOf($part)];
            [$row->material, $row->work, $row->other, $row->isPart] = $cost === null ? [$zero, $zero, $zero, false] : [$cost->material, $cost->work, $cost->other, $cost->isPart];
            $row->fact = $row->material->plus($row->work)->plus($row->other);
            $row->ahead = $zero;
            foreach ($ahead[$id] ?? [] as $one) {
                if ($one->volume->isGreaterThan($whole)) {
                    $row->ahead = $row->ahead->plus($one->amount->multipliedBy($one->volume->minus($whole))->dividedBy($one->volume, 2, RoundingMode::HalfUp));
                }
            }
            $here = $row->fact->minus($row->ahead);
            [$row->difference, $row->result] = [$row->planned?->minus($here), $row->sold?->minus($here)];
            $row->bought = ($stock[$id] ?? null)?->averagePrice();
            $row->note = match (true) {
                $part->isZero() && $here->isPositive() => 'hesabatda yoxdur',
                $part->isPositive() && $row->fact->isZero() && ! $row->isPart && ! $this->isGiven($stock[$id] ?? null) && ! $row->planned?->isZero() => 'xərc yazılmayıb',
                default => null,
            };
        }

        return $rows;
    }

    /** The customer's own material costs nothing, and nobody has to write anything. */
    private function isGiven(?ItemStock $item): bool
    {
        return $item?->used('customer')->isPositive() ?? false;
    }

    /** @return array<int, EstimateLine> every line that was chosen, each with its building and its estimate */
    private function lines(): array
    {
        $lines = [];
        $all = EstimateLine::whereIn('estimate_id', $this->project->estimates()->reorder()->select('id'))->when($this->site, fn ($query) => $query->where('site_id', $this->site->id))
            // Only those that the schedule in force knows: what nobody has approved yet is nobody's work.
            ->when($this->responsible !== null, fn ($query) => $query->whereIn('id', ScheduleTask::present()->where('project_id', $this->project->id)->where('responsible_id', $this->responsible)->select('estimate_line_id')));
        foreach ($all->orderBy('estimate_id')->orderBy('position')->orderBy('id')->get() as $line) {
            $lines[$line->id] = $line;
        }
        relate($lines, 'site', 'site_id', $this->project->sites);
        relate($lines, 'estimate', 'estimate_id', $this->project->estimates);
        foreach (array_filter(explode(' ', Text::fold($this->text))) as $word) {
            $lines = array_filter($lines, fn (EstimateLine $line) => str_contains(Text::fold("{$line->code()} {$line->name} {$line->spec} {$line->section}"), $word));
        }

        return $lines;
    }

    /** @return object with SUMS and the number of lines that are missing in "plan" */
    public function total(): object
    {
        $sums = array_fill_keys(self::SUMS, $zero = Debts::sum([]));
        [$unknown, $parts] = [0, 0];
        foreach ($this->rows() as $row) {
            foreach (self::SUMS as $what) {
                if (isset($row->{$what})) {
                    $sums[$what] = $sums[$what]->plus($row->{$what});
                }
            }
            $unknown += $this->sums !== null && $row->plan === null ? 1 : 0;
            $parts += $row->isPart ?? false ? 1 : 0;
        }

        return (object) [...$sums, 'unknown' => $unknown, 'parts' => $parts];
    }

    /** @return list<object{line: EstimateLine, fact: BigDecimal, isPart: bool}> what the estimate does not have any more, and has cost something all the same */
    public function removed(): array
    {
        $this->rows();
        $rows = array_map(fn (EstimateLine $line) => (object) ['line' => $line, 'fact' => isset($this->spent[$line->id]) ? $this->spent[$line->id]->material->plus($this->spent[$line->id]->work)->plus($this->spent[$line->id]->other) : Debts::sum([]), 'isPart' => $this->spent[$line->id]->isPart ?? false], array_values($this->removed));

        return array_values(array_filter($rows, fn (object $row) => ! $row->fact->isZero() || $row->isPart));
    }

    /** @return array<string, BigDecimal> the costs that belong to no line, by the key of BELOW, only where there is something. See $lacking */
    public function below(): array
    {
        if ($this->sums === null || ! $this->isWhole()) {
            return [];
        }
        $spent = new Spent($this->project->id, $this->sums);
        $spent->lines();
        $this->lacking = array_values(array_filter(array_keys(self::BELOW), $spent->lacks(...)));
        $sums = ['outside' => $spent->outside, ...(array) $spent->loose(), 'beside' => (new ProjectMoney($this->project, $this->sums))->beside];

        return array_filter(array_replace(self::BELOW, $sums), fn (BigDecimal $sum, string $whose) => ! $sum->isZero() || in_array($whose, $this->lacking, true), ARRAY_FILTER_USE_BOTH);
    }
}
