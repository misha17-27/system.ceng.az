<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\Notice;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Support\Approval\Approvals;
use App\Support\Change\Changes;
use App\Support\Control\Duties;
use App\Support\Control\Unfinished;
use App\Support\Estimate\Estimates;
use App\Support\Labour\Deals;
use App\Support\Money\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** The card of a project: from the day it is opened until it is closed, and opened again. */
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

    /** @param callable(): void $unchanged refuses if someone else has saved this card in the meantime */
    public function save(Project $project, array $data, callable $unchanged): void
    {
        $project->exclusively(function () use ($project, $data, $unchanged) {
            $project->refresh();
            $unchanged();
            $was = self::stage($project);
            $project->update($data);
            if (! $project->wasChanged()) {
                return;
            }
            if ($project->wasChanged('status')) {
                Duties::sync();
                Project::mustWarn();
            }
            $now = self::stage($project);
            journal('Layihə dəyişdirildi'.($now === $was ? '' : ". Status: {$now}. Əvvəl: {$was}"), $project);
        }, warns: false);
    }

    /** The status and, if it is known, the day of the handover. */
    private static function stage(Project $project): string
    {
        return Project::STATUSES[$project->status].($project->handed_on ? ", {$project->handed_on->format('d.m.Y')}" : '');
    }

    /** @param array{code: string, name: string} $data */
    public function addSite(Project $project, array $data): Site
    {
        return Estimates::open($project, function () use ($project, $data) {
            if ($known = $project->sites()->firstWhere('code', $data['code'])) {
                // The second press finds it there.
                return $known->name === $data['name'] ? $known : throw ValidationException::withMessages(['code' => 'Bu kod başqa binanındır: '.$known->name.'. Başqa kod yazın.']);
            }
            journal("Bina əlavə edildi: {$data['code']}", $project);
            [$only, $site] = [$project->onlySite(), $project->sites()->create($data)];
            // General material was for this one or for all of the project, and nobody had to ask. From now on it is shared.
            if ($only !== null && $project->unsetRelation('sites')->onlySite() === null) {
                Project::mustWarn();
            }

            return $site;
        }, warns: false);
    }

    /**
     * The code stands in the number of every line and stays. The former name is in the journal, because older papers still say it.
     *
     * @param  callable(): void  $unchanged  refuses if someone else has renamed it in the meantime
     */
    public function renameSite(Project $project, Site $site, string $name, callable $unchanged): void
    {
        Estimates::open($project, function () use ($project, $site, $name, $unchanged) {
            // The second press finds it done.
            if (($former = $site->refresh()->name) === $name) {
                return;
            }
            $unchanged();
            $site->update(['name' => $name]);
            // This is the only reminder that calls a building by its name.
            if (Notice::where('project_id', $project->id)->where('type', 'reserve')->exists()) {
                Project::mustWarn();
            }
            journal("Binanın adı dəyişdirildi: {$site->code} {$former} → {$name}", $project);
        }, warns: false);
    }

    /**
     * The building goes to the customer. Whatever is not finished or not paid can still be written down afterwards.
     *
     * @param  ?UploadedFile  $paper  goes to the documents of the project, where the customer does not see it until somebody opens it
     */
    public function handOver(Project $project, User $user, string $day, ?UploadedFile $paper): bool
    {
        return $project->exclusively(function () use ($project, $user, $day, $paper) {
            $was = self::stage($project->refresh());
            // The second press finds it done, and keeps neither another day nor the same paper again. A wrong day is taken back with a reason.
            if ($project->status === 'handed' && $project->handed_on) {
                return false;
            }
            $project->forceFill(['status' => 'handed', 'handed_on' => $day])->save();
            Duties::sync();
            journal('Layihə təhvil verildi. Status: '.self::stage($project).". Əvvəl: {$was}", $project);
            Attachment::keep($paper, $project, $user);

            return true;
        });
    }

    /** It was a mistake, or the work goes on. The former day stays in the journal. */
    public function takeBack(Project $project, string $reason): bool
    {
        return $project->exclusively(function () use ($project, $reason) {
            if ($project->refresh()->status !== 'handed') {
                return false;
            }
            $was = self::stage($project);
            $project->forceFill(['status' => 'active', 'handed_on' => null])->save();
            Duties::sync();
            journal('Təhvil geri alındı. Status: '.self::stage($project).". Əvvəl: {$was}. Səbəb: {$reason}", $project);

            return true;
        });
    }

    /**
     * Nothing can be written in it any more, see Project::exclusively(), but debts can still be paid.
     *
     * @param  string  $seen  the mark of the list that the person has read, see Unfinished::mark()
     */
    public function close(Project $project, User $user, string $seen): void
    {
        // An invoice is posted under the lock of the money alone, so both are taken, the project first.
        $project->exclusively(fn () => Money::exclusively(function () use ($project, $user, $seen) {
            $was = self::stage($project->refresh());
            $left = new Unfinished($project, $user);
            if (! hash_equals($left->mark(), $seen)) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən layihədə nəsə dəyişib, layihə hələ bağlanmayıb. Siyahıya yenidən baxın və bir də basın.']);
            }
            $project->forceFill(['status' => 'closed', 'closed_on' => today()])->save();
            Duties::sync();
            Deals::closeAll($project);
            Notices::close($project);
            // Nobody can answer these any more, and their people are told so after everything else has been told to rest. When the project is opened again, they are sent anew.
            Approvals::close($project);
            Changes::close($project);
            journal("Layihə bağlandı. Əvvəl: {$was}".($left->isNothing() ? '' : ". Açıq qalıb: {$left->summary()}"), $project);
        }));
    }

    /** With a day of the handover it goes back to handed over, and otherwise to work. Pressing the button twice opens it once. */
    public function reopen(Project $project, string $reason): bool
    {
        return all_or_nothing(function () use ($project, $reason) {
            if (! Project::whereKey($project->id)->where('status', 'closed')->update(['status' => DB::raw("case when handed_on is null then 'active' else 'handed' end"), 'closed_on' => null])) {
                return false;
            }
            // From here on it is open, so the rest is done like everything else in a project, and the warnings are counted at the end of it.
            $project->refresh()->exclusively(function () use ($project, $reason) {
                Project::labourChanged();
                Duties::sync();
                journal('Layihə yenidən açıldı. Status: '.self::stage($project).". Səbəb: {$reason}", $project);
            });

            return true;
        });
    }
}
