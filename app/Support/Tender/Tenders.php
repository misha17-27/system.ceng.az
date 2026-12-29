<?php

namespace App\Support\Tender;

use App\Models\Attachment;
use App\Models\Project;
use App\Models\Tender;
use App\Models\User;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** A state tender or a private order, from the first card to the customer's answer. */
class Tenders
{
    /** These belong to the project's card, which stays the same after the contract. */
    private const CARD = ['name', 'customer_id', 'address'];

    /**
     * Those who may answer for a tender.
     *
     * @return Collection<int, User>
     */
    public static function people(): Collection
    {
        return User::with('roles')->where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->whereIn('role', [Role::Director->value, Role::Manager->value, Role::Estimator->value]))->orderBy('full_name')->get();
    }

    /** Pressing the button twice opens one card. */
    public function open(User $user, array $data): Project
    {
        // Two cards made at the same moment would get the same code, so the second one tries again.
        return retry(3, fn () => DB::transaction(function () use ($user, $data) {
            // First a write that changes nothing: SQLite refuses one that comes after reading if somebody else has written since.
            DB::table('users')->where('id', $user->id)->update(['username' => DB::raw('username')]);
            if ($known = Tender::with('project')->firstWhere('form_key', $data['form_key'])) {
                return $known->project;
            }
            $project = Project::create([...Arr::only($data, self::CARD), 'status' => 'tender']);
            Tender::create([...Arr::except($data, self::CARD), 'project_id' => $project->id, 'user_id' => $user->id]);
            $project->members()->sync(array_unique([$user->id, (int) $data['responsible_id']]));
            journal('Tender yaradıldı', $project);
            Notices::tenders($project);

            return $project;
        }), 100, fn (Throwable $error) => $error instanceof UniqueConstraintViolationException);
    }

    /** What has been decided does not change until the tender is opened again. */
    public static function change(Project $project, callable $work): mixed
    {
        return $project->exclusively(function () use ($project, $work) {
            $tender = Tender::where('project_id', $project->id)->firstOrFail();
            if ($locked = $tender->locked()) {
                throw ValidationException::withMessages(['project' => $locked]);
            }

            return $work($tender);
        }, warns: false);
    }

    /** @param callable(Tender): void $unchanged refuses if someone else has saved this card in the meantime */
    public function save(Project $project, array $data, callable $unchanged): void
    {
        self::change($project, function (Tender $tender) use ($project, $data, $unchanged) {
            [$card, $rest] = [Arr::only($data, self::CARD), Arr::except($data, self::CARD)];
            if (! is_written($project->refresh(), $card) || ! is_written($tender, $rest)) {
                $unchanged($tender);
            }
            $project->update($card);
            $tender->update($rest);
            $project->members()->syncWithoutDetaching([$tender->responsible_id]);
            if ($project->wasChanged() || $tender->wasChanged()) {
                journal('Tender dəyişdirildi', $project);
                Notices::tenders($project);
            }
        });
    }

    /** @param array{outcome: string, decided_on: string, offer_id?: ?int, reason?: ?string} $data */
    public function decide(Project $project, array $data): void
    {
        self::change($project, function (Tender $tender) use ($project, $data) {
            $won = $data['outcome'] === 'accepted';
            $offer = $won ? $project->offers()->where('status', 'approved')->find($data['offer_id']) : null;
            if ($won && ! $offer) {
                throw ValidationException::withMessages(['offer_id' => 'Təsdiqlənmiş versiyanı seçin.']);
            }
            if ($offer && ! Offers::matches($offer)) {
                throw ValidationException::withMessages(['offer_id' => "Versiya {$offer->version} təsdiqlənəndən sonra smeta dəyişib. Yeni versiya hazırlayın və ya smetanı əvvəlki halına qaytarın."]);
            }
            $tender->forceFill(['outcome' => $data['outcome'], 'decided_on' => $data['decided_on'], 'reason' => $won ? null : $data['reason'], 'offer_id' => $offer?->id])->save();
            if (! $won) {
                $project->update(['status' => 'lost']);
            }
            foreach ($project->offers()->pluck('id') as $id) {
                Notices::settle("offer:{$id}");
            }
            Notices::tenders($project);
            journal($won ? "{$offer->title()} qəbul edildi" : 'Tender: '.Tender::OUTCOMES[$data['outcome']].". Səbəb: {$data['reason']}", $project);
        });
    }

    /**
     * Papers may come after the answer too, so they are taken as long as the project is not closed.
     *
     * @param  array<UploadedFile>  $files
     * @return int how many of them are new
     */
    public function attach(Project $project, array $files, User $user): int
    {
        return $project->exclusively(function () use ($project, $files, $user) {
            $new = array_filter($files, fn (UploadedFile $file) => Attachment::keep($file, $project->tender, $user));
            foreach ($new as $file) {
                journal("Tenderə fayl əlavə edildi: {$file->getClientOriginalName()}", $project);
            }

            return count($new);
        }, warns: false);
    }

    public function detach(Project $project, Attachment $file): void
    {
        self::change($project, function () use ($project, $file) {
            $file->delete();
            journal("Tenderin faylı silindi: {$file->original_name}", $project);
        });
    }

    /** The answer was written by mistake, or the customer has come back. Once there is a contract, it stands. */
    public function reopen(Project $project, string $reason): void
    {
        $project->exclusively(function () use ($project, $reason) {
            $tender = Tender::where('project_id', $project->id)->firstOrFail();
            if ($tender->outcome === null || ! $project->refresh()->isTender()) {
                throw ValidationException::withMessages(['project' => $tender->locked() ?? 'Bu tender onsuz da açıqdır.']);
            }
            $was = Tender::OUTCOMES[$tender->outcome].', '.$tender->decided_on->format('d.m.Y').($tender->reason ? ", {$tender->reason}" : '');
            $tender->forceFill(['outcome' => null, 'decided_on' => null, 'reason' => null, 'offer_id' => null])->save();
            $project->update(['status' => 'tender']);
            journal("Tender yenidən açıldı. Səbəb: {$reason}. Əvvəlki nəticə: {$was}", $project);
            Notices::tenders($project);
            // The answer has put this notice away, but nobody has looked at the version.
            if (($last = $project->offers()->first())?->status === 'sent') {
                Offers::callDirectors($last);
            }
        });
    }
}
