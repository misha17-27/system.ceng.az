<?php

namespace App\Support\Change;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Site;
use App\Support\Estimate\EstimateChanges;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a corrected file of an estimate changes in what was signed: other volumes, lines that are new, that come back and that are gone, as the rows of one request.
 * The rest of the file is about the company alone. It waits until the request is decided, and then the same file makes a version, see Estimates::renew(). Nothing is written here.
 */
class ChangeFile
{
    /** @var list<ChangeLine> not saved yet: in the order of the file, and after them the lines that it does not have. Each knows its line or its building, which may not be in the project yet */
    public readonly array $rows;

    /** @var array<string, Site> the buildings that the file may speak of, by code */
    private array $sites;

    public function __construct(public readonly EstimateChanges $changes)
    {
        $this->sites = $changes->estimate->project->sites->keyBy('code')->all();
        foreach ($changes->newSites() as $code => $name) {
            $this->sites[$code] = new Site(['code' => (string) $code, 'name' => $name]);
        }
        $wanted = [...$changes->volumes(), ...$changes->returned(), ...$changes->added()];
        sort($wanted);
        $this->rows = [...array_map($this->row(...), $wanted), ...array_map($this->leave(...), $changes->removed()->values()->all())];
    }

    private function row(int $index): ChangeLine
    {
        [$line, $after] = [$this->changes->line($index), $this->changes->after($index)];
        if ($line === null) {
            return (new ChangeLine(['what' => 'add', 'estimate_id' => $this->changes->estimate->id, ...$after]))->setRelation('estimateLine', null)->setRelation('site', $this->sites[$this->changes->rows[$index]['site']]);
        }
        if (isset($this->changes->held()[$line->id])) {
            return $this->leave($line);
        }

        return $this->about($line, $line->isRemoved() ? ['quantity' => $after['quantity'], 'price' => $after['sale_price']] : ['quantity' => (string) BigDecimal::of($after['quantity'])->minus($line->plan())]);
    }

    /** What is done has to be paid for, so only the rest of such a line can go. If nothing is left to go, the file does not touch it, see EstimateChanges::staying(). */
    private function leave(EstimateLine $line): ChangeLine
    {
        $held = $this->changes->held()[$line->id];

        return $this->about($line, $held->isZero() ? ['isOut' => true] : ['quantity' => (string) $held->minus($line->plan())]);
    }

    /** As long as its price stays there is one row for a line, whatever is done of it, see ChangeRows::of(). */
    private function about(EstimateLine $line, array $said): ChangeLine
    {
        return ChangeRows::about($line, $said, BigDecimal::zero())[0]->setRelation('estimateLine', $line);
    }

    /** What becomes of a line that the file does not have any more, or of which it wants nothing. Null for any other line. */
    public function fate(EstimateLine $line): ?string
    {
        $held = $this->changes->held()[$line->id] ?? null;

        return match (true) {
            $held === null => null,
            $held->isZero() => 'Smetadan çıxır',
            isset($this->changes->staying()[$line->id]) => 'Qalır: '.qty($line->plan())." {$line->unit}. Hamısı görülüb və ya materialı işlədilib",
            default => 'Azalır: '.qty($line->plan()).' → '.qty($held)." {$line->unit}. Bu qədər iş görülüb və ya material işlədilib",
        };
    }

    /** By how much the contract changes. Rows without a sale price are not in it, see unpriced(). */
    public function sum(): BigDecimal
    {
        return ChangeSums::rows($this->rows);
    }

    public function unpriced(): int
    {
        return count(array_filter($this->rows, fn (ChangeLine $row) => $row->saleTotal() === null));
    }

    /** @return ?string the code of the building, if all of it is about one */
    public function place(): ?string
    {
        $codes = array_unique(array_map(fn (ChangeLine $row) => $row->about()->site->code, $this->rows));

        return count($codes) === 1 ? reset($codes) : null;
    }

    /** Where a request of this kind is opened from, see the column in the table of changes. */
    public static function source(Estimate $estimate): string
    {
        return "file:{$estimate->id}";
    }

    /** The request from an earlier file of this estimate that nobody has decided on yet. A second one would ask for the same metres again. */
    public static function known(Estimate $estimate): ?Change
    {
        return Changes::known($estimate->project, [self::source($estimate)])->first();
    }

    /** @return Collection<int, Change> other open requests about the same lines. What they add comes on top of what the file adds */
    public function others(): Collection
    {
        $lines = array_values(array_filter(array_map(fn (ChangeLine $row) => $row->estimate_line_id, $this->rows)));

        return $lines === [] ? collect() : Change::open()->where('project_id', $this->changes->estimate->project_id)
            ->whereHas('lines', fn (Builder $rows) => $rows->where(fn (Builder $row) => $row->whereIntegerInRaw('estimate_line_id', $lines)->orWhereIntegerInRaw('from_line_id', $lines)))->orderBy('number')->get()->toBase();
    }
}
