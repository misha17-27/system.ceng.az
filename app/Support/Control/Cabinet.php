<?php

namespace App\Support\Control;

use App\Models\Attachment;
use App\Models\DailyReport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** What a customer may see of a project. Everything is closed until the manager opens it: three parts as a whole, and one by one the reports, photos and documents. */
class Cabinet
{
    /** Address => name of the parts that are opened as a whole. Of the reports only those are shown that somebody has opened one by one. */
    public const SECTIONS = ['qrafik' => 'İş qrafiki', 'hesabatlar' => 'Gündəlik hesabatlar', 'odenisler' => 'Ödənişlər və qalan məbləğ'];

    /** The routes of their pages. */
    public const PAGES = ['qrafik' => 'cabinet.schedule', 'hesabatlar' => 'cabinet.reports', 'odenisler' => 'cabinet.payments'];

    /**
     * @param  list<string>  $open  of SECTIONS
     * @param  callable(): void  $unchanged  refuses if someone else has opened or closed one in the meantime
     * @return bool false if it was so already
     */
    public function sections(Project $project, array $open, callable $unchanged): bool
    {
        return $project->exclusively(function () use ($project, $open, $unchanged) {
            [$before, $now] = [$project->refresh()->cabinet ?? [], array_values(array_intersect(array_keys(self::SECTIONS), $open))];
            if ($before === $now) {
                return false;
            }
            $unchanged();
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
        return $this->pick($project, Attachment::forCabinet($project, 'report'), $shown, $ticked, 'fotolar');
    }

    /** The same with a page of approved reports. One that was corrected in the meantime is not among them any more. */
    public function reports(Project $project, array $shown, array $ticked): array
    {
        return $this->pick($project, DailyReport::where('project_id', $project->id)->where('status', 'approved')->current(), $shown, $ticked, 'hesabatlar');
    }

    private function pick(Project $project, Builder $rows, array $shown, array $ticked, string $what): array
    {
        return $project->exclusively(function () use ($project, $rows, $shown, $ticked, $what) {
            [$change, $others] = [[[], []], 0];
            foreach ($rows->whereKey(array_keys($shown))->get() as $row) {
                $wish = in_array($row->id, $ticked, true);
                if ($row->visible_to_customer === $wish) {
                    continue;
                }
                if ($shown[$row->id] === $wish) {
                    $others++;

                    continue;
                }
                $change[(int) $wish][] = $row->id;
            }
            foreach (array_filter($change) as $wish => $ids) {
                $rows->getModel()->newQuery()->whereKey($ids)->update(['visible_to_customer' => (bool) $wish]);
            }
            [$closed, $opened] = array_map(count(...), $change);
            if ($opened || $closed) {
                journal("Sifarişçi üçün {$what}: açıldı {$opened}, bağlandı {$closed}", $project);
            }

            return [$opened, $closed, $others];
        }, warns: false);
    }

    /**
     * One approved report and what is written beside it for the customer.
     *
     * @param  array{visible_to_customer: bool, customer_note: ?string}  $told
     * @param  callable(): void  $unchanged  refuses if someone else has answered in the meantime
     */
    public function note(DailyReport $report, array $told, callable $unchanged): void
    {
        $report->project->exclusively(function () use ($report, $told, $unchanged) {
            if ($report->refresh()->load('corrections')->isReplaced()) {
                throw ValidationException::withMessages(['project' => 'Bu hesabat düzəldilib. Sifarişçi üçün yeni hesabatı açın.']);
            }
            $unchanged();
            if ($report->fill($told)->isDirty()) {
                $report->save();
                journal("{$report->title()}: sifarişçi ".($report->visible_to_customer ? 'görür' : 'görmür').($report->wasChanged('customer_note') ? ', şərh dəyişdirildi' : ''), $report->project);
            }
        }, warns: false);
    }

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
