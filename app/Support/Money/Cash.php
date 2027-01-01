<?php

namespace App\Support\Money;

use App\Models\Account;
use App\Models\MoneyOperation;
use App\Models\ScheduleTask;
use App\Support\Exact;
use App\Support\Workbook;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** Balances of the cash boxes and bank accounts, counted from the operations. */
class Cash
{
    /** What the report for a period shows about an account. */
    public const COLUMNS = [
        'start' => 'Əvvəlki qalıq', 'income' => 'Daxilolma', 'paid' => 'Ödənişlər', 'in' => 'Köçürmə ilə gəlib', 'out' => 'Köçürmə ilə gedib', 'corrected' => 'Düzəlişlər', 'end' => 'Son qalıq',
    ];

    /**
     * What left the accounts, as a negative number, and what came to them.
     *
     * @param  callable(Builder, string): mixed  $only  says which operations; the second one is the column of the account
     * @param  array<string, string>  $apart  what is not to be added together, name => column
     * @return Collection<int, object{account: int, change: BigDecimal}>
     */
    private static function changes(callable $only, array $apart = []): Collection
    {
        return collect(['from_account_id', 'to_account_id'])->flatMap(function (string $end) use ($only, $apart) {
            $query = DB::table('money_operations')->whereNotNull($end)->groupBy($end, ...array_map(DB::raw(...), array_values($apart)));
            $only($query, $end);

            return $query->get(["{$end} as account", Exact::sum('amount', 'change'), ...array_map(fn (string $name) => DB::raw("{$apart[$name]} as {$name}"), array_keys($apart))])->each(function (object $row) use ($end) {
                $sum = decimal($row->change)->toScale(2);
                $row->change = $end === 'to_account_id' ? $sum : $sum->negated();
            });
        });
    }

    /** @return array<int, BigDecimal> by account */
    public static function balances(): array
    {
        $balances = Account::pluck('opening_balance', 'id')->map(fn (mixed $opening) => BigDecimal::of($opening))->all();
        foreach (self::changes(fn () => null) as $row) {
            $balances[$row->account] = $balances[$row->account]->plus($row->change);
        }

        return $balances;
    }

    /** @return array<int, string> for the lists in the forms; only for those who write about money */
    public static function choices(): array
    {
        $balances = self::balances();

        return Account::orderBy('id')->get()->mapWithKeys(fn (Account $account) => [$account->id => "{$account->name}, qalıq: ".azn($balances[$account->id]).' AZN'])->all();
    }

    /** The lowest end-of-day balance from this day on. What leaves on that day must be there on every later day too. */
    public static function lowest(Account $account, string $day): BigDecimal
    {
        $lowest = $balance = self::changes(fn (Builder $query, string $end) => $query->where($end, $account->id)->where('happened_on', '<', day_after($day)))
            ->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->change), BigDecimal::of($account->opening_balance));
        $later = self::changes(fn (Builder $query, string $end) => $query->where($end, $account->id)->where('happened_on', '>=', day_after($day)), ['day' => 'happened_on']);
        foreach ($later->groupBy('day')->sortKeys() as $rows) {
            $balance = $rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->change), $balance);
            $lowest = BigDecimal::min($lowest, $balance);
        }

        return $lowest;
    }

    /**
     * What happened to every account in a period. An operation that was turned back leaves the same column it had entered, and what was given back to a customer makes the income smaller.
     *
     * @return Collection<int, array{name: string, start: BigDecimal, income: BigDecimal, paid: BigDecimal, in: BigDecimal, out: BigDecimal, corrected: BigDecimal, end: BigDecimal}> one row for an account
     */
    public static function report(string $from, string $to): Collection
    {
        $before = self::changes(fn (Builder $query) => $query->where('happened_on', '<', $from))->groupBy('account');
        $changes = self::changes(fn (Builder $query) => $query->where('happened_on', '>=', $from)->where('happened_on', '<', day_after($to)), [
            'kind' => 'kind', 'back' => 'case when reverses_id is null then 0 else 1 end',
        ])->groupBy('account');

        return Account::orderBy('id')->whereDate('opened_on', '<=', $to)->get()->toBase()->map(function (Account $account) use ($before, $changes) {
            [$old, $new] = [$before->get($account->id, collect()), $changes->get($account->id, collect())];
            $sum = fn (Collection $rows) => Debts::sum($rows->pluck('change'));
            $of = fn (string ...$kinds) => $new->whereIn('kind', $kinds);
            $start = $sum($old)->plus($account->opening_balance);
            $came = fn (object $row) => $row->change->isPositive() !== (bool) $row->back;

            return [
                'name' => $account->name, 'start' => $start,
                'income' => $sum($of('supplier_refund', ...Settled::KINDS)), 'paid' => $sum($of(...MoneyOperation::PAYMENTS))->negated(),
                'in' => $sum($of('transfer')->filter($came)), 'out' => $sum($of('transfer')->reject($came))->negated(),
                'corrected' => $sum($of('correction')), 'end' => $start->plus($sum($new)),
            ];
        });
    }

    /** @return array<string, BigDecimal> all accounts together, by column */
    public static function total(Collection $rows): array
    {
        return array_map(fn (string $column) => Debts::sum($rows->pluck($column)), array_combine(array_keys(self::COLUMNS), array_keys(self::COLUMNS)));
    }

    /** The same report as an Excel book. */
    public static function sheet(string $from, string $to): Spreadsheet
    {
        $rows = self::report($from, $to);
        $day = fn (string $date) => Carbon::parse($date)->format('d.m.Y');
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Kassa və bank');
        // A name typed by a person stays a text, even if it starts like a formula.
        $text = fn (string $cell, string $value) => $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
        $text('A1', 'Kassa və bank hesabatı');
        $text('A2', ScheduleTask::days($from, $to).', AZN');
        foreach (['Hesab', ...array_values(self::COLUMNS)] as $index => $name) {
            $text(chr(65 + $index).'4', $name);
        }
        $line = 5;
        foreach ([...$rows, ['name' => 'Cəmi', ...self::total($rows)]] as $row) {
            $text("A{$line}", $row['name']);
            foreach (array_keys(self::COLUMNS) as $index => $column) {
                $sheet->setCellValueExplicit(chr(66 + $index).$line, (string) $row[$column], DataType::TYPE_NUMERIC);
            }
            $line++;
        }
        $last = $line - 1;
        $sheet->getStyle("B5:H{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('A1:H4')->getFont()->setBold(true);
        $sheet->getStyle("A{$last}:H{$last}")->getFont()->setBold(true);
        $sheet->getStyle('B4:H4')->getAlignment()->setHorizontal('right');
        $sheet->getColumnDimension('A')->setWidth(34);
        foreach (range('B', 'H') as $column) {
            $sheet->getColumnDimension($column)->setWidth(20);
        }
        Workbook::forPaper($sheet, 4);

        return $book;
    }
}
