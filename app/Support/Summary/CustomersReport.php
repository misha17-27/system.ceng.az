<?php

namespace App\Support\Summary;

use App\Models\Change;
use App\Models\Customer;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Support\Money\Debts;
use App\Support\Money\Settled;
use Brick\Math\BigDecimal;

/** "Sifarişçilərlə hesablaşma": what was signed, what has changed, what has come and what is still to come, all on one day. */
class CustomersReport implements Report
{
    private const SUMS = ['first', 'changes', 'now', 'came', 'rest', 'extra'];

    private readonly string $day;

    public function __construct(private readonly Choice $choice)
    {
        $this->day = $choice->day;
    }

    public static function keys(): array
    {
        return ['gun', 'sifarisci', 'layihe'];
    }

    public function words(): array
    {
        return $this->choice->words(self::keys());
    }

    public function hasDays(): bool
    {
        return false;
    }

    public function nothing(): string
    {
        return 'Davam edən və ya ödənişi qalan layihə yoxdur. Təhvil verilmiş və ya bağlanmış layihəni siyahıdan seçin.';
    }

    public function table(bool $isWhole = false, bool $isExcel = false): Table
    {
        $chosen = $this->choice->project;
        $projects = $chosen ? collect([$chosen->id => $chosen]) : $this->choice->projects->when($this->choice->customer(), fn ($all, Customer $one) => $all->where('customer_id', $one->id));
        $settled = new Settled($projects->keys()->all(), $this->day);
        // Handed over or closed, and nobody owes anybody anything: then it stands here only if somebody asks for it.
        $projects = $chosen ? $projects : $projects->filter(fn (Project $project) => $project->isGoingOn() || ! ($settled->of($project->id)->rest ?? Debts::sum([]))->isZero() || $settled->of($project->id)->extra?->isPositive());
        $names = Customer::whereIntegerInRaw('id', $projects->pluck('customer_id')->unique())->pluck('name', 'id');
        $rows = $projects->map(fn (Project $project) => Table::row(['name' => $project->title(), ...$this->cells($settled->of($project->id))], $chosen ? [] : ['name' => route('summary.customers', $this->choice->with(['layihe' => $project->id]))],
            ['name' => collect([$names[$project->customer_id], $settled->of($project->id)->first === null ? 'müqavilə yazılmayıb' : null])->filter()->implode(', ')], isSum: $chosen !== null))->values()->all();
        $rows = $chosen ? [...$rows, ...$this->papers($chosen)] : $rows;
        $sums = [];
        foreach (self::SUMS as $what) {
            $sums[$what] = Debts::sum($projects->map(fn (Project $project) => $settled->of($project->id)->{$what})->filter());
        }

        return new Table([
            'name' => ['Layihə', Table::TEXT, 46], 'first' => ['İlkin məbləğ', Table::MONEY, 17], 'changes' => ['Dəyişikliklər', Table::MONEY, 15], 'now' => ['İndiki məbləğ', Table::MONEY, 17], 'came' => ['Gəlib', Table::MONEY, 17], 'rest' => ['Müqavilə üzrə qalan məbləğ', Table::MONEY, 18], 'extra' => ['Artıq ödəniş', Table::MONEY, 15],
        ], count($rows), fn (int $from, ?int $many) => array_slice($rows, $from, $many), $chosen ? null : Table::row(['name' => 'Cəmi', ...$sums], isSum: true), ['Məbləğlər AZN ilədir.']);
    }

    /** What has not been signed has no sum, and that is not unknown either. */
    private function cells(object $sums): array
    {
        return array_map(fn (string $what) => $sums->{$what} ?? '', array_combine(self::SUMS, self::SUMS));
    }

    /** Every paper stands in the column that it has made: they add up to the row of the project. @return list<object> */
    private function papers(Project $project): array
    {
        $contract = $project->contract()->first();
        $rows = [];
        if ($contract && $contract->dated_on->format('Y-m-d') <= $this->day) {
            $rows[] = [$contract->dated_on->format('Y-m-d'), Table::row(['name' => $contract->title(), 'first' => $contract->amount === null ? null : BigDecimal::of($contract->amount)], ['name' => route('contracts.show', $project->id)], ['name' => $contract->dated_on->format('d.m.Y')])];
            foreach ($contract->approvedChanges->filter(fn (Change $change) => $change->decided_at->format('Y-m-d') <= $this->day) as $change) {
                $rows[] = [$change->decided_at->format('Y-m-d'), Table::row(['name' => "Dəyişiklik № {$change->number}", 'changes' => BigDecimal::of($change->amount)], $this->choice->user->seesChanges() ? ['name' => route('changes.show', $change->id)] : [], ['name' => $change->decided_at->format('d.m.Y')])];
            }
        }
        // What was turned back by that day has never come.
        $money = MoneyOperation::with('toAccount')->whereIn('kind', Settled::KINDS)->where('project_id', $project->id)->whereNull('reverses_id')->where('happened_on', '<', day_after($this->day))
            ->whereDoesntHave('reversal', fn ($back) => $back->where('happened_on', '<', day_after($this->day)))->orderBy('happened_on')->orderBy('id')->get();
        foreach ($money as $one) {
            $sum = BigDecimal::of($one->amount);
            $rows[] = [$one->happened_on->format('Y-m-d'), Table::row(['name' => $one->kind === 'customer_income' ? 'Daxilolma' : 'Sifarişçiyə qaytarılıb', 'came' => $one->kind === 'customer_income' ? $sum : $sum->negated()], $this->choice->user->seesCash() ? ['name' => route('cash', ['hesab' => $one->to_account_id ?? $one->from_account_id]).'#emeliyyatlar'] : [],
                ['name' => collect([$one->happened_on->format('d.m.Y'), $one->purposeName(), $one->document ? "sənəd № {$one->document}" : null, $one->reason])->filter()->implode(', ')])];
        }
        usort($rows, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return array_column($rows, 1);
    }
}
