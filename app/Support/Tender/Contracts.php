<?php

namespace App\Support\Tender;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\Offer;
use App\Models\Project;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Control\Duties;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\Totals;
use App\Support\Notices;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The signed contract. With it a tender becomes a project, and what was agreed becomes the estimate. */
class Contracts
{
    /** How the journal calls what has been corrected, the most important first. */
    private const NAMES = [
        'number' => 'nömrə', 'amount' => 'məbləğ', 'dated_on' => 'tarix', 'starts_on' => 'başlanğıc', 'ends_on' => 'bitmə', 'vat' => 'qiymətlər', 'advance' => 'avans', 'retention' => 'tutulma',
        'customer_name' => 'sifarişçi', 'customer_voen' => 'VÖEN', 'customer_address' => 'ünvan', 'representative' => 'nümayəndə', 'manager_id' => 'layihə rəhbəri', 'payment_terms' => 'ödəniş şərtləri', 'difference_reason' => 'fərqin səbəbi',
    ];

    /**
     * Those who may lead a project.
     *
     * @return Collection<int, User>
     */
    public static function managers(): Collection
    {
        return User::with('roles')->where('is_active', true)->whereHas('roles', fn (Builder $query) => $query->whereIn('role', [Role::Director->value, Role::Manager->value]))->orderBy('full_name')->get();
    }

    /** What the signed sum is compared with: the accepted offer, or the estimates of a project that had no tender. Null if there are none. */
    public static function expected(Project $project): ?BigDecimal
    {
        if ($offer = $project->tender?->offer) {
            return BigDecimal::of($offer->amount);
        }
        $total = Totals::of($project);

        return $total->count ? $total->sale : null;
    }

    public function sign(Project $project, User $user, array $data, ?UploadedFile $file): Contract
    {
        return $project->exclusively(function () use ($project, $user, $data, $file) {
            if ($known = Contract::firstWhere('project_id', $project->id)) {
                if ($known->form_key === $data['form_key']) {
                    return $known;
                }
                throw ValidationException::withMessages(['project' => 'Bu layihənin müqaviləsini başqa əməkdaş artıq yazıb.']);
            }
            $project->refresh()->load('tender.offer');
            if ($project->isTender()) {
                $this->agree($project, $this->accepted($project), $user);
            }
            $project->estimates()->update(['agreed_version' => DB::raw('version')]);
            $contract = new Contract(collect($data)->except('form_key')->all());
            $contract->forceFill(['project_id' => $project->id, 'offer_id' => $project->tender?->offer_id, 'user_id' => $user->id, 'form_key' => $data['form_key'], 'estimate_amount' => self::expected($project)?->__toString()]);
            $this->mustExplain($contract);
            $total = Totals::of($project);
            if ($total->sale->isGreaterThanOrEqualTo(Amount::LIMIT) || $total->cost->isGreaterThanOrEqualTo(Amount::LIMIT)) {
                throw ValidationException::withMessages(['project' => 'Smetaların cəmi çox böyük alınır. Miqdarları və qiymətləri yoxlayın.']);
            }
            $contract->forceFill(['budget' => (string) $total->cost, 'unpriced' => $total->incomplete])->save();
            Attachment::keep($file, $contract, $user);
            $project->update([
                'status' => $project->isTender() ? 'preparing' : $project->status,
                // Days that somebody has already planned here stay as they are.
                'starts_on' => $project->starts_on ?? $contract->starts_on, 'ends_on' => $project->ends_on ?? $contract->ends_on,
            ]);
            $this->appoint($contract);
            journal("{$contract->title()} yazıldı: ".azn($contract->amount).' AZN', $project);

            return $contract;
        });
    }

    private function accepted(Project $project): Offer
    {
        $offer = $project->tender->outcome === 'accepted' ? $project->tender->offer : null;
        if (! $offer) {
            throw ValidationException::withMessages(['project' => 'Müqavilə yazmaq üçün əvvəlcə tenderin nəticəsini yazın: hansı versiya qəbul edilib.']);
        }
        if (! Offers::matches($offer)) {
            throw ValidationException::withMessages(['project' => "Versiya {$offer->version} hazırkı smetaya uyğun deyil. Tenderi yenidən açın və yeni versiya hazırlayın."]);
        }

        return $offer;
    }

    /** The accepted prices go into the estimates. What they were before stays in the earlier version. */
    private function agree(Project $project, Offer $offer, User $user): void
    {
        foreach ($project->estimates()->get() as $estimate) {
            Estimates::archive($estimate, $user);
            $estimate->lines()->reorder()->update(['sale_price' => DB::raw("(select offer_lines.sale_price from offer_lines where offer_lines.offer_id = {$offer->id} and offer_lines.estimate_line_id = estimate_lines.id)")]);
            $estimate->forceFill(['version' => $estimate->version + 1, 'origin' => 'contract', 'note' => null])->save();
        }
    }

