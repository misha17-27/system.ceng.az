<?php

use App\Models\LogEntry;
use App\Models\Project;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function decimal_text(BigDecimal $value): string
{
    [$whole, $rest] = array_pad(explode('.', (string) $value->abs()), 2, '');
    $whole = str_replace(' ', "\u{00A0}", strrev(implode(' ', str_split(strrev($whole), 3))));

    return ($value->isNegative() ? '-' : '').$whole.($rest === '' ? '' : ','.$rest);
}

/** 1700 becomes "1 700,00". */
function azn(BigDecimal|string|int|null $value): string
{
    return $value === null ? '' : decimal_text(BigDecimal::of($value)->toScale(2, RoundingMode::HalfUp));
}

/** 8.5000 becomes "8,5". */
function qty(BigDecimal|string|int|null $value): string
{
    if ($value === null) {
        return '';
    }
    $value = BigDecimal::of($value)->strippedOfTrailingZeros();

    return decimal_text($value->toScale(max(0, $value->getScale())));
}

/** 22 becomes "22,00" and 22.1250 "22,125": whoever multiplies it by the quantity must get the sum that stands next to it. */
function price(BigDecimal|string|int|null $value): string
{
    $scale = $value === null ? 0 : BigDecimal::of($value)->strippedOfTrailingZeros()->getScale();

    return $scale > 2 ? qty($value) : azn($value);
}

/** The same number for a box that a person types in: "1200,5". */
function box(BigDecimal|string|int|null $value): string
{
    return str_replace("\u{00A0}", '', qty($value));
}

/** A number from the database. SQLite returns floats, and a plain (string) cast would cut long ones. */
function decimal(mixed $value): BigDecimal
{
    // Whole ten-thousandths, as nearly all of them are. A page has thousands of them, and this is three times faster than reading them as text.
    if ((is_int($value) || is_float($value)) && abs($value) < 1e11 && ($units = (int) round($value * 10000)) / 10000 == $value) {
        return BigDecimal::ofUnscaledValue($units, 4);
    }
    // The same as a text. PostgreSQL and our own sums write all four decimals down.
    if (is_string($value) && strlen($value) < 19 && preg_match('/^-?\d+\.\d{4}$/D', $value)) {
        return BigDecimal::ofUnscaledValue((int) str_replace('.', '', $value), 4);
    }

    return BigDecimal::of(is_float($value) ? var_export($value, true) : (string) $value)->toScale(4, RoundingMode::HalfUp);
}

/** The address of a ready file in public/. The browser keeps such files for a long time, and one that has changed gets another address. */
function versioned(string $file): string
{
    return asset($file).'?v='.filemtime(public_path($file));
}

/** The next day. In SQLite a day has its midnight written next to it, so "until that day" is asked for as "before the next one". A condition on the plain column is found by its index, whereDate() is not. */
function day_after(string $day): string
{
    return Carbon::parse($day)->addDay()->format('Y-m-d');
}

/**
 * A column that is only checked and does not choose the index. SQLite does not know how many rows a condition leaves: of a whole project and one of its materials it may begin with the project.
 *
 * @param  bool  $when  false leaves the choice to the database
 */
function aside(string $column, bool $when = true): Expression|string
{
    return $when ? DB::raw("+{$column}") : $column;
}

/**
 * Gives every row what it belongs to, out of what has been read already. On thousands of rows Eloquent takes longer for this than the database for all of them.
 *
 * @param  iterable<Model>  $rows
 * @param  string  $key  the column that leads there
 * @param  iterable<Model>  $owners
 */
function relate(iterable $rows, string $relation, string $key, iterable $owners): void
{
    $known = [];
    foreach ($owners as $owner) {
        $known[$owner->getAttributes()['id']] = $owner;
    }
    foreach ($rows as $row) {
        $row->setRelation($relation, $known[$row->getAttributes()[$key] ?? ''] ?? null);
    }
}

/**
 * Changes many rows with a few statements instead of one for each.
 *
 * @param  list<array<string, mixed>>  $rows  as they will be, whole: the database asks for every column that may not be empty, although the row is there already
 */
function rewrite(string $table, array $rows): void
{
    // A float from SQLite would lose its last digits on the way back.
    $exact = fn (mixed $value) => is_float($value) ? var_export($value, true) : $value;
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table($table)->upsert(array_map(fn (array $row) => array_map($exact, $row), $chunk), 'id', array_keys(Arr::except($chunk[0], 'id')));
    }
}

/**
 * All of it or nothing, in one transaction. If the work of somebody else stood in the way and the database gave this one up, the page says so and keeps what was typed.
 * There is no second try: done again with the same objects, an action only looks as if it had been done.
 */
function all_or_nothing(callable $work): mixed
{
    try {
        return DB::transaction($work);
    } catch (PDOException $wrong) {
        // Inside a larger one it is for that one to say.
        if (DB::transactionLevel() > 0 || ! app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($wrong)) {
            throw $wrong;
        }
        report($wrong);

        throw ValidationException::withMessages(['project' => Project::BUSY]);
    }
}

/**
 * What the person has seen of a form that comes back, by its mark. After a mistake in a field it is still what they saw when it was opened: nobody has told them yet what a colleague has changed since.
 * When they are told, at the top of the page, it is what stands there today.
 *
 * @param  string  $today  see seen()
 * @param  string  $bag  of a form that is one of several on its page, see Controller::inBag(). There they are told in the form itself, with the word "moved"
 */
function last_seen(string $today, string $bag = 'default'): string
{
    $wrong = view()->shared('errors')?->getBag($bag);

    return $wrong?->any() && ! $wrong->has('moved') && in_array($wrong->first('project'), ['', Project::BUSY], true) ? old('version', $today) : $today;
}

/** Whether everything stands in the record already that somebody wants to write there. Mostly it is the second press of a button, and no colleague is to blame that the record has changed. */
function is_written(Model $record, array $data): bool
{
    return (clone $record)->forceFill($data)->isClean();
}

/** A mark of what a person saw on the page. The key of the system is in it: otherwise hidden prices could be found out by trying them one after another. */
function seen(mixed $what): string
{
    return hash_hmac('sha256', json_encode($what), config('app.key'));
}

/** Whether a folded text has all of these words. @param list<string> $words */
function array_all_in(array $words, string $text): bool
{
    foreach ($words as $word) {
        if (! str_contains($text, $word)) {
            return false;
        }
    }

    return true;
}

function journal(string $text, ?Project $project = null): void
{
    LogEntry::create(['user_id' => auth()->id(), 'project_id' => $project?->id, 'text' => $text]);
}
