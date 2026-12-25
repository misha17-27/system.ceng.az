<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What stands in a drawing: a material or a work, how much of it and on which sheet. */
class DrawingLine extends Model
{
    use QuickRows;

    /** Nobody knows which line of the estimate it is, and so nothing is known of what its unit makes there. */
    public const FREE = ['estimate_line_id' => null, 'is_part' => false, 'is_apart' => false, 'is_found' => false, 'per' => null, 'factor' => null, 'factor_unit' => null];

    public $timestamps = false;

    protected $fillable = ['drawing_id', 'first_id', 'position', 'site_id', 'place', 'name', 'unit', 'quantity', 'estimate_line_id', 'is_part', 'is_apart', 'is_found', 'refused', 'per', 'factor', 'factor_unit', 'user_id', 'written_at', 'form_key'];

    protected $attributes = ['is_part' => false, 'is_apart' => false, 'is_found' => false];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'per' => 'decimal:6', 'factor' => 'decimal:6', 'is_part' => 'boolean', 'is_apart' => 'boolean', 'is_found' => 'boolean', 'refused' => 'array',
            'first_id' => 'integer', 'site_id' => 'integer', 'estimate_line_id' => 'integer', 'user_id' => 'integer', 'position' => 'integer', 'written_at' => 'datetime',
        ];
    }

    public function drawing(): BelongsTo
    {
        return $this->belongsTo(Drawing::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function estimateLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    /** Whoever has written or corrected it last. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A mark of it and of what was decided about it: nobody deletes what they have not seen. */
    public function mark(): string
    {
        return seen([$this->getAttributes(), Difference::about($this->drawing->project_id, [$this->root()])->modelKeys()]);
    }

    /** The same line in the version where it was written first. */
    public function root(): int
    {
        return (int) ($this->attributes['first_id'] ?? $this->attributes['id']);
    }

    /** The line of the estimate it holds on to, as long as the estimate has it. */
    public function planned(): ?EstimateLine
    {
        $line = $this->relations['estimateLine'] ?? $this->estimateLine;

        return $line?->isRemoved() ? null : $line;
    }

    /**
     * Somebody has said which line of the estimate it is, or which work it is a part of. Not saved yet.
     * Work that was found on the site is never looked for in the estimate: it is more than the estimate has, whatever it is called.
     */
    public function attach(EstimateLine $to, bool $isPart = false): void
    {
        $this->fill([...self::FREE, 'estimate_line_id' => $to->id, 'is_part' => $isPart, 'is_apart' => $this->drawing->isVisit()])->setRelation('estimateLine', $to);
        if (! $isPart) {
            $this->refused = array_values(array_diff($this->refused ?? [], [EstimateLine::thing($to)])) ?: null;
        }
    }

    /** It is not that line of the estimate after all. One that is called the same would be found again by itself, so this is kept as well. Not saved yet. */
    public function detach(): void
    {
        if ($was = $this->estimateLine) {
            if (! $this->is_part) {
                $this->refuse(EstimateLine::thing($was));
            }
            $this->fill([...self::FREE, 'is_apart' => $this->drawing->isVisit() || $this->isCalledLike($was)])->setRelation('estimateLine', null);
        }
    }

    /**
     * It is never taken for these lines of the estimate by itself, whatever it will be called. Not saved yet.
     *
     * @param  string  ...$things  see EstimateLine::thing()
     */
    public function refuse(string ...$things): void
    {
        $this->refused = array_values(array_unique([...$this->refused ?? [], ...$things])) ?: null;
    }

    /** @param object $plan a line of the estimate */
    public function isRefused(object $plan): bool
    {
        return $this->refused && in_array(EstimateLine::thing($plan), $this->refused, true);
    }

    /** By its name alone it would be taken for this line of the estimate. */
    public function isCalledLike(EstimateLine $line): bool
    {
        return in_array(Text::key($this->site_id, $this->name), EstimateLine::calls($line), true);
    }

    /** The same thing in the same building and unit, however it is written. */
    public function material(): string
    {
        return Text::key($this->site_id, $this->name, $this->unit);
    }

    /** Null when it could not be read. */
    public function amount(): ?BigDecimal
    {
        // As it is in the database, see EstimateLine::number().
        return isset($this->attributes['quantity']) ? decimal($this->attributes['quantity']) : null;
    }

    public function isIn(string $unit): bool
    {
        return Text::plain($this->attributes['unit']) === Text::plain($unit);
    }

    /** What one unit of the drawing makes in this unit, exactly. Null while nobody has confirmed it; what was confirmed for another unit says nothing. */
    public function factorTo(string $unit): ?BigRational
    {
        return match (true) {
            $this->isIn($unit) => BigRational::one(),
            $this->factor !== null && Text::plain($this->factor_unit) === Text::plain($unit) => BigRational::of($this->factor)->dividedBy($this->per),
            default => null,
        };
    }

    /** "520 m²" */
    public function said(): string
    {
        return match (true) {
            $this->quantity !== null => qty($this->quantity)." {$this->unit}",
            $this->drawing->isVisit() => 'həcm məlum deyil',
            default => 'həcm oxunmur',
        };
    }

    /** "Fasad suvağı, 520 m², vərəq 3" */
    public function about(): string
    {
        return "{$this->name}, {$this->said()}".($this->place === null ? '' : ", {$this->place}");
    }

    /** Where it was taken from: the document with its version, and the sheet. */
    public function source(): string
    {
        return $this->drawing->title().($this->place === null ? '' : ", {$this->place}");
    }
}
