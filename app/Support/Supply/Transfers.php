<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Site;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Exact;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Material that one building gives to another, out of its store and into the store there. Two movements stand for it, so that each of both sees its own, and neither has a price: what the goods
 * have cost is looked up where they were bought, see Supply::stock(). Whoever answers for the project gives it at once, and everybody else asks for it.
 */
class Transfers
{
    public function __construct(private Purchasing $purchasing, private Reserves $reserves, private Warehouse $warehouse) {}

    /**
     * What the material may be in that building.
     *
     * @return array{Collection, Collection} positions of the same name, mark and unit, and all the others that are counted in this unit, the likeliest first
     */
    public static function targets(Project $project, EstimateLine|ExtraMaterial $item, Site $site, User $user): array
    {
        [$name, $words] = [Text::plain(self::called($item)), Text::words(self::called($item))];
        [$same, $others] = Items::search($project, $site->code, '', withExtrasFor: $user)
            ->filter(fn (EstimateLine|ExtraMaterial $one) => $one->ref() !== $item->ref() && Text::plain($one->unit) === Text::plain($item->unit))
            ->partition(fn (EstimateLine|ExtraMaterial $one) => Text::plain(self::called($one)) === $name);

        return [$same->values(), $others->sortByDesc(fn (EstimateLine|ExtraMaterial $one) => count(array_intersect($words, Text::words(self::called($one)))))->values()];
    }

    /** A material outside the estimate has its mark in its name. */
    public static function called(EstimateLine|ExtraMaterial $item): string
    {
        return $item instanceof EstimateLine ? EstimateLine::marked($item->name, $item->spec) : $item->name;
    }

    /**
     * The customer has agreed to another product for the new place, or to none yet although it has to be asked. Then both stand on the page, and somebody has to say that this material may go there all the same.
     *
     * @return ?array{?string, ?string} what is agreed to here and there. Null: there is nothing to look at
     */
    public static function products(Project $project, EstimateLine|ExtraMaterial $item, EstimateLine|ExtraMaterial $target): ?array
    {
        $clearance = Clearance::in($project, [$item, $target]);
        if (! $clearance->isNeeded($target)) {
            return null;
        }
        [$here, $there] = [$clearance->inForce($item), $clearance->inForce($target)];
        $isSame = $here && $there && ($here->id === $there->id || Text::plain($here->name()) === Text::plain($there->name()));

        return $isSame ? null : [$here?->name(), $there?->name()];
    }

    /** How much of this position may leave the store: of general material only what is free. All other material is kept for requests of its own building at most, and they give way. */
    public static function most(Project $project, EstimateLine|ExtraMaterial $item, Kept $kept, string $owner): BigDecimal
    {
        return Reserves::most($kept, Reserves::forLeaving($project->shares($item)), $owner);
    }

    /** @return array{BigDecimal, BigDecimal} how much has come to this position in this way, and how much has left it */
    public static function sums(EstimateLine|ExtraMaterial $item): array
    {
        [$from, $to] = Transfer::columnsOf($item);
        $sum = fn (string $column) => decimal(Transfer::where($column, $item->id)->where('status', 'confirmed')->toBase()->value(Exact::sum('quantity', 'quantity')));

        return [$sum($to), $sum($from)];
    }

    /**
     * What was bought somewhere else and came here in this way. A supplier gets it back only from there, so it has to go home first.
     *
     * @return Collection<int, object{quantity: BigDecimal, from: string, home: string, code: string}> the company's own, by building, or by position within this one. There and back is one difference
     */
    public static function borrowed(Project $project, EstimateLine|ExtraMaterial $item): Collection
    {
        $sources = Supply::sources($project->id)[$item->ref()] ?? [];
        $isNear = fn (EstimateLine|ExtraMaterial $one): bool => $one->site_id === $item->site_id;

        return Items::many($project, array_keys($sources))->groupBy(fn (EstimateLine|ExtraMaterial $one) => $isNear($one) ? $one->code() : $one->site->code)->map(function (Collection $some) use ($sources, $isNear) {
            [$from, $home] = $isNear($some[0]) ? ["{$some[0]->code()} mövqeyindən", 'həmin mövqeyə'] : $some[0]->site->directions();

            return (object) ['quantity' => $some->reduce(fn (BigDecimal $sum, EstimateLine|ExtraMaterial $one) => $sum->plus($sources[$one->ref()]), BigDecimal::zero()), 'from' => $from, 'home' => $home, 'code' => $some[0]->site->code];
        })->values();
    }

