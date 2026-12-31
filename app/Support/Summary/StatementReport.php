<?php

namespace App\Support\Summary;

use App\Models\Invoice;
use App\Models\Performer;
use App\Models\Supplier;
use App\Support\Exact;
use App\Support\Money\Debts;
use App\Support\Money\Wages;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** "Hesablaşma çıxarışı": whom the company owes something today and who has an advance, or day by day how it has come to that with one of them. */
class StatementReport implements Report
{
    /** He has earned more than stands here, and nobody has written how much. */
    private const UNPRICED = 'Natamam: bəzi hesablamaların qiyməti hələ yazılmayıb, onlar borca daxil deyil.';

    private readonly Supplier|Performer|null $whom;

    public function __construct(private readonly Choice $choice)
    {
        $this->whom = $choice->whom();
    }

    public static function keys(): array
    {
        return ['kim', 'ad', 'dovr', 'layihe'];
    }

    /** The list of everybody is about today and not about a period, and one account is not looked for by a name. */
    public function words(): array
    {
        return $this->whom === null ? [today()->format('d.m.Y').' tarixinə', ...$this->choice->words(['ad', 'layihe'])] : $this->choice->words(['kim', 'dovr', 'layihe']);
    }

    public function whom(): Supplier|Performer|null
    {
        return $this->whom;
    }

    public function hasDays(): bool
    {
        return $this->whom !== null;
    }

    public function nothing(): string
    {
        return match (true) {
            $this->whom !== null => 'Seçdiyiniz dövrdə heç nə yoxdur. Başqa dövr və ya layihə seçin.',
            $this->choice->has('ad') => 'Bu adla borc və ya avans yoxdur. Başqa ad yazın.',
            default => 'Bu gün borc və avans yoxdur. İnvoys, hesablama və ya xərc yazılanda burada görünəcək.',
        };
    }

    public function table(bool $isWhole = false, bool $isExcel = false): Table
    {
        return $this->whom === null ? $this->everybody() : $this->account();
    }

