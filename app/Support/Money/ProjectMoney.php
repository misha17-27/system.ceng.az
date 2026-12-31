<?php

namespace App\Support\Money;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Support\Labour\Undone;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** The money of one project. These sums are about different things, and only cost() and "debt" add some of them up. */
class ProjectMoney
{
    /** Where the money of a project goes. */
    public const PARTS = ['suppliers' => 'Təchizatçılar', 'performers' => 'Ustalar və texnika', 'expenses' => 'Əlavə xərclər'];

    /** Invoices of the project, their discount and delivery included. */
    public BigDecimal $invoiced;

    /** What has left the accounts for this project, advances included. */
    public BigDecimal $paid;

    /** Everything that is still owed: invoices, what masters have earned, and expenses. */
    public BigDecimal $debt;

    /** Invoices that are still to be paid. */
    public BigDecimal $owed;

    /** What suppliers have been paid ahead. */
    public BigDecimal $advance;

    /** Delivery less the discounts of the invoices. */
    public BigDecimal $beside;

    public BigDecimal $expenses;

    /** @var array<string, object{paid: BigDecimal, debt: BigDecimal, advance: BigDecimal}> what "paid" and "debt" are made of, by the keys of PARTS. Not everybody may see all of it, see partsFor() */
    public readonly array $parts;

    /** @var array<string, SupplierDebt> what the debt is made of, see Debts::totals() */
    public readonly array $debts;

    /** What masters, crews and contractors have earned here, with the installation in the invoices, see Wages::of(). */
    public readonly object $wages;

    /** Whether there is anything between the company and a master here. */
    private readonly bool $hasPerformers;

    /** @var array<string, array{BigDecimal, list<string>}> */
    private array $worth = [];

    private readonly Sums $sums;

    /** @param  ?Sums  $sums  if there are other projects on the page, too */
    public function __construct(private readonly Project $project, ?Sums $sums = null)
    {
        $this->sums = $sums ?? new Sums([$project->id]);
        ['debts' => $this->debts, 'expenses' => $this->expenses, 'paid' => $paid] = $this->sums->of($project->id);
        $this->wages = $this->sums->wages()->of($project->id);
        $this->hasPerformers = in_array($project->id, array_column($this->sums->wages()->debts, 'project'), true);
        $debts = collect($this->debts);
        $this->invoiced = Debts::sum($debts->pluck('invoiced'));
        $this->owed = Debts::sum($debts->map->debt());
        $this->advance = Debts::sum($debts->pluck('advance'));
        $this->beside = Debts::sum($debts->pluck('beside'));
        $this->parts = [
            'suppliers' => (object) ['paid' => Debts::sum($debts->pluck('paid')), 'debt' => $this->owed, 'advance' => $this->advance],
            'performers' => $this->wages,
            'expenses' => (object) ['paid' => $paid, 'debt' => $this->expenses->minus($paid), 'advance' => Debts::sum([])],
        ];
        $this->paid = Debts::sum(array_column($this->parts, 'paid'));
        $this->debt = Debts::sum(array_column($this->parts, 'debt'));
    }

    /** Whether something in these sums is closed to this person: whoever sees the invoices need not know what masters earn. Then no total of what is paid and owed may say it either, or it could be counted out of the others. */
    public function isClosedTo(User $user): bool
    {
        return $this->hasPerformers && ! $user->seesWages();
    }

    /** @return array<string, object{paid: BigDecimal, debt: BigDecimal, advance: BigDecimal}> what this person may see of $parts */
    public function partsFor(User $user): array
    {
        return $user->seesWages() ? $this->parts : array_diff_key($this->parts, ['performers' => true]);
    }

    /** The contract as it is now, what the customer has paid and what is still to come. @return object see Settled::of() */
    public function settled(): object
    {
        return $this->sums->settled($this->project->id);
    }

    /** What has come from the customer less what has left the accounts for the project. */
    public function flow(): BigDecimal
    {
        return $this->settled()->came->minus($this->paid);
    }

    /** @return array<string, ItemStock> by position. It takes longer than all the sums above, and not everyone may see what the material costs */
    public function materials(): array
    {
        return $this->sums->materials($this->project->id);
    }

    /**
     * @param  string  $what  usedValue, lostValue or value, see ItemStock
     * @return array{BigDecimal, list<string>} the sum of what is known, and the positions that are not known, or only in part
     */
    private function worth(string $what): array
    {
        if (! isset($this->worth[$what])) {
            [$sum, $unknown] = [Debts::sum([]), []];
            foreach ($this->materials() as $ref => $item) {
                $value = $item->{$what}();
                $sum = $sum->plus($value ?? 0);
                if ($value === null || $value->isPositive() && $item->hasUnpriced()) {
                    $unknown[] = (string) $ref;
                }
            }
            $this->worth[$what] = [$sum, $unknown];
        }

        return $this->worth[$what];
    }

    /** Material used up by approved reports. Null means that nothing of it is known yet, and that is not zero. */
    public function used(): ?BigDecimal
    {
        return $this->known('usedValue');
    }

