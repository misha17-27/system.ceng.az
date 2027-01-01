<?php

namespace App\Models;

use App\Support\Text;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A master, a crew or a contractor. One list for the whole company, and no prices in it: what was agreed stands in the terms of every project, see Deal. */
class Performer extends Model
{
    public const KINDS = ['person' => 'Usta', 'crew' => 'Briqada', 'company' => 'Podratçı'];

    /** So many last digits of a phone say whose it is: people write the rest as 0, as +994 or not at all. */
    private const DIGITS = 9;

    protected $fillable = ['kind', 'name', 'phone', 'speciality', 'crew_id', 'note', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['crew_id' => 'integer'];
    }

    /** The crew this person belongs to. */
    public function crew(): BelongsTo
    {
        return $this->belongsTo(self::class, 'crew_id');
    }

    /** Whoever says that he belongs to this crew. */
    public function people(): HasMany
    {
        return $this->hasMany(self::class, 'crew_id')->orderBy('name')->orderBy('id');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Those that have all the words in the name, in the phone or in what they are and do, as in "Rauf usta"; without words all of them. A phone is found however it was written. */
    public static function matching(string $text): Builder
    {
        $found = self::orderBy('name')->orderBy('id');
        if ($digits = self::digits($text)) {
            return $found->withPhone($digits);
        }
        $kind = 'case kind '.implode(' ', array_map(fn (string $kind, string $word) => "when '{$kind}' then '{$word}'", array_keys(self::KINDS), self::KINDS)).' end';
        foreach (Text::words($text) as $word) {
            $found->whereRaw(...Words::in("{$kind} || ' ' || name || ' ' || coalesce(speciality, '') || ' ' || coalesce(phone, '')", $word, isPart: true));
        }

        return $found;
    }

    /** Those who have this phone, however it was written. */
    public function scopeWithPhone(Builder $query, string $digits): void
    {
        $query->whereRaw(self::digitsOf('phone').' like ?', ["%{$digits}"]);
    }

    /** @return ?string the digits that say whose phone it is; null if this is no phone, or not a whole one */
    public static function digits(?string $phone): ?string
    {
        $digits = preg_replace('/[\s()+.\x{00A0}-]+/u', '', (string) $phone);

        return preg_match('/^\d{9,15}$/', $digits) ? substr($digits, -self::DIGITS) : null;
    }

    /** The same in the database. */
    private static function digitsOf(string $column): string
    {
        return array_reduce([' ', "\u{00A0}", '-', '(', ')', '+', '.'], fn (string $sql, string $mark) => "replace({$sql}, '{$mark}', '')", $column);
    }

    public function isPerson(): bool
    {
        return $this->kind === 'person';
    }

    /** What he does, in one line beside his name: "Usta, suvaqçı", "Usta, suvaqçı, briqada: Rəşadın dəstəsi". */
    public function trade(): string
    {
        return collect([self::KINDS[$this->kind], $this->speciality, $this->crew ? "briqada: {$this->crew->name}" : null])->filter()->implode(', ');
    }

    /** What somebody chooses him by: "Elşən, usta, suvaqçı, 050 123 45 67". */
    public function said(): string
    {
        return collect([$this->name, Text::lower(self::KINDS[$this->kind]), $this->speciality, $this->phone])->filter()->implode(', ');
    }
}
