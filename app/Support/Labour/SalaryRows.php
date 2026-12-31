<?php

namespace App\Support\Labour;

use App\Models\Accrual;
use App\Models\Deal;
use App\Models\Performer;
use App\Models\ScheduleTask;
use App\Support\Money\Debts;
use App\Support\Schedule\Workdays;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The salaries and the day wages of one month in the words of the page. What is confirmed keeps the numbers it was confirmed with: a holiday that somebody writes later changes nothing in it. */
class SalaryRows
{
    /** How somebody stands, and the colour of it. Whose month is not over has none of them. */
    public const STATES = [
        'confirmed' => ['Təsdiqlənib', 'active'], 'waiting' => ['Təsdiq gözləyir', 'preparing'], 'unmarked' => ['Qeyd olunmayan gün var', 'preparing'], 'unpriced' => ['Qiymət yazılmayıb', 'loss'], 'none' => ['Bu ay günü yoxdur', ''],
    ];

    /**
     * In the order of the names. name: see Performers::apart(); state: one of STATES or "later"; days: how many count, out of how many; times: on how many days a crew came; price: null if nobody has written it, or if there were two (isMixed);
     * supposes: on what the sum still depends, null if it does not; about: what is said under the name; accrual: what the row stands for if it is confirmed; earlier: day wages of this month that were confirmed before the days of this row;
     * isTied: for some of the days that nobody has marked he has a salary in another project as well; due: from which day it may be confirmed, isDue: that day has come.
     *
     * @var Collection<int, object{id: int, performer: Performer, name: string, state: string, days: BigDecimal, of: ?int, times: ?int, price: ?BigDecimal, isMixed: bool, amount: ?BigDecimal, supposes: ?string, about: list<string>, accrual: ?int, earlier: Collection<int, Accrual>, isTied: bool, asksTick: bool, due: Carbon, isDue: bool}>
     */
    public readonly Collection $rows;

    /** @var array<string, list<string>> by day the names of those whose mark is missing */
    public readonly array $unmarked;

    /** Whoever is paid by the day has such days, too, and gets nothing for them. */
    public readonly bool $losesDays;

    /** How many days people work in this month. Null if nobody is paid by them. */
    public readonly ?int $workdays;

    /** @param array<int, object> $salaries see Salary::of() */
    public function __construct(array $salaries, private readonly Carbon $month)
    {
        [$from, $next] = [$month->copy()->startOfMonth()->format('Y-m-d'), $month->copy()->startOfMonth()->addMonth()->format('Y-m-d')];
        $performers = Performer::with('crew')->whereIntegerInRaw('id', array_map(fn (object $row) => $row->deal->performer_id, $salaries))->get()->keyBy('id');
        $written = Accrual::live()->whereIntegerInRaw('deal_id', array_keys($salaries))->where('from_on', '>=', $from)->where('from_on', '<', $next)->orderBy('from_on')->orderBy('id')->get()->groupBy('deal_id');
        $times = DB::table('attendances')->whereIntegerInRaw('accrual_id', $written->flatten()->pluck('id')->all())->groupBy('accrual_id')->selectRaw('accrual_id, count(*) as days')->pluck('days', 'accrual_id');
        $names = Performers::apart($performers);
        $this->rows = collect($salaries)->map(fn (object $row) => $this->row($row, $performers[$row->deal->performer_id], $names[$row->deal->performer_id], $written->get($row->deal->id, collect()), $times))
            ->sortBy(fn (object $row) => [Text::fold($row->performer->name), $row->id])->values();
        $unmarked = [];
        $isDay = fn (object $row) => $salaries[$row->id]->deal->kind === 'day';
        // A salary that is confirmed has its days. Whoever is paid by the day may still get those that somebody marks later.
        foreach ($this->rows->filter(fn (object $row) => $row->state !== 'confirmed' || $isDay($row)) as $row) {
            foreach ($salaries[$row->id]->unmarked as $day) {
                $unmarked[$day][] = $row->name;
            }
        }
        ksort($unmarked);
        $this->unmarked = $unmarked;
        $this->losesDays = $this->rows->contains(fn (object $row) => $isDay($row) && $salaries[$row->id]->unmarked !== []);
        $this->workdays = collect($salaries)->first(fn (object $row) => $row->deal->month_rule === 'workdays')?->of;
    }

