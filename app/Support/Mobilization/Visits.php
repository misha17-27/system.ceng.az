<?php

namespace App\Support\Mobilization;

use App\Models\Attachment;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\Project;
use App\Models\SiteVisit;
use App\Models\User;
use App\Support\Drawing\Drawings;
use App\Support\Estimate\Estimates;
use App\Support\Photo;
use Illuminate\Support\Str;

/** Visits to the site before the work. What is found there becomes a question of the check, see App\Support\Drawing\Drawings. */
class Visits
{
    /** @param array{dated_on: string, participants: string, state: string, access_limits: ?string, measurements: ?string, form_key: string} $data */
    public function write(Project $project, User $user, array $data): SiteVisit
    {
        return Estimates::open($project, function () use ($project, $user, $data) {
            if ($known = SiteVisit::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $visit = new SiteVisit([...$data, 'project_id' => $project->id, 'user_id' => $user->id]);
            // Nobody has to read it through: everything in it was typed by hand.
            $found = new Drawing(['project_id' => $project->id, 'kind' => Drawing::VISIT, 'name' => $visit->title(), 'dated_on' => $visit->dated_on, 'user_id' => $user->id, 'form_key' => (string) Str::uuid()]);
            $found->forceFill(['checked_by' => $user->id, 'checked_at' => now()])->save();
            $visit->drawing()->associate($found)->save();
            journal("{$visit->title()} yazıldı", $project);

            return $visit;
        }, warns: false);
    }

    /** @param callable $unchanged refuses if someone else has saved this visit in the meantime */
    public function correct(SiteVisit $visit, array $data, callable $unchanged): void
    {
        $this->change($visit, function () use ($visit, $data, $unchanged) {
            $unchanged();
            $before = $visit->title();
            $visit->fill($data);
            if ($visit->isDirty()) {
                $visit->save();
                $visit->drawing->update(['name' => $visit->title(), 'dated_on' => $visit->dated_on]);
                journal("{$before} düzəldildi".($before === $visit->title() ? '' : ". İndi: {$visit->title()}"), $visit->project);
            }
        });
    }

    private function change(SiteVisit $visit, callable $work): mixed
    {
        return Estimates::open($visit->project, function () use ($visit, $work) {
            $visit->refresh();

            return $work();
        }, warns: false);
    }

    /**
     * @param  array<array{name: string, content: string}>  $photos  already made small
     * @return int how many were new
     */
    public function addPhotos(SiteVisit $visit, User $user, array $photos): int
    {
        return $this->change($visit, function () use ($visit, $user, $photos) {
            if ($added = Photo::keep($visit, $user, $photos, 'Bir baxışda')) {
                journal("{$visit->title()}: {$added} foto əlavə edildi", $visit->project);
            }

            return $added;
        });
    }

    public function removePhoto(SiteVisit $visit, Attachment $photo): void
    {
        $this->change($visit, function () use ($visit, $photo) {
            // Nothing is left for a second press.
            if ($visit->attachments()->whereKey($photo->id)->exists()) {
                journal("{$visit->title()}: foto silindi, {$photo->original_name}", $visit->project);
                $photo->delete();
            }
        });
    }

    /**
     * Goes away with its photos and with everything that was found, also with what was decided about it.
     *
     * @param  callable  $unchanged  refuses if somebody has written something into it that the person has not seen
     */
    public function drop(SiteVisit $visit, callable $unchanged): void
    {
        $this->change($visit, function () use ($visit, $unchanged) {
            $unchanged();
            [$photos, $found] = [$visit->attachments, $visit->drawing];
            $works = $found->lines->map(fn (DrawingLine $line) => $line->root())->all();
            $visit->delete();
            $found->delete();
            if ($works) {
                Drawings::forget($visit->project, $works);
                Project::mustWarn();
            }
            journal("{$visit->title()} silindi".($works ? ', aşkar edilmiş '.count($works).' iş ilə birlikdə' : ''), $visit->project);
            // A file does not come back, so it goes last.
            $photos->each->delete();
        });
    }
}
