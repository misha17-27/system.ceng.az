<?php

namespace App\Support\Schedule;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Site;
use App\Support\Drawing\DrawingCheck;
use App\Support\Exact;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What people have put aside of one general material for one building, set against the schedule: another building may lack it on an earlier day, or the works of this one may not need so much.
 * It never moves by itself. A person has decided it, so a person is told what to write instead, see Warnings::reserves().
 */
class PutAside
{
    /** @var list<array{?WorkMaterial, BigDecimal}> which works it is for, in turn, and how much each of them needs. Last of all stands what none of them needs */
    private readonly array $parts;

    /**
     * @param  BigDecimal  $quantity  how much of it is still there
     * @param  BigDecimal  $decided  how much people have put aside. What is handed out later does not change that
     * @param  list<WorkMaterial>  $needs  of this building, in turn
     */
    private function __construct(private readonly int $site, private readonly BigDecimal $quantity, private readonly BigDecimal $decided, private readonly array $needs)
    {
        // What the building has on the site, for its requests and under another code is used first. Only what was put aside by hand can be given to somebody else.
        $beside = array_reduce($needs, fn (BigDecimal $sum, WorkMaterial $need) => $sum->plus($need->own), $needs ? $needs[0]->spare->minus($quantity) : BigDecimal::zero());
        [$parts, $rest] = [[], $quantity];
        foreach ($needs as $need) {
            $parts[] = [$need, $part = BigDecimal::max($need->own->minus($beside), 0)];
            [$beside, $rest] = [BigDecimal::max($beside->minus($need->own), 0), $rest->minus($part)];
        }
        $this->parts = array_values(array_filter([...$parts, [null, $rest]], fn (array $part) => self::matters($part[1])));
    }

    /** Less than that comes from rounding the quantities in the reports, and nobody can weigh it. */
    private static function matters(BigDecimal $quantity): bool
    {
        return $quantity->isGreaterThan('0.01');
    }

    /**
     * What is put aside for the wrong building. For every position that is one thing at a time: the next one shows once this one is settled.
     *
     * @param  Collection<int, WorkMaterial>  $needs  what the works need of everything, or at least of the position that is asked about
     * @param  ?string  $ref  null for all positions
     * @return Collection<string, Warning> by position
     */
    public static function wrongly(Project $project, Collection $needs, ?string $ref = null): Collection
    {
        // With one building there is nobody else, see Project::shares().
        if ($project->onlySite() !== null || ($rows = self::read($project, $ref))->isEmpty()) {
            return collect();
        }
        $wanted = $found = [];
        foreach ($needs->sortBy(fn (WorkMaterial $need) => $need->turn) as $need) {
            foreach ($need->refs as $one) {
                $wanted[$one][] = $need;
            }
        }
        // What is kept for requests matters only as long as somebody else could use it.
        $rows = $rows->map(fn (Collection $sites, string $one) => isset($wanted[$one]) ? $sites : $sites->whereNull('line'))->reject(fn (Collection $sites) => $sites->isEmpty());
        $named = self::named($project, $rows, $wanted);
        foreach ($rows as $one => $sites) {
            [$all, $idle] = [[], []];
            foreach ($sites as $row) {
                $own = array_values(array_filter($wanted[$one] ?? [], fn (WorkMaterial $need) => $need->building() === $row->for_site_id));
                // If the schedule has never named it for this building, nobody knows how much of it is too much.
                $over = $named[$one][$row->for_site_id] ?? null;
                if ($row->line === null && ($own || $over !== null)) {
                    $all[] = new self($row->for_site_id, decimal($row->quantity), decimal($row->decided), $own);
                } elseif ($row->line !== null && ! $own && $row->asked_at < $over) {
                    $idle[$row->for_site_id][] = $row;
                }
            }
            if ($wrong = self::find($all, $wanted[$one] ?? [])) {
                $found[$one] = $wrong;
            } elseif ($idle) {
                $found[$one] = [array_key_first($idle), reset($idle)];
            }
        }

        return $found === [] ? collect() : Items::many($project, array_keys($found))->mapWithKeys(function (EstimateLine|ExtraMaterial $item) use ($found, $rows, $project) {
            [$from, $lacking] = $found[$ref = $item->ref()];
            if (! $from instanceof self) {
                return [$ref => self::unused($item, $project->sites->firstWhere('id', $from), $lacking)];
            }
            $has = $lacking ? $rows[$ref]->whereNull('line')->firstWhere('for_site_id', $lacking[0]->building())?->quantity : null;

            return [$ref => $from->warning($item, $project->sites->keyBy('id'), $lacking, decimal($has ?? 0))];
        });
    }

