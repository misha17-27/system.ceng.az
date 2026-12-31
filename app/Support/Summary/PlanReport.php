<?php

namespace App\Support\Summary;

use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** "Plan və fakt": one project, line by line, and below it what belongs to no line. */
class PlanReport implements Report
{
    private readonly ?PlanFact $facts;

    /** Null for somebody who may not see what it costs. */
    private readonly ?Sums $sums;

    public function __construct(private readonly Choice $choice)
    {
        $this->sums = $choice->project && $choice->user->seesCosts() ? new Sums([$choice->project->id]) : null;
        $this->facts = $choice->project ? new PlanFact($choice->project, $this->sums, $choice->site, $choice->word('q'), $choice->person('mesul')?->id) : null;
    }

    public static function keys(): array
    {
        return ['layihe', 'bina', 'q', 'mesul'];
    }

    public function words(): array
    {
        return $this->choice->words(self::keys());
    }

    public function facts(): ?PlanFact
    {
        return $this->facts;
    }

    public function hasDays(): bool
    {
        return false;
    }

    public function nothing(): string
    {
        return match (true) {
            $this->facts === null => 'Layihə seçin.',
            ! $this->facts->isWhole() => 'Seçiminizə uyğun mövqe yoxdur. Başqa bina və ya söz seçin.',
            default => 'Bu layihədə hələ smeta yoxdur. Smeta yüklənəndə mövqelər burada görünəcək.',
        };
    }

    public function table(bool $isWhole = false, bool $isExcel = false): Table
    {
        $costs = $this->choice->user->seesCosts();
        $columns = [
            ...$isExcel ? ['code' => ['Kod', Table::TEXT, 12]] : [], 'name' => ['Ad', Table::TEXT, 44], ...$isExcel ? ['unit' => ['Vahid', Table::TEXT, 9]] : [],
            'volume' => ['Həcm', Table::QUANTITY, 12], 'done' => ['Görülüb', Table::QUANTITY, 12],
            ...$costs ? ['plan' => ['Smeta üzrə xərc', Table::MONEY, 15], 'planned' => ['Görülən işin planı', Table::MONEY, 15]] : ['percent' => ['Görülüb, %', Table::QUANTITY, 10]],
            ...$costs && $isExcel ? ['plannedMaterial' => ['Plan: material', Table::MONEY, 14], 'plannedWork' => ['Plan: iş', Table::MONEY, 14], 'material' => ['Faktiki: material', Table::MONEY, 14], 'work' => ['Faktiki: iş və texnika', Table::MONEY, 14], 'other' => ['Faktiki: digər', Table::MONEY, 14], 'price' => ['Alış qiyməti, smeta', Table::MONEY, 13], 'bought' => ['Alış qiyməti, faktiki', Table::MONEY, 13]] : [],
            ...$costs ? ['fact' => ['Faktiki', Table::MONEY, 15], ...$isExcel ? ['ahead' => ['Qabaqcadan hesablanıb', Table::MONEY, 14]] : [], 'difference' => ['Fərq', Table::MONEY, 14]] : [],
            ...$isExcel || ! $costs ? ['sale' => ['Satış', Table::MONEY, 15]] : [], 'sold' => ['Görülən işin satışı', Table::MONEY, 15], ...$costs ? ['result' => ['Görülən işin nəticəsi', Table::MONEY, 15]] : [],
        ];
        if ($this->facts === null) {
            return new Table($columns, 0, fn () => []);
        }
        $rows = $this->facts->rows();
        $total = $this->facts->total();
        $lines = Table::row([...array_map(fn (mixed $sum) => $sum instanceof BigDecimal ? $sum : '', (array) $total), 'name' => $this->facts->isWhole() ? 'Smeta mövqeləri, cəmi' : 'Cəmi, yalnız seçilən mövqelər'], hints: self::lacking($total->parts > 0, $total->ahead->isPositive() ? 'qabaqcadan hesablanıb: '.azn($total->ahead) : ''), isSum: true);
        // What belongs to no line has no plan either, so the difference is that of the lines alone, and the cost of the project is a sum of its own.
        $below = ($others = $this->below()) ? [$lines, ...$others] : [];
        $money = $this->sums && $this->facts->isWhole() ? new ProjectMoney($this->choice->project, $this->sums) : null;
        $isPart = $money?->isPart() === true;
        if ($isPart && ! $below) {
            $lines->hints['fact'] = 'natamam';
        }
        $all = $below ? Table::row(['name' => 'Faktiki maya dəyəri', 'fact' => Debts::sum([$total->fact, ...array_map(fn (object $row) => $row->cells['fact'], $others)])], hints: ['fact' => $isPart ? 'natamam' : ''], isSum: true) : $lines;
        $top = $costs ? ['Görülən işin planı' => $total->planned, 'Mövqelər üzrə faktiki' => $total->fact, ...$total->ahead->isPositive() ? ['Qabaqcadan hesablanıb' => $total->ahead] : [], 'Fərq' => $total->difference, 'Görülən işin satışı' => $total->sold, 'Görülən işin nəticəsi' => $total->result, ...$this->facts->isWhole() ? ['Faktiki maya dəyəri' => $all->cells['fact']] : []] : ['Satış' => $total->sale, 'Görülən işin satışı' => $total->sold];

        return new Table($columns, count($rows) + count($below), function (int $from, ?int $many) use ($rows, $below, $isExcel): iterable {
            foreach (array_slice($rows, $from, $many) as $row) {
                yield $this->row($row, $isExcel);
            }
            yield from array_slice($below, max(0, $from - count($rows)), $many === null ? null : max(0, $from + $many - max($from, count($rows))));
        }, $all, array_values(array_filter([
            $total->unknown ? "Qiyməti yazılmamış mövqelər: {$total->unknown}. Onların planı məlum deyil, fərqə daxil edilməyib." : null, $total->parts ? "Natamam: {$total->parts} mövqedə materialın və ya işin qiyməti məlum deyil." : null,
            'Hesabatda olmayan materialın işlədilən miqdarı görülmüş sayılır.', $costs ? 'Ümumi material binalara bölünür, işlərə bölünmür.' : null,
        ])), $top, partial: [...$total->parts ? ['Mövqelər üzrə faktiki', 'Fərq', 'Görülən işin nəticəsi'] : [], ...$isPart ? ['Faktiki maya dəyəri'] : []], isNoted: $costs, reasons: $isPart ? $money->reasons($this->choice->user) : []);
    }

