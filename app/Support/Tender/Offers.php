<?php

namespace App\Support\Tender;

use App\Models\EstimateLine;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Estimate\Totals;
use App\Support\Notices;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Versions of the price offer: made by the estimator, approved by the director, handed over to the customer. */
class Offers
{
    /** What is copied from a line of the estimate when a version is approved. */
    private const COPIED = ['estimate_id', 'site_id', 'position', 'seq', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'purchase_price', 'labor_price'];

    /** What a line says to the customer. If any of it has changed, the version does not fit the estimate any more. */
    private const PROMISED = ['estimate_vat', 'site_id', 'seq', 'section', 'name', 'spec', 'unit', 'quantity'];

    /** For whom and for what the offer is. */
    private const HEADING = ['customer_name', 'object_name', 'object_address', 'tender_number'];

    /**
     * The lines of a version with their prices, all under the same names; id is the line of the estimate.
     * Until the version is approved they are those of the estimates as they are now, after that its own copy.
     */
    public static function rows(Offer $offer): Builder
    {
        if ($offer->isApproved()) {
            return DB::table('offer_lines')->where('offer_id', $offer->id)->orderBy('estimate_id')->orderBy('position')
                ->select(['estimate_line_id as id', 'estimate_number', 'estimate_vat', ...self::COPIED, 'sale_price']);
        }

        // Without a price of its own in this version, a line has the one that came with the estimate.
        return DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->where('estimates.project_id', $offer->project_id)->whereNull('estimate_lines.removed_in')
            ->leftJoin('offer_prices', fn ($join) => $join->on('offer_prices.estimate_line_id', '=', 'estimate_lines.id')->where('offer_prices.offer_id', $offer->id))
            ->orderBy('estimate_lines.estimate_id')->orderBy('estimate_lines.position')
            ->select(['estimate_lines.id', 'estimates.number as estimate_number', 'estimates.vat as estimate_vat', ...array_map(fn (string $column) => "estimate_lines.{$column}", self::COPIED)])
            ->selectRaw('case when offer_prices.offer_id is null then estimate_lines.sale_price else offer_prices.price end as sale_price');
    }

    /** @return array<string, ?string> from the tender's card until the version is approved, after that its own copy */
    public static function heading(Offer $offer): array
    {
        $project = $offer->project;

        return $offer->isApproved() ? $offer->only(self::HEADING) : array_combine(self::HEADING, [$project->customer->name, $project->name, $project->address, $project->tender->number]);
    }

    /** The buildings of these lines by their number. A name may be corrected, but an approved version goes on saying what it said. @return Collection<int, Site> */
    public static function sites(Offer $offer, Collection $rows): Collection
    {
        return $offer->project->sites->whereIn('id', $rows->pluck('site_id')->unique())->keyBy('id')->each(fn (Site $site) => $site->name = $offer->site_names[$site->id] ?? $site->name);
    }

    /**
     * A mark of what the person saw: everything that the lines say, with all their prices.
     *
     * @param  ?Offer  $whole  the director looks at the whole version: also for whom it is and what its buildings are called
     */
    public static function mark(Collection $rows, ?Offer $whole = null): string
    {
        return seen([$whole ? [self::heading($whole), self::sites($whole, $rows)->pluck('name', 'id')] : [], $rows->values()]);
    }

    /** One version is in work at a time: the button opens it if there is one already. */
    public function start(Project $project, User $user, string $key): Offer
    {
        return Tenders::change($project, function () use ($project, $user, $key) {
            $last = $project->offers()->first();
            // A press that comes late may have started a version that is not even the last one any more.
            if ($last && (! $last->isApproved() || $project->offers()->where('form_key', $key)->exists())) {
                return $last;
            }
            $offer = new Offer(['project_id' => $project->id, 'version' => ($last?->version ?? 0) + 1, 'user_id' => $user->id, 'form_key' => $key]);
            if (self::rows($offer)->doesntExist()) {
                throw ValidationException::withMessages(['project' => 'Əvvəlcə smetanı yükləyin və ya işləri əl ilə yazın.']);
            }
            $offer->save();
            if ($last) {
                DB::table('offer_prices')->insertUsing(['offer_id', 'estimate_line_id', 'price'], DB::table('offer_lines')->where('offer_id', $last->id)->whereNotNull('estimate_line_id')
                    ->selectRaw("{$offer->id} as offer_id")->addSelect(['estimate_line_id', 'sale_price']));
            }
            journal("{$offer->title()} hazırlanmağa başladı", $project);

            return $offer;
        });
    }

