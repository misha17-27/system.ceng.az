<?php

namespace App\Models;

use App\Support\Schedule\PlannedRow;
use Illuminate\Database\Eloquent\Model;

/** What one person has loaded from one Excel table of the schedule: what each row said then, and which work it is. See App\Support\Schedule\PlannedRow::recall(). */
class ScheduleTable extends Model
{
    /** Nobody goes on filling in a table for longer than this many days. */
    private const KEPT = 90;

    protected $fillable = ['project_id', 'token', 'user_id', 'rows'];

    protected function casts(): array
    {
        return ['rows' => 'array'];
    }

    /**
     * What this person has loaded from these tables before.
     *
     * @param  list<string>  $tokens
     * @return list<array<string, mixed>> see PlannedRow::kept()
     */
    public static function loaded(Project $project, array $tokens, User $user): array
    {
        $loaded = [];
        foreach (self::where(['project_id' => $project->id, 'user_id' => $user->id])->whereIn('token', $tokens)->orderByDesc('updated_at')->orderByDesc('id')->get() as $table) {
            foreach ($table->rows as $task => $row) {
                $loaded[] = ['token' => $table->token, 'task' => (int) $task, ...array_combine(PlannedRow::KEPT, $row)];
            }
        }

        return $loaded;
    }

    /** @param array<string, array<int, list<mixed>>> $rows by the mark of the table and by work, see PlannedRow::kept() */
    public static function keep(Project $project, User $user, array $rows): void
    {
        // Those of other projects as well, or they would stay for ever: nobody comes back to a closed one.
        self::where('updated_at', '<', now()->subDays(self::KEPT))->delete();
        foreach ($rows as $token => $kept) {
            $table = self::firstOrNew(['project_id' => $project->id, 'token' => (string) $token, 'user_id' => $user->id]);
            $table->fill(['rows' => $kept + ($table->rows ?? [])])->save();
        }
    }
}
