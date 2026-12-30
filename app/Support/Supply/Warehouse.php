<?php

namespace App\Support\Supply;

use App\Models\Attachment;
use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\ReportMaterial;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Money\Money;
use App\Support\Notices;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection as Rows;
use Illuminate\Validation\ValidationException;

/** Receipts and every movement of material. The balance is checked inside the transaction. */
class Warehouse
{
    public const ROUTES = ['issue' => ['stock', 'site'], 'return' => ['site', 'stock'], 'supplier_return' => ['stock', null]];

    public function __construct(private Purchasing $purchasing, private Reserves $reserves) {}

    /** Starts a draft receipt. An order fills it with what has not arrived yet. */
    public function startReceipt(Project $project, ?PurchaseOrder $order, User $user, array $data, ?UploadedFile $photo): Receipt
    {
        return $project->exclusively(function () use ($project, $order, $user, $data, $photo) {
            if ($known = Receipt::firstWhere('form_key', $data['form_key'])) {
                // "Back" is the only way to correct the waybill of a draft, so what was typed last counts.
                if ($known->project_id === $project->id && $known->user_id === $user->id && ! $known->posted_at) {
                    $known->update(array_diff_key($data, ['source' => 0, 'form_key' => 0]));
                    if ($known->wasChanged('supplier_id')) {
                        $this->untie($known);
                    }
                    Attachment::keep($photo, $known, $user);
                }

                return $known;
            }
            $receipt = Receipt::create([...$data, 'project_id' => $project->id, 'order_id' => $order?->id, 'user_id' => $user->id]);
            if ($order) {
                $lines = $order->lines()->with(array_map(fn ($name) => "requestLine.{$name}", ReceiptLine::ITEM))->get();
                $received = Supply::received($lines->pluck('id')->all());
                foreach ($lines as $line) {
                    $left = BigDecimal::max(BigDecimal::of($line->quantity)->minus($received[$line->id] ?? 0), 0);
                    $new = new ReceiptLine(['order_line_id' => $line->id, 'quantity' => (string) $left, 'price' => $line->price]);
                    $new->receipt_id = $receipt->id;
                    $new->setItem($line->requestLine->item())->save();
                }
            }
            Attachment::keep($photo, $receipt, $user);

            return $receipt;
        }, warns: false);
    }

    /** Another supplier has brought it: the orders that the lines have found, and the prices of these orders, are those of the former one. */
    private function untie(Receipt $receipt): void
    {
        foreach ($receipt->lines()->with('orderLine')->whereNotNull('order_line_id')->get()->groupBy(fn (ReceiptLine $line) => $line->ref()) as $lines) {
            // There is one for each agreement by which the former supplier had orders. Those in which nobody has written anything go with them.
            $written = $lines->reject(fn (ReceiptLine $line) => BigDecimal::of($line->quantity)->isZero());
            $kept = $written->isEmpty() ? $lines->take(1) : $written;
            $lines->diff($kept)->each->delete();
            foreach ($kept as $line) {
                $line->update(['order_line_id' => null, 'price' => $line->price === $line->orderLine->price ? null : $line->price]);
            }
        }
        $lines = $receipt->lines()->whereNull('order_line_id')->get();
        $waiting = self::awaited($receipt, $lines->map(fn (ReceiptLine $line) => $line->ref())->unique()->values()->all());
        foreach ($lines as $line) {
            $waiting = $this->tie($line, $waiting);
        }
    }

    /**
     * The line is about the open orders that wait for it. Orders by two agreements of the customer wait for two products. Which of them has come only the storekeeper sees, so each gets a line, and the quantity stands in the first one.
     *
     * @param  Rows<int, object>  $waiting  see awaited()
     * @return Rows<int, object> those that no line is about yet
     */
    private function tie(ReceiptLine $line, Rows $waiting): Rows
    {
        [$price, $found] = [$line->price, $waiting->filter(fn (object $order) => Supply::ref($order) === $line->ref())->unique('approval_id')];
        foreach ($found->values() as $at => $order) {
            $one = $at === 0 ? $line : $line->replicate(['form_key'])->fill(['quantity' => '0', 'price' => $price]);
            $one->fill(['order_line_id' => $order->id, 'price' => $price ?? $order->price])->save();
        }

        return $waiting->diffKeys($found);
    }

    public function attach(Receipt $receipt, UploadedFile $photo, User $user): void
    {
        $receipt->project->exclusively(function () use ($receipt, $photo, $user) {
            if (Attachment::keep($photo, $receipt, $user)) {
                journal("{$receipt->title()}: fayl əlavə edildi", $receipt->project);
            }
        }, warns: false);
    }

