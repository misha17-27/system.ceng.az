<?php

namespace App\Support\Mobilization;

use App\Models\Attachment;
use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Models\Project;
use App\Models\User;
use App\Support\Notices;
use App\Support\Schedule\Warnings;
use App\Support\Text;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/** What has to be ready on the site before the work begins, and the lists of it that the company uses again. */
class Preparations
{
    /** How many works one list has at most. */
    public const MOST = 100;

    /** @param array{area: string, title: string, resource: ?string, cost?: ?string, responsible_id: int, planned_on: string, form_key: string} $data */
    public function add(Project $project, User $user, array $data): Preparation
    {
        return $project->exclusively(function () use ($project, $user, $data) {
            if ($known = Preparation::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $work = Preparation::create([...$data, 'project_id' => $project->id, 'user_id' => $user->id]);
            journal("Hazırlıq işi yazıldı: {$work->said()}", $project);
            Warnings::siteChanged($project);
            Notices::preparations($project, $work->responsible, true);

            return $work;
        }, warns: false);
    }

    /**
     * Works of a ready list, with the person and the day that were given for their area. Pressing the button twice brings them once.
     *
     * @param  list<array{area: string, title: string, responsible_id: int, planned_on: string}>  $works
     * @param  callable  $unchanged  refuses if somebody else has brought works of this list here in the meantime
     * @return int how many are new
     */
    public function take(Project $project, User $user, PreparationTemplate $template, array $works, string $formKey, callable $unchanged): int
    {
        return $project->exclusively(function () use ($project, $user, $template, $works, $formKey, $unchanged) {
            $works = collect($works)->keyBy(fn (array $work) => Uuid::uuid5($formKey, "{$work['area']} {$work['title']}")->toString());
            $new = $works->except(Preparation::whereIn('form_key', $works->keys())->pluck('form_key'));
            if ($new->isEmpty()) {
                return 0;
            }
            $unchanged();
            foreach ($new as $key => $work) {
                Preparation::create([...$work, 'project_id' => $project->id, 'user_id' => $user->id, 'form_key' => $key]);
            }
            journal("“{$template->name}” siyahısından {$new->count()} hazırlıq işi götürüldü", $project);
            Warnings::siteChanged($project);
            User::findMany($new->pluck('responsible_id')->unique())->each(fn (User $person) => Notices::preparations($project, $person, true));

            return $new->count();
        }, warns: false);
    }

    /** What is ready or not needed does not change until it is opened again. */
    private function open(Preparation $work, callable $change): void
    {
        $work->project->exclusively(function () use ($work, $change) {
            if (! $work->refresh()->isOpen()) {
                throw ValidationException::withMessages(['project' => $work->status === 'done' ? 'Bu iş artıq hazırdır.' : 'Bu işin lazım olmadığı qeyd edilib.']);
            }
            $change();
        }, warns: false);
    }

    /** @param callable $unchanged refuses if someone else has saved this work in the meantime */
    public function change(Preparation $work, array $data, callable $unchanged): void
    {
        $this->open($work, function () use ($work, $data, $unchanged) {
            $unchanged();
            [$before, $project] = [$work->responsible, $work->project];
            $work->fill($data);
            if ($work->isClean()) {
                return;
            }
            if ($isPassedOn = $work->isDirty('responsible_id')) {
                // The other person has not begun yet.
                $work->status = 'new';
                $work->unsetRelation('responsible');
            }
            $work->save();
            journal("Hazırlıq işi dəyişdirildi: {$work->said()}", $project);
            Warnings::siteChanged($project);
            if ($isPassedOn) {
                Notices::preparations($project, $before, false);
            }
            Notices::preparations($project, $work->responsible, $isPassedOn || $work->wasChanged(['title', 'planned_on']));
        });
    }

    /** The work may have been passed on to somebody else while the page was open. */
    private static function mustBeOurs(Preparation $work, User $user): void
    {
        if (! $work->canBeMovedBy($user)) {
            throw ValidationException::withMessages(['project' => 'Bu iş artıq başqa əməkdaşa verilib.']);
        }
    }

    /** Pressing the button twice changes nothing. */
    public function start(Preparation $work, User $user): void
    {
        $this->open($work, function () use ($work, $user) {
            self::mustBeOurs($work, $user);
            $work->forceFill(['status' => 'working'])->save();
        });
    }

    /**
     * It is ready, and something shows it: a few words, a paper or a photo.
     *
     * @param  array{done_on: string, proof: ?string}  $data
     * @param  array<UploadedFile>  $files
     * @return bool false if it was ready before: then the words and the day have not been written down, and the files are kept all the same
     */
    public function finish(Preparation $work, User $user, array $data, array $files): bool
    {
        return $work->project->exclusively(function () use ($work, $user, $data, $files) {
            self::mustBeOurs($work->refresh(), $user);
            if ($work->status === 'done') {
                $this->attach($work, $user, $files);

                return $work->proof === $data['proof'] && $work->done_on->format('Y-m-d') === $data['done_on'];
            }
            if (! $work->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu işin lazım olmadığı qeyd edilib.']);
            }
            $work->forceFill([...$data, 'status' => 'done', 'done_by' => $user->id])->save();
            $this->keep($work, $user, $files);
            journal("Hazırlıq işi hazırdır: {$work->title}, {$work->done_on->format('d.m.Y')}".($work->proof === null ? '' : ". Sübut: {$work->proof}"), $work->project);
            Warnings::siteChanged($work->project);
            Notices::preparations($work->project, $work->responsible, false);

            return true;
        }, warns: false);
    }

    /** @param array<UploadedFile> $files */
    private function keep(Preparation $work, User $user, array $files): int
    {
        return count(array_filter($files, fn (UploadedFile $file) => Attachment::keep($file, $work, $user)));
    }

    /**
     * A paper that has come later.
     *
     * @param  array<UploadedFile>  $files
     * @return int how many were new
     */
    public function attach(Preparation $work, User $user, array $files): int
    {
        return $work->project->exclusively(function () use ($work, $user, $files) {
            self::mustBeOurs($work->refresh(), $user);
            if ($added = $this->keep($work, $user, $files)) {
                journal("Hazırlıq işinə {$added} fayl əlavə edildi: {$work->title}", $work->project);
            }

            return $added;
        }, warns: false);
    }

    public function detach(Preparation $work, User $user, Attachment $file): void
    {
        $work->project->exclusively(function () use ($work, $user, $file) {
            self::mustBeOurs($work->refresh(), $user);
            if ($work->attachments()->whereKey($file->id)->doesntExist()) {
                // The first press has just taken it away.
                return;
            }
            if ($work->status === 'done' && blank($work->proof) && $work->attachments()->count() === 1) {
                throw ValidationException::withMessages(['project' => 'Bu fayl işin yeganə sübutudur. Əvvəlcə düzgün faylı əlavə edin, sonra bunu silin.']);
            }
            journal("Hazırlıq işinin faylı silindi: {$work->title}, {$file->original_name}", $work->project);
            $file->delete();
        }, warns: false);
    }

    /**
     * It is not ready after all, or it is needed after all.
     *
     * @param  callable  $unchanged  refuses if somebody else has changed this work since the question was asked
     */
    public function reopen(Preparation $work, string $reason, callable $unchanged): void
    {
        $work->project->exclusively(function () use ($work, $reason, $unchanged) {
            if ($work->refresh()->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu iş artıq açıqdır.']);
            }
            $unchanged();
            $work->forceFill(['status' => 'new', 'done_on' => null, 'done_by' => null, 'proof' => null, 'skip_reason' => null])->save();
            journal("Hazırlıq işi yenidən açıldı: {$work->title}. Səbəb: {$reason}", $work->project);
            Warnings::siteChanged($work->project);
            Notices::preparations($work->project, $work->responsible, true);
        }, warns: false);
    }

    /**
     * This site does without it.
     *
     * @param  callable  $unchanged  refuses if somebody else has changed this work since the question was asked
     */
    public function skip(Preparation $work, string $reason, callable $unchanged): void
    {
        $this->open($work, function () use ($work, $reason, $unchanged) {
            $unchanged();
            $work->forceFill(['status' => 'skipped', 'skip_reason' => $reason])->save();
            journal("Hazırlıq işi lazım deyil: {$work->title}. Səbəb: {$reason}", $work->project);
            Warnings::siteChanged($work->project);
            Notices::preparations($work->project, $work->responsible, false);
        });
    }

    /** @return array<string, list<string>> the works of this project by area, as a ready list for others */
    public static function listOf(Project $project): array
    {
        $works = Preparation::where('project_id', $project->id)->where('status', '!=', 'skipped')->orderBy('id')->toBase()->get(['area', 'title'])->groupBy('area');

        return collect(Preparation::AREAS)->map(fn (string $name, string $area) => $works->get($area, collect())->pluck('title')->unique(Text::plain(...))->values()->all())->filter()->all();
    }

    /**
     * A ready list under a name that no other one has. Pressing the button twice keeps it once.
     *
     * @param  array<string, list<string>>  $works  by area
     * @param  ?callable  $unchanged  refuses if somebody else has saved this list in the meantime
     */
    public function saveTemplate(PreparationTemplate $template, string $name, array $works, ?callable $unchanged = null): PreparationTemplate
    {
        if (count($works, COUNT_RECURSIVE) - count($works) > self::MOST) {
            throw ValidationException::withMessages(['name' => 'Bir siyahıda ən çox '.self::MOST.' iş ola bilər.']);
        }
        $save = fn () => DB::transaction(function () use ($template, $name, $works, $unchanged) {
            self::hold($template);
            if ($template->exists) {
                $unchanged();
            }
            if ($twin = PreparationTemplate::whereKeyNot($template->id)->get()->first(fn (PreparationTemplate $other) => Text::plain($other->name) === Text::plain($name))) {
                if (! $template->exists && $twin->works == $works) {
                    return $twin;
                }
                throw ValidationException::withMessages(['name' => "“{$twin->name}” adlı siyahı artıq var. Başqa ad yazın."]);
            }
            $template->fill(['name' => $name, 'works' => $works]);
            if ($template->isDirty()) {
                $template->save();
                journal("Hazırlıq siyahısı saxlanıldı: {$template->name}");
            }

            return $template;
        });
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            // Somebody has taken the name in this very moment.
            return $save();
        }
    }

    /** Until the end of the transaction nobody else saves a list, not even a new one: no two of them are called the same. */
    private static function hold(PreparationTemplate $template): void
    {
        DB::table('preparation_templates')->update(['name' => DB::raw('name')]);
        $template->refresh();
    }

    /** @param callable $unchanged refuses if somebody else has saved this list since the question was asked */
    public function dropTemplate(PreparationTemplate $template, callable $unchanged): void
    {
        DB::transaction(function () use ($template, $unchanged) {
            self::hold($template);
            $unchanged();
            $template->delete();
            journal("Hazırlıq siyahısı silindi: {$template->name}");
        });
    }
}
