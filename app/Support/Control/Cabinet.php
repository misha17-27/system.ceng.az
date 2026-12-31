<?php

namespace App\Support\Control;

use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/** What a customer may see of a project. Everything is closed until the manager opens it, one file at a time. */
class Cabinet
{
    /** Address => name of the parts that are opened as a whole. Of the reports only those are shown that somebody has opened one by one. */
    public const SECTIONS = ['qrafik' => 'İş qrafiki', 'hesabatlar' => 'Gündəlik hesabatlar', 'odenisler' => 'Ödənişlər və qalan məbləğ'];

    /** The routes of their pages. */
    public const PAGES = ['qrafik' => 'cabinet.schedule', 'hesabatlar' => 'cabinet.reports', 'odenisler' => 'cabinet.payments'];

    /** @param list<string> $open of SECTIONS @return bool false if it was so already */
    public function sections(Project $project, array $open): bool
    {
        return $project->exclusively(function () use ($project, $open) {
            [$before, $now] = [$project->refresh()->cabinet ?? [], array_values(array_intersect(array_keys(self::SECTIONS), $open))];
            if ($before === $now) {
                return false;
            }
            $project->forceFill(['cabinet' => $now ?: null])->save();
            $names = fn (array $some) => implode(', ', array_intersect_key(self::SECTIONS, array_flip($some)));
            $changes = array_filter(['açıldı' => $names(array_diff($now, $before)), 'bağlandı' => $names(array_diff($before, $now))]);
            journal('Sifarişçinin kabineti: '.implode('. ', array_map(fn (string $what, string $names) => "{$what}: {$names}", array_keys($changes), $changes)), $project);

            return true;
        }, warns: false);
    }

    /**
     * The choice on one page of photos. Only what this person has changed on it counts: a page opened
     * before a colleague closed a photo must not show that photo to the customer again.
     *
     * @param  array<int, bool>  $shown  the photos that were on the page, and whether the customer saw them at that time
     * @param  array<int>  $ticked  those of them the customer is to see
     * @return array{int, int, int} how many were opened, how many closed, and how many a colleague has changed in the meantime
     */
    public function choose(Project $project, array $shown, array $ticked): array
    {
        return $project->exclusively(function () use ($project, $shown, $ticked) {
            [$opened, $closed, $others] = [0, 0, 0];
            foreach (Attachment::forCabinet($project, 'report')->whereKey(array_keys($shown))->get() as $photo) {
                $wish = in_array($photo->id, $ticked, true);
                if ($photo->visible_to_customer === $wish) {
                    continue;
                }
                if ($shown[$photo->id] === $wish) {
                    $others++;

                    continue;
                }
                $photo->forceFill(['visible_to_customer' => $wish])->save();
                $wish ? $opened++ : $closed++;
            }
            if ($opened || $closed) {
                journal("Sifarişçi üçün fotolar: açıldı {$opened}, bağlandı {$closed}", $project);
            }

            return [$opened, $closed, $others];
        }, warns: false);
    }

    /** @return bool false if the same file is here already */
    public function add(Project $project, User $user, UploadedFile $file): bool
    {
        return $project->exclusively(fn () => Attachment::keep($file, $project, $user), warns: false);
    }

    public function show(Project $project, Attachment $file, bool $open): void
    {
        $project->exclusively(function () use ($project, $file, $open) {
            if ($file->refresh()->visible_to_customer !== $open) {
                $file->forceFill(['visible_to_customer' => $open])->save();
                journal("Sənəd sifarişçi üçün ".($open ? 'açıldı' : 'bağlandı').": {$file->original_name}", $project);
            }
        }, warns: false);
    }

    public function drop(Project $project, Attachment $file): void
    {
        $project->exclusively(function () use ($project, $file) {
            $file->delete();
            journal("Layihənin sənədi silindi: {$file->original_name}", $project);
        }, warns: false);
    }
}
