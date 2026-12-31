<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Days on which nobody works, or this one does not: a holiday of the company, leave or illness of a master or of somebody of the staff. The schedule of the works does not know them. */
class DayOff extends Model
{
    public const KINDS = ['holiday' => 'Bayram', 'leave' => 'Məzuniyyət', 'illness' => 'Xəstəlik'];

    protected $table = 'days_off';

    protected $fillable = ['kind', 'starts_on', 'ends_on', 'name', 'performer_id', 'person_id', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'performer_id' => 'integer', 'person_id' => 'integer'];
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(Performer::class);
    }

    /** Somebody of the staff. */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'person_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** That have some of these days among them, both ends included. */
    public function scopeWithin(Builder $query, string $from, string $to): void
    {
        $query->where('starts_on', '<', day_after($to))->where('ends_on', '>=', $from);
    }

    public function isForAll(): bool
    {
        return $this->performer_id === null && $this->person_id === null;
    }
}