    /**
     * @param  EstimateLine|ExtraMaterial|array  $item  an array describes a new material outside the estimate
     * @return bool false if this form has already added its line
     */
    public function addLine(Receipt $receipt, User $user, EstimateLine|ExtraMaterial|array $item, array $data): bool
    {
        return $receipt->project->exclusively(function () use ($receipt, $user, $item, $data) {
            if (ReceiptLine::where('form_key', $data['form_key'])->exists()) {
                return false;
            }
            $this->mustBeDraft($receipt);
            if (is_array($item)) {
                Items::mustBeNew($receipt->project, $user, $item);
            }
            $item = is_array($item) ? ExtraMaterial::create([...$item, 'project_id' => $receipt->project_id, 'user_id' => $user->id]) : $item;
            $line = new ReceiptLine($data);
            $line->receipt_id = $receipt->id;
            $line->setItem($item)->save();
            $this->tie($line, self::awaited($receipt, [$item->ref()])->except($receipt->lines()->whereNotNull('order_line_id')->pluck('order_line_id')));

            return true;
        }, warns: is_array($item));
    }

    /**
     * What the open orders of this supplier still wait for, the one that was promised first at the head.
     *
     * @param  list<string>  $refs
     * @return Rows<int, object> by order line, see Supply::arriving()
     */
    private static function awaited(Receipt $receipt, array $refs): Rows
    {
        return $receipt->supplier_id === null ? collect() : Supply::arriving($receipt->project_id, $refs)
            ->filter(fn (object $order) => $order->supplier_id === $receipt->supplier_id && $order->left->isPositive())
            ->each(fn (object $order) => $order->price = $order->price === null ? null : (string) decimal($order->price))
            ->sortBy(fn (object $order) => [$order->expected_on ?? '9999', $order->order_id])->keyBy('id');
    }

    /** @return Collection<int, PurchaseOrder> */
    private static function ordersOf(Receipt $receipt): Collection
    {
        return PurchaseOrder::whereIn('id', PurchaseOrderLine::whereIn('id', $receipt->lines()->reorder()->select('order_line_id'))->select('order_id'))->get();
    }

    private function mustBeDraft(Receipt $receipt): void
    {
        if ($receipt->refresh()->posted_at) {
            throw ValidationException::withMessages(['project' => Receipt::FIXED]);
        }
    }

    /** @param array<int, array{quantity: string, price?: ?string, used_up?: bool, uses?: string}> $values by receipt line. "uses" is what the page has shown of them, see DirectUse */
    public function saveDraft(Receipt $receipt, array $values): void
    {
        $receipt->project->exclusively(function () use ($receipt, $values) {
            $this->mustBeDraft($receipt);
            $this->write($receipt, $values);
        }, warns: false);
    }

    private function write(Receipt $receipt, array $values): void
    {
        $lines = $receipt->lines()->with('uses')->get();
        foreach ($lines as $line) {
            // Where the buildings were named there is no tick on the page, so whoever sends one has an old page.
            $line->fill(array_diff_key($values[$line->id] ?? [], ['uses' => 0] + ($line->uses->isEmpty() ? [] : ['used_up' => 0])));
        }
        rewrite('receipt_lines', $lines->filter(fn (ReceiptLine $line) => $line->isDirty())->map(fn (ReceiptLine $line) => $line->getAttributes())->values()->all());
    }

    /** @param array<int, BigDecimal> $wanted by building: what of this line was used up at once. Whatever is not named goes to the store */
    public function saveUses(Receipt $receipt, ReceiptLine $line, array $wanted): void
    {
        $receipt->project->exclusively(function () use ($receipt, $line, $wanted) {
            $this->mustBeDraft($receipt);
            DirectUse::save($line->refresh(), $wanted);
        }, warns: false);
    }

    public function removeLine(Receipt $receipt, ReceiptLine $line): void
    {
        $receipt->project->exclusively(function () use ($receipt, $line) {
            $this->mustBeDraft($receipt);
            $line->delete();
            $line->extraMaterial?->dropIfUnused();
        }, warns: false);
    }

    public function dropDraft(Receipt $receipt): void
    {
        $receipt->project->exclusively(function () use ($receipt) {
            if (Receipt::whereKey($receipt->id)->doesntExist()) {
                return;
            }
            $this->mustBeDraft($receipt);
            $extras = $receipt->lines()->with('extraMaterial')->get()->pluck('extraMaterial')->filter();
            $receipt->attachments->each->delete();
            $receipt->delete();
            $extras->each->dropIfUnused();
        }, warns: false);
    }

