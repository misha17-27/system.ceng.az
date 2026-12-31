<?php

namespace App\Http\Controllers;

use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Support\Approval\Clearance;
use App\Support\Notices;
use App\Support\Schedule\Warnings;
use App\Support\Supply\ExtraRecord;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Purchasing;
use App\Support\Supply\Supply;
use App\Support\Supply\Surplus;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    /** How many undecided lines the page shows at a time: each one is a form of its own. */
    private const UNDECIDED = 200;

    public function __construct(private Purchasing $purchasing) {}

    public function index(Request $request)
    {
        $decides = $request->user()->editsPurchases();
        $isNew = fn (MaterialRequestLine $line) => $line->stock_quantity === null;
        [$new, $decided] = $decides ? $this->purchasing->asked($request->user())->with(['extraMaterial.parent.site', 'extraMaterial.user', 'request.project.sites'])->where(fn (Builder $query) => $query->whereNull('stock_quantity')->orWhere('status', '!=', 'done'))->get()->partition($isNew) : [collect(), collect()];
        // The schedule of a project says what is first, so it is counted once for both lists.
        [$undecided, $toBuy] = $this->purchasing->inOrder($new->concat($this->purchasing->toOrder($decided)->filter(fn ($line) => $line->left->isPositive())))->partition($isNew);
        $waiting = $undecided->take(self::UNDECIDED);

        return view('purchases.index', [
            'clearance' => Clearance::ofRequests($toBuy), 'waiting' => $this->inStore($waiting),
            'undecided' => $undecided->count(), 'records' => ExtraRecord::of($waiting->pluck('extraMaterial')->filter()->unique('id'), $request->user()),
            'toBuy' => $toBuy->groupBy('request.project_id'),
            'orders' => PurchaseOrder::with(['project', 'supplier', 'lines'])->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))
                ->when(! $decides, fn (Builder $query) => $query->whereNotNull('ordered_at'))->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()->fragment('sifarisler'),
        ]);
    }

    /**
     * What lies in the store for each of these lines: "part" and "here", and where there is nothing "alike", the same material under other codes, see ChangeLine::alike().
     * Whoever asks for no more than has to be bought has been told of that already: it is needed as well. "isThere" means that it is enough for the whole line.
     */
    private function inStore(Collection $lines): Collection
    {
        $alike = ChangeLine::alike($projects = $lines->pluck('request.project_id')->unique()->all());
        $kept = Kept::of($projects, Supply::amounts($projects, $lines->flatMap(fn (MaterialRequestLine $line) => [$line->ref(), ...$alike[$line->ref()] ?? []])->unique()->values()->all()));
        foreach ($lines as $line) {
            $line->part = $kept[$line->ref()] ?? new Kept(new ItemStock);
            $line->here = $line->part->forRequest($line->building());
            $others = $line->here->isPositive() || blank($line->excess_reason) ? [] : array_intersect_key($kept, array_flip($alike[$line->ref()] ?? []));
            $line->alike = array_filter(array_map(fn (Kept $other) => $other->forRequest($line->building()), $others), fn (BigDecimal $quantity) => $quantity->isPositive());
            $line->isThere = $line->alike && BigDecimal::sum(...array_values($line->alike))->isGreaterThanOrEqualTo($line->quantity);
        }
        if ($refs = array_keys(array_replace([], ...$lines->pluck('alike')))) {
            [$extras, $known] = collect($refs)->partition(fn (int|string $ref) => str_starts_with((string) $ref, 'e'));
            $codes = EstimateLine::with('site')->findMany($known)->toBase()->concat(ExtraMaterial::with('site')->findMany($extras->map(fn (string $ref) => (int) substr($ref, 1))))->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => $item->code()]);
            $lines->each(fn (MaterialRequestLine $line) => $line->alike = collect($line->alike)->mapWithKeys(fn (BigDecimal $quantity, int|string $ref) => [$codes[$ref] => $quantity])->all());
        }

        return $lines;
    }

    public function decide(Request $request, int $line)
    {
        $found = $this->purchaseLine($request, $line);
        $bag = "line{$line}";
        $undo = $request->input('stock') === null && $request->boolean('undo');
        $this->inBag($bag, fn () => $this->purchasing->decide($found, $undo ? null : Amount::parse($request->validate(['stock' => ['required', new Amount(allowZero: true)]])['stock'])));

        return $undo
            ? redirect()->route('requests.show', $found->request_id)->with('success', 'Qərar geri götürüldü.')
            : redirect()->route('purchases')->with('success', 'Qərar saxlanıldı.');
    }

    private function purchaseLine(Request $request, int $id): MaterialRequestLine
    {
        $found = MaterialRequestLine::with(['request.project', ...MaterialRequestLine::ITEM])
            ->whereHas('request', fn (Builder $query) => $query->where('status', '!=', 'draft')->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id')))->findOrFail($id);
        $this->mustBeOpen($found->request->project);

        return $found;
    }

    /** An order that was never placed, thrown away or not, is only for those who buy. */
    private function order(Request $request, int $id): PurchaseOrder
    {
        return PurchaseOrder::with(['project', 'supplier', 'user', 'lines'])->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))
            ->when(! $request->user()->editsPurchases(), fn (Builder $query) => $query->whereNotNull('ordered_at'))->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $order = $this->order($request, $id);
        Notices::seen($request->user(), "order:{$id}");
        if ($order->status === 'draft' && ! $order->project->isClosed()) {
            return $this->form($request, $order->project, $order);
        }
        $order->load(['lines.approval.options', 'lines.requestLine.request', ...array_map(fn ($name) => "lines.requestLine.{$name}", MaterialRequestLine::ITEM)]);
        [$warning, $surplus] = $order->isOpen() && ! $order->project->isClosed() ? [Warnings::ofOrder($order), Surplus::in($order)] : [null, null];

        return view('purchases.show', ['order' => $order, 'surplus' => $surplus, 'receipts' => $order->receipts()->get(), 'clearance' => $order->isOpen() ? Clearance::ofRequests($order->lines->pluck('requestLine')->toBase()) : null, 'received' => Supply::received($order->lines->pluck('id')->all()), 'warning' => $warning?->isProblem ? $warning : null, 'version' => self::version($order->withoutRelations())]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        if (Supplier::doesntExist()) {
            return redirect()->route('suppliers.create')->with('warning', 'Əvvəlcə təchizatçını əlavə edin.');
        }

        return $this->form($request, $project, null);
    }

    private function form(Request $request, Project $project, ?PurchaseOrder $order)
    {
        $inOrder = $order?->lines->keyBy('request_line_id') ?? collect();
        // Of what is done nothing is left to buy.
        $asked = $this->purchasing->asked($request->user())->whereNotNull('stock_quantity')->whereRelation('request', 'project_id', $project->id)->where(fn (Builder $query) => $query->where('status', '!=', 'done')->orWhereIn('id', $inOrder->keys()));
        $lines = $this->purchasing->stillNeeded($project, $this->purchasing->toOrder($asked->orderBy('needed_on')->orderBy('id')->get(), $order?->id)
            ->filter(fn ($line) => $line->left->isPositive() || $inOrder->has($line->id))->values());

        $clearance = Clearance::ofRequests($lines->toBase());

        return view('purchases.form', [
            'clearance' => $clearance, 'use' => $clearance->left($project), 'project' => $project, 'order' => $order ?? new PurchaseOrder, 'lines' => $lines, 'inOrder' => $inOrder,
            'suppliers' => Supplier::orderBy('name')->pluck('name', 'id'), 'version' => $order ? self::version($order) : null,
        ]);
    }

    public function store(Request $request, int $id)
    {
        return $this->save($request, $this->openProject($request, $id), null);
    }

    public function update(Request $request, int $id)
    {
        $order = $this->order($request, $id);
        $this->mustBeOpen($order->project);
        if ($order->status !== 'draft') {
            return redirect()->route('orders.show', $id)->with('warning', PurchaseOrder::FIXED);
        }

        return $this->save($request, $order->project, $order);
    }

    private function save(Request $request, Project $project, ?PurchaseOrder $order)
    {
        $head = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'expected_on' => 'nullable|'.self::DAY,
            'delivery_cost' => ['nullable', new Amount(allowZero: true, scale: 2)],
            'terms' => 'nullable|string|max:300',
            'form_key' => 'required|uuid',
            'lines' => 'array',
        ]);
        unset($head['lines']);
        $head['delivery_cost'] = isset($head['delivery_cost']) ? (string) Amount::parse($head['delivery_cost']) : null;
        $lines = $this->orderLines($request->input('lines', []), $order);
        if ($order) {
            unset($head['form_key']);
        }
        $place = $request->input('action') === 'place';
        $saved = $this->purchasing->saveOrder($project, $order, $request->user(), $head, $lines, $place, fn () => $this->guardVersion($request, $order));

        if ($saved->objections) {
            return redirect()->route('orders.show', $saved->id)->withErrors($saved->objections)->withInput($request->except('version'))->with('warning', 'Sifariş hələ verilməyib, qaralama kimi saxlanıldı. Sifarişçinin təsdiqinə baxın: səbəb materialların altında yazılıb.');
        }

        return redirect()->route('orders.show', $saved->id)->with(...match (true) {
            // "Back" and once more: the first one is kept, and whatever was typed now is not in it.
            ! $order && ! $saved->wasRecentlyCreated => ['warning', $saved->status === 'draft'
                ? 'Bu sifariş artıq qaralama kimi saxlanılıb, təkrar yazılmadı. Miqdarı və qiyməti burada düzəldin.'
                : 'Bu sifariş artıq verilib, təkrar yazılmadı.'],
            $place => ['success', 'Təchizatçıya sifariş verildi.'],
            default => ['success', 'Qaralama saxlanıldı.'],
        });
    }

    /** Only the ticked lines count. A price in another one says that its tick was forgotten. */
    private function orderLines(array $input, ?PurchaseOrder $order): array
    {
        $lines = $problems = [];
        $saved = $order?->lines->keyBy('request_line_id');
        foreach ($input as $id => $line) {
            if (! is_int($id) || ! is_array($line)) {
                continue;
            }
            $price = is_string($line['price'] ?? null) && trim($line['price']) !== '' ? $line['price'] : null;
            if (empty($line['on'])) {
                // A line that is taken out of a draft still has the price that it was saved with.
                if ($price !== null && $price !== box($saved?->get($id)?->price)) {
                    $problems["lines.{$id}.price"] = 'Qiymət yazmısınız, amma materialı seçməmisiniz. Onu seçin və ya qiyməti silin.';
                }

                continue;
            }
            $problems["lines.{$id}.quantity"] = (new Amount)->problem($line['quantity'] ?? null);
            $problems["lines.{$id}.price"] = $price === null ? null : (new Amount(allowZero: true))->problem($price);
            $reason = is_string($line['excess_reason'] ?? null) ? trim(mb_substr($line['excess_reason'], 0, 300)) : null;
            $lines[$id] = ['quantity' => (string) Amount::parse($line['quantity'] ?? null), 'price' => $price === null ? null : (string) Amount::parse($price), 'excess_reason' => $reason ?: null, 'former' => ! empty($line['former']), 'agreed' => is_string($line['agreed'] ?? null) && ctype_digit($line['agreed']) ? (int) $line['agreed'] : null];
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }
        if (! $lines) {
            throw ValidationException::withMessages(['lines' => 'Ən azı bir material seçin.']);
        }

        return $lines;
    }

    /** Whoever is late names another day. */
    public function expect(Request $request, int $id)
    {
        $order = $this->order($request, $id);
        $this->mustBeOpen($order->project);
        $day = $request->validate(['expected_on' => 'required|'.self::DAY.'|after_or_equal:today'], ['expected_on.after_or_equal' => 'Bu tarix keçib. Bugünkü və ya sonrakı tarixi seçin.'])['expected_on'];
        $this->purchasing->expect($order, $day, fn () => $this->guardVersion($request, $order->withoutRelations()));

        return redirect()->route('orders.show', $id)->with('success', 'Yeni gəlmə tarixi saxlanıldı.');
    }

    public function cancel(Request $request, int $id)
    {
        $order = $this->order($request, $id);
        $this->mustBeOpen($order->project);
        $reason = $this->reason($request, 'cancel');
        $this->inBag('cancel', fn () => $this->purchasing->cancelOrder($order, $reason));

        return redirect()->route('orders.show', $id)->with('success', 'Sifariş ləğv edildi.');
    }
}
