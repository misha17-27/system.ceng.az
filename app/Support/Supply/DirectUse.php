<?php

namespace App\Support\Supply;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\ReceiptUse;
use App\Models\Site;
use App\Support\Exact;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder as Query;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection as Rows;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What is used up the moment it comes, as concrete is: it never lies in the store, and no report has to say it again.
 * In the draft it is a tick for all of a line or a row for every building. Posted, it is a movement from the store to nowhere, together with the one that brought the goods.
 */
class DirectUse
{
    public const UNAPPROVED = 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər dərhal istifadə yazılmır.';

    private BigDecimal $quantity;

    private function __construct(public readonly EstimateLine|ExtraMaterial $item, private readonly Receipt $receipt)
    {
        $this->quantity = BigDecimal::zero();
    }

    /** @return Rows<int, Site> where it may have been used up: its own building, and general material wherever there is a choice */
    public static function sites(Project $project, EstimateLine|ExtraMaterial $item): Rows
    {
        return $project->shares($item) ? $project->sites->toBase() : collect([$item->site->isGeneral() ? $project->onlySite() : $item->site]);
    }

    /**
     * What was used up of this line, building by building. A row takes the place of the tick.
     *
     * @param  array<int, BigDecimal>  $wanted  by building
     */
    public static function save(ReceiptLine $line, array $wanted): void
    {
        $item = $line->item();
        if (! $item->isApproved()) {
            throw ValidationException::withMessages(['project' => self::UNAPPROVED]);
        }
        $wanted = array_filter($wanted, fn (BigDecimal $quantity) => $quantity->isPositive());
        $sum = array_reduce($wanted, fn (BigDecimal $sum, BigDecimal $one) => $sum->plus($one), BigDecimal::zero());
        if ($sum->isGreaterThan($line->quantity)) {
            throw ValidationException::withMessages(['rows.'.array_key_last($wanted) => 'Gəlib: '.qty($line->quantity)." {$item->unit}, siz cəmi ".qty($sum)." {$item->unit} yazmısınız. Bundan çox yazmaq olmaz."]);
        }
        $line->uses()->delete();
        ReceiptUse::insert(array_map(fn (int $site, BigDecimal $quantity) => ['receipt_line_id' => $line->id, 'site_id' => $site, 'quantity' => (string) $quantity], array_keys($wanted), $wanted));
        $line->update(['used_up' => false]);
    }

    /**
     * Asked once more when the receipt is posted: the quantity may have been corrected since, and the project may have got another building.
     *
     * @param  Collection<int, ReceiptLine>  $lines  also those of which nothing has come
     * @param  array<int, array{uses?: string}>  $values  what the page has shown, by line, see ReceiptLine::usesMark()
     */
    public static function mustFit(Project $project, Collection $lines, array $values): void
    {
        $problems = [];
        foreach ($lines as $line) {
            [$item, $used] = [$line->item(), $line->usedAtOnce()];
            $problems["lines.{$line->id}.quantity"] = match (true) {
                ($values[$line->id]['uses'] ?? '') !== $line->usesMark() => 'Dərhal istifadə başqa pəncərədə dəyişib. Yoxlayın və qəbulu yenidən təsdiqləyin.',
                ! $line->used_up && $used->isZero() => null,
                ! $item->isApproved() => self::UNAPPROVED,
                $line->used_up && $project->shares($item) => 'Layihədə bir neçə bina var. Dərhal istifadəni binalar üzrə yazın.',
                $used->isGreaterThan($line->quantity) => 'Gəlib: '.qty($line->quantity)." {$item->unit}, dərhal istifadə: ".qty($used)." {$item->unit}. Miqdarı və ya istifadəni düzəldin.",
                default => null,
            };
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }
    }

    /**
     * A line may have been split among several orders after somebody had typed what was used up of it, see Warehouse::shareOut(). No part gives more than it has,
     * and what a building has used up comes first out of what was bought for this building.
     *
     * @param  Collection<int, ReceiptLine>  $lines  with the requests of their orders, before they are saved
     */
    public static function divide(Project $project, Collection $lines): void
    {
        foreach ($lines->where('used_up', true) as $line) {
            self::put($line, [self::sites($project, $line->item())->sole()->id => BigDecimal::of($line->quantity)]);
        }
        // What was split off is a copy and still names the uses of the line that it comes from.
        foreach ($lines->where('used_up', false)->filter(fn (ReceiptLine $line) => $line->uses->isNotEmpty())->groupBy(fn (ReceiptLine $line) => $line->uses[0]->receipt_line_id) as $parts) {
            $left = $parts[0]->uses->mapWithKeys(fn (ReceiptUse $use) => [$use->site_id => BigDecimal::of($use->quantity)])->all();
            [$room, $given] = [$parts->map(fn (ReceiptLine $part) => BigDecimal::of($part->quantity))->all(), []];
            foreach ([true, false] as $isOwn) {
                foreach (array_keys($left) as $site) {
                    foreach ($parts as $index => $part) {
                        $some = $isOwn && $part->orderLine?->requestLine?->for_site_id !== $site ? BigDecimal::zero() : BigDecimal::min($left[$site], $room[$index]);
                        [$left[$site], $room[$index]] = [$left[$site]->minus($some), $room[$index]->minus($some)];
                        $given[$index][$site] = $some->plus($given[$index][$site] ?? 0);
                    }
                }
            }
            foreach ($parts as $index => $part) {
                self::put($part, $given[$index]);
            }
        }
    }

