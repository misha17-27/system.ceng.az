<?php

namespace App\Models;

use App\Models\Concerns\HasItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** From the store of one building to the store of another. Its own position is the one that the material leaves. */
class Transfer extends Model
{
    use HasItem;

    public const STATUSES = ['waiting' => 'Təsdiq gözləyir', 'confirmed' => 'Təsdiqlənib', 'refused' => 'Rədd edilib', 'withdrawn' => 'Geri götürülüb', 'cancelled' => 'Ləğv edilib'];

    /** It has moved something, or may still do so. */
    public const ALIVE = ['waiting', 'confirmed'];

    /** Its both ends, as the pages name them. */
    public const PLACES = [...self::ITEM, 'toLine.site', 'toLine.estimate', 'toExtra.site'];

    protected $fillable = ['project_id', 'number', 'owner', 'quantity', 'happened_on', 'reason', 'status', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'happened_on' => 'date', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function toSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'to_site_id');
    }

    public function toLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'to_line_id');
    }

    public function toExtra(): BelongsTo
    {
        return $this->belongsTo(ExtraMaterial::class, 'to_extra_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** What the material is called where it arrives. */
    public function target(): EstimateLine|ExtraMaterial
    {
        return $this->to_line_id !== null ? $this->toLine : $this->toExtra;
    }

    public function setTarget(EstimateLine|ExtraMaterial $item): static
    {
        $this->to_site_id = $item->site_id;
        $this->to_line_id = $item instanceof EstimateLine ? $item->id : null;
        $this->to_extra_id = $item instanceof ExtraMaterial ? $item->id : null;

        return $this->setRelation($item instanceof EstimateLine ? 'toLine' : 'toExtra', $item);
    }

    /** @return array{string, string} the columns for the position that gives and the one that gets, if it is this one */
    public static function columnsOf(EstimateLine|ExtraMaterial $item): array
    {
        return $item instanceof EstimateLine ? ['estimate_line_id', 'to_line_id'] : ['extra_material_id', 'to_extra_id'];
    }

    /** That leave this position or come to it. */
    public function scopeAbout(Builder $query, EstimateLine|ExtraMaterial $item): void
    {
        [$from, $to] = self::columnsOf($item);
        $query->where(fn (Builder $query) => $query->where($from, $item->id)->orWhere($to, $item->id));
    }

    public function isWaiting(): bool
    {
        return $this->status === 'waiting';
    }

    /** @return array<string, string> what each status is called. In a closed project nobody decides any more */
    public static function names(Project $project): array
    {
        return $project->isClosed() ? ['waiting' => 'Təsdiqlənməyib'] + self::STATUSES : self::STATUSES;
    }

    /** "Köçürmə" alone is what goes from one account of the company to another. */
    public function title(): string
    {
        return "Material köçürməsi № {$this->number}";
    }

    public function amount(): string
    {
        return qty($this->quantity)." {$this->item()->unit}";
    }

    /** "Bina 01 → Bina 02". Inside one building only the codes tell the two places apart. */
    public function way(): string
    {
        [$item, $target] = [$this->item(), $this->target()];

        return $this->site_id === $this->to_site_id ? "{$item->code()} → {$target->code()}" : "{$item->site->name} → {$target->site->name}";
    }

    /** Whom it is for, in a sentence: "50 m² B02 üçün təsdiq gözləyir". */
    public function goal(): string
    {
        $target = $this->target();

        return match (true) {
            $this->site_id === $this->to_site_id => $target->code(),
            $target->site->isGeneral() => 'ümumi hissə',
            default => $target->site->code,
        };
    }

    /** In one line, for the notifications and the journal. There is no price in it. */
    public function summary(): string
    {
        return "{$this->title()}: {$this->goods()}";
    }

    public function goods(): string
    {
        return "{$this->item()->name}, {$this->amount()}, {$this->way()}";
    }
}
