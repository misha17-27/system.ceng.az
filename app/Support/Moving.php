<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Brings what was written on a computer to a server: from the file of SQLite to an empty PostgreSQL. All or nothing:
 * every row is read again before it counts, and if one value has changed on the way, the server stays as empty as it was.
 * An amount is rounded to the digits of its column, as the pages show it.
 */
class Moving
{
    /** Not what people have written: who is signed in, what pages keep for a while, and what has run on the server itself. */
    private const OWN = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    private Connection $file;

    /** The table that is being brought now: the message names it if something is wrong there. */
    public string $table = '';

    public function __construct(private string $path)
    {
        $this->file = DB::build(['driver' => 'sqlite', 'database' => $path]);
    }

    /** Why it cannot be done. Null if it can. */
    public function problem(): ?string
    {
        if (DB::getDriverName() !== 'pgsql') {
            return 'This is for a server, where DB_CONNECTION in .env is pgsql. From one computer to another the file of the database is simply copied, see README.md.';
        }
        if (! is_file($this->path) || ! is_readable($this->path)) {
            return "There is no file {$this->path}, or this user may not read it.";
        }
        if (! extension_loaded('pdo_sqlite')) {
            return 'PHP on this server cannot read the file of the computer: it has no pdo_sqlite. In Ubuntu and Debian: apt install php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'-sqlite3';
        }
        if (! Schema::hasTable('migrations')) {
            return 'There are no tables on the server yet. First: php artisan migrate --force';
        }
        $versions = fn (Connection $where): array => $where->table('migrations')->pluck('migration')->all();
        try {
            $whole = $this->file->scalar('pragma integrity_check') === 'ok';
            $there = $whole ? $versions($this->file) : [];
        } catch (QueryException) {
            $there = [];
        }
        $here = $versions(DB::connection());

        return match (true) {
            // A write that was cut off is undone when the system starts. Until then half of it stands in the file.
            $there === [] => 'The file is damaged or is not the database of this system. Start the system on the computer once, close it and copy database\\database.sqlite once more.',
            array_diff($there, $here) !== [] => 'The server has an older version of the system than the computer. Put the new one on the server first.',
            array_diff($here, $there) !== [] => 'The computer has an older version of the system than the server. Put the new one there, start it once, close it and copy database\\database.sqlite once more.',
            User::query()->exists() => 'There are accounts on the server already, and what is written there would be lost. The data can only be brought to an empty database. If it was only a trial and nobody works there yet: php artisan migrate:fresh --force deletes everything that is written on the server.',
            ! $this->file->table('users')->exists() => 'Nobody has an account in this file. Is it the right one?',
            default => null,
        };
    }

    /** @return array<string, int> how many rows each table has got */
    public function run(): array
    {
        $rows = DB::transaction(function () {
            // The tables point at each other in circles, so nothing is checked until everything is there. Then the database itself checks every row.
            $links = DB::select("select conrelid::regclass::text as place, quote_ident(conname) as name, pg_get_constraintdef(oid) as rule from pg_constraint where contype = 'f' and connamespace = current_schema()::regnamespace");
            foreach ($links as $link) {
                DB::statement("alter table {$link->place} drop constraint {$link->name}");
            }
            $given = $this->file->table('sqlite_sequence')->pluck('seq', 'name');
            $rows = [];
            foreach (array_diff(Schema::getTableListing(Schema::getCurrentSchemaListing(), false), self::OWN) as $table) {
                $rows[$this->table = $table] = $this->bring((int) ($given[$table] ?? 0));
            }
            foreach ($links as $link) {
                $this->table = $link->place;
                DB::statement("alter table {$link->place} add constraint {$link->name} {$link->rule}");
            }
            journal('Məlumat kompüterdən serverə köçürüldü');

            return $rows;
        });
        // Otherwise the database would not know for a while how large the tables are, and the first pages would wait. Everything is there already, whatever becomes of this.
        rescue(fn () => DB::statement('analyze'));

        return $rows;
    }

    /** @param  int  $given  the last number that a row of this table has ever had */
    private function bring(int $given): int
    {
        $types = array_column(Schema::getColumns($this->table), 'type', 'name');
        // What the migrations have written here. The file has the same rows, and people may have changed them since.
        DB::table($this->table)->delete();
        $sent = $arrived = [0, 0];
        foreach ($this->file->table($this->table)->cursor()->chunk(intdiv(30000, count($types))) as $some) {
            $some = $some->map(fn (object $row) => $this->ready($row, $types))->all();
            DB::table($this->table)->insert($some);
            $sent = $this->count($sent, $some);
        }
        $again = DB::table($this->table);
        foreach ((isset($types['id']) ? $again->lazyById(5000) : $again->cursor()) as $row) {
            $arrived = $this->count($arrived, [$this->ready($row, $types)]);
        }
        if ($sent !== $arrived) {
            throw new RuntimeException('what has arrived is not the same as what was sent');
        }
        // A number that was given once is never given again: an old notice would lead to another document.
        if (($types['id'] ?? '') === 'bigint' && $given = max($given, (int) DB::table($this->table)->max('id'))) {
            DB::select("select setval(pg_get_serial_sequence(?, 'id'), ?)", [$this->table, $given]);
        }

        return $sent[0];
    }

    /** How many rows there are, and the sum of their prints: it does not depend on their order. */
    private function count(array $sum, array $rows): array
    {
        foreach ($rows as $row) {
            $sum = [$sum[0] + 1, ($sum[1] + hexdec(substr(md5(serialize($row)), 0, 12))) % 2 ** 48];
        }

        return $sum;
    }

    /** A row as PostgreSQL gives it back. SQLite keeps an amount as a float, a day with a time and "yes" as 1. */
    private function ready(object $row, array $types): array
    {
        $ready = [];
        foreach ($types as $name => $type) {
            $value = $row->{$name};
            $ready[$name] = match (true) {
                $value === null => null,
                $type === 'boolean' => (int) $value,
                $type === 'date' => substr($value, 0, 10),
                $type === 'uuid' => strtolower($value),
                str_starts_with($type, 'timestamp') => substr(str_pad($value, 19, ' 00:00:00'), 0, 19),
                // The same rounding as in decimal(). A plain (string) would cut a long float.
                str_starts_with($type, 'numeric') => (string) BigDecimal::of(is_float($value) ? var_export($value, true) : $value)->toScale((int) Str::between($type, ',', ')'), RoundingMode::HalfUp),
                default => $value,
            };
        }

        return $ready;
    }
}
