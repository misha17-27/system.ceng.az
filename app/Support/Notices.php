<?php

namespace App\Support;

use App\Models\ExtraMaterial;
use App\Models\Notice;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tells people inside the system what waits for them. A person has one notification about one thing:
 * when the same happens again, it becomes new again. Once somebody has dealt with it, it is read for everyone.
 */
class Notices
{
    /** A payment is reminded of this many days ahead. */
    public const AHEAD = 3;

    private const PAYMENTS = ['due', 'late'];

    /** An offer is reminded of this many days before it has to be handed in. Each of these days makes the reminder new again. */
    private const TENDER_DAYS = [0, 1, 3, 7];

    /** A person has one notification of a kind about one thing. */
    private const UNIQUE = ['notifiable_type', 'notifiable_id', 'type', 'subject'];

    /** @param iterable<User> $people the one who has just done it is left out */
    public static function tell(string $type, string $subject, Project $project, iterable $people, string $text): void
    {
        self::reword($type, $subject, $text);
        $rows = collect($people)->unique('id')->where('id', '!=', auth()->id())->map(fn (User $user) => self::row($type, $subject, $project->id, $user, $text))->values()->all();
        self::renew($rows);
    }

    /** What was there before becomes new again. */
    private static function renew(array $rows): void
    {
        DB::table('notifications')->upsert($rows, self::UNIQUE, ['project_id', 'data', 'read_at', 'created_at', 'updated_at']);
    }

