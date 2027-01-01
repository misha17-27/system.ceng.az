<?php

namespace App\Support\Money;

use App\Models\Invoice;
use App\Models\User;
use App\Support\Words;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Invoices as the lists show them: with the part that belongs to the person's own projects. After some years there are thousands of them, so only what is shown is counted. */
class InvoiceRows
{
    /** @var array<int, string> the person's own projects, by id */
    private readonly array $titles;

    /** @var ?array<int, string> all of them, by id, as soon as a word is looked for */
    private ?array $suppliers = null;

    public function __construct(private readonly User $user)
    {
        $this->titles = $user->visibleProjects()->get(['projects.id', 'code', 'name'])->keyBy('id')->map->title()->all();
    }

    /** The newest first, own drafts on top. */
    public function query(): Builder
    {
        return Invoice::visibleTo($this->user)->orderByRaw("case when status = 'draft' then 0 else 1 end")->orderByDesc('dated_on')->orderByDesc('invoices.id');
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     * @param  ?array<string, SupplierDebt>  $debts  if somebody has counted those of their suppliers already
     * @return Collection<int, array{invoice: Invoice, projects: string, amount: BigDecimal, left: BigDecimal, state: string}> in the same order
     */
    public function of(Collection $invoices, ?array $debts = null): Collection
    {
        $projects = $this->projects($invoices->pluck('id')->all());
        $amounts = $left = [];
        foreach ($debts ?? $this->debts($invoices->pluck('supplier_id')->unique()->values()->all()) as $debt) {
            foreach ($debt->amounts as $invoice => $amount) {
                $amounts[$invoice][] = $amount;
                $left[$invoice][] = $debt->left[$invoice];
            }
        }

        return $invoices->toBase()->map(function (Invoice $invoice) use ($projects, $amounts, $left) {
            [$amount, $rest] = [Debts::sum($amounts[$invoice->id] ?? []), Debts::sum($left[$invoice->id] ?? [])];

            return ['invoice' => $invoice, 'amount' => $amount, 'left' => $rest, 'state' => $invoice->state($amount, $rest), 'projects' => $projects[$invoice->id] ?? ''];
        });
    }

    /**
     * What the person's projects owe.
     *
     * @param  ?array<int>  $supplierIds  null for all
     * @return array<string, SupplierDebt>
     */
    public function debts(?array $supplierIds = null): array
    {
        return Debts::load(array_keys($this->titles), $supplierIds);
    }

    /**
     * @param  array<string, SupplierDebt>  $debts
     * @return list<int> the invoices that are not paid to the end
     */
    public static function owed(array $debts): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(fn (SupplierDebt $debt) => array_keys(array_filter($debt->left, fn (BigDecimal $left) => $left->isPositive())), $debts)))));
    }

    /**
     * @param  array<string, SupplierDebt>  $debts
     * @return list<int> those of them that had to be paid by now, see SupplierDebt::overdue()
     */
    public static function late(array $debts): array
    {
        $owed = self::owed($debts);

        return $owed ? Invoice::whereIntegerInRaw('id', $owed)->pastDue()->pluck('id')->all() : [];
    }

    /** Adds, with "or", where an invoice itself may have the word: its number, its date, its supplier. */
    public function orHas(Builder $query, string $word, bool $isPart = false): Builder
    {
        $this->suppliers ??= DB::table('suppliers')->pluck('name', 'id')->all();

        return $query->orWhereRaw(...Words::in('number', $word, $isPart))->orWhereIntegerInRaw('supplier_id', Words::named($this->suppliers, $word))
            ->when($isPart || Words::isOfDay($word), fn (Builder $query) => $query->orWhereRaw(...Words::in(Words::day('dated_on'), $word)));
    }

    /** Adds the names of the person's projects in it. */
    public function orOfProject(Builder $query, string $word): Builder
    {
        return $query->orWhereIn('invoices.id', DB::table('invoice_lines')->select('invoice_id')->whereIntegerInRaw('project_id', Words::named($this->titles, $word)));
    }

    /**
     * @param  array<int>  $ids
     * @return array<int, string> the names of the person's projects, by invoice
     */
    public function projects(array $ids): array
    {
        $names = [];
        foreach (DB::table('invoice_lines')->whereIn(aside('project_id'), array_keys($this->titles))->whereIntegerInRaw('invoice_id', $ids)->distinct()->get(['invoice_id', 'project_id']) as $row) {
            $names[$row->invoice_id][] = $this->titles[$row->project_id];
        }

        return array_map(fn (array $titles) => implode(', ', collect($titles)->sort()->all()), $names);
    }
}