    /** @param array<int, BigDecimal> $quantities by building */
    private static function put(ReceiptLine $line, array $quantities): void
    {
        $quantities = array_filter($quantities, fn (BigDecimal $quantity) => $quantity->isPositive());
        $line->setRelation('uses', new Collection(array_map(fn (int $site, BigDecimal $quantity) => new ReceiptUse(['site_id' => $site, 'quantity' => (string) $quantity]), array_keys($quantities), $quantities)));
    }

    /**
     * The document keeps what was divided. A tick becomes a row like all the others, so the posted receipt says itself where everything has gone.
     *
     * @param  Collection<int, ReceiptLine>  $lines  saved
     */
    public static function keep(Collection $lines): void
    {
        $rows = [];
        foreach ($lines as $line) {
            foreach ($line->uses as $use) {
                $rows[] = ['receipt_line_id' => $line->id, 'site_id' => $use->site_id, 'quantity' => $use->quantity];
            }
        }
        if ($rows) {
            ReceiptUse::whereIntegerInRaw('receipt_line_id', $lines->modelKeys())->delete();
            ReceiptUse::insert($rows);
        }
    }

    /** ", dərhal istifadə olunub: UM-001 90 m³", or nothing */
    public static function told(Collection $lines): string
    {
        $texts = $lines->filter(fn (ReceiptLine $line) => $line->uses->isNotEmpty())->groupBy(fn (ReceiptLine $line) => $line->ref())
            ->map(fn (Collection $parts) => "{$parts[0]->item()->code()} ".qty($parts->reduce(fn (BigDecimal $sum, ReceiptLine $line) => $sum->plus($line->usedAtOnce()), BigDecimal::zero()))." {$parts[0]->item()->unit}");

        return $texts->isEmpty() ? '' : ', dərhal istifadə olunub: '.Text::some($texts->values()->all(), 6);
    }

    /**
     * What was used up at the receipts of a day, for reports of this day.
     *
     * @param  iterable<DailyReport>  $reports
     * @return array<int, list<self>> by building: one for every material of every receipt
     */
    public static function of(iterable $reports): array
    {
        $reports = collect($reports);
        if ($reports->isEmpty()) {
            return [];
        }
        $day = $reports->first()->work_date->format('Y-m-d');
        $uses = self::standing()->with(['line.receipt', ...array_map(fn (string $name) => "line.{$name}", ReceiptLine::ITEM)])->whereIntegerInRaw('receipts.project_id', $reports->pluck('project_id')->unique())
            ->where('received_on', '>=', $day)->where('received_on', '<', day_after($day))->orderBy('receipt_uses.id')->get('receipt_uses.*');
        $found = [];
        foreach ($uses as $use) {
            $line = $use->line;
            $one = $found[$use->site_id]["{$line->receipt_id}.{$line->ref()}"] ??= new self($line->item(), $line->receipt);
            $one->quantity = $one->quantity->plus($use->quantity);
        }

        return array_map(array_values(...), $found);
    }

    /**
     * What was used up in every building day by day. A day is open there as long as a report may still say what was done: none is approved yet, or beside the approved one another foreman has begun his.
     *
     * @param  ?array<string>  $refs  null for the whole project
     * @return Rows<int, object{estimate_line_id: ?int, extra_material_id: ?int, site_id: int, day: string, is_open: int, quantity: string}> the first day first
     */
    public static function byDay(int $projectId, ?array $refs, string $since): Rows
    {
        $has = fn (string $report) => "exists (select 1 from daily_reports where daily_reports.site_id = receipt_uses.site_id and work_date = received_on and {$report})";
        // A correction only replaces what is approved already.
        $isOpen = "(not {$has("status = 'approved'")} or {$has("status != 'approved' and corrects_id is null")})";

        return Supply::only(self::standing()->toBase(), 'receipt_lines', $refs)->where('receipts.project_id', $projectId)->where('received_on', '>=', $since)
            // Few deliveries are used up at once. Grouped by the bare column SQLite would go through all lines of all receipts, because their index has that order already.
            ->groupBy(aside('receipt_lines.estimate_line_id'), 'receipt_lines.extra_material_id', 'receipt_uses.site_id', 'received_on')->orderBy('received_on')
            ->get([DB::raw('+receipt_lines.estimate_line_id as estimate_line_id'), 'receipt_lines.extra_material_id', 'receipt_uses.site_id', 'received_on', DB::raw("case when {$isOpen} then 1 else 0 end as is_open"), Exact::sum('receipt_uses.quantity', 'quantity')])
            ->each(fn (object $row) => $row->day = substr($row->received_on, 0, 10));
    }