    private function mustExplain(Contract $contract): void
    {
        $difference = $contract->difference();
        if ($difference === null || $difference->isZero()) {
            $contract->difference_reason = null;
        } elseif (blank($contract->difference_reason)) {
            throw ValidationException::withMessages(['difference_reason' => ($contract->offer_id ? 'Qəbul edilən təklif ' : 'Smetaların cəmi ').azn($contract->estimate_amount).' AZN-dir. Müqavilə ondan '.azn($difference->abs()).' AZN '.($difference->isPositive() ? 'çoxdur' : 'azdır').'. Fərqin səbəbini yazın.']);
        }
    }

    /** What is corrected are the first numbers. The approved changes stand on them, and the contract must not become less than nothing. */
    private function mustMakeSense(Contract $contract): void
    {
        if ($contract->sum()->isNegative()) {
            throw ValidationException::withMessages(['amount' => 'Təsdiqlənmiş dəyişikliklərlə birlikdə müqavilənin məbləği sıfırdan az olur. Məbləği yoxlayın.']);
        }
        if ($contract->endsOn()->isBefore($contract->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => 'Təsdiqlənmiş dəyişikliklərlə birlikdə müqavilənin son günü ilk günündən əvvəl olur. Tarixi yoxlayın.']);
        }
    }

    private function appoint(Contract $contract): void
    {
        $contract->project->members()->syncWithoutDetaching([$contract->manager_id]);
        Duties::sync();
        Notices::tell('contract', "contract:{$contract->project_id}", $contract->project, [$contract->manager], "{$contract->project->title()}. {$contract->title()}");
    }

    /**
     * A mistake in what was written down. The earlier words stay in the journal.
     *
     * @param  callable  $unchanged  refuses if someone else has saved it in the meantime
     * @return bool whether the days of the project have changed with it
     */
    public function correct(Contract $contract, array $data, string $reason, callable $unchanged): bool
    {
        return $contract->project->exclusively(function () use ($contract, $data, $reason, $unchanged) {
            $contract->refresh();
            $unchanged();
            $contract->fill($data);
            $this->mustExplain($contract);
            if (! $contract->isDirty()) {
                return false;
            }
            $this->mustMakeSense($contract);
            $changed = array_intersect_key(self::NAMES, $contract->getDirty());
            $before = collect($changed)->map(fn (string $name, string $field) => "{$name} ".self::said($field, $contract->getOriginal($field)))->implode(', ');
            $moved = $this->moveDays($contract);
            $contract->save();
            journal("{$contract->title()} düzəldildi. Səbəb: {$reason}. Əvvəl: {$before}", $contract->project);
            if (isset($changed['manager_id'])) {
                $contract->unsetRelation('manager');
                Notices::settle("contract:{$contract->project_id}");
                $this->appoint($contract);
                Project::mustWarn();
            }

            return $moved;
        }, warns: false);
    }

    /** The project has got its days from the contract, so they are corrected together. A day that somebody has planned otherwise stays. */
    private function moveDays(Contract $contract): bool
    {
        $project = $contract->project;
        // The approved changes have moved the last day of both.
        $days = ['starts_on' => [$contract->getOriginal('starts_on'), $contract->starts_on], 'ends_on' => [$contract->endsOn($contract->getOriginal('ends_on')), $contract->endsOn()]];
        foreach ($days as $day => [$was, $now]) {
            if ($contract->isDirty($day) && $project->$day?->isSameDay($was)) {
                $project->$day = $now;
            }
        }
        if (! $project->isDirty() || ($project->starts_on && $project->ends_on?->isBefore($project->starts_on))) {
            $project->refresh();

            return false;
        }

        return $project->save();
    }

    public function attach(Contract $contract, UploadedFile $file, User $user): bool
    {
        return $contract->project->exclusively(function () use ($contract, $file, $user) {
            if ($added = Attachment::keep($file, $contract, $user)) {
                journal("{$contract->title()}: fayl əlavə edildi: {$file->getClientOriginalName()}", $contract->project);
            }

            return $added;
        }, warns: false);
    }

    public function detach(Contract $contract, int $id, string $reason): void
    {
        $contract->project->exclusively(function () use ($contract, $id, $reason) {
            // The second press of the button finds nothing, and that is no mistake.
            if ($file = $contract->attachments()->find($id)) {
                $file->delete();
                journal("{$contract->title()}: fayl silindi: {$file->original_name}. Səbəb: {$reason}", $contract->project);
            }
        }, warns: false);
    }

    private static function said(string $field, mixed $value): string
    {
        return match (true) {
            $value === null => 'yox idi',
            $value instanceof CarbonInterface => $value->format('d.m.Y'),
            $field === 'manager_id' => User::whereKey($value)->value('full_name'),
            in_array($field, ['amount', 'advance'], true) => azn($value),
            default => (string) $value,
        };
    }
}