    private function row(object $row, Performer $performer, string $name, Collection $was, Collection $times): object
    {
        [$isDay, $hasNew] = [$row->deal->kind === 'day', $row->marks !== []];
        $state = match (true) {
            $isDay ? ! $hasNew && $was->isNotEmpty() : $row->accrual !== null => 'confirmed',
            $isDay && ! $hasNew => 'none',
            $row->amount === null => 'unpriced',
            ! $row->isReady => 'later',
            ! $isDay && $row->unmarked !== [] => 'unmarked',
            default => 'waiting',
        };
        $isWritten = $state === 'confirmed';
        $prices = $was->pluck('price')->unique()->values();

        return (object) [
            'id' => $row->deal->id, 'performer' => $performer, 'name' => $name, 'state' => $state, 'asksTick' => $row->asksTick && $state === 'waiting', 'isTied' => $row->tied !== [], 'due' => Carbon::parse($row->to), 'isDue' => $isDay || $row->to <= today()->format('Y-m-d'),
            'days' => $isWritten ? Debts::sum($was->pluck('quantity')->all()) : $row->days, 'of' => $isDay ? null : ($isWritten ? $was[0]->month_days : $row->of),
            'times' => $performer->isPerson() ? null : ($isWritten ? $was->sum(fn (Accrual $one) => (int) $times->get($one->id, 0)) : count($row->marks)),
            'price' => match (true) {
                ! $isWritten => $row->price,
                count($prices) === 1 && $prices[0] !== null => decimal($prices[0]),
                default => null,
            },
            'isMixed' => $isWritten ? count($prices) > 1 || $prices[0] === null : $row->price === null && $row->amount !== null && $state !== 'none',
            'amount' => $isWritten ? Debts::sum($was->pluck('amount')->all()) : $row->amount,
            'supposes' => match (true) {
                $row->deal->month_rule !== 'workdays' || ! in_array($state, ['later', 'unmarked'], true) => null,
                // Whoever has two salaries is paid for no day that nobody has marked.
                $row->tied !== [] || $row->elsewhere && $state === 'later' => 'qeyd olunan günlər üçün',
                default => $state === 'later' ? 'qalan günlər işlənsə' : null,
            },
            'about' => $this->about($row, $performer, $isWritten ? $was : null), 'accrual' => $isWritten && count($was) === 1 ? $was[0]->id : null, 'earlier' => $isWritten && count($was) === 1 ? collect() : $was,
        ];
    }

    /** @param ?Collection<int, Accrual> $written what the row stands for if it is confirmed. @return list<string> how he is paid, for which days if that is not the whole month, and what was taken off */
    private function about(object $row, Performer $performer, ?Collection $written): array
    {
        $isDay = $row->deal->kind === 'day';
        $lines = $performer->trade() === Performer::KINDS['person'] ? [] : [$performer->trade()];
        $lines[] = Deal::KINDS[$row->deal->kind].($isDay ? '' : ', '.Text::lower(Deal::MONTH_RULES[$row->deal->month_rule]));
        if ($isDay ? $row->marks !== [] : $row->from > $this->month->copy()->startOfMonth()->format('Y-m-d') || $row->to < $this->month->copy()->endOfMonth()->format('Y-m-d')) {
            $lines[] = $row->from === $row->to ? Carbon::parse($row->from)->format('d.m.Y') : ScheduleTask::days(Carbon::parse($row->from), Carbon::parse($row->to));
        } elseif ($isDay && $written && count($written) === 1) {
            $lines[] = $written[0]->about();
        }
        [$missed, $today] = [[], today()->format('Y-m-d')];
        foreach (array_diff_key($row->missed, array_flip($row->unmarked)) as $day => $one) {
            // Of a day that has not come yet nobody knows where he will be.
            if ($day <= $today) {
                $missed[$one->why.($one->share->isLessThan(1) && $one->why === Salary::ELSEWHERE ? ', yarım gün' : '')][] = $day;
            }
        }
        ksort($missed);
        foreach ($missed as $why => $days) {
            $lines[] = "{$why}: ".self::named($days);
        }
        if ($row->unmarked !== []) {
            $lines[] = ($written && ! $isDay ? 'Qeyd olunmayıb, işlənmiş sayılıb: ' : 'Qeyd olunmayıb: ').self::named($row->unmarked);
        }

        return $lines;
    }

