<?php

namespace App\Models;

use App\Support\Text;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** An excavator, a crane, a lorry. One list for the whole company, and no prices in it: where a machine stands and what it costs there is written in the terms of every project, see Deal. */
class Machine extends Model
{
    /** What people put between the parts of a number. "10-AB-123" and "10 ab 123" are one machine. */
    private const MARKS = [' ', "\u{00A0}", '-', '.', '/', '_', '№', '#'];

    /** No project has it now. */
    public const NOWHERE = 'İndi heç yerdə deyil';

    protected $fillable = ['kind', 'number', 'is_own', 'owner', 'note', 'user_id', 'form_key'];

    protected function casts(): array
    {
        return ['is_own' => 'boolean'];
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Those that have all the words in what they are, in the number or in the name of the owner or of whoever rents them out; without words all of them. A number is found however it was written. */
    public static function matching(string $text): Builder
    {
        $found = self::orderBy('kind')->orderBy('number')->orderBy('id');
        $number = array_reduce(self::MARKS, fn (string $sql, string $mark) => "replace({$sql}, '{$mark}', '')", "coalesce(number, '')");
        foreach (Text::words($text) as $word) {
            $found->where(fn (Builder $any) => $any->whereRaw(...Words::in("kind || ' ' || coalesce(number, '') || ' ' || coalesce(owner, '')", $word))
                ->orWhereIn('id', fn (Query $rented) => $rented->select('deals.machine_id')->from('deals')->join('performers', 'performers.id', '=', 'deals.performer_id')->whereNotNull('deals.machine_id')->whereRaw(...Words::in('performers.name', $word)))
                ->when(self::bare($word), fn (Builder $any, string $bare) => $any->orWhereRaw(...Words::in($number, $bare))));
        }

        return $found;
    }

    /** The one that has this number already. A company has few machines, so their numbers are looked through here. */
    public static function numbered(?string $number, ?int $except = null): ?self
    {
        $bare = self::bare($number);
        $known = $bare === '' ? false : self::whereNotNull('number')->whereKeyNot($except)->orderBy('id')->pluck('number', 'id')->search(fn (string $other) => self::bare($other) === $bare);

        return $known === false ? null : self::find($known);
    }

    /** The last time that each of these machines was somewhere, whoever's project it was: it says who rents them out. @param list<int> $ids @return Collection<int, Deal> by the machine */
    public static function lastStays(array $ids): Collection
    {
        return $ids === [] ? collect() : Deal::with('performer')->whereIn('id', Deal::selectRaw('max(id)')->whereIntegerInRaw('machine_id', $ids)->groupBy('machine_id'))->get()->keyBy('machine_id')->toBase();
    }

    /** Whose it is, in a list. @param ?Deal $last see lastStays() */
    public function whose(?Deal $last): string
    {
        return $this->is_own ? 'Bizimdir' : $last?->performer?->name ?? $this->owner ?? 'İcarə';
    }

    /**
     * Where each of these machines stands now, in words. A project that the person does not see is not named.
     *
     * @param  list<int>  $ids
     * @return array<int, string> by the machine; nothing for one that stands nowhere
     */
    public static function places(array $ids, User $user): array
    {
        $stays = $ids === [] ? collect() : Deal::with(['project', 'site'])->whereIntegerInRaw('machine_id', $ids)->whereNull('ends_on')->orderBy('id')->get()->toBase();
        $mine = $stays->isEmpty() ? collect() : $user->visibleProjects()->whereIntegerInRaw('projects.id', $stays->pluck('project_id')->unique())->pluck('projects.id')->flip();
        $where = fn (Deal $deal) => $mine->has($deal->project_id) ? $deal->project->title().($deal->site ? ", {$deal->site->code}" : '') : 'başqa layihədədir';

        return $stays->groupBy('machine_id')->map(fn (Collection $its) => Str::ucfirst($its->map($where)->unique()->implode('; ')))->all();
    }

    /** Only the letters and the digits of a number. */
    private static function bare(?string $number): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', Text::fold((string) $number));
    }

    /** What everybody calls it: "Ekskavator, 10-AB-123". */
    public function title(): string
    {
        return $this->number === null ? $this->kind : "{$this->kind}, {$this->number}";
    }
}
