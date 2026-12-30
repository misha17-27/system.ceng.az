<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How a request stands for the customer, who knows what was sent and what was answered. Who counts it now, what it costs and why it was given back is not for them. */
class CustomerView
{
    /** What the customer reads instead of Change::STATUSES: the colour of the tag, and its words. */
    public const STATES = [
        'asked' => ['preparing', 'Cavab gözlənilir'], 'counting' => ['preparing', 'Yenidən hesablanır'], 'yes' => ['active', 'Razılıq verilib'], 'no' => ['loss', 'Razılıq verilməyib'],
        'approved' => ['active', 'Qüvvədədir'], 'refused' => ['loss', 'İmtina edilib'], 'withdrawn' => ['loss', 'Geri götürülüb'],
    ];

    /** Of a sheet in a list. Its rows are left out: there may be thousands of them. */
    private const SHORT = ['id', 'change_id', 'what', 'amount', 'days', 'answer_by', 'sent_at', 'answer', 'user_id', 'answered_at', 'name', 'dated_on'];

    /** One of STATES */
    public readonly string $state;

    /** @param Change $change with its answers */
    public function __construct(public readonly Change $change)
    {
        $said = $change->lastAnswer();
        $this->state = match (true) {
            ! $change->isOpen(), $change->status === 'asked' => $change->status,
            // The company has counted it anew since the last answer, or does so now. Whether the numbers have changed is told with the next sheet.
            $change->isCounting() || $said === null || $change->counted_at?->isAfter($said->answered_at) => 'counting',
            default => $said->answer,
        };
    }

    /** Every request of which the customer has got a sheet: what waits for an answer first, and then the newest. */
    public static function sent(Project $project): Builder
    {
        return Change::where('project_id', $project->id)->whereHas('answers', fn (Builder $sheets) => $sheets->whereNotNull('sent_at'))
            ->with(['answers' => fn (HasMany $sheets) => $sheets->select(self::SHORT), 'answers.user'])->orderByRaw("case when status = 'asked' then 0 else 1 end")->orderByDesc('number');
    }

    /** By how much the contract changes: of what is in force, of what was agreed to, or else of what was sent last. */
    public function difference(): string
    {
        $meant = match ($this->state) {
            'approved' => $this->change,
            'yes', 'no' => $this->change->lastAnswer(),
            default => $this->change->lastSheet(),
        };

        return self::inWords($meant->amount, $meant->days);
    }

    /** "+1 000,00 AZN, +3 iş günü" */
    public static function inWords(string $amount, int $days): string
    {
        $sum = BigDecimal::of($amount);

        return implode(', ', array_filter([$sum->isZero() ? null : ($sum->isPositive() ? '+' : '').azn($sum).' AZN', $days === 0 ? null : Change::inDays($days)])) ?: 'məbləğ və müddət dəyişmir';
    }

    /** Whether the contract has changed by just this sheet, or still may. The customer may have agreed to other numbers on paper since. */
    public function isCurrent(ChangeAnswer $sheet): bool
    {
        // What was refused stays refused, even if a later sheet with the same numbers was agreed to.
        if ($sheet->answer === 'no' && $this->change->lastSheet()->isNot($sheet)) {
            return false;
        }
        $meant = match ($this->state) {
            'asked' => $this->change->lastSheet(),
            'yes' => $this->change->lastAnswer(),
            'approved' => $this->change->answers->last(fn (ChangeAnswer $one) => $one->answer === 'yes'),
            default => null,
        };

        return $meant?->isLike($sheet) === true && ($this->state !== 'approved' || $this->change->days === $sheet->days && BigDecimal::of($this->change->amount)->isEqualTo($sheet->amount));
    }

    /**
     * What becomes of the contract by a sheet. Of an open request these are the numbers of today, which another request may still move, and of one in force those of its own day.
     *
     * @return array{array{BigDecimal, CarbonInterface}, array{BigDecimal, CarbonInterface}} its sum and its last day, without this change and with it
     */
    public static function contract(ChangeAnswer $sheet): array
    {
        [$change, $contract] = [$sheet->change, $sheet->change->project->contract];
        if ($change->status === 'approved') {
            $contract = (clone $contract)->setRelation('approvedChanges', $contract->approvedChanges->takeUntil(fn (Change $one) => $one->is($change))->values());
        }

        return [[$contract->sum(), $contract->endsOn()], [$contract->sum()->plus($sheet->amount), $contract->endsOn(more: $sheet->days)]];
    }
}
