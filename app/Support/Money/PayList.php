<?php

namespace App\Support\Money;

use App\Models\Deal;
use App\Models\Performer;
use App\Models\Project;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * "Siyahı ilə ödə": whoever works in a project today or is owed something there. It is read anew every time, for the page and once more behind the lock before anybody is paid.
 * What of a payment is an advance, and which one is the last, is said here for a single payment as well.
 */
class PayList
{
    /** @var Collection<int, object{performer: Performer, deals: Collection<int, Deal>, sums: object, beside: array<string, ?string>}> by performer, those who are owed something first. "deals" are his works of today, or else what he has done; "sums" is one of Wages::$debts */
    public readonly Collection $rows;

    public function __construct(public readonly Project $project)
    {
        $debts = collect((new Wages([$project->id]))->debts)->filter(fn (object $sums) => self::isPayable($sums, $project))->keyBy('performer');
        $deals = Deal::with(Deal::NAMED)->where('project_id', $project->id)->whereIntegerInRaw('performer_id', $debts->keys())->orderBy('id')->get();
        $this->rows = $deals->toBase()->groupBy('performer_id')->map(function (Collection $his, int $who) use ($debts) {
            $now = $his->filter(fn (Deal $deal) => $deal->isInForce(today()));

            return (object) ['performer' => $his[0]->performer, 'deals' => $now->isEmpty() ? $his : $now->values(), 'sums' => $debts[$who], 'beside' => self::beside($debts[$who])];
        })->sortBy(fn (object $row, int $who) => [! $row->sums->debt->isPositive(), Text::fold($row->performer->name), $who]);
    }

    /** Whether somebody may get money there: in a closed project only what is owed to him, because there will be no work for an advance. @param object $sums one of Wages::$debts */
    public static function isPayable(object $sums, Project $project): bool
    {
        $today = today()->format('Y-m-d');

        return $sums->debt->isPositive() || ! $project->isClosed() && array_filter($sums->deals, fn (object $deal) => $deal->starts_on < day_after($today) && ($deal->ends_on === null || $deal->ends_on >= $today)) !== [];
    }

    /**
     * Why he may say that more is owed to him: work that is not in the debt yet, or not known in money.
     *
     * @param  object  $sums  one of Wages::$debts
     * @return array{waiting: ?string, unpriced: ?string, held: ?string, days: ?string}
     */
    public static function beside(object $sums): array
    {
        $has = fn (callable $such) => array_filter($sums->deals, fn (object $deal) => ! $deal->never && $such($deal)) !== [];

        return [
            'waiting' => $sums->waiting->isPositive() ? azn($sums->waiting).' AZN hesablanıb, amma hələ təsdiqlənməyib. Təsdiqlənəndə borca əlavə olunacaq.' : null,
            'unpriced' => $sums->unpriced || $has(fn (object $deal) => ! $deal->rates) ? 'İşinin qiyməti hələ yazılmayıb, ona görə borc natamam ola bilər.' : null,
            'held' => $sums->held->isPositive() ? azn($sums->held).' AZN borca daxil deyil: invoysda montajın qiyməti ayrıca yazılmayıb.' : null,
            'days' => $has(fn (object $deal) => in_array($deal->kind, ['month', 'day'], true)) ? 'Hələ hesablanmayan günlər borca daxil deyil.' : null,
        ];
    }

    /** What the page says of everybody, so that a refusal can name what has changed since: "12_44000" is a debt of 440 manats, "13_m5000" an advance of 50. Whoever sees this page sees these sums anyway. */
    public function version(): string
    {
        return $this->rows->map(fn (object $row, int $who) => $who.'_'.str_replace('-', 'm', (string) self::balance($row->sums)->getUnscaledValue()))->implode('x');
    }

    /** What is owed to him, or, below zero, what he has got in advance. */
    private static function balance(object $sums): BigDecimal
    {
        return $sums->debt->minus($sums->advance);
    }

