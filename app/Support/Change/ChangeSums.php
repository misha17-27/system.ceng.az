<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\ChangeLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Support\Exact;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What a request makes of the sum of the contract and of the planned cost, and whether the customer has agreed to exactly that. */
class ChangeSums
{
    /** @var Collection<int, ChangeLine> its rows in the order in which they were written, each with its line, its building, its estimate and its material */
    public readonly Collection $rows;

    /** What the rows add up to. A page asks for it many times, and there may be thousands of them. */
    private ?BigDecimal $sum = null;

    /** @var ?array{BigDecimal, int} see costs() */
    private ?array $costs = null;

    /** @var ?list<array<string, mixed>> see sheet() */
    private ?array $sheet = null;

    /** What the customer would be asked today, see ChangeAnswer::mark(). */
    private ?string $asked = null;

    /** @var array<int, bool> by sheet, see isSame() */
    private array $same = [];

    public function __construct(public readonly Change $change)
    {
        $project = $change->project;
        $this->rows = $change->lines()->get()->toBase();
        if ($this->rows->isNotEmpty()) {
            $lines = EstimateLine::ofProject($project, [...$this->rows->pluck('estimate_line_id'), ...$this->rows->pluck('from_line_id')]);
            relate($this->rows, 'estimateLine', 'estimate_line_id', $lines);
            relate($this->rows, 'fromLine', 'from_line_id', $lines);
            relate($this->rows, 'site', 'site_id', $project->sites()->get());
            relate($this->rows, 'estimate', 'estimate_id', $project->estimates()->get());
            $extras = $this->rows->pluck('extra_material_id')->filter();
            relate($this->rows, 'extraMaterial', 'extra_material_id', $extras->isEmpty() ? [] : ExtraMaterial::with('site')->findMany($extras));
        }
    }

    /** Neither a row nor a day nor a sum: nobody has counted anything yet. */
    public function isEmpty(): bool
    {
        return $this->rows->isEmpty() && $this->change->days === 0 && ($this->change->amount === null || BigDecimal::of($this->change->amount)->isZero());
    }

    /**
     * Rows without a sale price are not in it.
     *
     * @param  iterable<ChangeLine>  $rows
     */
    public static function rows(iterable $rows): BigDecimal
    {
        $sum = BigDecimal::zero()->toScale(2);
        foreach ($rows as $row) {
            $sum = $sum->plus($row->saleTotal() ?? 0);
        }

        return $sum;
    }

    /**
     * By how much the volume of the lines themselves changes. What goes on at another price is a line of its own, see positions().
     *
     * @return array<int, BigDecimal> by line of the estimate, also those of which only the price changes
     */
    public function volumes(): array
    {
        $volumes = [];
        foreach ($this->rows as $row) {
            if ($row->estimate_line_id !== null) {
                $volumes[$row->estimate_line_id] = ($volumes[$row->estimate_line_id] ?? BigDecimal::zero())->plus($row->what === 'price' ? 0 : $row->quantity);
            }
        }

        return $volumes;
    }

    /**
     * By how much the need of the material changes. A part of a line that goes on at another price is still the same material, and what was bought outside the estimate is needed once it is a line.
     *
     * @return array<string, BigDecimal> by position, see EstimateLine::ref(). Nothing can have been bought yet for a line that is quite new, so it is missing
     */
    public function positions(): array
    {
        $volumes = [];
        foreach ($this->rows as $row) {
            $ref = match (true) {
                $row->estimate_line_id !== null => (string) $row->estimate_line_id,
                $row->from_line_id !== null => (string) $row->from_line_id,
                $row->extra_material_id !== null => "e{$row->extra_material_id}",
                default => null,
            };
            if ($ref !== null && $row->what !== 'price') {
                $volumes[$ref] = ($volumes[$ref] ?? BigDecimal::zero())->plus($row->quantity);
            }
        }

        return $volumes;
    }

    /** So many rows have no sale price: without a typed sum the difference of the contract is not known. */
    public function unpriced(): int
    {
        return $this->rows->filter(fn (ChangeLine $row) => $row->saleTotal() === null)->count();
    }

    /**
     * The contract is with VAT and the prices of the estimate are without it, or the other way round: then the rows do not add up to the difference of the contract, and only a person can say what it is.
     *
     * @return Collection<int, Estimate>
     */
    public function otherVat(): Collection
    {
        return $this->rows->pluck('estimate')->unique('id')->where('vat', '!=', $this->change->project->contract->vat)->values();
    }

    /** The contract changes by so much: what was written by hand, and otherwise what the rows add up to. */
    public function amount(): BigDecimal
    {
        return $this->change->amount === null ? $this->worth() : BigDecimal::of($this->change->amount);
    }

    private function worth(): BigDecimal
    {
        return $this->sum ??= self::rows($this->rows);
    }

    /** What stands beside the sum that a person writes by hand: they have to have seen it. */
    public function mark(): string
    {
        return seen([$this->change->only(['amount', 'amount_reason']), $this->worth(), $this->unpriced()]);
    }

    /**
     * The planned cost changes by so much.
     *
     * @return array{BigDecimal, int} and so many rows have no known cost: that is not zero, the sum is incomplete then
     */
    public function costs(): array
    {
        if ($this->costs === null) {
            [$sum, $unknown] = [BigDecimal::zero()->toScale(2), 0];
            foreach ($this->rows as $row) {
                $cost = $row->costTotal();
                $cost === null ? $unknown++ : $sum = $sum->plus($cost);
            }
            $this->costs = [$sum, $unknown];
        }

        return $this->costs;
    }

