<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One version of a drawing, a specification or an explanation. The system does not read the file: the engineer writes down what is in it. */
class Drawing extends Model
{
    public const KINDS = ['drawing' => 'Cizgi', 'spec' => 'Spesifikasiya', 'note' => 'İzahat', 'other' => 'Başqa sənəd'];

    /** No document at all: what was found on the site is written down in the same way, see SiteVisit. It has no file and no versions. */
    public const VISIT = 'visit';

    protected $fillable = ['project_id', 'first_id', 'version', 'kind', 'name', 'dated_on', 'note', 'user_id', 'form_key'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['dated_on' => 'date', 'checked_at' => 'datetime', 'version' => 'integer', 'first_id' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Whoever has uploaded it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DrawingLine::class)->orderBy('position')->orderBy('id')->chaperone();
    }

    public function visit(): HasOne
    {
        return $this->hasOne(SiteVisit::class);
    }

    public function isVisit(): bool
    {
        return $this->kind === self::VISIT;
    }

    /** The page where its lines are. */
    public function url(): string
    {
        return $this->isVisit() ? route('visits.show', $this->visit->id) : route('drawings.show', $this->id);
    }

    /** There is one file in every version. */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** A mark of everything that is written down from it: nobody deletes what they have not seen. */
    public function mark(): string
    {
        return seen($this->lines()->toBase()->get()->all());
    }

    /** All versions of one document have it in common. */
    public function document(): int
    {
        return $this->first_id ?? $this->id;
    }

    public function title(): string
    {
        return $this->version > 1 ? "{$this->name}, versiya {$this->version}" : $this->name;
    }

    /** Everything that is in it has been written down. */
    public function isChecked(): bool
    {
        return $this->checked_at !== null;
    }

    /**
     * The last version of every document: the former ones are only looked at.
     *
     * @return Collection<int, self>
     */
    public static function present(Project $project): Collection
    {
        $last = self::where('project_id', $project->id)->where('kind', '!=', self::VISIT)->toBase()->selectRaw('max(id) as id')->groupByRaw('coalesce(first_id, id)')->pluck('id');

        return self::whereIntegerInRaw('id', $last->all())->orderBy('name')->orderBy('id')->get();
    }

    /** @return Collection<int, self> every version of this document, the newest first */
    public function versions(): Collection
    {
        return self::with(['user', 'attachments'])->where(fn ($query) => $query->whereKey($this->document())->orWhere('first_id', $this->document()))->orderByDesc('version')->get();
    }

    public function isPresent(): bool
    {
        return self::where('first_id', $this->document())->where('version', '>', $this->version)->doesntExist();
    }
}
