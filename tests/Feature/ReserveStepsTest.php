<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\Site;
use App\Models\StockMovement;
use App\Support\Supply\Handed;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Purchasing;
use App\Support\Supply\Reserves;
use App\Support\Supply\Supply;
use App\Support\Supply\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 17: several people work with the same store for weeks. Whatever they do, and in whatever order, the reserve adds up, and there always is a way back. */
class ReserveStepsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** What people do, and how often in a week. */
    private const STEPS = [
        'bring' => 2, 'putAside' => 4, 'ask' => 5, 'decide' => 6, 'undecide' => 2, 'order' => 4, 'receive' => 4, 'handOut' => 6, 'bringBack' => 3, 'useUp' => 2, 'lose' => 4,
        'sendBack' => 3, 'letGo' => 2, 'cancelRequest' => 2, 'cancelOrder' => 2, 'cancelReceipt' => 3, 'turnBack' => 3,
    ];

    /** @var array<int, EstimateLine> by id: general material and material of one building */
    private array $items = [];

    /** @var list<Site> all of them, the general one too */
    private array $sites;

    /** @var array<string, int> how many steps of each kind have changed something */
    private array $done = [];

    /** @return array<string, array{int, int}> */
    public static function rounds(): array
    {
        return ['two buildings' => [300, 2], 'two buildings again' => [301, 2], 'three buildings' => [300, 3], 'three buildings again' => [301, 3]];
    }

    #[DataProvider('rounds')]
    public function test_whatever_is_done_the_reserve_adds_up(int $seed, int $buildings): void
    {
        mt_srand($seed);
        $this->buildProject();
        foreach (range(1, $buildings) as $number) {
            $roof = $this->line('14', '1000', "B0{$number}");
        }
        foreach ([$this->line('7', '1000', 'UM', ['name' => 'Sement', 'unit' => 'kisə']), $roof] as $item) {
            $this->items[$item->id] = $item;
        }
        $this->sites = $this->project->load('sites')->sites->all();
        // The reminders have been counted for today, as on every day that somebody works on.
        $this->switchTo('director')->get(route('home'));
        $steps = array_merge(...array_map(fn (string $step, int $often) => array_fill(0, $often, $step), array_keys(self::STEPS), self::STEPS));
        foreach (range(1, 3) as $week) {
            shuffle($steps);
            foreach ($steps as $number => $step) {
                $this->attempt($this->{$step}(...), $step);
                $this->assertAddsUp("seed {$seed}, week {$week}, step {$number}: {$step}");
            }
        }
        // Not one of the steps was only tried.
        $this->assertSame([], array_diff_key(self::STEPS, $this->done));
        array_map($this->assertPageAddsUp(...), $this->items);
        $this->turnEverythingBack($seed);
    }

    /** What is refused changes nothing, and assertAddsUp() sees that. */
    private function attempt(callable $work, string $step): void
    {
        try {
            if ($work() !== false) {
                $this->done[$step] = 1 + ($this->done[$step] ?? 0);
            }
        } catch (ValidationException) {
        }
    }

    private function pick(array $some): mixed
    {
        return $some === [] ? null : array_values($some)[mt_rand(0, count($some) - 1)];
    }

    /** One of these records, read from the database alone, as a page does it. */
    private function one(Builder $query): ?Model
    {
        return $query->find($this->pick((clone $query)->orderBy('id')->pluck('id')->all()));
    }

    /** A part of it, all of it, or now and then a little too much. */
    private function some(BigDecimal $of): BigDecimal
    {
        return match (mt_rand(0, 9)) {
            0 => $of->plus('0.25'),
            1, 2, 3 => $of,
            default => $of->multipliedBy(mt_rand(1, 99))->dividedBy(100, 4, RoundingMode::Down),
        };
    }

    /**
     * A material, its owner and a building of which there is something.
     *
     * @param  callable(EstimateLine, string, ?int): BigDecimal  $most
     * @return array{?EstimateLine, string, ?int, BigDecimal} with some of it, zero if there is nothing anywhere
     */
    private function somewhere(callable $most): array
    {
        $places = [];
        foreach ($this->items as $item) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                foreach ($this->project->shares($item) ? [null, ...array_column($this->sites, 'id')] : [null] as $site) {
                    if (($here = $most($item, $owner, $site))->isPositive()) {
                        $places[] = [$item, $owner, $site, $here];
                    }
                }
            }
        }
        [$item, $owner, $site, $here] = $this->pick($places) ?? [null, '', null, BigDecimal::zero()];

        return [$item, $owner, $site, $here->isZero() ? $here : $this->some($here)];
    }

    /** What lies on the site for a building. */
    private function onSite(): callable
    {
        [$stock, $handed] = [array_map($this->stock(...), $this->items), array_map(fn (EstimateLine $item) => Handed::ofItem($item, $this->project->id), $this->items)];

        return fn (EstimateLine $item, string $owner, ?int $site) => $this->project->shares($item) ? $handed[$item->id]->held($site, $owner) : $stock[$item->id]->at('site', $owner);
    }

    private function kept(EstimateLine $item): Kept
    {
        return Kept::ofItem($item, $this->project->id);
    }

    private function claimed(MaterialRequestLine $line): BigDecimal
    {
        return $this->kept($line->item())->claims()[$line->id] ?? BigDecimal::zero();
    }

    private function lines(): Builder
    {
        return MaterialRequestLine::with(['request.project', ...MaterialRequestLine::ITEM]);
    }

    private function bring(): void
    {
        $receipt = $this->started(null, $this->pick(['company', 'company', 'customer']));
        app(Warehouse::class)->addLine($receipt, $this->people['storekeeper'], $this->pick($this->items), ['quantity' => (string) mt_rand(1, 40), 'price' => null, 'form_key' => $this->key()]);
        $this->posted($receipt);
    }

    private function started(?PurchaseOrder $order, string $source = 'company'): Receipt
    {
        $data = ['source' => $source, 'supplier_id' => $source === 'company' ? $this->supplier->id : null, 'received_on' => today(), 'form_key' => $this->key()];

        return app(Warehouse::class)->startReceipt($this->project, $order, $this->people['storekeeper'], $data, null);
    }

    private function posted(Receipt $receipt, array $values = []): void
    {
        app(Warehouse::class)->post($receipt, $this->people['storekeeper'], $values, overConfirmed: true, unagreedConfirmed: true);
    }

    private function putAside(): bool
    {
        $kept = array_map($this->kept(...), $this->items);
        [$item, $owner, $site, $quantity] = $this->somewhere(fn (EstimateLine $item, string $owner, ?int $site) => $site ? $kept[$item->id]->free($owner)->plus($kept[$item->id]->aside($site, $owner)) : BigDecimal::zero());

        return $item && app(Reserves::class)->setAside($this->project, $item, [$owner => [$site => $quantity]], 'Səbəb', $this->key(), fn () => null);
    }

    private function ask(): void
    {
        [$purchasing, $request] = [app(Purchasing::class), null];
        foreach (range(1, mt_rand(1, 2)) as $number) {
            $data = ['quantity' => (string) mt_rand(1, 30), 'needed_on' => today()->addWeek(), 'excess_reason' => 'Bir də lazımdır', 'for_site_id' => $this->pick([null, ...array_column($this->sites, 'id')]), 'form_key' => $this->key()];
            $request = $purchasing->addLine($this->project, $request, $this->people['foreman'], $this->pick($this->items), $data, null)->request;
        }
        $purchasing->send($request, []);
    }

    private function decide(): bool
    {
        if (! $line = $this->one($this->lines()->where('status', 'waiting'))) {
            return false;
        }
        $here = BigDecimal::min($this->kept($line->item())->forRequest($line->building()), $line->quantity);
        app(Purchasing::class)->decide($line, mt_rand(0, 2) ? $this->some($here) : BigDecimal::zero());

        return true;
    }

    private function undecide(): bool
    {
        if (! $line = $this->one($this->lines()->whereNotNull('stock_quantity')->where('status', '!=', 'cancelled'))) {
            return false;
        }
        app(Purchasing::class)->decide($line, null);
        $this->assertTrue($this->claimed($line)->isZero());

        return true;
    }

    private function order(): bool
    {
        $purchasing = app(Purchasing::class);
        $lines = $purchasing->toOrder($this->lines()->whereNotNull('stock_quantity')->whereIn('status', ['progress', 'partial'])->orderBy('id')->get());
        if (! $line = $this->pick($lines->filter(fn (MaterialRequestLine $line) => $line->left->isPositive())->all())) {
            return false;
        }
        $rows = [$line->id => ['quantity' => (string) $this->some($line->left), 'price' => '10', 'excess_reason' => 'Artıq alınır']];
        $purchasing->saveOrder($this->project, null, $this->people['buyer'], ['supplier_id' => $this->supplier->id, 'form_key' => $this->key()], $rows, place: true);

        return true;
    }

    private function receive(): bool
    {
        if (! $order = $this->one(PurchaseOrder::whereIn('status', PurchaseOrder::OPEN))) {
            return false;
        }
        $receipt = $this->started($order);
        $this->posted($receipt, $receipt->lines()->get()->mapWithKeys(fn (ReceiptLine $line) => [$line->id => ['quantity' => (string) $this->some(BigDecimal::of($line->quantity))]])->all());

        return true;
    }

    /** @param array{?EstimateLine, string, ?int, BigDecimal} $what see somewhere() */
    private function moved(string $kind, array $what, array $more = []): bool
    {
        [$item, $owner, $site, $quantity] = $what;
        if (! $quantity->isPositive()) {
            return false;
        }
        $data = ['owner' => $owner, 'quantity' => (string) $quantity, 'for_site_id' => $site, 'given_by' => 'Anbardar', 'taken_by' => 'Usta Əli', 'reason' => 'Səbəb', 'happened_on' => today(), 'form_key' => $this->key(), ...$more];
        app(Warehouse::class)->move($this->project, $item, $kind, $data, $this->people['storekeeper']);

        return true;
    }

    /** Now and then it was a mistake. Nobody has touched it yet, so nothing may stand in the way, and the reserve is just as it was. */
    private function movedOrNot(string $kind, array $what, array $more = []): bool
    {
        $state = fn () => [$this->parts(), MaterialRequestLine::orderBy('id')->pluck('stock_quantity', 'id')->all()];
        [$before, $isTooMuch] = [$state(), $this->isTooMuchOrdered()];
        if (($isMoved = $this->moved($kind, $what, $more)) && mt_rand(0, 2) === 0) {
            $this->assertAddsUp($kind);
            try {
                app(Warehouse::class)->reverse(StockMovement::latest('id')->first(), 'Səhv', $this->people['storekeeper']);
            } catch (ValidationException $refused) {
                $this->fail("A moment ago, {$kind}: {$refused->getMessage()}");
            }
            // If more is on its way than was to be bought, a part of what was cut off the decision of the buyer is not needed any more.
            if (! $isTooMuch) {
                $this->assertEquals($before, $state(), $kind);
            }
        }

        return $isMoved;
    }

    private function isTooMuchOrdered(): bool
    {
        $ordered = Supply::ordered(MaterialRequestLine::pluck('id')->all(), withDrafts: true);

        return $this->lines()->whereNotNull('stock_quantity')->get()->contains(fn (MaterialRequestLine $line) => $line->toBuy()->isLessThan($ordered[$line->id] ?? 0));
    }

    private function handOut(): bool
    {
        $kept = array_map($this->kept(...), $this->items);

        return $this->movedOrNot('issue', $this->somewhere(fn (EstimateLine $item, string $owner, ?int $site) => Reserves::most($kept[$item->id], Reserves::forIssue($this->project->shares($item), $site), $owner)));
    }

    private function bringBack(): bool
    {
        return $this->movedOrNot('return', $this->somewhere($this->onSite()));
    }

    /** By the report of any building: nobody looks whom it was handed out for. */
    private function useUp(): bool
    {
        $stock = array_map($this->stock(...), $this->items);
        [$item, $owner, $site, $quantity] = $this->somewhere(fn (EstimateLine $item, string $owner) => $stock[$item->id]->at('site', $owner));
        if (! $item || $quantity->isGreaterThan($stock[$item->id]->at('site', $owner))) {
            return false;
        }
        $this->written($item, ['owner' => $owner, 'from_place' => 'site', 'quantity' => (string) $quantity, 'for_site_id' => $item->site->isGeneral() ? $site ?? $this->sites[0]->id : null]);

        return true;
    }

    private function written(EstimateLine $item, array $data): void
    {
        $movement = new StockMovement([...$data, 'project_id' => $this->project->id, 'kind' => 'use', 'user_id' => $this->people['foreman']->id, 'happened_on' => today()]);
        $movement->setItem($item)->save();
    }

    /** On the site, out of what is free in the store, or out of what is kept there for a building. */
    private function lose(): bool
    {
        if (! $where = mt_rand(0, 3)) {
            return $this->movedOrNot('write_off', $this->somewhere($this->onSite()), ['place' => 'site']);
        }
        [$kept, $isKept] = [array_map($this->kept(...), $this->items), $where > 1];
        $most = fn (EstimateLine $item, string $owner, ?int $site) => Reserves::most($kept[$item->id], $isKept && $this->project->shares($item) ? Reserves::forLoss($site) : Reserves::forLeaving($this->project->shares($item)), $owner);

        return $this->movedOrNot('write_off', $this->somewhere($most), ['place' => 'stock', 'kept' => $isKept]);
    }

    private function sendBack(): bool
    {
        $choice = [];
        foreach ($this->items as $item) {
            foreach (app(Warehouse::class)->returnable($item, $this->project->id) as $line) {
                $places = Reserves::forLeaving($this->project->shares($item), app(Reserves::class)->arrived([$line->id])[$line->id] ?? []);
                $choice[] = [$line->id, $item, BigDecimal::min($line->left, Reserves::most($this->kept($item), $places, 'company'))];
            }
        }
        [$id, $item, $most] = $this->pick(array_filter($choice, fn (array $one) => $one[2]->isPositive())) ?? [null, null, BigDecimal::zero()];

        return $id && $this->movedOrNot('supplier_return', [$item, 'company', null, $this->some($most)], ['receipt_line_id' => $id]);
    }

    private function letGo(): bool
    {
        $lines = array_merge(...array_map(fn (EstimateLine $item) => array_keys($this->kept($item)->claims()), array_values($this->items)));
        if (! $line = $this->lines()->find($this->pick($lines))) {
            return false;
        }
        app(Reserves::class)->letGo($line, 'Daha lazım deyil');
        $this->assertTrue($this->claimed($line)->isZero());

        return true;
    }

    private function cancelRequest(): bool
    {
        if (! $request = $this->one(MaterialRequest::whereIn('status', MaterialRequest::OPEN))) {
            return false;
        }
        app(Purchasing::class)->cancel($request, null, $this->people['foreman'], 'İş dayanıb');

        return true;
    }

    private function cancelOrder(): bool
    {
        if (! $order = $this->one(PurchaseOrder::whereIn('status', PurchaseOrder::OPEN))) {
            return false;
        }
        app(Purchasing::class)->cancelOrder($order, 'Təchizatçı gətirmir');

        return true;
    }

    private function cancelReceipt(): bool
    {
        if (! $receipt = $this->one(Receipt::whereNotNull('posted_at'))) {
            return false;
        }
        app(Warehouse::class)->cancelReceipt($receipt, 'Səhv qaimə', $this->people['storekeeper']);

        return true;
    }

    private function turnBack(): bool
    {
        if (! $movement = $this->one($this->standing()->where('kind', '!=', 'use'))) {
            return false;
        }
        app(Warehouse::class)->reverse($movement, 'Səhv', $this->people['storekeeper']);

        return true;
    }

    /** Movements that nobody has turned back. */
    private function standing(): Builder
    {
        return StockMovement::with(StockMovement::ITEM)->whereNull('reverses_id')->whereDoesntHave('reversal');
    }

    /** From the last step to the first, until nothing can be turned back any more. */
    private function turnEverythingBack(int $seed): void
    {
        do {
            $done = $this->done['back'] ?? 0;
            foreach ($this->standing()->orderByDesc('id')->pluck('id') as $id) {
                $movement = $this->standing()->find($id);
                $this->attempt(fn () => $movement->kind === 'use'
                    ? $this->written($movement->item(), [...$movement->only(['owner', 'quantity', 'for_site_id']), 'to_place' => 'site', 'reverses_id' => $id])
                    : app(Warehouse::class)->reverse($movement, 'Səhv', $this->people['storekeeper']), 'back');
                $this->assertAddsUp("seed {$seed}, back {$id}: {$movement->kind}");
            }
        } while ($this->done['back'] > $done || $this->emptyTheReserve());
        // A receipt that was cancelled in the middle may have taken goods of another one. What stands now has to go another way, and nothing holds it.
        foreach ($this->items as $item) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                foreach ($this->project->shares($item) ? [null, ...array_column($this->sites, 'id')] : [null] as $site) {
                    $this->moved('return', [$item, $owner, $site, $this->onSite()($item, $owner, $site)]);
                }
                $this->moved('write_off', [$item, $owner, null, $this->stock($item)->at('stock', $owner)], ['place' => 'stock']);
            }
            $this->assertNumbers(['0', '0', '0'], [$this->stock($item)->onHand(), $this->kept($item)->total(), $this->kept($item)->free()]);
        }
        $this->assertSame([], $this->parts());
    }

    /** By hand, as the refusals say. @return bool whether there was something */
    private function emptyTheReserve(): bool
    {
        $was = $this->parts();
        foreach ($this->items as $item) {
            foreach ($this->lines()->findMany(array_keys($this->kept($item)->claims())) as $line) {
                app(Reserves::class)->letGo($line, 'Daha lazım deyil');
            }
            if ($this->project->shares($item)) {
                $nothing = array_fill_keys(array_column($this->sites, 'id'), BigDecimal::zero());
                app(Reserves::class)->setAside($this->project, $item, ['company' => $nothing, 'customer' => $nothing], 'Səhv', $this->key(), fn () => null);
            }
        }
        $this->assertSame([], $this->parts());

        return $was !== [];
    }

    /**
     * Straight from the rows, and added up here: whoever reads them for a page leaves out what is less than nothing.
     *
     * @return array<string, array<string, string>> by position and owner: what is kept there, by building and line of a request
     */
    private function parts(): array
    {
        $sums = [];
        foreach (DB::table('stock_reserves')->orderBy('id')->get() as $row) {
            [$of, $group] = ["{$row->estimate_line_id} {$row->owner}", 'site '.($row->for_site_id ?? 'none').($row->is_claim ? " line {$row->request_line_id}" : '')];
            $sums[$of][$group] = decimal($row->quantity)->plus($sums[$of][$group] ?? 0);
        }
        foreach ($sums as $of => $groups) {
            $sums[$of] = array_map(strval(...), array_filter($groups, fn (BigDecimal $sum) => ! $sum->isZero()));
            ksort($sums[$of]);
        }
        ksort($sums);

        return array_filter($sums);
    }

    private function assertAddsUp(string $when): void
    {
        [$stock, $parts, $claims] = [Supply::amounts($this->project->id), $this->parts(), []];
        $sum = fn (array $some) => array_reduce($some, fn (BigDecimal $sum, BigDecimal|string $one) => $sum->plus($one), BigDecimal::zero());
        foreach ($this->items as $id => $item) {
            [$here, $kept] = [$stock[$item->ref()] ?? new ItemStock, $this->kept($item)];
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                foreach ($parts["{$id} {$owner}"] ?? [] as $part => $quantity) {
                    $this->assertTrue(BigDecimal::of($quantity)->isPositive(), "{$when}. {$owner}, {$part}: {$quantity}");
                    $this->assertTrue(str_contains($part, 'line') || $item->site->isGeneral(), "{$when}. Put aside for the building that owns it: {$part}");
                    if (preg_match('/line (\d+)$/', $part, $line)) {
                        $claims[$line[1]] = BigDecimal::of($quantity)->plus($claims[$line[1]] ?? 0);
                    }
                }
                $all = $sum($parts["{$id} {$owner}"] ?? []);
                $this->assertTrue($all->isLessThanOrEqualTo($here->at('stock', $owner)), "{$when}. {$owner}: {$all} is kept, {$here->at('stock', $owner)} is there");
                // What people see: what is kept and what is free are all that there is, building by building too.
                $bySite = $sum(array_map(fn (?int $site) => $kept->forSite($site, $owner), [null, ...array_column($this->sites, 'id')]));
                $this->assertTrue($all->isEqualTo($kept->total($owner)) && $all->isEqualTo($bySite), "{$when}. {$owner}: {$all}, the page says {$kept->total($owner)}, by building {$bySite}");
                $this->assertTrue($all->plus($kept->free($owner))->isEqualTo($here->at('stock', $owner)), "{$when}. {$owner}: free is {$kept->free($owner)}");
                $this->assertFalse($here->at('site', $owner)->isNegative(), $when);
            }
            if ($item->site->isGeneral()) {
                $held = array_map(Handed::ofItem($item, $this->project->id)->held(...), [null, ...array_column($this->sites, 'id')]);
                $this->assertSame([], array_filter($held, fn (BigDecimal $some) => $some->isNegative()), $when);
                $this->assertTrue($sum($held)->isEqualTo($here->at('site')), "{$when}. On the site");
            }
        }
        $provided = app(Purchasing::class)->provided(MaterialRequestLine::pluck('id')->all());
        $gone = DB::table('stock_reserves')->join('stock_movements', 'stock_movements.id', '=', 'movement_id')->where('is_claim', true)->where('kind', 'issue')->get(['request_line_id', 'stock_reserves.quantity'])->groupBy('request_line_id');
        foreach (MaterialRequestLine::orderBy('id')->get() as $line) {
            [$claim, $taken, $came] = [$claims[$line->id] ?? BigDecimal::zero(), BigDecimal::of($line->stock_quantity ?? 0), $provided[$line->id] ?? BigDecimal::zero()];
            $had = $sum($gone->get($line->id, collect())->map(fn (object $row) => decimal($row->quantity)->negated())->all());
            $says = "{$when}. Line {$line->id}, {$line->status}: asked for {$line->quantity}, from the store {$taken}, bought {$came}, handed out {$had}, kept {$claim}";
            $this->assertTrue($line->isDecided() || $claim->isZero(), $says);
            $this->assertTrue($claim->isZero() || $claim->plus($had)->isLessThanOrEqualTo(BigDecimal::min($line->quantity, $taken->plus($came))), $says);
            $this->assertFalse($taken->isNegative() || $taken->isGreaterThan($line->quantity) || $had->isNegative(), $says);
        }
    }

    /** The numbers on the page of the material, as a person adds them up. */
    private function assertPageAddsUp(EstimateLine $item): void
    {
        $page = $this->said($this->switchTo('foreman')->get(route('stock.item', [$this->project->id, $item->ref()]))->assertOk());
        $number = '((?:\d+ )*\d+(?:,\d+)?)';
        $read = fn (string $text) => BigDecimal::of(str_replace([' ', ','], ['', '.'], $text));
        if (! preg_match("/Anbarda {$number} {$item->unit} (?:Binalara|Sifarişlər üçün) ayrılıb {$number} {$item->unit} Sərbəst {$number} {$item->unit} Sahədə {$number}/u", $page, $found)) {
            $this->assertTrue($this->kept($item)->total()->isZero());

            return;
        }
        [, $here, $kept, $free, $away] = $found;
        $this->assertTrue($read($here)->isEqualTo($read($kept)->plus($read($free))), "{$here} = {$kept} + {$free}");
        if ($this->project->shares($item)) {
            $names = implode('|', array_map(fn (string $name) => preg_quote($name, '/'), [...array_column($this->sites, 'name'), 'Binası bilinmir']));
            preg_match_all("/(?:{$names}) {$number} {$item->unit} {$number} {$item->unit}/u", $page, $rows);
            foreach ([1 => $kept, 2 => $away] as $column => $whole) {
                $this->assertTrue($read($whole)->isEqualTo(array_reduce($rows[$column], fn (BigDecimal $sum, string $some) => $sum->plus($read($some)), BigDecimal::zero())), "{$whole} = ".implode(' + ', $rows[$column]));
            }
        }
    }
}
