<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksWorks;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\MontageAnswer;
use App\Rules\Amount;
use App\Support\Labour\Mounting;
use App\Support\Money\Billing;
use App\Support\Text;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Installation that a supplier has put into his invoice: as a line of its own or inside the price of his goods. And whether a master is paid for the same work. */
class MontageController extends Controller
{
    use PicksWorks;

    public function __construct(private Billing $billing, private Mounting $mounting) {}

    /** Nobody but the author sees a draft, so it is their own. A posted invoice takes no more lines. */
    private function draft(Request $request, int $id): Invoice
    {
        $invoice = Invoice::visibleTo($request->user())->with('supplier')->findOrFail($id);
        if (! $invoice->isDraft()) {
            throw new HttpResponseException(redirect()->route('invoices.show', $id)->with('warning', Invoice::FIXED));
        }

        return $invoice;
    }

    /** The project first, then the work, then how much of it and for how much. */
    public function pick(Request $request, int $id, ?int $project = null)
    {
        [$invoice, $back] = [$this->draft($request, $id), route('invoices.show', $id)];
        if ($project === null) {
            $open = $request->user()->visibleProjects()->where('status', '!=', 'closed')->orderBy('code')->get();

            return $open->count() === 1
                ? redirect()->route('invoices.montage', [$id, $open->first()->id])
                : view('invoices.projects', ['projects' => $open, 'title' => 'Montaj hansı layihə üçündür?', 'back' => $back, 'backText' => $invoice->title(), 'to' => fn ($project) => route('invoices.montage', [$id, $project->id])]);
        }
        $found = $this->openProject($request, $project);
        if ($this->word($request, 'movqe') === '') {
            return $this->pickWork($request, $found, ['title' => 'Nə quraşdırılıb?', 'intro' => 'İnvoysda yazılan montaj smetanın hansı mövqeyidir? Üzərinə basın.', 'back' => $back, 'backText' => $invoice->title()]);
        }

        return view('invoices.montage', ['invoice' => $invoice, 'work' => $this->workOf($found, $request->query('movqe')), 'url' => route('invoices.montage', [$id, $project])]);
    }

    public function add(Request $request, int $id, int $project)
    {
        $invoice = $this->draft($request, $id);
        $found = $this->openProject($request, $project);
        $work = $this->workOf($found, $request->input('movqe'));
        $data = $request->validate(['quantity' => ['required', new Amount], 'price' => ['required', new Amount(allowZero: true)], 'form_key' => 'required|uuid']);
        $added = $this->billing->addLine($invoice, $found, $request->user(), $work, ['quantity' => (string) Amount::parse($data['quantity']), 'price' => (string) Amount::parse($data['price']), 'form_key' => $data['form_key'], 'is_labour' => true]);

        return redirect()->route('invoices.show', $id)->with(...$added ? ['success', 'Montaj əlavə edildi.'] : ['warning', 'Bu montaj artıq əlavə edilib, təkrar yazılmadı. Həcmi və qiyməti aşağıda düzəltmək olar.']);
    }

    /** Goods with a price, in an open project of this person. Their invoice is a draft of his own or a posted one. */
    private function goods(Request $request, int $id, int $line): InvoiceLine
    {
        $user = $request->user();
        $invoice = Invoice::visibleTo($user)->findOrFail($id);
        $row = $invoice->lines()->with([...InvoiceLine::ITEM, 'project', 'labour.line.site'])->where('is_labour', false)->whereIn('project_id', $user->visibleProjects()->select('projects.id'))->findOrFail($line)->setRelation('invoice', $invoice);
        $refuse = fn (string $why) => throw new HttpResponseException(redirect()->route('invoices.show', $id)->with('warning', $why));
        if ($invoice->status === 'cancelled') {
            $refuse('Bu invoys ləğv edilib. Onun qiymətləri dəyişmir.');
        }
        $this->mustBeOpen($row->project);
        if (! $row->total()?->isPositive()) {
            $refuse('Əvvəl bu materialın miqdarını və qiymətini yazın.');
        }

        return $row;
    }

