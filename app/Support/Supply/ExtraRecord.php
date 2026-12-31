<?php

namespace App\Support\Supply;

use App\Models\ExtraMaterial;
use App\Models\User;
use App\Support\Money\Coverage;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the record of a material outside the estimate says beside its reason: how much there is of it, what that costs the company, and who answers for it.
 * It costs what has come at its price, what was invoiced beyond that at the price of the invoice and what is on its way beyond that at the price of the order. Only what is asked for beyond all this has no price yet.
 */
readonly class ExtraRecord
{
    /**
     * @param  array<string, BigDecimal>  $figures  how much there is of it, by its name on the page
     * @param  list<?BigDecimal>  $sums  what the company pays for every part of it, null for a part whose price nobody knows. Empty if it pays nothing, and for those who do not see purchase prices
     * @param  list<string>  $people  who has confirmed it, or as long as nobody has, who can
     */
    private function __construct(private array $figures, private array $sums, public array $people) {}

    /**
     * Everything is read once for the whole list.
     *
     * @param  Collection<int, ExtraMaterial>  $extras  of one project or of several
     * @param  ?array<string, ItemStock>  $stock  if it has been counted already, see Supply::stock()
     * @return array<int, self> by material
     */
    public static function of(Collection $extras, User $user, ?array $stock = null): array
    {
        if ($extras->isEmpty()) {
            return [];
        }
        $extras = $extras->toBase()->keyBy(fn (ExtraMaterial $extra) => $extra->ref());
        [$projects, $refs, $none, $sees] = [$extras->pluck('project_id')->unique()->values()->all(), $extras->keys()->all(), BigDecimal::zero(), $user->seesCosts()];
        [$asked, $bought, $given] = [Supply::asked($projects, $refs), Supply::bought($projects, $refs), Supply::bought($projects, $refs, 'customer')];
        $coming = Supply::arriving($projects, $refs)->filter(fn (object $row) => $row->left->isPositive())->groupBy(Supply::ref(...));
        // By position, and there by supplier: an invoice speaks of the goods of its own supplier.
        $billed = [];
        foreach (Coverage::load($projects, refs: $refs) as $key => $goods) {
            $billed[explode('.', $key)[2]][$goods->supplier_id] = $goods;
        }
        if ($sees) {
            $open = Supply::requested($projects, $refs);
            $stock ??= $bought ? Supply::stock($projects, array_keys($bought)) : [];
        }
        [$people, $records] = [self::people($extras), []];
        foreach ($extras as $ref => $extra) {
            [$own, $onWay, $bills, $sums] = [$bought[$ref] ?? $none, $coming->get($ref, collect()), $billed[$ref] ?? [], []];
            $here = $own->plus($given[$ref] ?? 0);
            if ($sees && $own->isPositive()) {
                array_push($sums, $stock[$ref]->paid($own), ...$stock[$ref]->hasUnpriced() ? [null] : []);
            }
            [$ahead, $known] = [array_map(fn (Coverage $goods) => $goods->ahead(), $bills), $here];
            // What is on its way and in an invoice already is paid once, so there the invoice is about the oldest order.
            $covered = array_map(fn (array $lines) => BigDecimal::sum($none, ...array_column($lines, 'rest')), $ahead);
            foreach (array_merge(...array_values($ahead)) as $line) {
                [$sums[], $known] = [$line['price']->multipliedBy($line['rest'])->toScale(2, RoundingMode::HalfUp), $known->plus($line['rest'])];
            }
            foreach ($onWay->sortBy('id') as $row) {
                $same = BigDecimal::min($row->left, $covered[$row->supplier_id] ?? $none);
                $covered[$row->supplier_id] = ($covered[$row->supplier_id] ?? $none)->minus($same);
                if (($left = $row->left->minus($same))->isPositive()) {
                    [$sums[], $known] = [$row->price === null ? null : decimal($row->price)->multipliedBy($left)->toScale(2, RoundingMode::HalfUp), $known->plus($left)];
                }
            }
            $wanted = $asked[$ref] ?? $none;
            // Nobody has ordered it yet, so there is no price that anybody could know. A request stays open for goods that have come without an order, and they are not missing.
            if ($sees && BigDecimal::min($open[$ref] ?? $none, $wanted->minus($known))->isPositive()) {
                $sums[] = null;
            }
            // Once the goods are here, their invoice has nothing to add.
            $invoiced = array_filter($ahead) ? BigDecimal::sum($none, ...array_map(fn (Coverage $goods) => $goods->billed(), array_values($bills))) : $none;
            $figures = ['istənilib' => $wanted, 'invoysda' => $invoiced, 'yoldadır' => $onWay->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->left), $none), 'gəlib' => $here];
            $records[$extra->id] = new self(array_filter($figures, fn (BigDecimal $figure) => $figure->isPositive()), $sees ? $sums : [], $people[$ref]);
        }

        return $records;
    }

    /**
     * Those who are told that it waits for them, see Project::inCharge().
     *
     * @param  Collection<string, ExtraMaterial>  $extras
     * @return array<string, list<string>> by position
     */
    private static function people(Collection $extras): array
    {
        $active = fn (Role $role) => User::where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->where('role', $role->value))->orderBy('users.id');
        [$done, $open] = $extras->partition(fn (ExtraMaterial $extra) => $extra->isApproved());
        $who = User::findMany($done->pluck('approved_by')->filter()->unique())->pluck('full_name', 'id');
        $teams = $open->isEmpty() ? collect() : $active(Role::Estimator)->join('project_user', 'project_user.user_id', '=', 'users.id')->whereIntegerInRaw('project_id', $open->pluck('project_id')->unique()->all())
            ->get(['project_id', 'full_name'])->toBase()->groupBy('project_id')->map(fn (Collection $team) => $team->pluck('full_name')->all());
        $directors = $open->every(fn (ExtraMaterial $extra) => $teams->has($extra->project_id)) ? [] : $active(Role::Director)->pluck('full_name')->all();

        return $extras->map(fn (ExtraMaterial $extra) => $extra->isApproved() ? array_filter([$who[$extra->approved_by] ?? null]) : $teams->get($extra->project_id, $directors))->all();
    }

    /** "İstənilib: 300 m, yoldadır: 150 m, gəlib: 150 m". Empty as long as it stands only in a draft. */
    public function amounts(string $unit): string
    {
        $said = implode(', ', array_map(fn (string $name, BigDecimal $figure) => "{$name}: ".qty($figure)." {$unit}", array_keys($this->figures), $this->figures));

        // Of an "i" PHP makes an "I" without its dot.
        return str_starts_with($said, 'i') ? 'İ'.substr($said, 1) : Str::ucfirst($said);
    }

    /** Whether there is a cost to speak of. What the customer brings has none. */
    public function isPaid(): bool
    {
        return $this->sums !== [];
    }

    /** What has come and what is on its way. Null while not one price is known. */
    public function cost(): ?BigDecimal
    {
        $known = array_values(array_filter($this->sums));

        return $known ? BigDecimal::sum(...$known) : null;
    }

    /** A part of it has no price yet. */
    public function isPartial(): bool
    {
        return in_array(null, $this->sums, true);
    }
}
