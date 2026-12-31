<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One difference between the estimate and what it is to become: "+40 m² at 25", never "it was 500 and will be 540". Several requests about one line can wait at the same time,
 * and each of them stays true whichever comes into force first. How they are made of what a person writes: App\Support\Change\ChangeRows.
 */
class ChangeLine extends Model
{
    use QuickRows;

    public const KINDS = ['volume' => 'Həcm', 'price' => 'Qiymət', 'add' => 'Yeni mövqe', 'remove' => 'Smetadan çıxır'];

    /** What a new line of the estimate is made of. */
    public const LINE = ['site_id', 'section', 'name', 'spec', 'unit', 'kind', 'note', 'quantity', 'sale_price', 'purchase_price', 'labor_price'];

    /**
     * What goes on with something else since a change of the contract: the rest of a line at another price, and a line that was made out of what had been bought outside the estimate. It is the same material as before.
     *
     * @param  iterable<int>  $projectIds
     * @return array<int, string> by the line the position that it goes on with, the oldest first
     */
    public static function origins(iterable $projectIds): array
    {
        return DB::table('change_lines')->whereIn('change_id', DB::table('changes')->whereIntegerInRaw('project_id', $projectIds)->select('id'))->whereNotNull('estimate_line_id')
            ->where(fn (QueryBuilder $query) => $query->whereNotNull('from_line_id')->orWhereNotNull('extra_material_id'))->orderBy('id')->get(['estimate_line_id', 'from_line_id', 'extra_material_id'])
            ->mapWithKeys(fn (object $row) => [$row->estimate_line_id => (string) ($row->from_line_id ?? "e{$row->extra_material_id}")])->all();
    }

    /**
     * One material under several codes since a change of the contract, see origins().
     *
     * @param  iterable<int>  $projectIds
     * @return array<string, list<string>> by position all the others that are the same
     */
    public static function alike(iterable $projectIds): array
    {
        $first = $alike = [];
        foreach (self::origins($projectIds) as $line => $from) {
            $first[$line] = $first[$from] ?? $from;
        }
        foreach (array_unique($first) as $one) {
            $all = [$one, ...array_map(strval(...), array_keys($first, $one, true))];
            foreach ($all as $ref) {
                $alike[$ref] = array_values(array_diff($all, [$ref]));
            }
        }

        return $alike;
    }

    protected $fillable = ['estimate_id', 'estimate_line_id', 'from_line_id', 'extra_material_id', 'what', 'quantity', 'sale_price', 'unit', 'site_id', 'section', 'name', 'spec', 'kind', 'note', 'purchase_price', 'labor_price', 'was_price', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'sale_price' => 'decimal:4', 'purchase_price' => 'decimal:4', 'labor_price' => 'decimal:4', 'was_quantity' => 'decimal:4', 'was_price' => 'decimal:4'];
    }

    public function change(): BelongsTo
    {
        return $this->belongsTo(Change::class);
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    /** The line it is about. A new line has none until the request comes into force. */
    public function estimateLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    /** The line that a new one goes on with at another price. */
    public function fromLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    /** What was bought outside the estimate and becomes a line of it. */
    public function extraMaterial(): BelongsTo
    {
        return $this->belongsTo(ExtraMaterial::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Those of which saleTotal() is not known. */
    public function scopeUnpriced(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('sale_price')->orWhere(fn (Builder $query) => $query->where('what', 'price')->whereNull('was_price')));
    }

    /** It gives the estimate a line: a new one, or one that was taken out before. */
    public function isNew(): bool
    {
        return $this->what === 'add';
    }

    /** What names it: the line of the estimate, and as long as there is none this row itself. */
    public function about(): EstimateLine|self
    {
        return $this->estimateLine ?? $this;
    }

    /** "B01-012", or the word for a line that has no number yet */
    public function code(): string
    {
        return $this->estimateLine?->code() ?? "{$this->site->code}, yeni";
    }

    /** "B01-012 Kafel", or "B01, yeni: Kafel" */
    public function title(): string
    {
        return $this->code().($this->estimate_line_id === null ? ': ' : ' ').$this->about()->name;
    }

    /** The contract changes by so much because of it. Null while its price is unknown. */
    public function saleTotal(): ?BigDecimal
    {
        return $this->total($this->sale_price, $this->what === 'price' ? $this->was_price : '0');
    }

    /** The planned cost changes by so much. Another sale price changes nothing in it. Null while the cost is unknown, that is not zero. */
    public function costTotal(): ?BigDecimal
    {
        if ($this->what === 'price') {
            return BigDecimal::zero()->toScale(2);
        }
        $cost = $this->priced()->unitCost();

        return $cost === null ? null : $this->total((string) $cost, '0');
    }

    /** Until it comes into force it costs what the estimate says today, of its own line or of the one that it goes on with. Then that is written down here, see Changes::approve(). */
    public function priced(): EstimateLine|self
    {
        return $this->isInForce() ? $this : $this->estimateLine ?? $this->fromLine ?? $this;
    }

    public function isInForce(): bool
    {
        return $this->was_quantity !== null;
    }

    /** Purchase + labour, or null while a price that applies is unknown. The same as EstimateLine::unitCost(). */
    public function unitCost(): ?BigDecimal
    {
        $purchase = $this->purchase_price ?? ($this->kind === 'work' ? '0' : null);

        return $purchase === null || $this->labor_price === null ? null : BigDecimal::of($purchase)->plus($this->labor_price);
    }

    /** Each row is rounded to the qəpik on its own, as the lines of the estimate are. */
    private function total(?string $price, ?string $was): ?BigDecimal
    {
        if ($price === null || $was === null || $this->quantity === null) {
            return null;
        }
        $sum = fn (string $price) => BigDecimal::of($this->quantity)->multipliedBy($price)->toScale(2, RoundingMode::HalfUp);

        return $sum($price)->minus($sum($was));
    }
}
