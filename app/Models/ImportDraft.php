<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** An uploaded estimate waiting for the user to look at it and confirm. */
class ImportDraft extends Model
{
    protected $fillable = ['project_id', 'user_id', 'filename', 'file', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (ImportDraft $draft) => Storage::delete($draft->file));
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