    /**
     * What the person has seen beside those whom they pay has to be so still. What has changed for all the others does not stand in the way.
     *
     * @param  string  $seen  see version()
     * @param  array<int, BigDecimal>  $sums  typed, by performer
     */
    public function mustBeAs(string $seen, array $sums): void
    {
        preg_match_all('/(\d{1,15})_(m?)(\d{1,18})(?!\d)/', $seen, $found, PREG_SET_ORDER);
        $before = array_column(array_map(fn (array $one) => [(int) $one[1], BigDecimal::ofUnscaledValue(($one[2] === 'm' ? '-' : '').$one[3], 2)], $found), 1, 0);
        $say = fn (BigDecimal $balance) => match (true) { $balance->isPositive() => 'borc '.azn($balance).' AZN', $balance->isNegative() => 'avans '.azn($balance->negated()).' AZN', default => 'borc yoxdur' };
        [$changes, $gone] = [[], array_diff_key($sums, $this->rows->all())];
        foreach (array_intersect_key($sums, $this->rows->all()) as $who => $sum) {
            $now = self::balance($this->rows[$who]->sums);
            if (! isset($before[$who]) || ! $before[$who]->isEqualTo($now)) {
                $changes["rows.{$who}"] = 'Dəyişib. '.(isset($before[$who]) ? "Əvvəl: {$say($before[$who])}. " : '')."İndi: {$say($now)}.";
            }
        }
        if ($changes || $gone) {
            $names = Performer::whereIntegerInRaw('id', array_keys($gone))->orderBy('id')->pluck('name')->implode(', ') ?: 'Seçdiyiniz adam';

            throw ValidationException::withMessages(['project' => implode(' ', [
                'Siz yazarkən bu siyahı dəyişib.', ...$gone ? ["{$names} artıq siyahıda deyil: işi bitib və ona borc yoxdur."] : [],
                $changes ? 'Dəyişən yerlər aşağıda göstərilib. Yazdıqlarınız yerindədir: yoxlayın və düyməni yenidən basın.' : 'Yoxlayın və düyməni yenidən basın.',
            ]), ...$changes]);
        }
    }

    /**
     * More than the debt is an advance. There is none in a closed project, and otherwise somebody has to have seen how much of it is one.
     *
     * @param  array<int, BigDecimal>  $sums
     * @param  ?string  $confirmed  the tick on the page, see mark()
     */
    public function mustBeMeant(array $sums, ?string $confirmed): void
    {
        $advances = $this->advances($sums);
        if ($advances !== [] && $this->project->isClosed()) {
            throw ValidationException::withMessages(array_combine(array_map(fn (int $who) => "rows.{$who}", array_keys($advances)), array_map(fn (int $who) => self::noAdvance($this->rows[$who]->sums), array_keys($advances))));
        }
        if ($advances !== [] && $confirmed !== self::mark($advances)) {
            $names = implode(', ', array_map(fn (int $who, BigDecimal $more) => "{$this->rows[$who]->performer->name} ".azn($more).' AZN', array_keys($advances), $advances));

            throw ValidationException::withMessages(['advance' => 'Cəmi '.azn(Debts::sum($sums))." AZN yazılıb. Borcdan çoxdur: {$names}. Bu pul avans olacaq. Avans verirsinizsə, bunu təsdiqləyin."]);
        }
    }

    /** @param array<int, BigDecimal> $sums. @return array<int, BigDecimal> what of them is more than is owed, by performer */
    public function advances(array $sums): array
    {
        $more = [];
        foreach ($this->rows as $who => $row) {
            if (isset($sums[$who]) && $sums[$who]->isGreaterThan($row->sums->debt)) {
                $more[$who] = $sums[$who]->minus($row->sums->debt);
            }
        }

        return $more;
    }

    /** What the tick beside an advance says "yes" to. With other sums it says nothing. @param array<int, BigDecimal> $advances by performer */
    public static function mark(array $advances): string
    {
        return seen(array_map(fn (BigDecimal $more) => (string) $more->toScale(2), $advances));
    }

    /** Why there is no advance in a project that is over. */
    public static function noAdvance(object $sums): string
    {
        return $sums->debt->isZero() ? 'Layihə bağlanıb və ona borc yoxdur.' : 'Layihə bağlanıb: yalnız borcu ödəmək olar, '.azn($sums->debt).' AZN.';
    }

    /** More than the debt is an advance. All of the debt of somebody whose terms are over is the last payment. @param object $sums one of Wages::$debts */
    public static function purpose(object $sums, BigDecimal $amount): string
    {
        $isOver = array_filter($sums->deals, fn (object $deal) => $deal->ends_on === null || $deal->ends_on >= day_after(today()->format('Y-m-d'))) === [];

        return match (true) {
            $amount->isGreaterThan($sums->debt) => 'advance',
            $amount->isEqualTo($sums->debt) && $isOver => 'last',
            default => 'part',
        };
    }
}
