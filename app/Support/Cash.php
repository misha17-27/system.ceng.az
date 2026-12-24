<?php

namespace App\Support;

use App\Models\Account;
use App\Models\MoneyOperation;
use Brick\Math\BigDecimal;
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

    /** @return Collection<int, object{day: string, account: int, change: BigDecimal, kind: string, back: bool}> one row for each end of an operation */
    private static function changes(?int $accountId = null): Collection
    {
        return DB::table('money_operations')
            ->when($accountId, fn ($query) => $query->where(fn ($query) => $query->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId)))
            ->get(['kind', 'from_account_id', 'to_account_id', 'amount', 'happened_on', 'reverses_id'])
            ->flatMap(function (object $row) {
                $amount = decimal($row->amount)->toScale(2);
                $end = fn (?int $account, BigDecimal $change) => $account === null ? [] : [(object) ['day' => substr($row->happened_on, 0, 10), 'account' => $account, 'change' => $change, 'kind' => $row->kind, 'back' => $row->reverses_id !== null]];

                return [...$end($row->from_account_id, $amount->negated()), ...$end($row->to_account_id, $amount)];
            });
    }

    /** @return array<int, BigDecimal> by account */
    public static function balances(): array
    {
        $balances = Account::pluck('opening_balance', 'id')->map(fn (mixed $opening) => BigDecimal::of($opening))->all();
        foreach (self::changes() as $row) {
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
        [$before, $after] = self::changes($account->id)->where('account', $account->id)->partition(fn (object $row) => $row->day <= $day);
        $lowest = $balance = $before->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->change), BigDecimal::of($account->opening_balance));
        foreach ($after->groupBy('day')->sortKeys() as $rows) {
            $balance = $rows->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->change), $balance);
            $lowest = BigDecimal::min($lowest, $balance);
        }

        return $lowest;
    }

    /**
     * What happened to every account in a period. An operation that was turned back leaves the same column it had entered.
     *
     * @return Collection<int, array{name: string, start: BigDecimal, income: BigDecimal, paid: BigDecimal, in: BigDecimal, out: BigDecimal, corrected: BigDecimal, end: BigDecimal}> one row for an account
     */
    public static function report(string $from, string $to): Collection
    {
        $changes = self::changes()->where('day', '<=', $to)->groupBy('account');

        return Account::orderBy('id')->whereDate('opened_on', '<=', $to)->get()->toBase()->map(function (Account $account) use ($changes, $from) {
            [$old, $new] = $changes->get($account->id, collect())->partition(fn (object $row) => $row->day < $from);
            $sum = fn (Collection $rows) => Debts::sum($rows->pluck('change'));
            $of = fn (string ...$kinds) => $new->whereIn('kind', $kinds);
            $start = $sum($old)->plus($account->opening_balance);
            $came = fn (object $row) => $row->change->isPositive() !== $row->back;

            return [
                'name' => $account->name, 'start' => $start,
                'income' => $sum($of('customer_income')), 'paid' => $sum($of(...MoneyOperation::PAYMENTS))->negated(),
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
        $text('A2', "{$day($from)} – {$day($to)}, AZN");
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