    /** The prices change until the version is sent, and again after it has been returned. */
    private function change(Offer $offer, callable $work): mixed
    {
        return Tenders::change($offer->project, function () use ($offer, $work) {
            if (! $offer->refresh()->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu versiya artıq təsdiqə göndərilib. Onun qiymətlərini dəyişmək olmaz.']);
            }

            return $work();
        });
    }

    /**
     * @param  array<int, ?string>  $prices  by line of the estimate
     * @param  callable(Collection, bool): void  $unchanged  refuses if someone else has changed these prices in the meantime. It is told whether any of the new ones is another one
     * @return int how many of them are new
     */
    public function setPrices(Offer $offer, array $prices, callable $unchanged): int
    {
        return $this->change($offer, function () use ($offer, $prices, $unchanged) {
            $rows = self::rows($offer)->whereIn('estimate_lines.id', array_keys($prices))->get()->keyBy('id');
            $said = fn (mixed $price) => $price === null ? null : (string) decimal($price);
            $new = array_filter($prices = array_intersect_key($prices, $rows->all()), fn (?string $price, int $line) => $said($price) !== $said($rows[$line]->sale_price), ARRAY_FILTER_USE_BOTH);
            $unchanged($rows, $new !== []);
            $this->put($offer, $prices);

            return count($new);
        });
    }