    /** All that is owed today: together it is the debt of the panel. An advance does not cover the debt to somebody else, and neither does one of another project. */
    private function everybody(): Table
    {
        [$user, $ids, $zero] = [$this->choice->user, $this->choice->projectIds(), Debts::sum([])];
        [$groups, $unknown] = [[], []];
        $people = fn (iterable $debts, callable $whose, callable $owed, array $unknown = []) => collect($debts)->groupBy($whose)->map(fn ($some) => [Debts::sum($some->map(fn ($one) => $owed($one)[0])), Debts::sum($some->map(fn ($one) => $owed($one)[1]))])->reject(fn (array $sums, int $who) => $sums[0]->isZero() && $sums[1]->isZero() && ! isset($unknown[$who]));
        if ($user->seesCash()) {
            $groups['Təchizatçılar'] = ['t', Supplier::class, $people(Debts::totals($ids), fn ($debt) => $debt->supplierId, fn ($debt) => [$debt->debt(), $debt->advance])];
        }
        if ($user->seesWages()) {
            $debts = (new Wages($ids, hasJobs: false))->debts;
            // He has earned something, and nobody has written how much: he stands in the list, whatever the rest comes to.
            $unknown = array_flip(array_column(array_filter($debts, fn (object $debt) => $debt->unpriced > 0), 'performer'));
            $groups['Ustalar və texnika'] = ['u', Performer::class, $people($debts, fn ($debt) => $debt->performer, fn ($debt) => [$debt->debt, $debt->advance], $unknown)];
        }
        [$rows, $all] = [[], [$zero, $zero]];
        $words = array_filter(explode(' ', Text::fold($this->choice->word('ad'))));
        // These sums are of today, so the account behind a name ends today, too, also in the first days of a month, when a report begins with the month before.
        [$from, $until] = [$this->choice->from, $this->choice->until];
        $days = $until === null || $until === today()->format('Y-m-d') ? [] : ['dovr' => $from === null ? 'butun' : null, 'bas' => $from, 'son' => null];
        $add = function (string $title, array $some) use (&$rows, &$all): void {
            if ($some !== []) {
                $sums = [Debts::sum(array_map(fn (object $row) => $row->cells['debt'], $some)), Debts::sum(array_filter(array_map(fn (object $row) => $row->cells['advance'], $some), is_object(...)))];
                $rows = [...$rows, Table::row(['name' => $title, 'debt' => $sums[0], 'advance' => $sums[1]], isSum: true), ...$some];
                $all = [$all[0]->plus($sums[0]), $all[1]->plus($sums[1])];
            }
        };
        foreach ($groups as $title => [$mark, $model, $sums]) {
            $names = $model::whereIntegerInRaw('id', $sums->keys())->orderBy('name')->pluck('name', 'id')->filter(fn (string $name) => array_all_in($words, Text::fold($name)));
            $add($title, $names->map(fn (string $name, int $id) => Table::row(['name' => $name, 'debt' => $sums[$id][0], 'advance' => $sums[$id][1]], ['name' => route('summary.statement', $this->choice->with(['kim' => "{$mark}{$id}", 'ad' => null, ...$days]))], ['debt' => $mark === 'u' && isset($unknown[$id]) ? 'natamam' : '']))->values()->all());
        }
        if ($user->seesCash()) {
            $paid = '(select '.Exact::added(Exact::coins('payment_allocations.amount')).' from payment_allocations join money_operations on money_operations.id = payment_allocations.operation_id where payment_allocations.expense_id = expenses.id and not exists (select 1 from money_operations as back where back.reverses_id = money_operations.id))';
            $open = DB::table('expenses')->whereIntegerInRaw('project_id', $ids)->whereNull('cancelled_at')->select('id', 'project_id', 'payee', 'spent_on')->selectRaw(Exact::coins('amount')." - {$paid} as coins");
            $unpaid = DB::query()->fromSub($open, 'open')->where('coins', '>', 0)->orderBy('spent_on')->orderBy('id')->select('*')->addSelect(Exact::shown('coins', 2, 'rest'))->get()->filter(fn (object $row) => array_all_in($words, Text::fold($row->payee)));
            $add('Ödənilməmiş xərclər', $unpaid->map(fn (object $row) => Table::row(['name' => $row->payee, 'debt' => decimal($row->rest)->toScale(2), 'advance' => ''], $user->seesMoney() ? ['name' => route('expenses.show', $row->id)] : [], ['name' => Carbon::parse($row->spent_on)->format('d.m.Y').", {$this->choice->projects[$row->project_id]->title()}"]))->values()->all());
        }
        $isPart = ! $user->seesCash() || ! $user->seesWages();
        $lacks = array_filter($rows, fn (object $row) => ($row->hints['debt'] ?? '') !== '') !== [];

        return new Table(['name' => ['Ad', Table::TEXT, 46], 'debt' => ['Borc, AZN', Table::MONEY, 18], 'advance' => ['Avans, AZN', Table::MONEY, 18]], count($rows), fn (int $from, ?int $many) => array_slice($rows, $from, $many),
            // Whoever sees only a part must not find out the rest by subtraction.
            $isPart ? null : Table::row(['name' => 'Cəmi', 'debt' => $all[0], 'advance' => $all[1]], isSum: true), [$isPart ? 'Bəzi məbləğlər sizə bağlıdır.' : 'Bir layihənin və ya bir adamın avansı başqasının borcunu bağlamır, ona görə bu iki məbləğ bir-birindən çıxılmır.', ...$lacks ? [self::UNPRICED] : []],
            partial: $lacks ? ['Borc, AZN'] : [], isNoted: true);
    }

