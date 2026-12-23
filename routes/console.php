<?php

use App\Models\User;
use App\Support\Role;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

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
