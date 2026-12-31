<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LogEntry extends Model
{
    public const UPDATED_AT = null;

    /** Written when somebody of a customer signs in, see AuthController::login(). There is an index of exactly this text, see index_sign_ins. */
    public const SIGNED_IN = 'Sistemə daxil oldu';

    protected $fillable = ['user_id', 'project_id', 'text'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** The text stands in the statement itself: SQLite would not take the index for a value that comes beside it. */
    public function scopeSignIns(Builder $query): void
    {
        $query->whereRaw("text = '".self::SIGNED_IN."'");
    }
}
