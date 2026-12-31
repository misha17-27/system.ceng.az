<?php

namespace App\Support\Change;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\Change;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Site;
use App\Models\User;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Workdays;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Where somebody has seen that the contract has to change, and what is known there already: what it is about, how much of it is done, and what the request says about the estimate.
 * Nobody writes down again what the system has counted. It is counted when the form is opened, and once more when it is sent: in between somebody may have put a report right.
 *
 * All of these are null if there is nothing to ask the customer about, or not any more.
 */
class Source
{
    /** What the person reads who comes from a page that says so no longer. */
    public const GONE = 'Bunun üçün dəyişiklik sorğusu artıq lazım deyil. Başqa dəyişiklik varsa, “Yeni dəyişiklik” düyməsini basın.';

    /**
     * @param  string  $key  as the request keeps it: "line:12", "extra:5", "gap:c123", "approval:7", "schedule"
     * @param  ?Change  $change  the request that is about the same already
     * @param  array  $about  what the form is filled in with. The customer reads the words, so they never name a price or say how much is done already
     * @param  ?Closure(): list<array{?EstimateLine, array}>  $rows  see Changes::open(). A page that only shows the button does not ask
     * @param  int  $days  the last day of the contract moves by so many working days
     */
    private function __construct(public readonly string $key, public readonly ?Change $change, public readonly array $about, private readonly ?Closure $rows = null, private readonly int $days = 0, private readonly ?string $why = null) {}

    /**
     * For a page where the reason is seen: null if this person cannot do or see anything about it there.
     *
     * @param  callable(): ?self  $find
     */
    public static function on(Project $project, User $user, callable $find): ?self
    {
        $source = $user->seesChanges() && $project->takesChanges() ? $find() : null;

        return $source?->change || $user->asksChanges() ? $source : null;
    }

    /** As it stands in the address. */
    public static function find(Project $project, User $user, string $key): ?self
    {
        [$kind, $id] = explode(':', "{$key}:");
        if ($kind === 'gap' && preg_match('/^'.Gap::REF.'$/D', $id) === 1) {
            $check = DrawingCheck::questions($project);
            // Those that agree are looked at too: a request may still be open about them.
            $gap = $check->find($id) ?? ($check = new DrawingCheck($project))->find($id);

            return $gap ? self::gap($check, $gap) : null;
        }
        if ($kind === 'schedule') {
            return $user->editsSchedule() ? self::schedule(new Schedule($project)) : null;
        }
        if (preg_match('/^[0-9]{1,15}$/D', $id) !== 1) {
            return null;
        }

        return match ($kind) {
            'line' => ($row = Unagreed::works($project, [(int) $id])[(int) $id] ?? null) && ! Unagreed::following($project, [(int) $id]) ? self::work($row) : null,
            'extra' => ($extra = ExtraMaterial::with('site')->visibleTo($user)->where('project_id', $project->id)->find($id)) ? self::material($project, $extra) : null,
            'approval' => ($approval = Approval::visibleTo($user)->where('project_id', $project->id)->find($id)) ? self::approval($approval) : null,
            default => null,
        };
    }

    /** @param object $row see Unagreed::works() */
    public static function work(object $row): self
    {
        [$line, $much] = [$row->line, qty($row->quantity)." {$row->unit}"];
        // What was taken out comes back as it was, and what is there keeps its price.
        [$text, $said] = $line->isRemoved()
            ? ["{$row->title} smetadan çıxarılıb, amma bu iş lazımdır: müqaviləyə {$much} qaytarılmalıdır.", ['quantity' => (string) $row->quantity, 'price' => $line->sale_price]]
            : ["{$row->title}: smetada ".qty($line->plan())." {$row->unit} var, amma daha çoxu lazımdır. Müqaviləyə {$much} əlavə olunmalıdır.", ['quantity' => (string) $row->quantity]];

        return new self($row->source, $row->change, [...self::at($line->site), 'what' => $text, 'done_quantity' => (string) $row->quantity, 'done_unit' => $row->unit], fn () => [[$line, $said]]);
    }

