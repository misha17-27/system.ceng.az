<?php

namespace App\Models;

use App\Support\Drawing\DrawnRow;
use Illuminate\Database\Eloquent\Model;

/** What one person has loaded from one Excel table of volumes: what each row said then, and which volume it is. See App\Support\Drawing\DrawnRow::recall(). */
class DrawingTable extends Model
{
    /** Nobody goes on filling in a table for longer than this many days. */
    private const KEPT = 90;

    protected $fillable = ['drawing_id', 'token', 'user_id', 'rows'];

    protected function casts(): array
    {
        return ['rows' => 'array', 'user_id' => 'integer'];
    }

    /**
     * What was loaded from these tables before, first by this person and the newest first. One that has lost its hidden column may be anybody's, so only their own are known.
     *
     * @param  list<string>  $tokens
     * @return list<array{root: int, line: int, said: array<string, string>, from: int, number: int, isOwn: bool}>
     */
    public static function loaded(Drawing $drawing, array $tokens, User $user): array
    {
        $loaded = [];
        $tables = self::where('drawing_id', $drawing->document())->whereIn('token', $tokens ?: [''])->when(! $tokens, fn ($query) => $query->where('user_id', $user->id))->orderByDesc('updated_at')->orderByDesc('id')->get();
        foreach ($tables->sortBy(fn (self $table) => $table->user_id !== $user->id) as $table) {
            foreach ($table->rows as $root => [$line, $said, $from, $number]) {
                $loaded[] = ['root' => (int) $root, 'line' => $line, 'said' => array_combine(DrawnRow::SAID, $said), 'from' => $from, 'number' => $number, 'isOwn' => $table->user_id === $user->id];
            }
        }

        return $loaded;
    }

    /** @param array<int, array{int, list<string>, int, int}> $rows by volume, see DrawnRow::kept() */
    public static function keep(Drawing $drawing, string $token, User $user, array $rows): void
    {
        // Those of other documents as well, or they would stay for ever: hardly anybody comes back to one.
        self::where('updated_at', '<', now()->subDays(self::KEPT))->delete();
        if ($rows) {
            $table = self::firstOrNew(['drawing_id' => $drawing->document(), 'token' => $token, 'user_id' => $user->id]);
            $table->fill(['rows' => $rows + ($table->rows ?? [])])->save();
        }
    }
}