    /**
     * How much of what was bought for these lines of requests another building has used up the moment it came. The one that has asked for it still waits for that.
     * The general area is no other building: what was asked for the whole project is used up in one of them, and what a building has asked for may be written down as used on the general area.
     *
     * @param  array<int>  $requestLineIds
     * @return array<int, BigDecimal> by line of a request
     */
    public static function elsewhere(array $requestLineIds): array
    {
        return self::ofOthers()->join('purchase_order_lines', 'purchase_order_lines.id', '=', 'receipt_lines.order_line_id')->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')
            ->whereIntegerInRaw('request_line_id', $requestLineIds)->groupBy('request_line_id')->toBase()
            ->get(['request_line_id', Exact::sum('receipt_uses.quantity', 'quantity')])->mapWithKeys(fn (object $row) => [$row->request_line_id => decimal($row->quantity)])->all();
    }

    /** @return Query<ReceiptUse> what others have used up than those that have asked for it. Only within a question about lines of requests */
    public static function ofOthers(): Query
    {
        // General material belongs to the general area, so that is where the line of the receipt stands.
        return self::standing()->whereColumn('material_request_lines.for_site_id', '!=', 'receipt_uses.site_id')
            ->whereColumn('receipt_lines.site_id', '!=', 'receipt_uses.site_id')->whereColumn('receipt_lines.site_id', '!=', 'material_request_lines.for_site_id');
    }

    /**
     * What suppliers have brought for these lines of requests. What went back to them does not count, and neither does what another building used up the moment it came.
     * What the building that has asked for it used up at once counts, but it is neither in the store nor on the site for it, so nothing is kept in its place.
     *
     * @param  array<int>  $requestLineIds
     * @return array<int, object{came: BigDecimal, spent: BigDecimal, back: BigDecimal}> by line of a request. "back" is what went back to the supplier
     */
    public static function ofRequests(array $requestLineIds): array
    {
        // Whatever is turned back goes the other way round.
        $signed = 'case when to_place is null then -stock_movements.quantity else stock_movements.quantity end';
        // As in ofOthers().
        $isElsewhere = 'stock_movements.for_site_id is not null and material_request_lines.for_site_id is not null and stock_movements.for_site_id != material_request_lines.for_site_id
            and stock_movements.site_id != stock_movements.for_site_id and stock_movements.site_id != material_request_lines.for_site_id';

        return DB::table('purchase_order_lines')->join('receipt_lines', 'receipt_lines.order_line_id', '=', 'purchase_order_lines.id')->join('stock_movements', 'stock_movements.receipt_line_id', '=', 'receipt_lines.id')
            ->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')->whereIntegerInRaw('request_line_id', $requestLineIds)->groupBy('request_line_id')
            ->get(['request_line_id', Exact::sum("case when stock_movements.kind != 'use' or ({$isElsewhere}) then ({$signed}) else 0 end", 'came'), Exact::sum("case when stock_movements.kind = 'use' and not ({$isElsewhere}) then -({$signed}) else 0 end", 'spent'), Exact::sum("case when stock_movements.kind = 'supplier_return' then -({$signed}) else 0 end", 'back')])
            ->mapWithKeys(fn (object $row) => [$row->request_line_id => (object) ['came' => decimal($row->came), 'spent' => decimal($row->spent), 'back' => decimal($row->back)]])->all();
    }

    /**
     * What posted receipts have used up. A cancelled one has turned it back. Few lines are used up at once, so the database is to begin with these and not with all the receipts of a project, see aside().
     *
     * @return Query<ReceiptUse>
     */
    private static function standing(): Query
    {
        return ReceiptUse::join('receipt_lines', 'receipt_lines.id', '=', 'receipt_uses.receipt_line_id')->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')->whereNotNull('posted_at')
            ->whereNotExists(fn (Builder $query) => $query->from('stock_movements as back')->whereColumn('back.receipt_line_id', 'receipt_lines.id')->where('back.kind', 'use')->whereNotNull('back.reverses_id'));
    }

    /** @return Rows<int, self> what this report does not have to say */
    public static function in(DailyReport $report): Rows
    {
        return collect(self::of([$report])[$report->site_id] ?? []);
    }

    /**
     * What a refused report is told of a material that the site lacks.
     *
     * @param  Rows<int, self>  $uses  see in()
     */
    public static function already(Rows $uses, EstimateLine|ExtraMaterial $item): string
    {
        $uses = $uses->filter(fn (self $use) => $use->item->is($item));

        return $uses->isEmpty() ? '' : ' '.$uses->map->text()->implode('. ').'. Hesabata ikinci dəfə yazılmır.';
    }

    /** "60 m³" */
    public function amount(): string
    {
        return qty($this->quantity)." {$this->item->unit}";
    }

    /** "Birbaşa istifadə: Beton, 60 m³, qəbul № 12" */
    public function text(): string
    {
        return "Birbaşa istifadə: {$this->item->name}, {$this->amount()}, ".lcfirst($this->receipt->title());
    }

    public function url(): string
    {
        return route('receipts.show', $this->receipt->id);
    }
}