    public function edit(Request $request, int $id, int $line)
    {
        [$row, $url] = [$this->goods($request, $id, $line), route('invoices.split', [$id, $line])];
        if ($this->word($request, 'is') === 'sec') {
            return $this->pickWork($request, $row->project, [
                'title' => 'Nə quraşdırılıb?', 'intro' => 'Bu montaj smetanın hansı mövqeyidir? Üzərinə basın.', 'back' => $url, 'backText' => 'Geri', 'kept' => ['is' => 'sec'], 'to' => fn (EstimateLine $work) => "{$url}?movqe={$work->ref()}",
            ]);
        }

        return view('invoices.split', ['invoice' => $row->invoice, 'row' => $row, 'work' => $this->mounted($row, $request->query('movqe')), 'version' => Mounting::version($row), 'url' => $url]);
    }

    /** Which work it is: the one that was chosen, or was written there before, or else the line of the goods themselves. A material outside the estimate has none of its own until a change of the contract gives it one. */
    private function mounted(InvoiceLine $row, mixed $ref): ?EstimateLine
    {
        $written = $row->labour?->line ?? $row->estimateLine ?? $row->extraMaterial->line;

        return $ref === null || $ref === '' || $written?->ref() === $ref ? $written : $this->workOf($row->project, $ref);
    }

    public function update(Request $request, int $id, int $line)
    {
        $row = $this->goods($request, $id, $line);
        $work = $this->mounted($row, $request->input('movqe'));
        $data = $request->validate(['amount' => ['nullable', new Amount(scale: 2)], 'quantity' => ['nullable', new Amount], 'reason' => 'nullable|string|max:300', 'form_key' => 'required|uuid']);
        $number = fn (string $box) => blank($data[$box] ?? null) ? null : (string) Amount::parse($data[$box]);
        $this->mounting->put($row, $request->user(), [
            'amount' => $number('amount'), 'quantity' => $number('quantity'), 'estimate_line_id' => $work?->id, 'reason' => filled($data['reason'] ?? null) ? Text::clean($data['reason']) : null, 'form_key' => $data['form_key'],
        ], $this->unchanged($request));

        return redirect()->route('invoices.show', $id)->with('success', $number('amount') === null
            ? 'Yazıldı: qiymətə montaj da daxildir. Məbləği biləndə həmin sətirdən yazın.'
            : 'Yazıldı: material '.azn($row->total()->minus($number('amount'))).' AZN, montaj '.azn($number('amount')).' AZN.');
    }

    /** "Montaj yoxdur": the mark was set by mistake. */
    public function none(Request $request, int $id, int $line)
    {
        $row = $this->goods($request, $id, $line);
        $reason = $row->invoice->isDraft() ? null : $this->reason($request, 'yoxdur');
        $this->mounting->put($row, $request->user(), ['amount' => Mounting::NONE, 'quantity' => null, 'estimate_line_id' => null, 'reason' => $reason, 'form_key' => (string) Str::uuid()], $this->unchanged($request));

        return redirect()->route('invoices.show', $id)->with('success', 'Yazıldı: bu qiymətdə montaj yoxdur.');
    }

    private function unchanged(Request $request): Closure
    {
        return function (InvoiceLine $row) use ($request): void {
            if ($request->input('version') !== Mounting::version($row)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən bu sətir dəyişib. Aşağıda yoxlayın və yenidən saxlayın.']);
            }
        };
    }

    /** "Eyni işdir?" on the page of the terms. */
    public function answer(Request $request, int $id, int $line)
    {
        $deal = Deal::visibleTo($request->user())->with(['project', ...Deal::NAMED])->findOrFail($id);
        $this->mustBeOpen($deal->project);
        $row = InvoiceLine::with('invoice')->where('project_id', $deal->project_id)->whereHas('invoice', fn ($invoice) => $invoice->where('status', '!=', 'draft'))->findOrFail($line);
        $answer = $this->inBag("montaj-{$line}", fn () => $request->validate(['answer' => ['required', Rule::in(array_keys(MontageAnswer::ANSWERS))]], ['answer.*' => 'Cavabı seçin.']))['answer'];
        $this->mounting->answer($deal, $row, $request->user(), $answer, function () use ($request, $id, $line): void {
            if ($request->input('version') !== Mounting::seenAnswer(MontageAnswer::where('deal_id', $id)->where('invoice_line_id', $line)->orderByDesc('id')->first())) {
                throw ValidationException::withMessages(['project' => 'Bu suala başqa əməkdaş cavab verib. Aşağıda onun cavabına baxın, lazımdırsa, dəyişin.']);
            }
        });

        return $this->toPart(route('deals.show', $id), 'montaj')->with('success', 'Cavab yazıldı: '.MontageAnswer::ANSWERS[$answer].'.');
    }
}