    /** @param bool $isExcel the unit and the prices have columns of their own there */
    private function row(object $row, bool $isExcel): object
    {
        $line = $row->line;
        $percent = $line->plan()->isPositive() ? $row->done->multipliedBy(100)->dividedBy($line->plan(), 1, RoundingMode::HalfUp) : null;
        $cells = ['code' => $line->code(), 'name' => $line->name, 'unit' => $line->unit, 'volume' => $line->plan(), 'done' => $row->done, 'percent' => $percent ?? '', 'sale' => $row->sale, 'sold' => $row->sold];
        if (! isset($row->fact)) {
            return Table::row($cells, hints: ['name' => $isExcel ? '' : $line->unit]);
        }
        $price = fn (mixed $price) => $price === null ? null : decimal($price);
        $material = $line->purchase_price === null ? ($line->kind === 'work' ? Debts::sum([]) : null) : decimal($line->purchase_price)->multipliedBy($row->done)->toScale(2, RoundingMode::HalfUp);

        return Table::row([
            ...$cells, 'plan' => $row->plan, 'planned' => $row->planned, 'plannedMaterial' => $material, 'plannedWork' => $material === null || $row->planned === null ? null : $row->planned->minus($material), 'material' => $row->material, 'work' => $row->work, 'other' => $row->other,
            'price' => $line->kind === 'work' ? '' : $price($line->purchase_price), 'bought' => $row->bought ?? '', 'fact' => $row->fact, 'ahead' => $row->ahead->isZero() ? '' : $row->ahead, 'difference' => $row->difference, 'result' => $row->result,
        ], ['fact' => $this->costs(['movqe' => $line->ref()])], [
            'name' => $isExcel ? '' : collect([$line->unit, $row->bought !== null ? 'alış: smetada '.($line->purchase_price === null ? 'məlum deyil' : price($line->purchase_price)).', faktiki '.price($row->bought->toScale(2, RoundingMode::HalfUp)) : null])->filter()->implode(', '),
            ...self::lacking($row->isPart, $row->note ?? (! $row->ahead->isZero() ? 'qabaqcadan hesablanıb: '.azn($row->ahead) : ($row->difference?->isNegative() ? 'artıq xərc' : ''))),
        ]);
    }

    /** Where a price is missing it has cost more than that, and so nothing that follows from it is known to the end. @return array<string, string> */
    private static function lacking(bool $isPart, string $note): array
    {
        return ['fact' => $isPart ? 'natamam' : '', 'difference' => implode(', ', array_filter([$note, $isPart ? 'natamam' : ''])), 'result' => $isPart ? 'natamam' : ''];
    }

    /** All that the figure is made of, and nothing but that: whatever was chosen for the other report would make it another sum. */
    private function costs(array $of): string
    {
        return route('summary.costs', ['layihe' => $this->choice->project->id, 'dovr' => 'butun', ...$of]);
    }

    /** @return list<object> what belongs to no line. Only for the whole project: a building has a report of its own costs */
    private function below(): array
    {
        $row = fn (string $name, BigDecimal $sum, bool $isPart, array $opens, array $links = []) => Table::row(['name' => $name, 'fact' => $sum], ['fact' => $this->costs($opens), ...$links], ['fact' => $isPart ? 'natamam' : '']);
        $list = $this->choice->user->seesStock() ? ['outside' => ['name' => route('extras', $this->choice->project->id)]] : [];
        $rows = array_map(fn (string $key, BigDecimal $sum) => $row(PlanFact::BELOW[$key], $sum, in_array($key, $this->facts->lacking, true), ['movqesiz' => array_search($key, CostsReport::LOOSE, true)], $list[$key] ?? []), array_keys($below = $this->facts->below()), $below);
        $removed = $this->facts->isWhole() ? $this->facts->removed() : [];

        return [...$rows, ...$removed ? [$row('Smetadan çıxarılmış mövqelər', Debts::sum(array_column($removed, 'fact')), in_array(true, array_column($removed, 'isPart'), true), ['movqe' => CostsReport::REMOVED])] : []];
    }
}