    /** @param array<int, ?string> $prices */
    private function put(Offer $offer, array $prices): void
    {
        $rows = array_map(fn (int $line, ?string $price) => ['offer_id' => $offer->id, 'estimate_line_id' => $line, 'price' => $price], array_keys($prices), $prices);
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('offer_prices')->upsert($chunk, ['offer_id', 'estimate_line_id'], ['price']);
        }
    }

    /**
     * Counts sale prices from the cost of a unit: plus a sum or plus a percent. A line whose cost is not known keeps what it has.
     *
     * @param  callable(object): bool  $chosen
     * @return array{int, int} how many prices were counted, and how many lines have no cost to count from
     */
    public function countPrices(Offer $offer, callable $chosen, string $way, BigDecimal $more): array
    {
        return $this->change($offer, function () use ($offer, $chosen, $way, $more) {
            [$line, $prices, $unknown] = [new EstimateLine, [], 0];
            foreach (self::rows($offer)->get()->filter($chosen) as $row) {
                $cost = $line->setRawAttributes((array) $row)->unitCost();
                if ($cost === null) {
                    $unknown++;

                    continue;
                }
                $price = $way === 'percent' ? $cost->multipliedBy($more->plus(100))->dividedBy(100, 2, RoundingMode::HalfUp) : $cost->plus($more)->toScale(2, RoundingMode::HalfUp);
                if ($price->isGreaterThanOrEqualTo(Amount::LIMIT)) {
                    throw ValidationException::withMessages(['more' => 'Qiymət çox böyük alınır. Rəqəmi yoxlayın.']);
                }
                $prices[(int) $row->id] = (string) $price;
            }
            $this->put($offer, $prices);

            return [count($prices), $unknown];
        });
    }

    public function send(Offer $offer): void
    {
        Tenders::change($offer->project, function () use ($offer) {
            if (! $offer->refresh()->isOpen()) {
                return;
            }
            $this->mustBeComplete(Totals::ofRows(self::rows($offer)->cursor()));
            $offer->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
            journal("{$offer->title()} təsdiqə göndərildi", $offer->project);
            Notices::settle("offer:{$offer->id}");
            self::callDirectors($offer);
        });
    }

    /** Somebody has to look at it and to approve it. */
    public static function callDirectors(Offer $offer): void
    {
        $directors = User::where('is_active', true)->whereHas('roles', fn ($query) => $query->where('role', Role::Director->value))->get();
        Notices::tell('offer', "offer:{$offer->id}", $offer->project, $directors, "{$offer->project->title()}. {$offer->title()}, {$offer->user->full_name}");
    }

    private function mustBeComplete(Totals $total): void
    {
        $problem = match (true) {
            ! $total->count => 'Smetada mövqe yoxdur.',
            $total->unpriced > 0 => "{$total->unpriced} mövqenin satış qiyməti yoxdur. Onları yazın, sonra təklifi göndərin.",
            $total->sale->isGreaterThanOrEqualTo(Amount::LIMIT) => 'Təklifin məbləği çox böyük alınır. Miqdarları və qiymətləri yoxlayın.',
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['project' => $problem]);
        }
    }

    /** @param callable(Collection): void $unchanged refuses if it is not what the director has just looked at */
    public function approve(Offer $offer, User $user, callable $unchanged): void
    {
        Tenders::change($offer->project, function () use ($offer, $user, $unchanged) {
            if ($offer->refresh()->isApproved()) {
                return;
            }
            if ($offer->status !== 'sent') {
                throw ValidationException::withMessages(['project' => 'Bu versiya geri qaytarılıb. Onu yenidən göndərmək lazımdır.']);
            }
            $rows = self::rows($offer)->get();
            $unchanged($rows);
            $total = Totals::ofRows($rows);
            $this->mustBeComplete($total);
            DB::table('offer_lines')->insertUsing(['estimate_line_id', 'estimate_number', 'estimate_vat', ...self::COPIED, 'sale_price', 'offer_id'], self::rows($offer)->reorder()->selectRaw("{$offer->id} as offer_id"));
            DB::table('offer_prices')->where('offer_id', $offer->id)->delete();
            $offer->forceFill([...self::heading($offer), 'site_names' => self::sites($offer, $rows)->pluck('name', 'id'), 'status' => 'approved', 'amount' => (string) $total->sale, 'approved_by' => $user->id, 'approved_at' => now(), 'return_reason' => null])->save();
            journal("{$offer->title()} təsdiqləndi", $offer->project);
            Notices::settle("offer:{$offer->id}");
            Notices::tell('offer_ok', "offer:{$offer->id}", $offer->project, [$offer->user], "{$offer->project->title()}. {$offer->title()}");
        });
    }

    public function sendBack(Offer $offer, string $reason): void
    {
        Tenders::change($offer->project, function () use ($offer, $reason) {
            if ($offer->refresh()->status !== 'sent') {
                throw ValidationException::withMessages(['project' => 'Bu versiya artıq təsdiqlənib və ya geri qaytarılıb.']);
            }
            $offer->forceFill(['status' => 'returned', 'return_reason' => $reason])->save();
            journal("{$offer->title()} geri qaytarıldı: {$reason}", $offer->project);
            Notices::settle("offer:{$offer->id}");
            Notices::tell('offer_back', "offer:{$offer->id}", $offer->project, [$offer->user], "{$offer->project->title()}. {$offer->title()}. Səbəb: {$reason}");
        });
    }

    /** Nobody has seen it yet, so nothing is lost. An approved version stays. */
    public function drop(Offer $offer): void
    {
        $this->change($offer, function () use ($offer) {
            Notice::where('subject', "offer:{$offer->id}")->delete();
            $offer->delete();
            journal("{$offer->title()} silindi", $offer->project);
        });
    }

    /** The day it was handed over to the customer. The same button corrects the day. */
    public function submit(Offer $offer, string $day): void
    {
        Tenders::change($offer->project, function () use ($offer, $day) {
            if (! $offer->refresh()->isApproved()) {
                throw ValidationException::withMessages(['project' => 'Sifarişçiyə yalnız təsdiqlənmiş versiya təqdim edilir.']);
            }
            $offer->submitted_on = $day;
            if ($offer->isDirty()) {
                $offer->save();
                journal("{$offer->title()} sifarişçiyə təqdim edildi: {$offer->submitted_on->format('d.m.Y')}", $offer->project);
                Notices::tenders($offer->project);
            }
        });
    }

    public function takeBack(Offer $offer, string $reason): void
    {
        Tenders::change($offer->project, function () use ($offer, $reason) {
            if ($offer->refresh()->submitted_on === null) {
                return;
            }
            $offer->submitted_on = null;
            $offer->save();
            journal("{$offer->title()}: təqdim edilmə qeydi silindi. Səbəb: {$reason}", $offer->project);
            Notices::tenders($offer->project);
        });
    }

    /** Whether the version still says all that the estimates do. After it was approved someone may have loaded or changed a line. */
    public static function matches(Offer $offer): bool
    {
        $said = fn (object $row) => implode('|', array_map(fn (string $column) => $column === 'quantity' ? (string) decimal($row->$column) : $row->$column, self::PROMISED));
        $now = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->where('project_id', $offer->project_id)->whereNull('removed_in')
            ->get(['estimate_lines.id', 'estimates.vat as estimate_vat', ...array_slice(self::PROMISED, 1)])->mapWithKeys(fn (object $row) => [$row->id => $said($row)])->all();
        $offered = self::rows($offer)->get();

        return $offered->count() === count($now) && $offered->every(fn (object $row) => ($now[(int) $row->id] ?? null) === $said($row));
    }
}