    /** All that was bought of it and is on its way, or what somebody has asked for as long as there is nothing else. What is used up already is work that is done. */
    public static function material(Project $project, ExtraMaterial $extra): ?self
    {
        if ($extra->line_id !== null || $extra->parent_line_id !== null) {
            return null;
        }
        $ref = $extra->ref();
        $gaps = ($check = Unagreed::drawn($project, collect([$extra])))?->wanting(collect([$extra]))[$ref]['gaps'] ?? [];
        // Where the drawings ask for it, the request is about what was decided there.
        if ($gap = Arr::first($gaps, fn (Gap $gap) => ! Unagreed::isAgreed($gap))) {
            return self::gap($check, $gap);
        }
        $known = (new Opened($project))->ofMaterial($extra);
        [$much, $arriving] = [Supply::bought($project->id, [$ref])[$ref] ?? BigDecimal::zero(), Supply::arriving($project->id, [$ref])];
        $much = $arriving->reduce(fn (BigDecimal $sum, object $row) => $sum->plus(BigDecimal::max($row->left, 0)), $much);
        if (! $much->isPositive()) {
            $much = Supply::requested($project->id, [$ref])[$ref] ?? $much;
        }
        if (! $known && ($gaps || ! $much->isPositive())) {
            return null;
        }
        $used = ($stock = Supply::stockOf($extra, $project->id))->used('company');

        return new self("extra:{$extra->id}", $known, [
            ...self::at($extra->site), 'what' => "Smetada olmayan material lazımdır: {$extra->name}, ".qty($much)." {$extra->unit}.", ...$used->isPositive() ? ['done_quantity' => (string) $used, 'done_unit' => $extra->unit] : [],
        ], fn () => self::newLine($project, $extra->site, $much, ['name' => $extra->name, 'unit' => $extra->unit, 'kind' => 'material', 'extra_material_id' => $extra->id, 'purchase_price' => self::price($stock, $arriving)]));
    }

    /** What one of it has cost the company on average, or what it costs in the orders as long as nothing has come. Null if nobody has written a price. */
    private static function price(ItemStock $stock, Collection $arriving): ?string
    {
        if ($stock->averagePrice()) {
            return (string) $stock->averagePrice();
        }
        $all = $cost = BigDecimal::zero();
        foreach ($arriving->whereNotNull('price') as $row) {
            [$all, $cost] = [$all->plus($row->left), $cost->plus($row->left->multipliedBy(decimal($row->price)))];
        }

        return $all->isPositive() ? (string) $cost->dividedBy($all, 4, RoundingMode::HalfUp) : null;
    }

    /** Only once somebody has decided that it is additional work: then it is the customer who has to agree. */
    public static function gap(DrawingCheck $check, Gap $gap): ?self
    {
        [$project, $materials] = [$check->project, $check->materials($gap)];
        $known = (new Opened($project))->ofGap($gap, $materials);
        $isExtra = $gap->state() === 'extra' && $gap->more()?->isPositive();
        if (! $known && ! $isExtra) {
            return null;
        }

        return new self("gap:{$gap->ref}", $known, [
            ...self::at($gap->site()), 'what' => Str::limit("{$gap->title()}. {$gap->summary()}. {$gap->source()}", 990), 'asked_by' => $gap->isFromVisit() ? 'own' : 'designer',
        ], fn () => match (true) {
            ! $isExtra => [],
            $gap->kind === 'quantity' => [[self::last($project, $gap->line), ['quantity' => (string) $gap->more()]]],
            default => self::newLine($project, $gap->site(), $gap->more(), self::called($project, $gap, $materials)),
        });
    }

    /** If the material was ordered already, the line is made of that one. What is found on the site is work. */
    private static function called(Project $project, Gap $gap, Collection $materials): array
    {
        $extra = $materials->first(fn (ExtraMaterial $extra) => $extra->line_id === null && $extra->parent_line_id === null && $gap->isIn($extra->unit));

        return [
            'name' => $gap->name(), 'unit' => $gap->unit(), 'kind' => $gap->isFromVisit() && ! $extra ? 'work' : 'both',
            ...$extra ? ['extra_material_id' => $extra->id, 'purchase_price' => self::price(Supply::stockOf($extra, $project->id), Supply::arriving($project->id, [$extra->ref()]))] : [],
        ];
    }

    /** Of a line that goes on at another price, more of it is done at the price that was agreed to last. */
    private static function last(Project $project, EstimateLine $line): EstimateLine
    {
        [$kin, $mains] = DrawingCheck::kin($project);
        $main = $mains[$line->id] ?? $line->id;

        return isset($kin[$main]) ? collect(EstimateLine::ofProject($project, [$main, ...array_keys($kin[$main])]))->reject(fn (EstimateLine $line) => $line->isRemoved())->sortKeys()->last() : $line;
    }

