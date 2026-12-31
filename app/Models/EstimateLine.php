<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstimateLine extends Model
{
    use QuickRows;

    public const KINDS = ['work' => 'İş', 'material' => 'Material', 'both' => 'İş və material'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'sale_price' => 'decimal:4', 'purchase_price' => 'decimal:4', 'labor_price' => 'decimal:4'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    /**
     * Many lines of one project in the order of its estimates, each with its building and its estimate.
     *
     * @param  iterable<?int>  $ids
     * @param  bool  $isLoaded  whether the project has its buildings and estimates with it. They are not read again then
     * @return array<int, self> by id
     */
    public static function ofProject(Project $project, iterable $ids, bool $isLoaded = false): array
    {
        $lines = [];
        if ($ids = array_unique(array_filter([...$ids]))) {
            foreach (self::whereIntegerInRaw('id', $ids)->orderBy('estimate_id')->orderBy('position')->orderBy('id')->get() as $line) {
                $lines[$line->attributes['id']] = $line;
            }
        }
        if (! $lines) {
            return [];
        }
        relate($lines, 'site', 'site_id', $isLoaded ? $project->sites : $project->sites()->get());
        relate($lines, 'estimate', 'estimate_id', $isLoaded ? $project->estimates : $project->estimates()->get());

        return $lines;
    }

    public function ref(): string
    {
        return (string) $this->attributes['id'];
    }

    /** The code is unique only inside one estimate, so the estimate's number goes next to it. A line that is gone may have the code of another one. */
    public function hint(): string
    {
        return $this->about("Smeta {$this->estimate->number}");
    }

    /** The same for the one line that somebody has chosen: its quantity goes by the present version, and the paper in their hand may be an earlier one. */
    public function chosenHint(): string
    {
        return $this->about("Smeta {$this->estimate->number}".($this->estimate->version > 1 ? ", versiya {$this->estimate->version}" : ''));
    }

    private function about(string $estimate): string
    {
        return collect([$estimate, $this->section, $this->spec, $this->isRemoved() ? 'smetadan çıxarılıb' : null])->filter()->implode(', ');
    }

    /** A newer version of the estimate does not have it. */
    public function isRemoved(): bool
    {
        // Asked thousands of times on a page, and reading a property of a model takes ten times longer than this.
        return isset($this->attributes['removed_in']);
    }

    /** How much of it the estimate has now. */
    public function plan(): BigDecimal
    {
        return $this->isRemoved() ? BigDecimal::zero() : $this->number('quantity');
    }

    /** Only materials outside the estimate wait for the estimator. */
    public function isApproved(): bool
    {
        return true;
    }

    public function code(): string
    {
        return self::codeOf($this->site->code, $this->seq);
    }

    public static function codeOf(string $site, string $seq): string
    {
        return $site.'-'.(ctype_digit($seq) ? str_pad($seq, 3, '0', STR_PAD_LEFT) : $seq);
    }

    /** Two pipes can have one name, and then it is the mark that tells them apart: "PVC boru Ø20". */
    public static function marked(string $name, ?string $spec): string
    {
        $mark = Text::plain($spec);

        return $mark === '' || str_ends_with(' '.Text::plain($name), " {$mark}") ? $name : mb_substr($name.' '.Text::clean($spec), 0, 300);
    }

    /**
     * What a line is called by in its building: its name, and its name with its mark.
     *
     * @param  self|object{site_id: int, name: string, spec: ?string}  $line
     * @return list<string>
     */
    public static function calls(object $line): array
    {
        return array_values(array_unique([Text::key($line->site_id, $line->name), Text::key($line->site_id, self::marked($line->name, $line->spec))]));
    }

    /**
     * A line by its building, its name and its mark, however they are written.
     *
     * @param  self|object{site_id: int, name: string, spec: ?string}  $line
     */
    public static function full(object $line): string
    {
        return Text::key($line->site_id, self::marked($line->name, $line->spec));
    }

    /**
     * The same in its unit: paint by weight and paint by area are two things.
     *
     * @param  self|object{site_id: int, name: string, spec: ?string, unit: string}  $line
     */
    public static function thing(object $line): string
    {
        return self::full($line)."\n".Text::plain($line->unit);
    }

    /** As it is in the database. A cast makes a text for the page, and on thousands of lines that takes longer than the sums. */
    private function number(string $name): ?BigDecimal
    {
        return isset($this->attributes[$name]) ? decimal($this->attributes[$name]) : null;
    }

    /** Purchase + labour, or null while a price that applies is unknown. */
    public function unitCost(): ?BigDecimal
    {
        $purchase = $this->number('purchase_price') ?? ($this->attributes['kind'] === 'work' ? BigDecimal::zero() : null);
        $labor = $this->number('labor_price');

        return $purchase === null || $labor === null ? null : $purchase->plus($labor);
    }

    /** Null while the sale price is unknown. That happens only in a tender. */
    public function saleTotal(): ?BigDecimal
    {
        return $this->saleOf($this->number('quantity'));
    }

    /** The same for a part of the line. */
    public function saleOf(BigDecimal $quantity): ?BigDecimal
    {
        $price = $this->number('sale_price');

        return $price === null ? null : self::rounded($quantity->multipliedBy($price));
    }

    public function costTotal(): ?BigDecimal
    {
        return $this->costOf($this->number('quantity'));
    }

    public function costOf(BigDecimal $quantity): ?BigDecimal
    {
        $cost = $this->unitCost();

        return $cost === null ? null : self::rounded($cost->multipliedBy($quantity));
    }

    public function profit(): ?BigDecimal
    {
        [$sale, $cost] = [$this->saleTotal(), $this->costTotal()];

        return $sale === null || $cost === null ? null : $sale->minus($cost);
    }

    /** Each line is rounded to the qəpik on its own. */
    private static function rounded(BigDecimal $sum): BigDecimal
    {
        return $sum->toScale(2, RoundingMode::HalfUp);
    }
}