    /**
     * Puts the goods into the store. Posting the same receipt again changes nothing.
     *
     * @return bool false if it was already posted
     */
    public function post(Receipt $receipt, User $user, array $values, bool $overConfirmed, bool $unagreedConfirmed = false): bool
    {
        return $receipt->project->exclusively(function () use ($receipt, $user, $values, $overConfirmed, $unagreedConfirmed) {
            if ($receipt->refresh()->posted_at) {
                return false;
            }
            if ($receipt->order && ! $receipt->order->isOpen()) {
                throw ValidationException::withMessages(['lines' => 'Təchizatçıya sifariş artıq bağlanıb. Bu qaralamanı silin və sifarişsiz qəbul yaradın.']);
            }
            $this->write($receipt, $values);
            $lines = $receipt->lines()->with([...ReceiptLine::ITEM, 'orderLine.approval', 'orderLine.order', 'uses'])->get();
            DirectUse::mustFit($receipt->project, $lines, $values);
            $empty = $lines->filter(fn (ReceiptLine $line) => BigDecimal::of($line->quantity)->isZero());
            $lines = $lines->diff($empty);
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Heç bir material yoxdur. Gələn miqdarı yazın.']);
            }
            $this->mustBeAwaited($lines);
            $clearance = Clearance::in($receipt->project, $receipt->source === 'company' ? $lines->map(fn (ReceiptLine $line) => $line->item()) : []);
            $this->mustBeCompared($lines->each(function (ReceiptLine $line) use ($clearance) {
                $approval = $clearance->ofReceipt($line)?->id;
                if ($line->approval_id !== null && $line->approval_id !== $approval) {
                    $line->fits = $line->misfit = null;
                }
                $line->approval_id = $approval;
            }));
            // Both are asked at once: somebody stands beside the goods and waits.
            $doubts = $overConfirmed ? [] : $this->excess($receipt, $lines);
            $unagreed = $unagreedConfirmed ? collect() : $lines->filter(fn (ReceiptLine $line) => $clearance->lacksFor($line));
            if ($unagreed->isNotEmpty()) {
                $doubts['unagreed'] = 'Sifarişçinin təsdiqi olmadan gəlib: '.$unagreed->map(fn (ReceiptLine $line) => $line->item()->name)->unique()->implode(', ').'. Yoxlayın, qəbul edirsinizsə, aşağıda təsdiq edin.';
            }
            if ($doubts) {
                throw ValidationException::withMessages($doubts);
            }
            foreach ($empty as $line) {
                $line->delete();
                $line->extraMaterial?->dropIfUnused();
            }
            $this->shareOut($receipt, $lines);
            // Some of them have found another order by now.
            [$goods, $wanted] = [[], $lines->load(['orderLine.approval', 'orderLine.requestLine'])->pluck('orderLine.requestLine')->filter()];
            $before = $this->purchasing->provided($wanted->pluck('id')->all());
            DirectUse::divide($receipt->project, $lines);
            foreach ($lines as $line) {
                $line->save();
                $movement = new StockMovement([
                    'project_id' => $receipt->project_id, 'owner' => $receipt->source, 'kind' => 'receipt', 'to_place' => 'stock',
                    'quantity' => $line->quantity, 'unit_price' => $line->price, 'receipt_line_id' => $line->id, 'user_id' => $user->id,
                    'given_by' => mb_substr($receipt->sourceText(), 0, 150), 'taken_by' => $user->full_name, 'happened_on' => $receipt->received_on,
                ]);
                $movement->setItem($line->item())->save();
                if ($asked = $line->orderLine?->requestLine) {
                    $goods[] = [$movement, $asked, $line->item()->site->isGeneral() ? $asked->for_site_id : $line->site_id, $line->usedAtOnce()];
                }
            }
            $this->useUp($receipt, $lines, $user);
            $this->reserves->arrive($goods, $before);
            Notices::handouts($receipt->project);
            $receipt->posted_at = now();
            $receipt->save();
            $this->purchasing->received(self::ordersOf($receipt));
            Notices::surplus($receipt->project);
            journal("{$receipt->title()} təsdiqləndi: {$receipt->sourceText()}, {$lines->count()} sətir".DirectUse::told($lines), $receipt->project);
            $this->remind($receipt);
            Notices::extras($receipt->project, $lines->pluck('extraMaterial'));
            $this->tellOfOther($receipt, $lines, $clearance);

            return true;
        });
    }

    /** What never lies in the store leaves it in the same document, on the same day. */
    private function useUp(Receipt $receipt, Collection $lines, User $user): void
    {
        DirectUse::keep($lines);
        foreach ($lines as $line) {
            foreach ($line->uses as $use) {
                $movement = new StockMovement([
                    'project_id' => $receipt->project_id, 'owner' => $receipt->source, 'kind' => 'use', 'from_place' => 'stock', 'quantity' => $use->quantity, 'receipt_line_id' => $line->id,
                    'for_site_id' => $line->item()->site->isGeneral() ? $use->site_id : null, 'user_id' => $user->id, 'given_by' => mb_substr($receipt->sourceText(), 0, 150), 'happened_on' => $receipt->received_on,
                ]);
                $movement->setItem($line->item())->save();
            }
        }
    }

    /** A line that was added to the receipt has found an order of its own, and that one may have been closed since then. */
    private function mustBeAwaited(Collection $lines): void
    {
        if ($line = $lines->first(fn (ReceiptLine $line) => $line->orderLine && ! $line->orderLine->order->isOpen())) {
            throw ValidationException::withMessages(['lines' => "{$line->item()->code()}: sifariş № {$line->orderLine->order->number} artıq bağlanıb. Material həqiqətən gəlibsə, bu sətri silin və materialı yenidən əlavə edin."]);
        }
    }

    /**
     * One waybill may be about several orders, and each of them has to know what has come: the order of the line first, then the others of this supplier.
     * What nobody waits for stays where it was typed. Somebody has confirmed it.
     *
     * @param  Collection<int, ReceiptLine>  $lines  before they are saved. What is split off from them is added here
     */
    private function shareOut(Receipt $receipt, Collection $lines): void
    {
        $waiting = self::awaited($receipt, $lines->map(fn (ReceiptLine $line) => $line->ref())->unique()->values()->all());
        $give = function (?object $order, BigDecimal $quantity): BigDecimal {
            $part = BigDecimal::min($order->left ?? 0, $quantity);
            if ($order) {
                $order->left = $order->left->minus($part);
            }

            return $part;
        };
        $rest = [];
        foreach ($lines as $line) {
            $rest[$line->id] = BigDecimal::of($line->quantity)->minus($give($waiting->get($line->order_line_id ?? 0), BigDecimal::of($line->quantity)));
        }
        foreach ($lines->all() as $line) {
            // A price that somebody has typed stays, one that came from an order goes with the order.
            $typed = $line->price !== $line->orderLine?->price;
            // An order that was placed by another agreement of the customer waits for another product.
            foreach ($waiting->filter(fn (object $order) => Supply::ref($order) === $line->ref() && ($order->approval_id === null || $order->approval_id === $line->approval_id)) as $order) {
                $part = $give($order, $rest[$line->id]);
                $rest[$line->id] = $rest[$line->id]->minus($part);
                $there = ['order_line_id' => $order->id, 'price' => $typed ? $line->price : $order->price];
                if ($part->isPositive() && $part->isEqualTo($line->quantity)) {
                    $line->fill($there);
                } elseif ($part->isPositive()) {
                    $line->quantity = (string) BigDecimal::of($line->quantity)->minus($part);
                    $lines->push($line->replicate(['form_key'])->fill([...$there, 'quantity' => (string) $part]));
                }
            }
        }
    }

    /** Whoever receives it has the goods and the agreement before their eyes at the same moment, and nobody after them. */
    private function mustBeCompared(Collection $lines): void
    {
        $problems = [];
        foreach ($lines->whereNotNull('approval_id') as $line) {
            if ($line->fits === null) {
                $problems["lines.{$line->id}.fits"] = 'Gələn materialı təsdiqlənmiş məhsulla müqayisə edin və cavabı seçin.';
            } elseif (! $line->fits && blank($line->misfit)) {
                $problems["lines.{$line->id}.misfit"] = 'Nə ilə fərqlənir? Yazın.';
            }
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }
    }

    /** It is here, so it is received. But the buyer and the manager have to know that the customer has not agreed to it. */
    private function tellOfOther(Receipt $receipt, Collection $lines, Clearance $clearance): void
    {
        $others = $lines->map(fn (ReceiptLine $line) => match (true) {
            $line->fits === false => "{$line->item()->name}: təsdiqlənmiş məhsuldan fərqlənir ({$line->misfit})",
            $clearance->lacksFor($line) => "{$line->item()->name}: sifarişçinin təsdiqi yoxdur",
            default => null,
        })->filter()->unique();
        if ($others->isNotEmpty()) {
            Notices::tell('misfit', "receipt:{$receipt->id}", $receipt->project, [...$receipt->project->inCharge(Role::Buyer), ...$receipt->project->inCharge(Role::Manager)], "{$receipt->title()}. {$others->implode('; ')}");
        }
    }

    /**
     * Whether so much has really come or a digit has slipped in, only the storekeeper knows.
     *
     * @return array<string, string> what is said about more than was ordered or is needed
     */
    private function excess(Receipt $receipt, Collection $lines): array
    {
        $received = Supply::received($lines->pluck('order_line_id')->filter()->all());
        $problems = [];
        foreach ($lines as $line) {
            if ($line->orderLine) {
                $left = BigDecimal::max(BigDecimal::of($line->orderLine->quantity)->minus($received[$line->order_line_id] ?? 0), 0);
                if ($left->isLessThan($line->quantity)) {
                    $problems["lines.{$line->id}.quantity"] = 'Sifarişdə '.qty($left)." {$line->item()->unit} qalıb, siz ".qty($line->quantity).' yazmısınız.';
                }
            }
        }
        $than = $problems ? 'Sifariş ediləndən' : 'Lazım olandan';
        $problems += $this->beyondTheEstimate($receipt, $lines);

        return $problems ? [...$problems, 'over' => "{$than} çox yazılıb. Miqdarı düzəldin və ya aşağıda təsdiq edin."] : [];
    }

    /**
     * What was ordered was compared with the estimate when it was asked for. What comes without an order is compared now, added up by material:
     * two lines may be right one by one and too much together.
     *
     * @return array<string, string> texts by the box of the last such line
     */
    private function beyondTheEstimate(Receipt $receipt, Collection $lines): array
    {
        $loose = $lines->whereNull('order_line_id')->keyBy(fn (ReceiptLine $line) => $line->ref());
        if ($loose->isEmpty()) {
            return [];
        }
        $needs = Supply::needs($receipt->project, $loose->map(fn (ReceiptLine $line) => $line->item())->values());
        $awaited = self::awaited($receipt, $loose->keys()->all());
        $sum = fn (Rows $rows, string $ref, string $what) => $rows->filter(fn (object $row) => Supply::ref($row) === $ref)->reduce(fn (BigDecimal $sum, object $row) => $sum->plus($row->$what), BigDecimal::zero());
        $problems = [];
        foreach ($loose as $line) {
            [$need, $unit] = [$needs[$line->ref()], $line->item()->unit];
            // What the orders of this supplier wait for is on its way no more: here it is.
            [$came, $ordered] = [$sum($lines, $line->ref(), 'quantity'), $sum($awaited, $line->ref(), 'left')];
            if ($need->toBuy() && $came->minus($ordered)->isGreaterThan(BigDecimal::max($need->toBuy(), 0))) {
                $onWay = $need->onWay->minus($ordered);
                $problems["lines.{$line->id}.quantity"] = 'Smeta üzrə daha '.qty(BigDecimal::max($need->toBuy()->plus($ordered), 0))." {$unit} lazımdır".($onWay->isPositive() ? ' ('.qty($onWay)." {$unit} yoldadır)" : '').', siz '.qty($came).' yazmısınız.';
            }
        }

        return $problems;
    }

    /**
     * Hands out, takes back, returns to the supplier or writes off.
     *
     * @param  array{owner: string, quantity: string, place?: string, for_site_id?: ?int, kept?: bool, request_line_id?: int, receipt_line_id?: int, given_by?: string, taken_by?: string, reason?: string, happened_on: string, form_key: string}  $data
     *                                                                                                                                                                                                                                 for_site_id: which building general material is for, null: nobody knows yet. kept: what is written off was kept for this building, or for the requests without one
     */
    public function move(Project $project, EstimateLine|ExtraMaterial $item, string $kind, array $data, User $user): StockMovement
    {
        return $project->exclusively(function () use ($project, $item, $kind, $data, $user) {
            if ($known = StockMovement::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            if ($kind === 'issue' && ! $item->refresh()->isApproved()) {
                throw ValidationException::withMessages(['quantity' => 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər verilmir.']);
            }
            [$from, $to] = self::ROUTES[$kind] ?? [$data['place'], null];
            $quantity = BigDecimal::of($data['quantity']);
            $kept = Kept::ofItem($item, $project->id);
            $this->mustHave($item, $kept->stock, $from, $data['owner'], $quantity);
            $source = $kind === 'supplier_return' ? $this->returnable($item, $project->id)->find($data['receipt_line_id']) : null;
            if ($kind === 'supplier_return' && (! $source || $quantity->isGreaterThan($source->left))) {
                throw ValidationException::withMessages(['quantity' => 'Bu qəbuldan ən çox '.qty($source?->left ?? 0)." {$item->unit} qaytarmaq olar."]);
            }
            [$isShared, $only] = [$project->shares($item), $project->onlySite()?->id];
            $site = $item->site->isGeneral() && in_array($kind, ['issue', 'return', 'write_off'], true) ? $only ?? $data['for_site_id'] ?? null : null;
            $places = match (true) {
                $from !== 'stock' => [],
                $kind === 'issue' => Reserves::forIssue($isShared, $site),
                $kind === 'write_off' && $isShared && ($data['kept'] ?? false) => Reserves::forLoss($site),
                default => Reserves::forLeaving($isShared, $source ? $this->reserves->arrived([$source->id])[$source->id] ?? [] : []),
            };
            if ($isShared) {
                $from === 'stock' ? $this->mustBeFree($project, $item, $kept, $places, $data['owner'], $quantity, $kind === 'issue' ? $site : false) : $this->mustHold($project, $item, $site, $data['owner'], $quantity);
            }
            $movement = new StockMovement([
                ...array_diff_key($data, ['place' => 0, 'kept' => 0, 'request_line_id' => 0]), 'for_site_id' => $from === 'stock' && $kind === 'write_off' ? null : $site, 'project_id' => $project->id, 'kind' => $kind, 'from_place' => $from, 'to_place' => $to,
                'unit_price' => $source?->price, 'user_id' => $user->id,
            ]);
            $movement->setItem($item)->save();
            $this->purchasing->cut($this->reserves->take($kept, $movement, $places, $data['request_line_id'] ?? null));
            Notices::handouts($project);
            journal(StockMovement::KINDS[$kind].": {$item->code()}, ".qty($quantity)." {$item->unit}".(($data['reason'] ?? null) ? ". Səbəb: {$data['reason']}" : ''), $project);
            if ($kind === 'supplier_return') {
                $this->remind($source->receipt);
            }
            self::watch($project, $movement);

            return $movement;
        }, warns: false);
    }

    /** What only goes from the store to the site or back is still there, and no work lacks more or less of it than before, see WorkMaterial. Where several buildings share it, it matters which of them has it. */
    private static function watch(Project $project, StockMovement $movement, ?PurchaseOrder $again = null): void
    {
        $comesOrGoes = $movement->from_place === null || $movement->to_place === null;
        if ($comesOrGoes || $project->shares($movement->item())) {
            Project::mustWarn();
        }
        if ($comesOrGoes) {
            Notices::surplus($project, again: $again ? [$again->id] : []);
        }
    }

    private function mustHave(EstimateLine|ExtraMaterial $item, ItemStock $stock, string $place, string $owner, BigDecimal $quantity): void
    {
        $here = $stock->at($place, $owner);
        if ($quantity->isGreaterThan($here)) {
            throw ValidationException::withMessages(['quantity' => ($place === 'stock' ? 'Anbarda' : 'Sahədə').' cəmi '.qty($here)." {$item->unit} var. Bundan çox yazmaq olmaz."]);
        }
    }

    /**
     * What is kept for one building is not given to another, and does not go away by itself.
     *
     * @param  int|false|null  $site  whom it is handed out for, null: nobody knows yet, false: it is not handed out
     */
    private function mustBeFree(Project $project, EstimateLine|ExtraMaterial $item, Kept $kept, array $places, string $owner, BigDecimal $quantity, int|false|null $site): void
    {
        $most = Reserves::most($kept, $places, $owner);
        if ($quantity->isGreaterThan($most)) {
            $for = $site ? $project->sites->firstWhere('id', $site)->purpose().' ən' : 'Ən';
            throw ValidationException::withMessages(['quantity' => "{$for} çox ".qty($most)." {$item->unit} ".($site === false ? 'yazmaq' : 'vermək').' olar. '.$kept->told($project, $owner)]);
        }
    }

    /** On the site too every building has its own part. */
    private function mustHold(Project $project, EstimateLine|ExtraMaterial $item, ?int $site, string $owner, BigDecimal $quantity): void
    {
        $here = Handed::ofItem($item, $project->id)->held($site, $owner);
        if ($quantity->isGreaterThan($here)) {
            throw ValidationException::withMessages(['quantity' => ($site ? $project->sites->firstWhere('id', $site)->purpose().' sahədə' : 'Sahədə binası bilinməyən').' cəmi '.qty($here)." {$item->unit} var. Bundan çox yazmaq olmaz."]);
        }
    }

    /** Receipts of the company's own material that something can still be returned from; "left" is how much. What was used up at once cannot be. */
    public function returnable(EstimateLine|ExtraMaterial $item, int $projectId)
    {
        $column = $item instanceof EstimateLine ? 'estimate_line_id' : 'extra_material_id';
        $left = [];
        foreach (StockMovement::where('project_id', $projectId)->where($column, $item->id)->where('owner', 'company')->whereIn('kind', ['receipt', 'supplier_return', 'use'])->whereNotNull('receipt_line_id')->get() as $movement) {
            $change = $movement->to_place !== null ? BigDecimal::of($movement->quantity) : BigDecimal::of($movement->quantity)->negated();
            $left[$movement->receipt_line_id] = ($left[$movement->receipt_line_id] ?? BigDecimal::zero())->plus($change);
        }
        $left = array_filter($left, fn (BigDecimal $quantity) => $quantity->isPositive());

        return ReceiptLine::with(['receipt.supplier', 'orderLine.order'])->whereKey(array_keys($left))->orderByDesc('id')->get()
            ->each(fn (ReceiptLine $line) => $line->left = $left[$line->id]);
    }

    /** Corrects a mistake by the opposite movement. The first one stays as it is. */
    public function reverse(StockMovement $movement, string $reason, User $user): void
    {
        // One half of it alone would leave the material in both buildings, or in none.
        if ($movement->transfer_id !== null) {
            throw ValidationException::withMessages(['reason' => 'Bu, binalar arası köçürmənin bir hissəsidir. Köçürməni öz səhifəsində bütövlükdə ləğv edin.']);
        }
        $project = Project::findOrFail($movement->project_id);
        $project->exclusively(function () use ($project, $movement, $reason, $user) {
            // Half of such a receipt would say that something was used up which has never come.
            if ($movement->reverses_id === null && in_array($movement->kind, ['receipt', 'use'], true) && $movement->reversal()->doesntExist() && $movement->receiptLine?->usesOfReceipt()->exists()) {
                throw ValidationException::withMessages(['reason' => 'Bu qəbulda dərhal istifadə olunan material var, ona görə onun hərəkətləri tək-tək geri alınmır. Qəbulu açın və bütövlükdə ləğv edin.']);
            }
            $this->turnBack($project, $movement->newCollection([$movement]), $reason, $user);
            $order = $movement->kind === 'receipt' ? $movement->receiptLine->orderLine?->order : null;
            if ($order) {
                $this->purchasing->received($order->newCollection([$order]));
            }
            $item = $movement->item();
            journal('Geri alındı ('.StockMovement::KINDS[$movement->kind]."): {$item->code()}, ".qty($movement->quantity)." {$item->unit}. Səbəb: {$reason}", $project);
            if (in_array($movement->kind, ['receipt', 'supplier_return'], true)) {
                $this->remind($movement->receiptLine->receipt);
                Notices::extrasChecked($project->id);
            }
            self::watch($project, $movement, $order);
        }, warns: false);
    }

    /**
     * What came from a supplier and what went back decides how much the company owes. Always in this order:
     * the project first, then the money, then the notifications, or two people would wait for each other for ever.
     */
    private function remind(Receipt $receipt): void
    {
        // What the customer has given is owed to nobody.
        if ($receipt->supplier_id) {
            Money::exclusively(fn () => Notices::payments($receipt->supplier_id));
        }
    }

    public function cancelReceipt(Receipt $receipt, string $reason, User $user): void
    {
        $receipt->project->exclusively(function () use ($receipt, $reason, $user) {
            // Its order may have been cancelled or received while this waited for the lock.
            $receipt->refresh();
            // Line by line, and what was used up at once comes back first: only then is there enough in the store for the goods to leave it.
            $movements = StockMovement::with(StockMovement::ITEM)->whereIn('receipt_line_id', $receipt->lines()->reorder()->select('id'))->whereIn('kind', ['receipt', 'use'])->whereNull('reverses_id')->whereDoesntHave('reversal')
                ->orderBy('receipt_line_id')->orderByRaw("case when kind = 'use' then 0 else 1 end")->orderBy('id')->get();
            if ($movements->isEmpty()) {
                throw ValidationException::withMessages(['reason' => 'Bu qəbul artıq ləğv edilib.']);
            }
            $this->turnBack($receipt->project, $movements, $reason, $user);
            $this->purchasing->received($orders = self::ordersOf($receipt));
            Notices::surplus($receipt->project, again: $orders->modelKeys());
            $this->remind($receipt);
            Notices::extrasChecked($receipt->project_id);
            Notices::settle("receipt:{$receipt->id}");
            journal("{$receipt->title()} ləğv edildi: {$reason}", $receipt->project);
        });
    }

    /** @param Collection<int, StockMovement> $movements of one project: all of them, or none if one cannot be turned back any more */
    public function turnBack(Project $project, Collection $movements, string $reason, User $user): void
    {
        $refuse = fn (string $text) => throw ValidationException::withMessages(['reason' => $text]);
        if ($movements->contains(fn (StockMovement $movement) => $movement->reverses_id !== null || $movement->kind === 'use' && ! $movement->isDirectUse()) || StockMovement::whereIn('reverses_id', $movements->modelKeys())->exists()) {
            $refuse('Bu əməliyyat artıq geri alınıb və ya geri alına bilməz.');
        }
        $returned = StockMovement::where('kind', 'supplier_return')->whereIn('receipt_line_id', $movements->where('kind', 'receipt')->pluck('receipt_line_id'))
            ->whereNull('reverses_id')->whereDoesntHave('reversal')->pluck('receipt_line_id')->all();
        $stock = Supply::amounts($project->id, $movements->map->ref()->all());
        [$kept, $rows, $cut] = [Kept::of($project->id, $stock), $this->reserves->rowsOf($movements), []];
        $arrived = $this->reserves->arrived($movements->where('kind', 'receipt')->pluck('receipt_line_id')->all());
        foreach ($movements as $movement) {
            $item = $movement->item();
            $isShared = $project->shares($item);
            if ($movement->kind === 'receipt' && in_array($movement->receipt_line_id, $returned, true)) {
                $refuse("{$item->code()}: bu qəbuldan təchizatçıya qaytarma var. Əvvəlcə onu geri alın.");
            }
            if ($movement->to_place !== null) {
                [$here, $for] = [$stock[$item->ref()]->at($movement->to_place, $movement->owner), ''];
                // What another building has on the site is not taken from it. What nobody has named a building for may be the very same goods.
                if ($movement->to_place === 'site' && $isShared) {
                    $handed = Handed::of($project->id, [$item->ref() => $stock[$item->ref()]])[$item->ref()];
                    $its = $handed->held(null, $movement->owner)->plus($movement->for_site_id ? $handed->held($movement->for_site_id, $movement->owner) : 0);
                    // It may have used up what was meant for another one before. What it got after that and nobody has touched is there all the same.
                    $here = BigDecimal::max($its, BigDecimal::min($here, BigDecimal::of($movement->quantity)->minus($this->takenSince($movement))));
                    $for = $movement->for_site_id ? $project->sites->firstWhere('id', $movement->for_site_id)->purpose().' ' : '';
                }
                if (BigDecimal::of($movement->quantity)->isGreaterThan($here)) {
                    // What was used up at once has come back a moment ago and only here: nobody would find it in the store.
                    $here = $movements->where('kind', 'use')->where('receipt_line_id', $movement->receipt_line_id)->reduce(fn (BigDecimal $left, StockMovement $use) => $left->minus($use->quantity), $here);
                    $refuse("{$item->code()}: {$for}".($movement->to_place === 'stock' ? 'anbarda' : 'sahədə').' cəmi '.qty($here)." {$item->unit} qalıb. Əvvəlcə sonrakı əməliyyatları geri alın.");
                }
            }
            $places = $movement->to_place === 'stock' ? Reserves::forLeaving($isShared, $movement->kind === 'receipt' ? $arrived[$movement->receipt_line_id] ?? [] : []) : [];
            if ($places && $isShared && BigDecimal::of($movement->quantity)->isGreaterThan($most = Reserves::most($kept[$item->ref()], $places, $movement->owner))) {
                $refuse("{$item->code()}: anbardan ən çox ".qty($most)." {$item->unit} götürmək olar. {$kept[$item->ref()]->told($project, $movement->owner)} Əvvəlcə rezervi azaldın.");
            }
            $back = $this->oppose($movement, $reason, $user);
            $places ? $cut[] = $this->reserves->take($kept[$item->ref()], $back, $places) : $this->reserves->giveBack($kept[$item->ref()], $rows[$movement->id] ?? collect(), $back);
            // The next one may be of the same material.
            $stock[$item->ref()]->move($back);
        }
        $asked = MaterialRequestLine::findMany([...$rows->flatten()->pluck('request_line_id'), ...array_merge(...array_map(array_keys(...), array_values($arrived)))]);
        $this->reserves->trim($asked, $asked->isEmpty() ? [] : $this->purchasing->provided($asked->modelKeys()));
        $this->purchasing->cut(array_merge(...$cut));
        Notices::handouts($project);
    }

    /** What was used up on the site, returned from there or written off after this handout, and still counts. */
    private function takenSince(StockMovement $issue): BigDecimal
    {
        return decimal(StockMovement::where($issue->only(['project_id', 'estimate_line_id', 'extra_material_id', 'owner']))->where('id', '>', $issue->id)
            ->where('from_place', 'site')->where('kind', '!=', 'issue')->whereNull('reverses_id')->whereDoesntHave('reversal')->sum('quantity'));
    }

    private function oppose(StockMovement $movement, string $reason, User $user): StockMovement
    {
        $back = new StockMovement([
            ...$movement->only(['project_id', 'owner', 'kind', 'quantity', 'unit_price', 'receipt_line_id', 'report_material_id', 'for_site_id', 'transfer_id']),
            'from_place' => $movement->to_place, 'to_place' => $movement->from_place, 'reverses_id' => $movement->id,
            'user_id' => $user->id, 'reason' => mb_substr($reason, 0, 300), 'happened_on' => today(),
        ]);
        $back->setItem($movement->item())->save();

        return $back;
    }

    /** What an approved daily report says was used up leaves the site. Every shortage is named at once. */
    public function spend(DailyReport $report, User $user): void
    {
        $lines = $report->materials()->with(ReportMaterial::ITEM)->get();
        $stock = Supply::amounts($report->project_id, $lines->map->ref()->all());
        [$problems, $direct] = [[], null];
        foreach ($lines as $line) {
            $here = ($stock[$line->ref()] ?? new ItemStock)->at('site', $line->owner);
            if ($here->isLessThan($line->quantity)) {
                $item = $line->item();
                // Perhaps it never went through the store and the foreman has written it once more.
                $direct ??= DirectUse::in($report);
                $problems[] = "{$item->code()} {$item->name}: sahədə cəmi ".qty($here)." {$item->unit} var, hesabatda ".qty($line->quantity).' yazılıb.'.DirectUse::already($direct, $item);
            }
        }
        if ($problems) {
            throw ValidationException::withMessages(['materials' => $problems]);
        }
        foreach ($lines as $line) {
            $movement = new StockMovement([
                'project_id' => $report->project_id, 'owner' => $line->owner, 'kind' => 'use', 'from_place' => 'site', 'quantity' => $line->quantity, 'for_site_id' => $line->item()->site->isGeneral() ? $report->site_id : null,
                'report_material_id' => $line->id, 'user_id' => $user->id, 'given_by' => $report->user->full_name, 'happened_on' => $report->work_date,
            ]);
            $movement->setItem($line->item())->save();
        }
    }

    /** The correction of a report first gives back to the site what the report took. */
    public function unspend(DailyReport $report, string $reason, User $user): void
    {
        $movements = StockMovement::with(StockMovement::ITEM)->whereIn('report_material_id', $report->materials()->reorder()->select('id'))
            ->whereNull('reverses_id')->whereDoesntHave('reversal')->get();
        foreach ($movements as $movement) {
            $this->oppose($movement, $reason, $user);
        }
    }
}
