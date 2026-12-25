<?php

namespace App\Support;

use App\Models\Project;
use App\Models\User;
use App\Support\Control\Duties;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The card of a project. */
class Projects
{
    /** Pressing the button twice makes one project. */
    public function open(User $user, array $data): Project
    {
        // Two projects made at the same moment would get the same code, so the second one tries again.
        return retry(3, fn () => DB::transaction(function () use ($user, $data) {
            // First a write that changes nothing: SQLite refuses one that comes after reading if somebody else has written since.
            DB::table('users')->where('id', $user->id)->update(['username' => DB::raw('username')]);
            if ($known = isset($data['form_key']) ? Project::firstWhere('form_key', $data['form_key']) : null) {
                return $known;
            }
            $project = Project::create($data);
            $project->members()->attach($user);
            Duties::sync();
            journal('Layihə yaradıldı', $project);

            return $project;
        }), 100, fn (Throwable $error) => $error instanceof UniqueConstraintViolationException);
    }
}