    /**
     * Writes a transfer down. If the person may decide about it, the material is there at once.
     *
     * @param  EstimateLine|ExtraMaterial|array  $target  an array describes a material that the estimate does not have in that building
     * @param  array{owner: string, quantity: string, happened_on: string, reason: string, form_key: string}  $data
     * @param  ?string  $sure  see mustBeSure()
     */
    public function ask(Project $project, EstimateLine|ExtraMaterial $item, EstimateLine|ExtraMaterial|array $target, User $user, array $data, ?string $sure): Transfer
    {
        return $project->exclusively(function () use ($project, $item, $target, $user, $data, $sure) {
            if ($known = Transfer::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            if (is_array($target)) {
                Items::mustBeNew($project, $user, $target);
                $target = ExtraMaterial::create([...$target, 'project_id' => $project->id, 'user_id' => $user->id])->load('site');
                // See ExtraMaterial::dropIfUnused().
                Project::mustWarn();
            } else {
                $target->refresh();
            }
            $transfer = new Transfer([...$data, 'project_id' => $project->id, 'number' => 1 + (int) Transfer::where('project_id', $project->id)->max('number'), 'status' => 'waiting', 'user_id' => $user->id]);
            $transfer->setItem($item->refresh())->setTarget($target);
            $kept = $this->mustBePossible($project, $transfer, $sure);
            $transfer->save();
            if ($user->decidesTransfers()) {
                $this->post($project, $transfer, $kept, $user);
            } else {
                Notices::tell('transfer_ask', "transfer:{$transfer->id}", $project, $project->inCharge(Role::Manager), "{$transfer->summary()}. Yazdı: {$user->full_name}");
            }
            Notices::extras($project, $target instanceof ExtraMaterial ? [$target] : []);
            journal($transfer->summary().($transfer->isWaiting() ? ', təsdiq gözləyir' : '').". Səbəb: {$transfer->reason}", $project);

            return $transfer;
        }, warns: false);
    }

    /** @return bool false if it is confirmed already: a second press does nothing */
    public function confirm(Transfer $transfer, ?string $sure, User $user): bool
    {
        return $transfer->project->exclusively(function () use ($transfer, $sure, $user) {
            if (! self::isStill('waiting', $transfer, 'confirmed')) {
                return false;
            }
            // What waits keeps nothing back, so by now somebody else may have the goods.
            $this->post($transfer->project, $transfer, $this->mustBePossible($transfer->project, $transfer, $sure), $user);
            $this->answer($transfer, 'təsdiqləndi', $user);

            return true;
        }, warns: false);
    }

    public function refuse(Transfer $transfer, string $reason, User $user): bool
    {
        return $transfer->project->exclusively(function () use ($transfer, $reason, $user) {
            if (! self::isStill('waiting', $transfer, 'refused')) {
                return false;
            }
            $transfer->forceFill(['status' => 'refused', 'decided_by' => $user->id, 'decided_at' => now(), 'decide_reason' => $reason])->save();
            $this->answer($transfer, "rədd edildi. Səbəb: {$reason}", $user);

            return true;
        }, warns: false);
    }

    /** Whoever has asked for it does not want it any more. */
    public function withdraw(Transfer $transfer): bool
    {
        return $transfer->project->exclusively(function () use ($transfer) {
            if (! self::isStill('waiting', $transfer, 'withdrawn')) {
                return false;
            }
            $transfer->update(['status' => 'withdrawn']);
            $this->answer($transfer, 'geri götürüldü');

            return true;
        }, warns: false);
    }

    /** All of it goes back, as long as it still lies in the new place and nobody there has a right to it. */
    public function cancel(Transfer $transfer, string $reason, User $user): bool
    {
        return $transfer->project->exclusively(function () use ($transfer, $reason, $user) {
            if (! self::isStill('confirmed', $transfer, 'cancelled')) {
                return false;
            }
            [$project, $item, $target] = [$transfer->project, $transfer->item(), $transfer->target()];
            $kept = Kept::ofItem($target, $project->id);
            if (BigDecimal::of($transfer->quantity)->isGreaterThan($most = self::most($project, $target, $kept, $transfer->owner))) {
                $left = $project->shares($target) ? 'anbardan ən çox '.qty($most)." {$target->unit} götürmək olar" : 'anbarda cəmi '.qty($most)." {$target->unit} var";
                $told = self::keptOf($project, $target, $kept, $transfer->owner);
                $way = ($told === '' ? 'Sahədə olanı əvvəlcə anbara qaytarın' : 'Əvvəlcə rezervi azaldın').($most->isPositive() ? ' və ya qalanı yeni köçürmə ilə geri verin.' : '.');
                throw ValidationException::withMessages(['reason' => "Köçürülən {$transfer->amount()} bütöv qayıtmalıdır, amma {$target->code()} üzrə {$left}.{$told} {$way}"]);
            }
            $this->purchasing->reconsider($project, $target, isMore: false);
            // Those decisions have kept something back, and now it is free.
            $kept = Kept::ofItem($target, $project->id);
            foreach (StockMovement::with(StockMovement::ITEM)->where('transfer_id', $transfer->id)->whereNull('reverses_id')->orderBy('id')->get() as $movement) {
                $back = $this->warehouse->oppose($movement, $reason, $user);
                if ($movement->to_place !== null) {
                    $this->purchasing->cut($this->reserves->take($kept, $back, Reserves::forLeaving($project->shares($target))));
                }
            }
            $transfer->forceFill(['status' => 'cancelled', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            $this->purchasing->reconsider($project, $item, isMore: true);
            $this->answer($transfer, "ləğv edildi. Səbəb: {$reason}", $user);
            $this->watch($project);

            return true;
        }, warns: false);
    }

    /**
     * Whether nobody else has decided or withdrawn it in the meantime.
     *
     * @return bool false if it is what this person wants already
     */
    private static function isStill(string $status, Transfer $transfer, string $wanted): bool
    {
        $now = $transfer->refresh()->status;
        if ($now !== $status && $now !== $wanted) {
            throw ValidationException::withMessages(['project' => "Bu səhifə açıq ikən köçürmənin vəziyyəti dəyişib. {$transfer->title()} indi belədir: ".Text::lower(Transfer::STATUSES[$now]).'.']);
        }
        $transfer->load(Transfer::PLACES);

        return $now === $status;
    }

    /** Asked when it is written and once more when somebody decides: since then a line may have left the estimate, the goods may be gone, and the customer may have answered. */
    private function mustBePossible(Project $project, Transfer $transfer, ?string $sure): Kept
    {
        [$item, $target] = [$transfer->item(), $transfer->target()];
        $problem = match (true) {
            ! $item->isApproved() => "{$item->name} smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər onu köçürmək olmaz.",
            $item->ref() === $target->ref() => 'Material onsuz da bu mövqedədir. Başqa mövqe seçin.',
            Text::plain($item->unit) !== Text::plain($target->unit) => "Ölçü vahidi eyni olmalıdır: {$item->code()} {$item->unit} ilə, {$target->code()} isə {$target->unit} ilə ölçülür. Başqa mövqe seçin.",
            $target instanceof EstimateLine && $target->isRemoved() => "{$target->code()} {$target->name} smetadan çıxarılıb, ora material köçürülmür. Başqa mövqe üçün yeni köçürmə yazın.",
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['project' => $problem]);
        }
        $kept = Kept::ofItem($item, $project->id);
        if (BigDecimal::of($transfer->quantity)->isGreaterThan($most = self::most($project, $item, $kept, $transfer->owner))) {
            [$from, $none] = $transfer->owner === 'customer' ? ['Sifarişçinin materialından', 'Anbarda sifarişçinin verilə bilən materialı yoxdur.'] : ['Anbardan', 'Anbarda verilə bilən material yoxdur.'];
            throw ValidationException::withMessages(['quantity' => ($most->isPositive() ? "{$from} ən çox ".qty($most)." {$item->unit} vermək olar." : $none).self::keptOf($project, $item, $kept, $transfer->owner)]);
        }
        // What belongs to the customer nobody has to compare with what the customer wants.
        if ($transfer->owner === 'company' && $products = self::products($project, $item, $target)) {
            self::mustBeSure($products, $sure);
        }

        return $kept;
    }

    /** What stands in the way of giving general material away. */
    private static function keptOf(Project $project, EstimateLine|ExtraMaterial $item, Kept $kept, string $owner): string
    {
        return $project->shares($item) && $kept->total($owner)->isPositive() ? " {$kept->told($project, $owner)}" : '';
    }

    /** @param ?string $sure the mark of the two products that stood on the page when the person said yes, see products() */
    private static function mustBeSure(array $products, ?string $sure): void
    {
        if ($sure !== seen($products)) {
            throw ValidationException::withMessages(['sure' => $sure === null ? 'Hər iki məhsula baxın və təsdiq edin.' : 'Bu səhifə açıq ikən sifarişçinin cavabı dəyişib. Məhsullara yenidən baxın və təsdiq edin.']);
        }
    }

    private function post(Project $project, Transfer $transfer, Kept $kept, User $user): void
    {
        [$item, $target] = [$transfer->item(), $transfer->target()];
        foreach ([[$item, 'stock', null], [$target, null, 'stock']] as [$position, $from, $to]) {
            $movement = new StockMovement([...$transfer->only(['project_id', 'owner', 'quantity', 'reason', 'happened_on']), 'kind' => 'transfer', 'from_place' => $from, 'to_place' => $to, 'transfer_id' => $transfer->id, 'user_id' => $user->id]);
            $movement->setItem($position)->save();
            if ($from !== null) {
                $this->purchasing->cut($this->reserves->take($kept, $movement, Reserves::forLeaving($project->shares($item))));
            }
        }
        $transfer->forceFill(['status' => 'confirmed', 'decided_by' => $user->id, 'decided_at' => now()])->save();
        $this->purchasing->reconsider($project, $target, isMore: true);
        $this->watch($project);
    }

    private function watch(Project $project): void
    {
        Notices::handouts($project);
        Notices::surplus($project);
        Project::mustWarn();
    }

    /** Nobody has to decide about it any more, and whoever has written it down hears what has become of it. */
    private function answer(Transfer $transfer, string $answer, ?User $user = null): void
    {
        [$project, $subject] = [$transfer->project, "transfer:{$transfer->id}"];
        Notices::settle($subject, 'transfer_ask');
        if ($user) {
            Notices::tell('transfer_answer', $subject, $project, [$transfer->user], "{$transfer->summary()} {$answer}");
        }
        Notices::extrasChecked($project->id);
        journal("{$transfer->summary()} {$answer}", $project);
    }
}
