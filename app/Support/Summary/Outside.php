<?php

namespace App\Support\Summary;

use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Support\Money\Debts;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** "Smetadan kənar materiallar": what no estimate of the project has, how much of it is where, and what it has cost. What has become a line since stands below. */
class Outside
{
    /** @return Collection<int, ExtraMaterial> what somebody has asked for or bought, as far as this person may know of it */
    private static function items(Project $project, User $user): Collection
    {
        $items = ExtraMaterial::visibleTo($user)->wanted()->with(['parent', 'line'])->where('project_id', $project->id)->orderBy('id')->get()->toBase();
        relate($items, 'site', 'site_id', $project->sites);
        foreach (['parent', 'line'] as $relation) {
            relate($items->pluck($relation)->filter(), 'site', 'site_id', $project->sites);
        }

        return $items;
    }

    /** How many of them no estimate has today. Null if there has never been one: then nobody needs the list. */
    public static function count(Project $project, User $user): ?int
    {
        $lines = ExtraMaterial::visibleTo($user)->wanted()->where('project_id', $project->id)->pluck('line_id');

        return $lines->isEmpty() ? null : $lines->whereNull()->count();
    }

    /** The value of what was used of the first group is ProjectMoney::outside(). */
    public static function table(Project $project, User $user): Table
    {
        [$items, $costs] = [self::items($project, $user), $user->seesCosts()];
        $refs = $items->map(fn (ExtraMaterial $item) => $item->ref())->all();
        $needs = $refs === [] ? [] : Supply::needs($project, $items);
        $stock = $refs === [] ? [] : ($costs ? Supply::stock($project->id, $refs) : Supply::amounts($project->id, $refs));
        [$rows, $sums] = [[], []];
        foreach ([['Smetada yoxdur', $items->whereNull('line_id')], ['Smetaya əlavə edilib', $items->whereNotNull('line_id')]] as $group => [$title, $some]) {
            if ($some->isEmpty()) {
                continue;
            }
            $sums[$group] = Debts::sum($some->map(fn (ExtraMaterial $item) => ($stock[$item->ref()] ?? null)?->usedValue())->filter());
            $rows[] = Table::row(['name' => "{$title}: {$some->count()}", ...$costs ? ['value' => $sums[$group]] : []], isSum: true);
            foreach ($some as $item) {
                [$here, $need] = [$stock[$item->ref()] ?? new ItemStock, $needs[$item->ref()]];
                $came = $here->onHand()->plus($here->used())->plus($here->lost());
                $rows[] = Table::row([
                    'code' => $item->code(), 'name' => $item->name, 'unit' => $item->unit, 'parent' => $item->parent ? "{$item->parent->code()} {$item->parent->name}" : '', 'drawn' => $need->total() ?? '',
                    'asked' => self::some($need->requested), 'way' => self::some($need->onWay), 'came' => self::some($came), 'used' => self::some($here->used()), 'lost' => self::some($here->lost()), 'hand' => self::some($here->onHand()),
                    'buy' => $need->toBuy() === null ? '' : self::some(BigDecimal::max($need->toBuy(), 0)),
                    ...$costs ? ['price' => $came->isZero() ? '' : $here->averagePrice(), 'value' => $here->used()->isZero() ? '' : $here->usedValue()] : [],
                ], ['name' => route('stock.item', [$project->id, $item->ref()]), ...$item->parent ? ['parent' => route('stock.item', [$project->id, $item->parent->ref()])] : []],
                    ['name' => collect([$item->unit, $item->line ? "{$item->line->code()} mövqeyi olub" : ($item->isApproved() ? null : 'yoxlama gözləyir'), $item->reason])->filter()->implode(', '), 'value' => $costs && $here->usedValue()?->isPositive() && $here->hasUnpriced() ? 'natamam' : '']);
            }
        }

        return new Table([
            'name' => ['Material', Table::TEXT, 44], 'parent' => ['Əsas material', Table::TEXT, 30], 'drawn' => ['Cizgidə', Table::QUANTITY, 12], 'asked' => ['Sifariş gözləyir', Table::QUANTITY, 12], 'way' => ['Yoldadır', Table::QUANTITY, 12], 'came' => ['Gəlib', Table::QUANTITY, 12],
            'used' => ['İşlədilib', Table::QUANTITY, 12], 'lost' => ['İtki', Table::QUANTITY, 12], 'hand' => ['Qalıb', Table::QUANTITY, 12], 'buy' => ['Alınmalı', Table::QUANTITY, 12],
            ...$costs ? ['price' => ['Orta alış qiyməti', Table::MONEY, 14], 'value' => ['İşlədilənin dəyəri, AZN', Table::MONEY, 18]] : [],
        ], count($rows), fn (int $from, ?int $many) => array_slice($rows, $from, $many), null, isset($sums[1]) ? ['Smetaya əlavə edilmiş material öz mövqeyi ilə birlikdə hesablanır.'] : [], $costs && isset($sums[0]) ? ['Smetadan kənar material, AZN' => $sums[0]] : [], isNoted: $costs);
    }

    /** Nothing is no figure to read here: eight columns of zeros would hide the few that count. */
    private static function some(BigDecimal $quantity): BigDecimal|string
    {
        return $quantity->isZero() ? '' : $quantity;
    }
}