    /** The same of days that may lie in several months. @param list<string> $days in their order */
    public static function namedAll(array $days): string
    {
        return collect($days)->groupBy(fn (string $day) => substr($day, 0, 7))->map(fn ($some, string $month) => self::named($some->all()).($month < today()->format('Y') ? ' '.substr($month, 0, 4) : ''))->implode('; ');
    }

    /** "8, 10 – 13, 20 dekabr". A Sunday between two days does not part them. @param list<string> $days all of one month */
    public static function named(array $days): string
    {
        $runs = [];
        foreach ($days as $day) {
            $last = array_key_last($runs);
            if ($last !== null && Workdays::number($day) === Workdays::number(end($runs[$last])) + 1) {
                $runs[$last][] = $day;
            } else {
                $runs[] = [$day];
            }
        }
        $number = fn (string $day) => (string) (int) substr($day, 8, 2);

        return implode(', ', array_map(fn (array $run) => count($run) > 2 ? $number($run[0]).' – '.$number(end($run)) : implode(', ', array_map($number, $run)), $runs)).' '.Text::lower(Workdays::MONTHS[(int) substr($days[0], 5, 2)]);
    }

    public function has(string ...$states): bool
    {
        return $this->rows->contains(fn (object $row) => in_array($row->state, $states, true));
    }

    /** Of somebody the month is not over yet, so his salary has to wait. */
    public function isRunning(): bool
    {
        return $this->rows->contains(fn (object $row) => $row->state !== 'confirmed' && ! $row->isDue);
    }

    /** Somebody could be confirmed today if only his price were known. */
    public function lacksPrice(): bool
    {
        return $this->rows->contains(fn (object $row) => $row->state === 'unpriced' && $row->isDue);
    }

    /** One tick for the whole list helps whoever has nothing but unmarked days in his way. A second salary is no such thing: somebody has to say where he was. */
    public function isHelpedByTick(): bool
    {
        return $this->rows->contains(fn (object $row) => $row->state === 'unmarked' && ! $row->isTied);
    }

    public function canBeConfirmed(): bool
    {
        return $this->has('waiting') || $this->isHelpedByTick();
    }

    /** @return list<string> whose missing marks nobody can replace by a tick */
    public function tied(): array
    {
        return $this->rows->filter(fn (object $row) => $row->state === 'unmarked' && $row->isTied)->map(fn (object $row) => $row->name)->unique()->values()->all();
    }

    /** What is confirmed ("confirmed") or may be confirmed today ("waiting"). */
    public function sum(string $what): BigDecimal
    {
        return Debts::sum($what === 'confirmed' ? $this->rows->flatMap(fn (object $row) => $row->state === 'confirmed' ? [$row->amount] : $row->earlier->pluck('amount'))->all() : $this->rows->whereIn('state', ['waiting', 'unmarked'])->pluck('amount')->all());
    }

    /** Of somebody the sum is not known, because a price or a mark is missing. */
    public function isPart(): bool
    {
        return $this->lacksPrice() || $this->tied() !== [];
    }
}
