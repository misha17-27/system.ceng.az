<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/** What a customer may see of a project. Everything is closed until the manager opens it, one file at a time. */
class Cabinet
{
    /**
     * The choice on one page of photos.
     *
     * @param  array<int>  $shown  the photos that were on the page
     * @param  array<int>  $open  those of them the customer is to see
     * @return array{int, int} how many were opened and closed
     */
    public function choose(Project $project, array $shown, array $open): array
    {
        return $project->exclusively(function () use ($project, $shown, $open) {
            $photos = Attachment::forCabinet($project)->where('attachable_type', 'report')->whereKey($shown)->get();
            $new = $photos->where('visible_to_customer', false)->whereIn('id', $open);
            $old = $photos->where('visible_to_customer', true)->whereNotIn('id', $open);
            $new->each(fn (Attachment $photo) => $photo->forceFill(['visible_to_customer' => true])->save());
            $old->each(fn (Attachment $photo) => $photo->forceFill(['visible_to_customer' => false])->save());
            if ($new->isNotEmpty() || $old->isNotEmpty()) {
                journal("Sifarişçi üçün fotolar: açıldı {$new->count()}, bağlandı {$old->count()}", $project);
            }

            return [$new->count(), $old->count()];
        });
    }

    /** @return bool false if the same file is here already */
    public function add(Project $project, User $user, UploadedFile $file): bool
    {
        return $project->exclusively(fn () => Attachment::keep($file, $project, $user));
    }

    public function show(Project $project, Attachment $file, bool $open): void
    {
        $project->exclusively(function () use ($project, $file, $open) {
            if ($file->refresh()->visible_to_customer !== $open) {
                $file->forceFill(['visible_to_customer' => $open])->save();
                journal("Sənəd sifarişçi üçün ".($open ? 'açıldı' : 'bağlandı').": {$file->original_name}", $project);
            }
        });
    }

    public function drop(Project $project, Attachment $file): void
    {
        $project->exclusively(function () use ($project, $file) {
            $file->delete();
            journal("Layihənin sənədi silindi: {$file->original_name}", $project);
        });
    }
}
