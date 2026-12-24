<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** What was seen on the site before the work: who was there, what it looks like and what is in the way. */
class SiteVisit extends Model
{
    /** How many photos are kept of one visit. */
    public const PHOTOS = 20;

    protected $fillable = ['project_id', 'dated_on', 'participants', 'state', 'access_limits', 'measurements', 'drawing_id', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['dated_on' => 'date'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The work that was found besides. It is written down like the quantities of a drawing, and the estimate is checked against both. */
    public function drawing(): BelongsTo
    {
        return $this->belongsTo(Drawing::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** A mark of everything that goes away together with it: nobody deletes what they have not seen. */
    public function mark(): string
    {
        $found = $this->drawing->lines()->get()->map(fn (DrawingLine $line) => $line->root())->all();

        return seen([$this->getAttributes(), $this->drawing->mark(), Difference::about($this->project_id, $found)->modelKeys(), $this->attachments()->pluck('id')->all()]);
    }

    public function title(): string
    {
        return "Əraziyə baxış {$this->dated_on->format('d.m.Y')}";
    }
}
