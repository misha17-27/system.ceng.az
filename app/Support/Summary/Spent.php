<?php

namespace App\Support\Summary;

use App\Models\ExpenseCategory;
use App\Support\Money\Debts;
use App\Support\Money\Sums;
use App\Support\Supply\ItemStock;
use Brick\Math\BigDecimal;

/** Where every manat of the actual cost of one project belongs: to a line of the estimate, or to none and why. All together it is ProjectMoney::cost(), to the last qəpik. */
class Spent
{
    /** @var ?array<int, object> see lines() */
    private ?array $lines = null;

    /** Outside material without a line that it belongs to. */
    public BigDecimal $outside;

    /** The price of some of it is not known. */
    private bool $isOutsidePart = false;

    public function __construct(private readonly int $projectId, private readonly Sums $sums) {}

    /**
     * What every line has cost: its material and the outside material that belongs to it, work and machines, other expenses. "isPart": the price of some of its material or its work is not known.
     *
     * @return array<int, object{material: BigDecimal, work: BigDecimal, other: BigDecimal, isPart: bool}>
     */
    public function lines(): array
    {
        return $this->lines ??= $this->read();
    }

    /**
     * @param  array<int>  $ids
     * @param  bool  $withHand  together with what lies there under these lines
     * @return array<int, BigDecimal> by line
     */
    public function ofLines(array $ids, bool $withHand = false): array
    {
        $ids = array_flip($ids);
        $sums = array_map(fn (object $one) => $one->material->plus($one->work)->plus($one->other), array_intersect_key($this->lines ?? $this->read($ids), $ids));
        if ($withHand) {
            [$materials, $became] = [$this->sums->materials($this->projectId), array_intersect($this->sums->became($this->projectId), array_keys($ids))];
            foreach (array_intersect_key($materials, $ids + $became) as $ref => $item) {
                $line = $became[$ref] ?? $ref;
                $sums[$line] = ($sums[$line] ?? Debts::sum([]))->plus($item->value() ?? 0);
            }
        }

        return $sums;
    }

    /** @param ?array<int, mixed> $only these lines, null for all */
    private function read(?array $only = null): array
    {
        [$lines, $zero] = [[], Debts::sum([])];
        $add = function (int $line, string $what, BigDecimal $amount, bool $isPart = false) use (&$lines, $zero): void {
            $one = $lines[$line] ??= (object) ['material' => $zero, 'work' => $zero, 'other' => $zero, 'isPart' => false];
            [$one->{$what}, $one->isPart] = [$one->{$what}->plus($amount), $one->isPart || $isPart];
        };
        [$this->outside, $this->isOutsidePart] = [$zero, false];
        [$became, $parents] = [$this->sums->became($this->projectId), $this->sums->parents($this->projectId)];
        $materials = $this->sums->materials($this->projectId);
        foreach ($only === null ? $materials : array_intersect_key($materials, $only + $became + $parents) as $ref => $item) {
            [$cost, $isPart] = [self::cost($item), $item->hasUnpriced() && ($item->used('company')->isPositive() || $item->lost('company')->isPositive())];
            if ($cost->isZero() && ! $isPart) {
                continue;
            }
            $line = str_starts_with((string) $ref, 'e') ? $became[$ref] ?? $parents[$ref] ?? null : (int) $ref;
            if ($line === null) {
                [$this->outside, $this->isOutsidePart] = [$this->outside->plus($cost), $this->isOutsidePart || $isPart];
            } else {
                $add($line, 'material', $cost, $isPart);
            }
        }
        $work = $this->sums->work()->split($this->projectId);
        foreach ($work->lines as $line => $amount) {
            $add($line, 'work', $amount, isset($work->unknown[$line]));
        }
        foreach ($this->sums->expenses($this->projectId) as $one) {
            if ($one->line !== null) {
                $add($one->line, in_array($one->covers, ExpenseCategory::WORK, true) ? 'work' : 'other', $one->amount);
            }
        }

        return $lines;
    }

    /**
     * What belongs to no line: people and machines that nobody has divided, with the expenses that are for them, and all other expenses.
     *
     * @return object{people: BigDecimal, machines: BigDecimal, other: BigDecimal}
     */
    public function loose(): object
    {
        $split = $this->sums->work()->split($this->projectId);
        $sums = ['people' => $split->people, 'machines' => $split->machines, 'other' => Debts::sum([])];
        foreach ($this->sums->expenses($this->projectId) as $one) {
            if ($one->line === null) {
                $whose = match (true) { $one->covers === 'labour' => 'people', in_array($one->covers, ExpenseCategory::MACHINES, true) => 'machines', default => 'other' };
                $sums[$whose] = $sums[$whose]->plus($one->amount);
            }
        }

        return (object) $sums;
    }

    /** Whether the price of some of it is not known: of outside material, or of what loose() has. Asked after lines(). */
    public function lacks(string $whose): bool
    {
        return $whose === 'outside' ? $this->isOutsidePart : isset($this->sums->work()->split($this->projectId)->unknown[$whose]);
    }

    /** Used up and written off. What has no known price adds nothing, and the page says that something is missing. */
    public static function cost(ItemStock $item): BigDecimal
    {
        return Debts::sum(array_filter([$item->usedValue(), $item->lostValue()]));
    }
}
