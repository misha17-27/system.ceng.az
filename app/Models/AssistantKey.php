<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** With it a program with artificial intelligence asks questions in the name of one person and gets what this person may see. */
class AssistantKey extends Model
{
    /** For how many months a key is made. */
    public const TERMS = [1 => '1 ay', 3 => '3 ay', 12 => '1 il'];

    /** How many working keys one person may have: a computer, a phone and a few more. */
    public const MOST = 5;

    protected $fillable = ['name', 'hash', 'tail', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeWorking(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isWorking(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /**
     * Comes from what the form says and from its number, so a second press of the button shows the same key and does not make another one.
     * Nobody can work it out without the secret of this server.
     *
     * @param  array{form_key: string, name: string, months: int|string}  $form
     */
    public static function text(User $user, array $form): string
    {
        return 'ceng_'.substr(hash_hmac('sha256', json_encode(['assistant', $user->id, $form['form_key'], $form['name'], (int) $form['months']]), config('app.key')), 0, 40);
    }

    /** Nobody has more working keys than allowed, and a second press of the button finds the key of the first one. */
    public static function issue(User $user, array $form): self
    {
        return DB::transaction(function () use ($user, $form) {
            // One after another.
            DB::table('users')->where('id', $user->id)->update(['username' => DB::raw('username')]);
            $text = self::text($user, $form);
            if ($made = $user->assistantKeys()->where('hash', self::hashOf($text))->first()) {
                return $made;
            }
            if ($user->assistantKeys()->working()->count() >= self::MOST) {
                throw ValidationException::withMessages(['name' => 'Sizdə artıq '.self::MOST.' işlək açar var. Əvvəlcə aşağıda lazım olmayanı söndürün.']);
            }
            $key = $user->assistantKeys()->create(['name' => $form['name'], 'hash' => self::hashOf($text), 'tail' => substr($text, -4), 'expires_at' => now()->addMonthsNoOverflow((int) $form['months'])]);
            journal("Səsli köməkçi üçün açar yaradıldı: {$key->name}");

            return $key;
        });
    }

    /** All that is kept of a key. It is long and random, so it needs no slow hash like a password. */
    public static function hashOf(string $text): string
    {
        return hash('sha256', $text);
    }

    /** The key that a program has sent, if it still opens anything. */
    public static function sent(string $text): ?self
    {
        $key = self::working()->with('user.roles')->where('hash', self::hashOf($text))->first();

        return $key?->user->is_active && ! $key->user->must_change_password && $key->user->usesAssistant() ? $key : null;
    }

    /** For the page of keys. Once a minute is enough. */
    public function markUsed(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->lt(now()->subMinute())) {
            $this->forceFill(['last_used_at' => now()])->save();
        }
    }
}