    private static function row(string $type, string $subject, int $projectId, User $user, string $text, array $more = []): array
    {
        return [
            'id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'project_id' => $projectId, 'subject' => $subject,
            'data' => self::data($text, $more), 'read_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private static function data(string $text, array $more = []): string
    {
        return json_encode(['text' => Str::limit($text, 250), ...$more], JSON_UNESCAPED_UNICODE);
    }

    /** Dealt with, by whoever it was. */
    public static function settle(string $subject, ?string $type = null): void
    {
        Notice::where('subject', $subject)->when($type, fn ($query) => $query->where('type', $type))->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** The person has opened the page it is about, from the list or in any other way. */
    public static function seen(User $user, string $subject): void
    {
        Notice::for($user)->where('subject', $subject)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public static function unread(User $user): int
    {
        return Notice::for($user)->whereNull('read_at')->count();
    }

    /** @param iterable<?ExtraMaterial> $materials from a document that has just been sent or posted */
    public static function extras(Project $project, iterable $materials): void
    {
        if (collect($materials)->contains(fn (?ExtraMaterial $material) => $material && ! $material->isApproved())) {
            self::tell('extra', "extras:{$project->id}", $project, $project->inCharge(Role::Estimator), self::waiting($project->id));
        }
    }

    /** After a material outside the estimate was confirmed, or what brought it was cancelled. */
    public static function extrasChecked(int $projectId): void
    {
        $left = self::waiting($projectId);
        $left === '' ? self::settle("extras:{$projectId}") : self::reword('extra', "extras:{$projectId}", $left);
    }

    /** There is one notification for the whole project, so it names every material that waits, the newest first. */
    private static function waiting(int $projectId): string
    {
        return ExtraMaterial::waiting()->where('project_id', $projectId)->orderByDesc('id')->pluck('name')->implode(', ');
    }

    /** What it is about has changed. For whoever knows of that already it is nothing new, but the old words must not stay. */
    public static function reword(string $type, string $subject, string $text): void
    {
        Notice::where('type', $type)->where('subject', $subject)->update(['data' => self::data($text)]);
    }

    /** Kept with a notification that nobody has read before its question went away. */
    private const PAUSED = '"paused":true';

    /** @return list<string> what somebody still has to read, or would have to read if its question came back */
    public static function waitingFor(string $type, Project $project): array
    {
        return Notice::where('type', $type)->where('project_id', $project->id)->where(fn ($query) => $query->whereNull('read_at')->orWhere('data', 'like', '%'.self::PAUSED.'%'))->distinct()->pluck('subject')->all();
    }

    /** The numbers are equal now, so there is nothing to ask. A slip of the pen may have done that. */
    public static function pause(string $type, string $subject): void
    {
        foreach (Notice::where('type', $type)->where('subject', $subject)->whereNull('read_at')->get() as $notice) {
            $notice->forceFill(['read_at' => now(), 'data' => [...$notice->data, 'paused' => true]])->save();
        }
    }

    /** It is asked, perhaps again: whoever has not read of it is told anew, and everybody else finds the present numbers. */
    public static function resume(string $type, string $subject, string $text): void
    {
        Notice::where('type', $type)->where('subject', $subject)->where('data', 'like', '%'.self::PAUSED.'%')->update(['read_at' => null, 'created_at' => now()]);
        self::reword($type, $subject, $text);
    }

    /** One notification for everything that this person still has to get ready on this site, the nearest day first. */
    public static function preparations(Project $project, User $person, bool $isNew): void
    {
        $subject = "preparations:{$project->id}/{$person->id}";
        $left = Preparation::open()->where('project_id', $project->id)->where('responsible_id', $person->id)->orderBy('planned_on')->orderBy('id')->get()
            ->map(fn (Preparation $work) => "{$work->title} ({$work->planned_on->format('d.m.Y')})")->implode(', ');
        match (true) {
            $left === '' => self::settle($subject),
            $isNew => self::tell('preparation', $subject, $project, [$person], $left),
            default => self::reword('preparation', $subject, $left),
        };
    }

    /** @return array<string, callable> what a new day has to bring up to date for this person: nothing runs here at night */
    public static function daily(User $user): array
    {
        return array_filter([
            'reminded_on' => $user->editsMoney() ? fn () => Money::exclusively(fn () => self::payments()) : null,
            'tenders_on' => $user->seesTenders() ? fn () => DB::transaction(fn () => self::tenders()) : null,
        ]);
    }

    /**
     * Invoices that are to be paid within three days and those that should have been paid already. A reminder lives
     * as long as something is left to pay, and leads to a project where it is. Nothing runs here at night, so this is
     * called after every change of a debt and with the first page that a person who pays opens in a day.
     */
    public static function payments(): void
    {
        $wanted = [];
        $due = DB::table('invoices')->where('status', 'posted')->whereDate('due_on', '<=', today()->addDays(self::AHEAD))->get(['id', 'number', 'due_on', 'supplier_id'])->keyBy('id');
        if ($due->isNotEmpty()) {
            $names = DB::table('suppliers')->pluck('name', 'id');
            $people = [];
            foreach (Debts::load() as $debt) {
                foreach ($debt->left as $id => $left) {
                    if (! $left->isPositive() || ! $invoice = $due->get($id)) {
                        continue;
                    }
                    $day = substr($invoice->due_on, 0, 10);
                    $type = $day < today()->format('Y-m-d') ? 'late' : 'due';
                    $text = "İnvoys № {$invoice->number}, {$names[$invoice->supplier_id]}. Son tarix: ".date('d.m.Y', strtotime($day));
                    foreach ($people[$debt->projectId] ??= Project::findOrFail($debt->projectId)->inCharge(Role::Finance) as $user) {
                        $wanted["{$user->id} {$type} invoice:{$id}"] ??= self::row($type, "invoice:{$id}", $debt->projectId, $user, $text);
                    }
                }
            }
        }
        $known = Notice::whereIn('type', self::PAYMENTS)->get(['id', 'type', 'notifiable_id', 'subject', 'project_id'])->keyBy(fn (Notice $notice) => "{$notice->notifiable_id} {$notice->type} {$notice->subject}");
        Notice::whereKey($known->diffKeys($wanted)->pluck('id'))->delete();
        DB::table('notifications')->insertOrIgnore(array_values(array_diff_key($wanted, $known->all())));
        // One invoice may be for several projects: paid in the first one, it is still owed in the second.
        $known->intersectByKeys($wanted)->each(fn (Notice $notice, string $key) => $notice->forceFill(['project_id' => $wanted[$key]['project_id']])->save());
    }

    /**
     * Offers that have to be handed in within a week, or should have been already. Called after everything that changes
     * the answer for one tender, and for all of them with the first page that somebody who sees tenders opens in a day.
     */
    public static function tenders(?Project $project = null): void
    {
        $wanted = [];
        $soon = Tender::with(['project.offers', 'project.estimates', 'responsible.roles'])->whereNull('outcome')->whereDate('due_on', '<=', today()->addDays(max(self::TENDER_DAYS)))
            ->when($project, fn ($query) => $query->where('project_id', $project->id))->get();
        foreach ($soon as $tender) {
            if (($left = $tender->daysLeft()) === null) {
                continue;
            }
            $day = collect(self::TENDER_DAYS)->first(fn (int $day) => $left <= $day);
            $text = "{$tender->project->title()}. Təklifin son tarixi".($left < 0 ? ' keçib' : '').": {$tender->due_on->format('d.m.Y')}";
            foreach ($tender->isHeldBy($tender->responsible) ? [$tender->responsible] : $tender->project->inCharge(Role::Manager) as $user) {
                $wanted["{$user->id} tender:{$tender->project_id}"] = self::row('tender', "tender:{$tender->project_id}", $tender->project_id, $user, $text, ['day' => $day]);
            }
        }
        $known = Notice::where('type', 'tender')->when($project, fn ($query) => $query->where('subject', "tender:{$project->id}"))->get()->keyBy(fn (Notice $notice) => "{$notice->notifiable_id} {$notice->subject}");
        Notice::whereKey($known->diffKeys($wanted)->pluck('id'))->delete();
        [$same, $new] = collect($wanted)->partition(fn (array $row, string $key) => $known->get($key)?->data['day'] === json_decode($row['data'])->day);
        // The card may have been given another name or day. Whoever has read of it knows that already.
        $same->each(fn (array $row, string $key) => $known[$key]->forceFill(['data' => json_decode($row['data'], true)])->save());
        self::renew($new->values()->all());
    }
}
