<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Estimate extends Model
{
    public const VAT = ['ƏDV ilə' => 'ƏDV ilə', 'ƏDV-siz' => 'ƏDV-siz'];

    public const TAKEN = 'Bu layihədə belə nömrəli smeta artıq var.';

    /** What the present version was made by. */
    public const ORIGINS = ['file' => 'ilkin smeta', 'contract' => 'müqavilə smetası'];

    protected $fillable = ['project_id', 'number', 'dated_on', 'vat', 'file', 'user_id', 'form_key'];

    protected $attributes = ['version' => 1, 'origin' => 'file'];

    protected function casts(): array
    {
        return ['dated_on' => 'date', 'version' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(EstimateLine::class)->orderBy('position');
    }

    /** Those that came before the present one. */
    public function versions(): HasMany
    {
        return $this->hasMany(EstimateVersion::class)->orderByDesc('version');
    }

    /** Typed in on the site line by line: there is no file to keep unchanged. */
    public function isHandmade(): bool
    {
        return $this->file === '';
    }

    public function versionName(): string
    {
        return "Versiya {$this->version}, ".self::ORIGINS[$this->origin];
    }
}