    private function account(): Table
    {
        [$user, $ids] = [$this->choice->user, $this->choice->projectIds()];
        $today = today()->format('Y-m-d');
        $until = $this->choice->until ?? $today;
        $statement = $this->whom instanceof Supplier ? Statement::ofSupplier($this->whom->id, $ids) : Statement::ofPerformer($this->whom->id, $ids);
        [$rows, $debt, $advance, $lacks] = [[], Debts::sum([]), Debts::sum([]), false];
        $isAdvance = fn (BigDecimal $rest) => $rest->isNegative() ? 'avans' : '';
        $parts = $statement->within($this->choice->from, $until);
        foreach ($this->choice->projects->only(array_keys($parts)) as $id => $project) {
            $part = $parts[$id];
            if ($this->choice->from !== null) {
                $rows[] = Table::row(['project' => $project->code, 'day' => $this->choice->from, 'name' => 'Əvvəlki qalıq', 'rest' => $part->opening], hints: ['rest' => $isAdvance($part->opening)], isSum: true);
            }
            foreach ($part->rows as $row) {
                $rows[] = Table::row(['project' => $project->code, 'day' => $row->day, 'name' => $row->what, 'more' => $row->amount === null ? null : ($row->amount->isPositive() ? $row->amount : ''), 'less' => $row->amount?->isNegative() ? $row->amount->negated() : '', 'rest' => $row->rest],
                    ($url = $this->urlOf($row)) ? ['name' => $url] : [], ['rest' => $isAdvance($row->rest)]);
            }
            $lacks = $lacks || $part->unknown > 0;
            $rows[] = Table::row(['project' => $project->code, 'day' => $until, 'name' => 'Son qalıq', 'rest' => $part->closing], hints: ['rest' => implode(', ', array_filter([$isAdvance($part->closing), $part->unknown > 0 ? 'natamam' : '']))], isSum: true);
            [$debt, $advance] = [$debt->plus(BigDecimal::max($part->closing, 0)), $advance->plus(BigDecimal::max($part->closing->negated(), 0))];
        }
        $left = $this->whom instanceof Supplier && $until === $today ? $this->unpaid($ids) : [];

        return new Table([
            'name' => ['Sənəd', Table::TEXT, 44], 'project' => ['Layihə', Table::TEXT, 10], 'day' => ['Gün', Table::DAY, 12], 'more' => ['Artıb, AZN', Table::MONEY, 16], 'less' => ['Azalıb, AZN', Table::MONEY, 16], 'rest' => ['Qalıq, AZN', Table::MONEY, 16],
        ], count($rows = [...$rows, ...$left]), fn (int $from, ?int $many) => array_slice($rows, $from, $many), null, array_values(array_filter([
            'Borc: '.azn($debt).' AZN.'.($advance->isPositive() ? ' Avans: '.azn($advance).' AZN. Bir layihənin avansı başqa layihənin borcunu bağlamır.' : ''),
            $lacks ? self::UNPRICED : null,
        ])), ['Borc, AZN' => $debt, ...$advance->isPositive() ? ['Avans, AZN' => $advance] : []], $lacks ? ['Borc, AZN'] : [], isNoted: true);
    }

    /** What of the debt of today every invoice still has. @return list<object> */
    private function unpaid(array $ids): array
    {
        $left = [];
        foreach (Debts::load($ids, $this->whom->id) as $debt) {
            foreach (array_filter($debt->left, fn (BigDecimal $rest) => $rest->isPositive()) as $invoice => $rest) {
                $left[] = [$invoice, $debt->projectId, $rest];
            }
        }
        $invoices = Invoice::findMany(array_column($left, 0))->keyBy('id');
        $rows = array_map(fn (array $one) => Table::row(['project' => $this->choice->projects[$one[1]]->code, 'day' => $invoices[$one[0]]->dated_on->format('Y-m-d'), 'name' => $invoices[$one[0]]->title(), 'rest' => $one[2]], ['name' => route('invoices.show', $one[0])], ['name' => $invoices[$one[0]]->due_on ? 'son ödəniş: '.$invoices[$one[0]]->due_on->format('d.m.Y') : '']), $left);

        return $rows === [] ? [] : [Table::row(['name' => 'Ödənilməmiş invoyslar', 'rest' => Debts::sum(array_column($left, 2))], isSum: true), ...$rows];
    }

    private function urlOf(object $row): ?string
    {
        $user = $this->choice->user;

        return match (true) {
            $row->type === 'invoice' && $row->id !== null => $user->seesMoney() ? route('invoices.show', $row->id) : null,
            $row->type === 'return' => $user->seesStock() ? route('stock.item', [$row->project_id, $row->id]) : null,
            $row->type === 'accrual' => route('deals.show', $row->id),
            $row->type === 'operation' => $user->seesMoney() ? route('payments.show', $row->id) : null,
            default => null,
        };
    }
}