    /** The customer has chosen another material. Which price is another one then, only a person can say. */
    public static function approval(Approval $approval): ?self
    {
        $known = (new Opened($approval->project))->from("approval:{$approval->id}");
        if (! $known && ! in_array($approval->status, ['approved', 'changes'], true)) {
            return null;
        }
        // Only the page of the question itself has read its positions already.
        $items = $approval->loadMissing(array_map(fn (string $name) => "items.{$name}", ApprovalItem::ITEM))->items->map(fn (ApprovalItem $row) => $row->item());
        $names = $items->map(fn (EstimateLine|ExtraMaterial $item) => "{$item->code()} {$item->name}")->implode(', ');
        $answer = $approval->status === 'approved' ? "Sifarişçi “{$approval->name()}” materialını təsdiqləyib" : 'Sifarişçi başqa material istəyir';
        $words = $approval->status === 'changes' && filled($approval->comment) ? ". Sifarişçi yazıb: {$approval->comment}" : '';

        return new self("approval:{$approval->id}", $known, [
            ...$items->pluck('site_id')->unique()->count() === 1 ? self::at($items->first()->site) : [], 'what' => Str::limit("{$answer} ({$approval->title()}). Buna görə müqavilənin qiyməti dəyişir. Mövqe: {$names}{$words}", 990), 'asked_by' => 'letter',
        ]);
    }

    /** The works end after the last day of the contract, as they are planned now or as somebody wants to plan them. */
    public static function schedule(Schedule $schedule): ?self
    {
        [$contract, $ends] = [$schedule->project->contract, $schedule->wantedEnd()];
        $known = (new Opened($schedule->project))->from('schedule');
        if (! $known && ! $ends?->isAfter($contract->endsOn())) {
            return null;
        }
        [$last, $day] = [$contract->endsOn()->format('d.m.Y'), $ends?->format('d.m.Y')];

        return new self('schedule', $known, ['what' => "İşlər müqavilənin müddətindən gec bitir: müqavilə üzrə son gün {$last}, iş qrafiki üzrə {$day}.", 'asked_by' => 'own'],
            days: $ends ? max(Workdays::from($ends) - Workdays::number($contract->endsOn()), 0) : 0, why: "İş qrafiki üzrə işlər {$day} tarixində bitir");
    }

    /** What stands for the whole project is chosen as such in the form. */
    private static function at(Site $site): array
    {
        return ['site_id' => $site->isGeneral() ? null : $site->id];
    }

    /** In the estimate that this building is in. Its section and its sale price are for the estimator to write. @return list<array{null, array}> none if there is no estimate at all */
    private static function newLine(Project $project, Site $site, BigDecimal $quantity, array $said): array
    {
        $estimates = $project->estimates()->reorder('id')->pluck('id');
        $home = EstimateLine::whereIntegerInRaw('estimate_id', $estimates)->where('site_id', $site->id)->whereNull('removed_in')->min('estimate_id') ?? $estimates->first();

        return $home === null ? [] : [[null, ['estimate_id' => $home, 'site_id' => $site->id, 'quantity' => (string) $quantity, 'section' => null, 'sale_price' => null, ...$said]]];
    }

    /** @return list<array{?EstimateLine, array}> */
    private function rows(): array
    {
        return $this->rows ? ($this->rows)() : [];
    }

    /** @return list<string> what the request will say by itself, for the person who fills in the form. No prices */
    public function said(): array
    {
        $texts = array_map(function (array $row) {
            [$line, $said] = $row;
            $much = qty($said['quantity']).' '.($line?->unit ?? $said['unit']);

            return $line ? "{$line->code()} {$line->name}: +{$much}" : "yeni mövqe: {$said['name']}, {$much}";
        }, $this->rows());

        return [...$texts, ...$this->days ? ['müqavilənin müddəti: '.Change::inDays($this->days)] : []];
    }

    /**
     * Opens the request with what is known about its reason at this moment, see Changes::open().
     *
     * @return Change also one that is there already
     */
    public static function open(Changes $changes, Project $project, User $user, array $about, array $photos, array $papers): Change
    {
        return $project->exclusively(function () use ($changes, $project, $user, $about, $photos, $papers) {
            // When the form is sent twice, the second time its own request is known already.
            $source = Change::where('form_key', $about['form_key'])->exists() ? null : self::find($project, $user, $about['source'] ?? '');
            if ($source?->change) {
                return $source->change;
            }
            $change = $changes->open($project, $user, [...$about, ...$source ? ['source' => $source->key] : []], $photos, $papers, $source?->rows() ?? []);
            if ($change->wasRecentlyCreated && $source?->days) {
                $changes->setDays($change, $user, $source->days, $source->why, [], fn () => null);
            }

            return $change;
        }, warns: false);
    }
}
