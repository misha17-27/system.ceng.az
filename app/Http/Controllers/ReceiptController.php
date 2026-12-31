<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Models\Approval;
use App\Models\Attachment;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Support\Approval\Clearance;
use App\Support\Estimate\Estimates;
use App\Support\Money\Coverage;
use App\Support\Notices;
use App\Support\Supply\DirectUse;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use App\Support\Supply\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReceiptController extends Controller
{
    use PicksItems;

    private const FILE_TEXTS = ['photo.required' => 'Fayl seçin.', 'photo.max' => 'Fayl 10 MB-dan böyükdür.', 'photo.uploaded' => 'Fayl yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.'];

    private const GONE = 'Bu sətir artıq qəbulda yoxdur.';

    public function __construct(private Warehouse $warehouse) {}

    private function find(Request $request, int $id, bool $draft = false): Receipt
    {
        $found = Receipt::visibleTo($request->user())->with(['project', 'supplier', 'order'])->findOrFail($id);
        if ($draft) {
            abort_unless($found->user_id === $request->user()->id, 404);
            $this->mustBeOpen($found->project);
        }

        return $found;
    }

    /** First what has arrived, then the waybill. */
    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $open = PurchaseOrder::with('supplier')->withMaterials()->where('project_id', $id)->whereIn('status', PurchaseOrder::OPEN)->orderByDesc('id')->get();
        $order = $open->firstWhere('id', (int) $this->word($request, 'sifaris'));
        $source = $this->word($request, 'menbe');
        if (! $order && ! isset(Receipt::SOURCES[$source])) {
            return view('receipts.choose', ['project' => $project, 'orders' => $open]);
        }

        return view('receipts.create', ['project' => $project, 'order' => $order, 'source' => $order ? 'company' : $source, 'suppliers' => Supplier::orderBy('name')->pluck('name', 'id')]);
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $order = $request->filled('order_id') ? PurchaseOrder::where('project_id', $id)->whereNotNull('ordered_at')->findOrFail($request->integer('order_id')) : null;
        if ($order && ! $order->isOpen()) {
            return redirect()->route('receipts.create', $id)->with('warning', "Sifariş № {$order->number} artıq bağlanıb. Material yenə də gəlibsə, onu sifarişsiz qəbul edin.");
        }
        $data = $request->validate([
            'source' => ['required', Rule::in($order ? ['company'] : array_keys(Receipt::SOURCES))],
            'supplier_id' => $order || $request->input('source') !== 'company' ? 'exclude' : 'required|integer|exists:suppliers,id',
            'waybill_number' => 'nullable|string|max:60',
            'received_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'photo' => Attachment::RULES,
            'form_key' => 'required|uuid',
        ], self::FILE_TEXTS);
        unset($data['photo']);
        if ($order) {
            $data['supplier_id'] = $order->supplier_id;
        }
        $receipt = $this->warehouse->startReceipt($project, $order, $request->user(), $data, $request->file('photo'));

        return redirect()->route('receipts.show', $receipt->id)->with($receipt->posted_at ? ['warning' => Receipt::FIXED] : []);
    }

    public function show(Request $request, int $id)
    {
        $receipt = $this->find($request, $id)->load(['user', 'attachments', 'lines.orderLine.approval', 'lines.orderLine.order', 'lines.approval.options', 'lines.movement.reversal', 'lines.uses.site', ...array_map(fn ($name) => "lines.{$name}", ReceiptLine::ITEM)]);
        Notices::seen($request->user(), "receipt:{$id}");
        if ($receipt->posted_at) {
            $agreed = $receipt->lines->whereNotNull('price')->mapWithKeys(fn (ReceiptLine $line) => [$line->id => decimal($line->price)])->all();
            $prices = $request->user()->seesCosts() ? Coverage::prices($receipt->project_id, $receipt->lines->map->ref()->unique()->values()->all(), $agreed) : [];

            return view('receipts.show', ['receipt' => $receipt, 'project' => $receipt->project, 'prices' => array_map(fn (BigDecimal $price) => $price->toScale(4, RoundingMode::HalfUp), $prices)]);
        }

        $clearance = Clearance::in($receipt->project, $receipt->source === 'company' ? $receipt->lines->map(fn (ReceiptLine $line) => $line->item()) : []);
        $agreed = $receipt->lines->mapWithKeys(fn (ReceiptLine $line) => [$line->id => $clearance->ofReceipt($line)])->filter();
        // Several lines may be about one agreement, and each of them has its own copy of it.
        Collection::make($agreed->values())->loadMissing('options.attachments');

        return view('receipts.draft', [
            'receipt' => $receipt, 'project' => $receipt->project, 'received' => Supply::received($receipt->lines->pluck('order_line_id')->filter()->all()),
            'agreed' => $agreed, 'clearance' => $clearance,
        ]);
    }

    public function pickLine(Request $request, int $id)
    {
        $receipt = $this->find($request, $id, draft: true);
        if ($receipt->posted_at) {
            return redirect()->route('receipts.show', $id)->with('warning', Receipt::FIXED);
        }

        $ref = $this->word($request, 'movqe');
        $item = $ref === '' ? null : Items::find($receipt->project, $ref, $request->user());

        return $this->pick($request, $receipt->project, [
            'title' => 'Material əlavə et', 'back' => route('receipts.show', $id), 'backText' => $receipt->title(), 'fields' => 'receipts.fields', 'also' => Items::leftBehind($receipt->project),
            'priced' => $this->entersPrice($request, $receipt), 'need' => $item ? Supply::needs($receipt->project, [$item])[$item->ref()] : null, 'atFirst' => Estimates::atFirst($item),
        ]);
    }

    /** A price is typed only by someone allowed to see prices, and only when no order has set it. */
    private function entersPrice(Request $request, Receipt $receipt): bool
    {
        return $receipt->source === 'company' && $request->user()->seesCosts();
    }

    public function addLine(Request $request, int $id)
    {
        $receipt = $this->find($request, $id, draft: true);
        [$item, $data] = $this->chosen($request, $receipt->project, ['quantity' => ['required', new Amount], 'price' => ['nullable', new Amount(allowZero: true)], 'form_key' => 'required|uuid']);
        $price = $this->entersPrice($request, $receipt) && isset($data['price']) ? (string) Amount::parse($data['price']) : null;
        $added = $this->warehouse->addLine($receipt, $request->user(), $item, ['quantity' => (string) Amount::parse($data['quantity']), 'price' => $price, 'form_key' => $data['form_key']]);

        return redirect()->route('receipts.show', $id)->with(...$added ? ['success', 'Material əlavə edildi.'] : ['warning', 'Bu material artıq əlavə edilib, təkrar yazılmadı. Miqdarı aşağıda düzəltmək olar.']);
    }

    /** What of a line was used up the moment it came, and in which building. */
    public function uses(Request $request, int $id, int $line)
    {
        $receipt = $this->find($request, $id, draft: true);
        $found = $receipt->lines()->with([...ReceiptLine::ITEM, 'uses'])->find($line);
        $back = redirect()->route('receipts.show', $id);

        return match (true) {
            $receipt->posted_at !== null => $back->with('warning', Receipt::FIXED),
            $found === null => $back->with('warning', self::GONE),
            ! $found->item()->isApproved() => $back->with('warning', DirectUse::UNAPPROVED),
            BigDecimal::of($found->quantity)->isZero() => $back->withErrors(["lines.{$line}.quantity" => 'Əvvəlcə gələn miqdarı yazın.']),
            default => view('receipts.uses', ['receipt' => $receipt, 'line' => $found, 'sites' => $sites = DirectUse::sites($receipt->project, $found->item()), 'used' => match (true) {
                // Somebody has ticked all of it already and only has to say how much less it was.
                $found->used_up && $sites->count() === 1 => [$sites[0]->id => $found->quantity],
                default => $found->uses->pluck('quantity', 'site_id'),
            }]),
        };
    }

    public function saveUses(Request $request, int $id, int $line)
    {
        $receipt = $this->find($request, $id, draft: true);
        $found = $receipt->lines()->with(ReceiptLine::ITEM)->find($line);
        if (! $found) {
            return redirect()->route('receipts.show', $id)->with('warning', self::GONE);
        }
        [$typed, $wanted, $problems] = [$request->input('rows'), [], []];
        foreach (DirectUse::sites($receipt->project, $found->item()) as $site) {
            $quantity = is_array($typed) && is_string($typed[$site->id] ?? null) ? trim($typed[$site->id]) : '';
            $problems["rows.{$site->id}"] = $quantity === '' ? null : (new Amount(allowZero: true))->problem($quantity);
            $wanted[$site->id] = $quantity === '' ? BigDecimal::zero() : Amount::parse($quantity);
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }
        $this->warehouse->saveUses($receipt, $found, $wanted);

        return redirect()->route('receipts.show', $id)->with('success', $found->uses()->exists() ? 'Dərhal istifadə yadda saxlanıldı.' : 'Dərhal istifadə yazılmayıb. Gələn material anbara yazılacaq.');
    }

    /** One form, several buttons: whatever is pressed, the typed quantities are kept. */
    public function save(Request $request, int $id)
    {
        $receipt = $this->find($request, $id, draft: true);
        $action = $request->string('action')->toString();
        $values = $this->values($request, $receipt, whole: $action === 'post');
        if ($action !== 'post') {
            $this->warehouse->saveDraft($receipt, $values);
            if (preg_match('/^(remove|uses)-(\d{1,15})$/', $action, $found) && $line = $receipt->lines()->find((int) $found[2])) {
                if ($found[1] === 'uses') {
                    return redirect()->route('receipts.uses', [$id, $line->id]);
                }
                $this->warehouse->removeLine($receipt, $line);
            }

            return redirect()->route($action === 'add' ? 'receipts.line' : 'receipts.show', $id);
        }
        $posted = $this->warehouse->post($receipt, $request->user(), $values, $request->boolean('confirm_over'), $request->boolean('confirm_unagreed'));

        return redirect()->route('receipts.show', $id)->with(...$posted
            ? ['success', self::said($receipt)]
            : ['warning', 'Bu qəbul əvvəl təsdiqlənib, təkrar yazılmadı. Miqdar səhvdirsə, qəbulu ləğv edin və yenisini yaradın.']);
    }

    /** Where the goods are now. */
    private static function said(Receipt $receipt): string
    {
        $lines = $receipt->lines()->with('uses')->get();

        return 'Qəbul təsdiqləndi. '.match (true) {
            $lines->every(fn (ReceiptLine $line) => $line->uses->isEmpty()) => 'Material anbardadır.',
            $lines->every(fn (ReceiptLine $line) => $line->usedAtOnce()->isEqualTo($line->quantity)) => 'Material dərhal istifadə olunub, anbara yazılmayıb.',
            default => 'Dərhal istifadə olunan çıxılıb, qalan material anbardadır.',
        };
    }

    private function values(Request $request, Receipt $receipt, bool $whole): array
    {
        $input = $request->input('lines');
        $values = $problems = [];
        // Which agreement stood beside the answer when it was given.
        $said = collect(is_array($input) ? $input : [])->map(fn ($typed) => is_array($typed) && is_string($typed['agreed'] ?? null) && ctype_digit($typed['agreed']) ? (int) $typed['agreed'] : null)->filter();
        $agreed = $said->isEmpty() ? $said : Approval::where('project_id', $receipt->project_id)->whereIntegerInRaw('id', $said->unique())->pluck('id', 'id');
        foreach ($receipt->lines()->get() as $line) {
            $typed = is_array($input) ? ($input[$line->id] ?? null) : null;
            if (! is_array($typed)) {
                // This form has never shown the line, so it says nothing about it.
                if ($whole) {
                    throw ValidationException::withMessages(['lines' => 'Bu qəbula başqa pəncərədə material əlavə edilib. Siyahını yoxlayın və yenidən təsdiqləyin.']);
                }

                continue;
            }
            // An empty box means nothing of this has arrived.
            $quantity = is_string($typed['quantity'] ?? null) && trim($typed['quantity']) !== '' ? $typed['quantity'] : '0';
            $problems["lines.{$line->id}.quantity"] = (new Amount(allowZero: true))->problem($quantity);
            $values[$line->id] = ['quantity' => (string) Amount::parse($quantity), 'uses' => is_string($typed['uses'] ?? null) ? $typed['uses'] : ''];
            if (array_key_exists('used_up', $typed)) {
                $values[$line->id]['used_up'] = $typed['used_up'] === '1';
            }
            // Asked only about what the customer has agreed to.
            if (array_key_exists('fits', $typed)) {
                $fits = ['1' => true, '0' => false][is_string($typed['fits']) ? $typed['fits'] : ''] ?? null;
                $misfit = $fits === false && is_string($typed['misfit'] ?? null) ? trim($typed['misfit']) : null;
                $problems["lines.{$line->id}.misfit"] = mb_strlen((string) $misfit) > 300 ? 'Ən çox 300 simvol ola bilər.' : null;
                $values[$line->id] += ['fits' => $fits, 'misfit' => $misfit, 'approval_id' => $agreed[$said[$line->id] ?? 0] ?? null];
            }
            if ($line->order_line_id === null && $this->entersPrice($request, $receipt) && array_key_exists('price', $typed)) {
                $price = is_string($typed['price']) && trim($typed['price']) !== '' ? $typed['price'] : null;
                $problems["lines.{$line->id}.price"] = $price === null ? null : (new Amount(allowZero: true))->problem($price);
                $values[$line->id]['price'] = $price === null ? null : (string) Amount::parse($price);
            }
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }

        return $values;
    }

    public function destroy(Request $request, int $id, int $receipt)
    {
        $this->openProject($request, $id);
        // A second press finds nothing, and that is just what was asked for.
        if (Receipt::where('project_id', $id)->whereKey($receipt)->exists()) {
            $this->warehouse->dropDraft($this->find($request, $receipt, draft: true));
        }

        return redirect()->route('stock', $id)->with('success', 'Qaralama silindi.');
    }

    public function attach(Request $request, int $id)
    {
        $receipt = $this->find($request, $id);
        $this->mustBeOpen($receipt->project);
        $request->validate(['photo' => ['required', ...array_diff(Attachment::RULES, ['nullable'])]], self::FILE_TEXTS);
        $this->warehouse->attach($receipt, $request->file('photo'), $request->user());

        return redirect()->route('receipts.show', $id)->with('success', 'Fayl əlavə edildi.');
    }

    public function cancel(Request $request, int $id)
    {
        $receipt = $this->find($request, $id);
        $this->mustBeOpen($receipt->project);
        $reason = $this->reason($request, 'cancel');
        $this->inBag('cancel', fn () => $this->warehouse->cancelReceipt($receipt, $reason, $request->user()));
        $wasUsed = $receipt->lines()->whereHas('uses')->exists();

        return redirect()->route('receipts.show', $id)->with('success', 'Qəbul ləğv edildi. '.($wasUsed ? 'Dərhal istifadə də geri alındı.' : 'Material anbardan çıxarıldı.'));
    }
}