    /**
     * For which buildings the schedule names what no work needs there any more. It may stand in the schedule under another code of the same material.
     *
     * @param  Collection<string, Collection<int, object>>  $rows  see read()
     * @param  array<string, list<WorkMaterial>>  $wanted  by position
     * @return array<string, array<int, string>> by position and building, see WorkMaterial::named()
     */
    private static function named(Project $project, Collection $rows, array $wanted): array
    {
        $idle = $rows->map(fn (Collection $sites, string $ref) => $sites->reject(fn (object $row) => collect($wanted[$ref] ?? [])->contains(fn (WorkMaterial $need) => $need->building() === $row->for_site_id)))->reject(fn (Collection $sites) => $sites->isEmpty());
        if ($idle->isEmpty()) {
            return [];
        }
        $refs = $idle->keys()->map(strval(...));
        $heaps = [];
        foreach ($refs as $ref) {
            foreach ($wanted[$ref][0]->refs ?? [] as $code) {
                $heaps[$code] = $wanted[$ref][0]->refs[0];
            }
        }
        if ($unknown = $refs->reject(fn (string $ref) => isset($heaps[$ref]))->all()) {
            $items = Items::many($project, $unknown)->toBase();
            $heaps += WorkMaterial::heaps($items, DrawingCheck::shared($project, $items));
        }
        $named = WorkMaterial::named($project->id, $heaps, $idle->flatten(1)->pluck('for_site_id')->all());

        return $refs->mapWithKeys(fn (string $ref) => [$ref => $named[$heaps[$ref]] ?? []])->all();
    }

    /** @return Collection<string, Collection<int, object>> by position, one row for every building, and one for each line of a request ("line") that something is kept for */
    private static function read(Project $project, ?string $ref): Collection
    {
        $line = 'case when is_claim then stock_reserves.request_line_id end';

        return Supply::only(DB::table('stock_reserves')->where(aside('stock_reserves.project_id', $ref !== null), $project->id), 'stock_reserves', $ref === null ? null : [$ref])
            // Only what several buildings share.
            ->where('stock_reserves.site_id', $project->sites->first(fn (Site $site) => $site->isGeneral())?->id)->whereNotNull('stock_reserves.for_site_id')
            ->leftJoin('material_request_lines', fn (JoinClause $join) => $join->on('material_request_lines.id', '=', 'stock_reserves.request_line_id')->where('is_claim', true))
            ->leftJoin('material_requests', 'material_requests.id', '=', 'material_request_lines.request_id')
            ->groupByRaw("stock_reserves.estimate_line_id, stock_reserves.extra_material_id, stock_reserves.for_site_id, {$line}, sent_at, material_requests.number")->havingRaw('sum(stock_reserves.quantity) > 0.00001')->orderBy('stock_reserves.for_site_id')->orderByRaw($line)
            ->get(['stock_reserves.estimate_line_id', 'stock_reserves.extra_material_id', 'stock_reserves.for_site_id', DB::raw("{$line} as line"), 'sent_at as asked_at', 'material_requests.number',
                Exact::sum('stock_reserves.quantity', 'quantity'), Exact::sum('case when movement_id is null and request_line_id is null then stock_reserves.quantity else 0 end', 'decided')])
            ->groupBy(fn (object $row) => Supply::ref($row));
    }

    /**
     * Something still lies there for requests of a building whose works are over. The schedule gives it to the others, and the store does not as long as nobody lets it go.
     * The building may have asked for more since, so it matters which of its requests that is.
     *
     * @param  list<object>  $claims  one for every line of a request, see read()
     */
    private static function unused(EstimateLine|ExtraMaterial $item, Site $site, array $claims): Warning
    {
        $title = Str::limit($item->name, 40)." ({$item->code()})";
        $quantity = array_reduce($claims, fn (BigDecimal $sum, object $row) => $sum->plus(decimal($row->quantity)), BigDecimal::zero());
        $numbers = array_values(array_unique(array_map(fn (object $row) => "№ {$row->number}", $claims)));
        $asked = count($numbers) === 1 ? "material sifarişi {$numbers[0]}" : 'material sifarişləri '.implode(', ', array_slice($numbers, 0, 3)).(count($numbers) > 3 ? ' və daha '.(count($numbers) - 3) : '');
        $words = fn (string $for) => "{$for} {$asked} üzrə ".qty($quantity)." {$item->unit} ayrılıb, qrafikə görə artıq lazım deyil. Materialın səhifəsində onu sərbəst buraxın";
        $text = $words($site->purpose());

        return new Warning("reserve{$item->ref()}", $title, $text, today(), "asked {$site->id} ".implode(' ', array_column($claims, 'line')), false, short: mb_strlen("{$title}: {$text}") > Notices::ROOM ? $words("{$site->code} üçün") : null);
    }

