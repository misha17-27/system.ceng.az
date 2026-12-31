<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Attachment;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Support\Labour\Mounting;
use App\Support\Money\Billing;
use App\Support\Money\Debts;
use App\Support\Money\InvoiceRows;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    use PicksItems, TakesFiles;

    /** Address => name in the filter */
    public const FILTERS = ['' => 'Bütün invoyslar', 'borc' => 'Ödənilməyib', 'gecikir' => 'Vaxtı keçib'];

    public function __construct(private Billing $billing) {}

    public function index(Request $request)
    {
        [$query, $state] = [$this->word($request, 'q'), $this->word($request, 'hal')];
        $rows = new InvoiceRows($request->user());
        $list = $rows->query()->with('supplier');
        // Whether an invoice is paid follows from all the payments, so then the debts of everybody are counted, and otherwise only those of the suppliers on the page.
        $debts = in_array($state, ['borc', 'gecikir'], true) ? $rows->debts() : null;
        if ($debts !== null) {
            $list->whereIntegerInRaw('invoices.id', InvoiceRows::owed($debts))->when($state === 'gecikir', fn (Builder $query) => $query->where('due_on', '<', today()->format('Y-m-d')));
        }
        foreach (array_filter(explode(' ', Text::fold($query))) as $word) {
            $list->where(fn (Builder $query) => $rows->orOfProject($rows->orHas($query, $word), $word));
        }
        $page = $list->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString();

        return view('invoices.index', ['invoices' => $page->setCollection($rows->of($page->getCollection(), $debts)), 'query' => $query, 'chosen' => $state]);
    }

    private function find(Request $request, int $id): Invoice
    {
        return Invoice::visibleTo($request->user())->with('supplier')->findOrFail($id);
    }

    /** Nobody but the author sees a draft, so it is their own. */
    private function draft(Request $request, int $id): Invoice
    {
        $invoice = $this->find($request, $id);
        if (! $invoice->isDraft()) {
            throw new HttpResponseException(redirect()->route('invoices.show', $id)->with('warning', Invoice::FIXED));
        }

        return $invoice;
    }

    public function create(Request $request)
    {
        return $this->form(new Invoice(['supplier_id' => (int) $this->word($request, 'techizatci') ?: null]));
    }

    public function edit(Request $request, int $id)
    {
        return $this->form($this->draft($request, $id));
    }

    private function form(Invoice $invoice)
    {
        return view('invoices.form', ['invoice' => $invoice, 'suppliers' => Supplier::orderBy('name')->pluck('name', 'id')]);
    }

    private function head(Request $request, bool $new): array
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'number' => 'required|string|max:60',
            'dated_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'due_on' => 'nullable|'.self::DAY.'|after_or_equal:dated_on',
            'total' => ['required', new Amount(scale: 2)],
            'discount' => ['nullable', new Amount(allowZero: true, scale: 2)],
            'delivery' => ['nullable', new Amount(allowZero: true, scale: 2)],
            'file' => [$new ? 'required' : 'nullable', ...array_diff(Attachment::RULES, ['nullable'])],
            'form_key' => $new ? 'required|uuid' : 'exclude',
        ], [
            'due_on.after_or_equal' => 'Son ödəniş tarixi invoysun tarixindən əvvəl ola bilməz.', 'file.required' => 'İnvoysun fotosunu və ya PDF faylını seçin.',
            'file.max' => 'Fayl 10 MB-dan böyükdür.', 'file.uploaded' => 'Fayl yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.',
        ]);
        foreach (['total', 'discount', 'delivery'] as $key) {
            $data[$key] = (string) Amount::parse($data[$key] ?? '0');
        }
        $days = Supplier::findOrFail($data['supplier_id'])->payment_days;
        $data['due_on'] ??= $days === null ? null : Carbon::parse($data['dated_on'])->addDays($days)->format('Y-m-d');

        return array_diff_key($data, ['file' => 0]);
    }

    public function store(Request $request)
    {
        $invoice = $this->billing->start($request->user(), $this->head($request, new: true), $request->file('file'));

        return redirect()->route('invoices.show', $invoice->id)->with($invoice->isDraft() ? [] : ['warning' => Invoice::FIXED]);
    }

    public function update(Request $request, int $id)
    {
        $invoice = $this->draft($request, $id);
        $this->billing->saveHead($invoice, $this->head($request, new: false), $request->file('file'), $request->user());

        return redirect()->route('invoices.show', $id)->with('success', 'Yadda saxlanıldı.');
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        Notices::seen($user, "invoice:{$id}");
        $invoice = $this->find($request, $id)->load(['user', 'attachments', 'lines.project', 'lines.labour.line.site', ...array_map(fn ($name) => "lines.{$name}", InvoiceLine::ITEM)]);
        $page = ['invoice' => $invoice, 'compare' => $this->billing->compare($invoice)];
        if ($invoice->isDraft()) {
            $same = $this->billing->sameNumber($invoice);

            return view('invoices.draft', [...$page,
                'unbilled' => $this->billing->unbilled($invoice, $user->visibleProjects()->where('status', '!=', 'closed')->pluck('projects.id')->all())->groupBy('receipt_id'),
                'same' => $same, 'sameOpens' => $same && Invoice::visibleTo($user)->whereKey($same->id)->exists(),
                'sum' => $sum = Debts::sum($invoice->lines->map(fn (InvoiceLine $line) => $line->total())->whereNotNull()),
                'counted' => $sum->minus($invoice->discount)->plus($invoice->delivery),
            ]);
        }
        $mine = $user->visibleProjects()->pluck('projects.id')->all();
        $parts = collect(Debts::load(array_values(array_intersect($invoice->lines->pluck('project_id')->unique()->all(), $mine)), $invoice->supplier_id))
            ->filter(fn ($debt) => isset($debt->amounts[$id]))
            ->map(fn ($debt) => ['project' => $debt->projectId, 'amount' => $debt->amounts[$id], 'returned' => $debt->credits[$id] ?? Debts::sum([]), 'left' => $debt->left[$id]]);
        [$amount, $left] = [Debts::sum($parts->pluck('amount')), Debts::sum($parts->pluck('left'))];
        [$whole, $open] = [$invoice->isWholeFor($user), $invoice->lines->every(fn (InvoiceLine $line) => ! $line->project->isClosed())];
        // Who has changed what was written about installation, and why. It is seldom, so nothing is asked without need.
        $invoice->lines->filter(fn (InvoiceLine $line) => $line->labour?->reason !== null)->load(['labours.line.site', 'labours.user']);
        $cancels = $invoice->status === 'posted' && $user->editsMoney() && $whole && $open;

        return view('invoices.show', [...$page,
            'lines' => $invoice->lines->whereIn('project_id', $mine), 'whole' => $whole, 'parts' => $parts, 'amount' => $amount, 'left' => $left,
            'returned' => Debts::sum($parts->pluck('returned')), 'state' => $invoice->state($amount, $left), 'cancels' => $cancels, 'linked' => $cancels ? Mounting::linked($invoice) : collect(),
            'payments' => PaymentAllocation::with(['operation.fromAccount', 'operation.reversal', 'project'])->where('invoice_id', $id)->whereIn('project_id', $mine)->orderByDesc('id')->get(),
        ]);
    }

    /** The project first, then the material, then the quantity and the price. */
    public function pickLine(Request $request, int $id, ?int $project = null)
    {
        $invoice = $this->draft($request, $id);
        if ($project === null) {
            $open = $request->user()->visibleProjects()->where('status', '!=', 'closed')->orderBy('code')->get();

            return $open->count() === 1
                ? redirect()->route('invoices.line', [$id, $open->first()->id])
                : view('invoices.projects', ['projects' => $open, 'title' => 'Material hansı layihə üçündür?', 'back' => route('invoices.show', $id), 'backText' => $invoice->title(), 'to' => fn ($project) => route('invoices.line', [$id, $project->id])]);
        }

        $found = $this->openProject($request, $project);

        return $this->pick($request, $found, ['title' => 'Material əlavə et', 'back' => route('invoices.show', $id), 'backText' => $invoice->title(), 'fields' => 'invoices.fields', 'also' => Items::leftBehind($found)]);
    }

    public function addLine(Request $request, int $id, int $project)
    {
        $invoice = $this->draft($request, $id);
        $found = $this->openProject($request, $project);
        [$item, $data] = $this->chosen($request, $found, ['quantity' => ['required', new Amount], 'price' => ['required', new Amount(allowZero: true)], 'form_key' => 'required|uuid']);
        $added = $this->billing->addLine($invoice, $found, $request->user(), $item, ['quantity' => (string) Amount::parse($data['quantity']), 'price' => (string) Amount::parse($data['price']), 'form_key' => $data['form_key']]);

        return redirect()->route('invoices.show', $id)->with(...$added ? ['success', 'Material əlavə edildi.'] : ['warning', 'Bu material artıq əlavə edilib, təkrar yazılmadı. Miqdarı və qiyməti aşağıda düzəltmək olar.']);
    }

    /** One form, several buttons: whatever is pressed, the typed numbers are kept. */
    public function save(Request $request, int $id)
    {
        $invoice = $this->draft($request, $id);
        $action = $request->string('action')->toString();
        $values = $this->values($request, $invoice, whole: $action === 'post');
        if ($action === 'post') {
            $posted = $this->billing->post($invoice, $values, $request->boolean('confirm_same'));

            return redirect()->route('invoices.show', $id)->with(...$posted ? ['success', 'İnvoys təsdiqləndi.'] : ['warning', Invoice::FIXED]);
        }
        $this->billing->saveDraft($invoice, $values);
        $message = [];
        if (preg_match('/^(remove|receipt|split)-(\d{1,15})$/', $action, $found)) {
            if ($found[1] === 'split') {
                return $this->split($invoice, (int) $found[2]);
            }
            $message = $found[1] === 'remove' ? $this->remove($invoice, (int) $found[2]) : $this->addReceipt($request, $invoice, (int) $found[2]);
        }

        return redirect()->route(['add' => 'invoices.line', 'montage' => 'invoices.montage'][$action] ?? 'invoices.show', $id)->with($message);
    }

    /** How much of the price of a line is installation can only be said of a sum. */
    private function split(Invoice $invoice, int $id): RedirectResponse
    {
        // Somebody may have deleted it in another window.
        if (! $line = $invoice->lines()->where('is_labour', false)->find($id)) {
            return redirect()->route('invoices.show', $invoice->id);
        }
        if ($missing = array_filter(['quantity' => BigDecimal::of($line->quantity)->isPositive() ? null : 'Əvvəl miqdarı yazın.', 'price' => $line->price !== null && BigDecimal::of($line->price)->isPositive() ? null : 'Əvvəl qiyməti yazın.'])) {
            throw ValidationException::withMessages(array_combine(array_map(fn (string $box) => "lines.{$id}.{$box}", array_keys($missing)), $missing));
        }

        return redirect()->route('invoices.split', [$invoice->id, $id]);
    }

    private function remove(Invoice $invoice, int $line): array
    {
        // A second press finds nothing, and that is just what was asked for.
        if ($found = $invoice->lines()->find($line)) {
            $this->billing->removeLine($invoice, $found);
        }

        return [];
    }

    private function addReceipt(Request $request, Invoice $invoice, int $id): array
    {
        $receipt = Receipt::whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))->whereNotNull('posted_at')->where('supplier_id', $invoice->supplier_id)->findOrFail($id);
        $this->mustBeOpen($receipt->project);
        $added = $this->billing->addReceipt($invoice, $receipt);

        return $added ? ['success' => "{$added} material əlavə edildi. Miqdarı və qiyməti invoysla yoxlayın."] : ['warning' => 'Bu qəbulda invoysu olmayan material qalmayıb.'];
    }

    private function values(Request $request, Invoice $invoice, bool $whole): array
    {
        $input = $request->input('lines');
        $values = $problems = [];
        foreach ($invoice->lines()->get() as $line) {
            $typed = is_array($input) ? ($input[$line->id] ?? null) : null;
            if (! is_array($typed)) {
                // This form has never shown the line, so it says nothing about it.
                if ($whole) {
                    throw ValidationException::withMessages(['lines' => 'Bu invoysa başqa pəncərədə material əlavə edilib. Siyahını yoxlayın və yenidən təsdiqləyin.']);
                }

                continue;
            }
            foreach (['quantity' => '0', 'price' => null] as $key => $empty) {
                $text = is_string($typed[$key] ?? null) && trim($typed[$key]) !== '' ? $typed[$key] : $empty;
                $problems["lines.{$line->id}.{$key}"] = $text === null ? null : (new Amount(allowZero: true))->problem($text);
                $values[$line->id][$key] = $text === null ? null : (string) Amount::parse($text);
            }
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }

        return $values;
    }

    public function destroy(Request $request, int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        if (Invoice::whereKey($id)->exists()) {
            $this->billing->dropDraft($this->draft($request, $id));
        }

        return redirect()->route('invoices')->with('success', 'Qaralama silindi.');
    }

    /** Whoever does not see every project of it neither adds a paper to it nor takes it back. */
    private function whole(Request $request, int $id): Invoice
    {
        $invoice = $this->find($request, $id);
        abort_if($invoice->isDraft() || ! $invoice->isWholeFor($request->user()), 404);

        return $invoice;
    }

    /** One more page of it. What it was paid by stays: no file of a posted invoice is taken away. */
    public function attach(Request $request, int $id)
    {
        $invoice = $this->whole($request, $id);
        $added = $this->billing->attach($invoice, $this->paper($request), $request->user());

        return redirect()->route('invoices.show', $id)->with(...$added ? ['success', 'Fayl əlavə edildi.'] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    public function cancel(Request $request, int $id)
    {
        $invoice = $this->whole($request, $id);
        $reason = $this->reason($request, 'cancel');
        $this->billing->cancel($invoice, $reason);

        return redirect()->route('invoices.show', $id)->with('success', 'İnvoys ləğv edildi. Onun borcu silindi.');
    }
}