    /**
     * What the rows of many requests add up to, with one question to the database.
     *
     * @param  list<int>  $changeIds
     * @return array<int, BigDecimal> by request, those without rows are missing
     */
    public static function lines(array $changeIds): array
    {
        if ($changeIds === []) {
            return [];
        }
        // Exact::money() takes nothing below zero, so what comes and what goes are added up apart.
        $sums = DB::table('change_lines')->whereIntegerInRaw('change_id', $changeIds)->groupBy('change_id')->get(['change_id',
            Exact::money('case when quantity > 0 then quantity else 0 end', 'sale_price', 'more'),
            Exact::money('case when quantity < 0 then -quantity else 0 end', 'sale_price', 'less'),
            Exact::money("case when what = 'price' then quantity else 0 end", 'was_price', 'before'),
        ]);

        return $sums->mapWithKeys(fn (object $row) => [$row->change_id => decimal($row->more)->minus(decimal($row->less))->minus(decimal($row->before))->toScale(2)])->all();
    }

    /**
     * The same as amount(), for a list of requests.
     *
     * @param  iterable<Change|object{id: int, amount: ?string}>  $changes
     * @return array<int, BigDecimal> by request
     */
    public static function amounts(iterable $changes): array
    {
        $changes = collect($changes);
        $lines = self::lines($changes->whereNull('amount')->pluck('id')->all());

        return $changes->mapWithKeys(fn (object $change) => [$change->id => $change->amount === null ? $lines[$change->id] ?? BigDecimal::zero()->toScale(2) : decimal($change->amount)->toScale(2)])->all();
    }

    /**
     * The rows as the customer reads them, for change_answers. Whatever becomes of the estimate later on, this is what was sent: there is no cost in it, and nothing of what is done already.
     *
     * @return list<array{what: string, line: ?int, from: ?int, estimate: int, site: ?int, code: string, section: ?string, name: string, spec: ?string, unit: string, quantity: string, price: ?string, was: ?string, sum: ?string}>
     */
    public function sheet(): array
    {
        return $this->sheet ??= $this->rows->map(function (ChangeLine $row) {
            [$about, $exact] = [$row->about(), fn (?string $number) => $number === null ? null : (string) decimal($number)];

            return [
                'what' => $row->what, 'line' => $row->estimate_line_id, 'from' => $row->from_line_id, 'estimate' => $row->estimate_id, 'site' => $about->site_id, 'code' => $row->code(),
                'section' => $about->section, 'name' => $about->name, 'spec' => $about->spec, 'unit' => $row->unit,
                'quantity' => $exact($row->quantity), 'price' => $exact($row->sale_price), 'was' => $exact($row->was_price), 'sum' => $row->saleTotal()?->__toString(),
            ];
        })->values()->all();
    }

    /** The answer is about these very rows, this sum and these days, in whatever order they stand. What was sent never changes. */
    public function isSame(ChangeAnswer $sheet): bool
    {
        return $this->same[$sheet->id] ??= $sheet->mark() === ($this->asked ??= Changes::preview($this)->mark());
    }

    /**
     * What the customer agrees to in a row, as it stands on the sheet. A line that the estimate has already is known by itself: when a colleague corrects its name, nobody has to be asked again.
     * Nor when a new one gets into another section: the customer does not read that.
     *
     * @param  list<array<string, mixed>>  $rows  as sheet() gives them
     * @return list<string>
     */
    public static function agreed(array $rows): array
    {
        $rows = array_map(fn (array $row) => json_encode(Arr::only($row, ['what', 'line', 'quantity', 'price', 'was', ...$row['line'] === null ? ['site', 'name', 'spec', 'unit'] : []])), $rows);
        sort($rows);

        return $rows;
    }

    /** Some rows have no sale price, and nobody has written by how much the contract changes: whatever the others add up to is not it. */
    public function isUnknown(): bool
    {
        return $this->change->amount === null && $this->unpriced() > 0;
    }

    /** Another sum or another last day of the contract is not for the company alone to decide, and neither is less work for the same money. A sum that is not known yet is no zero. */
    public function needsConsent(): bool
    {
        return $this->change->days !== 0 || ! $this->amount()->isZero() || $this->isUnknown() || $this->isLessForTheSame();
    }

    /** The contract stays as it is, and the customer would get less for it. What a line is worth that has no sale price nobody knows, and less of it is less. */
    public function isLessForTheSame(): bool
    {
        return $this->change->days === 0 && $this->amount()->isZero() && ($this->worth()->isNegative() || $this->rows->contains(fn (ChangeLine $row) => $row->sale_price === null && decimal($row->quantity)->isNegative()));
    }

    /** What the customer has said about exactly this, last of all. An answer to other rows, another sum or other days is none. */
    public function answer(): ?ChangeAnswer
    {
        // What is in force stands there as it was agreed to, only its new lines have got their numbers since.
        $isMeant = $this->change->status === 'approved' ? fn (ChangeAnswer $sheet) => $sheet->in_force : fn (ChangeAnswer $sheet) => $sheet->answer !== null && $this->isSame($sheet);

        return $this->change->answers->last($isMeant);
    }

    /** Nothing but the decision of the director is missing. */
    public function isAgreed(): bool
    {
        return ! $this->needsConsent() || $this->answer()?->answer === 'yes';
    }

    /** The customer does not want it like this. */
    public function isRefused(): bool
    {
        return $this->needsConsent() && $this->answer()?->answer === 'no';
    }
}