    /**
     * @param  list<self>  $all  what is put aside of one position
     * @param  list<WorkMaterial>  $needs  what the works need of that material, in turn
     * @return ?array{self, list<WorkMaterial>} what has to be changed, and the works of another building that lack it. None of them: it is only too much
     */
    private static function find(array $all, array $needs): ?array
    {
        $lacking = array_filter($needs, fn (WorkMaterial $need) => self::matters($need->lacks()));
        foreach ($lacking as $first) {
            // First from whoever does not need it, and then from whoever needs it last.
            $from = collect($all)->filter(fn (self $one) => $one->site !== $first->building() && self::until($one->parts) > $first->day)->sortByDesc(fn (self $one) => self::until($one->parts))->first();
            if ($from) {
                return [$from, array_values(array_filter($lacking, fn (WorkMaterial $need) => $need->building() === $first->building() && $need->day < self::until($from->parts)))];
            }
        }
        $from = collect($all)->first(fn (self $one) => self::until($one->parts) === PHP_INT_MAX);

        return $from ? [$from, []] : null;
    }

    /** @param list<array{?WorkMaterial, BigDecimal}> $parts @return int the last day on which they are needed. What nobody needs can go on any day */
    private static function until(array $parts): int
    {
        return $parts === [] ? 0 : $parts[array_key_last($parts)][0]->day ?? PHP_INT_MAX;
    }

    /** What the works among these parts need, from this one on. */
    private static function needed(array $parts, ?WorkMaterial $since = null): BigDecimal
    {
        return array_reduce($parts, fn (BigDecimal $sum, array $part) => $part[0] && (! $since || $part[0]->turn >= $since->turn) ? $sum->plus($part[1]) : $sum, BigDecimal::zero());
    }

    /**
     * What is wrong, and what should be put aside instead.
     *
     * @param  Collection<int, Site>  $sites  by id
     * @param  list<WorkMaterial>  $lacking  see find()
     * @param  BigDecimal  $has  what is put aside for the building that lacks it
     */
    private function warning(EstimateLine|ExtraMaterial $item, Collection $sites, array $lacking, BigDecimal $has): Warning
    {
        [$parts, $since, $lacks, $given] = [$this->parts, null, BigDecimal::zero(), BigDecimal::zero()];
        foreach ($lacking as $need) {
            [$lack, $lacks] = [$need->lacks(), $lacks->plus($need->lacks())];
            while ($lack->isPositive() && self::until($parts) > $need->day) {
                [$for, $part] = array_pop($parts);
                $some = BigDecimal::min($lack, $part);
                [$lack, $given, $since] = [$lack->minus($some), $given->plus($some), $for ?? $since];
                if ($part->isGreaterThan($some)) {
                    $parts[] = [$for, $part->minus($some)];
                }
            }
        }
        $since ??= $this->parts[0][0];
        $wanted = self::needed($this->parts, $since);

        $first = $lacking[0] ?? null;
        $amount = fn (BigDecimal $quantity) => qty($quantity)." {$item->unit}";
        $from = fn (WorkMaterial $need) => "{$need->neededOn()->format('d.m.Y')} tarixindən";
        $why = "{$amount($this->quantity)} ayrılıb, qrafikə görə ".match (true) {
            $since === null => 'artıq lazım deyil',
            self::matters($this->quantity->minus($wanted)) => "ondan {$amount($wanted)} {$from($since)} lazımdır",
            default => "{$from($since)} lazımdır",
        };
        $rest = self::until($parts) === PHP_INT_MAX ? ', qalanı sərbəst olsun' : '';
        $words = fn (string $here, string $there) => match (true) {
            $first !== null => "{$there} {$from($first)} {$amount($lacks)} çatmır. {$here} {$why}. {$here} ".qty(self::needed($parts)).", {$there} {$amount($has->plus($given))} ayırın{$rest}",
            $since === null => "{$here} {$why}. Bu rezervi sərbəst buraxın",
            default => "{$here} {$why}. {$here} {$amount(self::needed($parts))} ayırın{$rest}",
        };
        [$here, $there] = [$sites[$this->site], $sites[$first?->building() ?? $this->site]];
        // The words end with what has to be done, and a notification has no room for long names. The codes of the buildings are short, and the page where it leads calls them by their names.
        [$title, $text] = [Str::limit($item->name, 40)." ({$item->code()})", $words($here->purpose(), $there->purpose())];
        $code = fn (Site $site) => $site->isGeneral() ? $site->purpose() : "{$site->code} üçün";
        $short = mb_strlen("{$title}: {$text}") > Notices::ROOM ? $words($code($here), $code($there)) : null;
        // Reports, receipts and handouts change the quantities every day, and which work comes next as well. That alone is no news. The buildings, the plan of the works that still need it and what people put aside are.
        $plan = fn (?WorkMaterial $need) => $need ? "{$need->building()} {$need->day} ".qty($need->row->neededFor($need->work->quantity)) : '-';

        return new Warning("reserve{$item->ref()}", $title, $text, ($first ?? $since)?->neededOn() ?? today(), implode(' ', [$this->site, qty($this->decided), seen(array_map($plan, $this->needs)), $plan($first)]), $first !== null, short: $short);
    }
}