    /** Written off. Null as in used(). */
    public function lost(): ?BigDecimal
    {
        return $this->known('lostValue');
    }

    /** What of the used material was never in the estimate, see ExtraMaterial. What has become a line since is no part of it, and what was written off is a loss like any other: it is the kind "kenar" of Costs. */
    public function outside(): BigDecimal
    {
        $known = $this->sums->became($this->project->id);

        return Debts::sum(array_filter(array_map(fn (string $ref, ItemStock $item) => str_starts_with($ref, 'e') && ! isset($known[$ref]) ? $item->usedValue() : null, array_map(strval(...), array_keys($this->materials())), $this->materials())));
    }

    /** How many materials that were used up or written off have a delivery whose price is not known. Those with no known price at all are not in the sum. */
    public function usedUnknown(): int
    {
        return count($this->gone());
    }

    /** @return list<string> which materials these are */
    private function gone(): array
    {
        return array_values(array_unique([...$this->worth('usedValue')[1], ...$this->worth('lostValue')[1]]));
    }

    /** What was used up and written off, delivery less discount, what masters and machines have earned, the installation in the invoices, and the expenses. A payment does not change it. Null as in used(). */
    public function cost(): ?BigDecimal
    {
        $cost = Debts::sum(array_filter([$this->used(), $this->lost(), $this->beside, $this->wages->accrued, $this->wages->montage, $this->expenses]));

        return $cost->isZero() && $this->usedUnknown() ? null : $cost;
    }

    /** Something of the cost is not known yet: the price of a material, see unpriced(), or what somebody has earned, see undone(). */
    public function isPart(): bool
    {
        return $this->usedUnknown() > 0 || $this->wages->isPart;
    }

    /** @return list<string> the positions of which something was used up, written off or is on hand, and nobody knows what all of it has cost */
    public function unpriced(): array
    {
        return array_values(array_unique([...$this->gone(), ...$this->worth('value')[1]]));
    }

    /**
     * Why the cost is "natamam". Whatever page, Excel or paper has this sum says it with these words.
     *
     * @param  bool  $withStock  what lies on the site counts as well: the page shows its value, too
     * @return list<object{text: string, names: list<array{string, string}>, more: int, all: string, then: string, do: ?array{string, string, string}}> names: what it is about, and where it is put right, or an empty text if this person may not go there; more: how many are not named; all: where they are; then: what has to happen
     */
    public function reasons(User $user, bool $withStock = false): array
    {
        [$id, $found] = [$this->project->id, []];
        $add = function (string $text, array $names = [], int $more = 0, string $all = '', string $then = '', ?array $do = null) use (&$found): void {
            $found[] = (object) ['text' => $text, 'names' => $names, 'more' => max(0, $more), 'all' => $all, 'then' => $then, 'do' => $do];
        };
        if ($unpriced = $withStock ? $this->unpriced() : $this->gone()) {
            $names = Items::many($this->project, array_slice($unpriced, 0, 5))->map(fn (EstimateLine|ExtraMaterial $item) => ["{$item->name} ({$item->code()})", $user->seesStock() ? route('stock.item', [$id, $item->ref()]) : ''])->values()->all();
            $add('Alış qiyməti məlum deyil', $names, count($unpriced) - 5, $user->seesStock() ? route('stock', $id) : '', $this->project->isClosed() ? 'Layihə bağlıdır: invoys yalnız layihə yenidən açılandan sonra yazıla bilər.' : 'İnvoys yazılanda qiymət özü görünəcək.', $user->editsMoney() && ! $this->project->isClosed() ? [route('invoices.create'), 'İnvoysu yazın', ', qiymət özü görünəcək.'] : null);
        }
        if ($this->isClosedTo($user)) {
            $this->wages->isPart && $add('Bəzi iş haqları hələ məlum deyil');

            return $found;
        }
        foreach ($this->undone()->groupBy('kind') as $kind => $some) {
            $add(Undone::KINDS[$kind], $some->take(5)->map(fn (Undone $one) => [$one->name, $one->url($user)])->values()->all(), $some->count() - 5, route('deals', $id));
        }

        return $found;
    }

    /** One of them for Excel and for paper, where nothing can be pressed. @param object $reason see reasons() */
    public static function inWords(object $reason): string
    {
        $names = implode('; ', array_column($reason->names, 0)).($reason->more ? " və daha {$reason->more}" : '');

        return $reason->text.($names === '' ? '' : ": {$names}").'.';
    }

    /** @return Collection<int, Undone> why something that masters have earned is not in the cost */
    public function undone(): Collection
    {
        return $this->wages->isPart ? Undone::of($this->project, $this->sums->wages())->filter(fn (Undone $one) => $one->isPart())->values() : collect();
    }

    /** Material on hand at the average price. Null as in used(). */
    public function stockValue(): ?BigDecimal
    {
        return $this->known('value');
    }

    /** @param string $what see worth() */
    private function known(string $what): ?BigDecimal
    {
        [$value, $unknown] = $this->worth($what);

        return $value->isZero() && $unknown ? null : $value;
    }

    public function stockUnknown(): int
    {
        return count($this->worth('value')[1]);
    }
}
