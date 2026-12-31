<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Estimate extends Model
{
    public const VAT = ['ƏDV ilə' => 'ƏDV ilə', 'ƏDV-siz' => 'ƏDV-siz'];

    public const TAKEN = 'Bu layihədə belə nömrəli smeta artıq var.';

    public const FROM_FILE = 'Bu smetanın yeni versiyası Excel faylı ilə saxlanılıb. İndi mövqelər yalnız fayl ilə dəyişir.';

    /** Why a corrected file does not change what was signed, see Project::hasAgreedEstimates(). */
    public const AGREED = 'Müqavilə var: həcmlər, mövqelər və satış qiymətləri yalnız təsdiqlənmiş dəyişikliklə dəyişir.';

    public const NO_MORE = 'Müqavilədən sonra yeni smeta əlavə olunmur. Yeni işləri hazırkı smetanın faylına yazın.';

    /** What the present version was made by. */
    public const ORIGINS = ['file' => 'ilkin smeta', 'contract' => 'müqavilə smetası', 'update' => 'yenilənmiş smeta', 'change' => 'dəyişiklik'];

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

    /** Those of the present version. What was taken out of the estimate is in removedLines(). */
    public function lines(): HasMany
    {
        return $this->hasMany(EstimateLine::class)->whereNull('removed_in')->orderBy('position');
    }

    /** They are not in the plan any more, but whatever was asked for, received or done on them is still here. */
    public function removedLines(): HasMany
    {
        return $this->hasMany(EstimateLine::class)->whereNotNull('removed_in')->orderByDesc('removed_in')->orderBy('position');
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

    /** Whoever put the former version away has made the next one. The first one came with the estimate. */
    public function authorOf(int $version): User
    {
        return $this->versions->firstWhere('version', $version - 1)?->user ?? $this->user;
    }

    public function versionName(): string
    {
        return "Versiya {$this->version}, ".self::ORIGINS[$this->origin];
    }
}
