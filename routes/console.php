<?php

use App\Models\User;
use App\Support\Moving;
use App\Support\Role;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** On a server the page for the first account is closed, or a stranger could be the first to open it. */
Artisan::command('director {username} {full_name}', function (string $username, string $full_name) {
    $check = Validator::make(compact('username', 'full_name'), ['username' => 'required|max:100|regex:/^[A-Za-z0-9._-]+$/', 'full_name' => 'required|max:150']);
    if ($check->fails() || User::query()->exists()) {
        $this->error($check->fails() ? 'The username may contain only Latin letters, digits, dots, dashes and underscores.' : 'There are accounts already. New people are added on the site.');

        return 1;
    }
    $person = new User(['full_name' => $full_name, 'username' => mb_strtolower($username)]);
    $code = $person->giveTemporaryPassword();
    DB::transaction(function () use ($person) {
        $person->save();
        $person->setRoles([Role::Director->value]);
        journal('Sistem quraşdırıldı');
    });
    $this->line("Username: {$person->username}");
    $this->line("Password for the first sign-in: {$code}");
})->purpose('Make the first account on a server, the director');

/** The only director has forgotten the password: nobody on the site may give them a new one. Whoever sits at this computer could open the database as well. */
Artisan::command('director:password {username}', function (string $username) {
    $person = User::where('username', mb_strtolower(trim($username)))->where('is_active', true)->first();
    if (! $person?->isDirector()) {
        $this->error('There is no director with this username. Passwords of other people are renewed on the site.');

        return 1;
    }
    $code = $person->giveTemporaryPassword();
    DB::transaction(function () use ($person) {
        $person->save();
        $person->dropAssistantKeys();
        journal("Parol yeniləndi: {$person->username}");
    });
    $this->line("Password for the next sign-in: {$code}");
})->purpose('Give a director who has forgotten the password a new one');

/** A whole copy of the database next to it, made while people work: a file copied by hand at such a moment may be damaged. start.bat calls it before anything is changed. */
Artisan::command('backup {--days=14 : how many days with a copy are kept}', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->error('On a server the copy is made by pg_dump, see README.md.');

        return 1;
    }
    File::ensureDirectoryExists($folder = dirname(DB::getDatabaseName()).'/copies');
    $file = now()->format('Y-m-d_His').'.sqlite';
    // Only what this command has made: people keep files of their own here as well.
    $made = fn (string $end = '') => preg_grep('~^\d{4}-\d\d-\d\d_\d{6}\.sqlite'.$end.'$~D', scandir($folder));
    $remove = fn (array $names) => File::delete(array_map(fn (string $name) => "{$folder}/{$name}", $names));
    // What is left of a copy whose window was closed. One that is being made now cannot be deleted in Windows.
    $remove($made('\.\d+\.part(-journal)?'));
    try {
        DB::statement('vacuum into ?', [$part = "{$folder}/{$file}.".getmypid().'.part']);
    } catch (QueryException $problem) {
        // It would be the newest file here, and the system would start empty with it.
        File::delete([$part, "{$part}-journal"]);
        if (! Str::contains($problem->getMessage(), ['not a database', 'malformed'])) {
            throw $problem;
        }
        $this->error('The file database\\database.sqlite is damaged. Close this window and put the newest copy from database\\copies in its place, see README.md.');

        return 2;
    }
    // It gets its name when it is whole.
    File::move($part, "{$folder}/{$file}");
    // Everything of the last two days stays, and of each day before them the last copy: whoever starts the system again and again
    // because something is wrong must not push the good copies out. A later name comes from a wrong clock and is left alone.
    $days = collect($made())->filter(fn (string $name) => $name <= $file)->groupBy(fn (string $name) => substr($name, 0, 10))->reverse()->values();
    $old = $days->flatMap(fn ($copies, int $age) => $age < 2 ? [] : $copies->slice(0, $age < (int) $this->option('days') ? -1 : null));
    $remove($old->all());
    $this->line("Copy of the database: {$file}, ".round(filesize("{$folder}/{$file}") / 1048576, 1).' MB, in database/copies. Old copies removed: '.$old->count().'.');
})->purpose('Copy the database of this computer into database/copies');

/** The system has got a server, and what was written on the computer goes there, see README.md. */
Artisan::command('move {file : database.sqlite of the computer}', function (string $file) {
    $moving = new Moving($file);
    if ($problem = $moving->problem()) {
        $this->error($problem);

        return 1;
    }
    try {
        $rows = $moving->run();
    } catch (RuntimeException $problem) {
        // Without the statement: it holds hundreds of rows.
        $this->error("Nothing has been brought, the server is as empty as before. Table {$moving->table}: ".($problem->getPrevious() ?? $problem)->getMessage());

        return 1;
    }
    $this->line('Brought: '.array_sum($rows).' rows of '.count(array_filter($rows)).' tables. Every row was read again, and nothing has changed on the way.');
    $this->line('Now copy the folder storage/app/private of the computer here and run: php artisan files:check');
})->purpose('Bring the data of a computer to the empty database of a server');

/** After a copy has been restored, and once in a while: is every file in its place? It only tells and deletes nothing. */
Artisan::command('files:check', function () {
    $lying = array_flip(array_merge(...array_map(Storage::disk('local')->allFiles(...), ['attachments', 'estimates', 'drafts'])));
    [$known, $missing] = [[], []];
    foreach (['attachments' => 'path', 'estimates' => 'file', 'estimate_versions' => 'file', 'import_drafts' => 'file'] as $table => $column) {
        foreach (DB::table($table)->select('id', "{$column} as path")->where($column, '!=', '')->lazyById(5000) as $row) {
            if (isset($lying[$row->path])) {
                $known[$row->path] = true;
            } else {
                $missing[] = "{$table} {$row->id}: {$row->path}";
            }
        }
    }
    $extra = array_keys(array_diff_key($lying, $known));
    $this->line('Files on the disk: '.count($lying).'. Missing: '.count($missing).'. Unknown to the database: '.count($extra).'.');
    foreach (['Missing' => $missing, 'Unknown' => $extra] as $what => $paths) {
        foreach (array_slice($paths, 0, 20) as $path) {
            $this->line("{$what}: {$path}");
        }
    }

    return $missing ? 1 : 0;
})->purpose('Compare the files with the database');
