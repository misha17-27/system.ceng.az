<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A supplier's invoice, from the draft to the debt. */
class Billing
{
    public function start(User $user, array $head, UploadedFile $file): Invoice
    {
        return Money::exclusively(function () use ($user, $head, $file) {
            if ($known = Invoice::firstWhere('form_key', $head['form_key'])) {
                // Someone went back to correct what was typed.
                if ($known->isDraft() && $known->user_id === $user->id) {
                    $this->correct($known, $head);
                    Attachment::keep($file, $known, $user);
                }

                return $known;
            }
            $invoice = Invoice::create([...$head, 'user_id' => $user->id]);
            Attachment::keep($file, $invoice, $user);

            return $invoice;
        });
    }

    public function saveHead(Invoice $invoice, array $head): void
    {
        Money::exclusively(function () use ($invoice, $head) {
            $this->mustBeDraft($invoice);
            $this->correct($invoice, $head);
        });
    }

    private function correct(Invoice $invoice, array $head): void
    {
        $invoice->update(array_diff_key($head, ['form_key' => 0]));
        if ($invoice->wasChanged('supplier_id')) {
            // The receipts were someone else's.
            $invoice->lines()->update(['receipt_line_id' => null]);
        }
    }

    private function mustBeDraft(Invoice $invoice): void
    {
        if (! $invoice->refresh()->isDraft()) {
            throw ValidationException::withMessages(['project' => Invoice::FIXED]);
        }
    }

    /**
     * @param  EstimateLine|ExtraMaterial|array  $item  an array describes a new material outside the estimate
     * @return bool false if this form has already added its line
     */
    public function addLine(Invoice $invoice, Project $project, User $user, EstimateLine|ExtraMaterial|array $item, array $data): bool
    {
        return Money::exclusively(function () use ($invoice, $project, $user, $item, $data) {
            if (InvoiceLine::where('form_key', $data['form_key'])->exists()) {
                return false;
            }
            $this->mustBeDraft($invoice);
            $item = is_array($item) ? ExtraMaterial::create([...$item, 'project_id' => $project->id, 'user_id' => $user->id]) : $item;
            $this->put($invoice, $project->id, $item, $data);

            return true;
        });
    }

    private function put(Invoice $invoice, int $projectId, EstimateLine|ExtraMaterial $item, array $data): void
    {
        $line = new InvoiceLine([...$data, 'project_id' => $projectId]);
        $line->invoice_id = $invoice->id;
        $line->setItem($item)->save();
    }

    /** @return int how many lines of the receipt were not in an invoice yet */
    public function addReceipt(Invoice $invoice, Receipt $receipt): int
    {
        return Money::exclusively(function () use ($invoice, $receipt) {
            $this->mustBeDraft($invoice);
            $lines = $this->unbilled($invoice, [$receipt->project_id])->where('receipt_id', $receipt->id)->sortBy('id');
            foreach ($lines as $line) {
                $this->put($invoice, $receipt->project_id, $line->item(), ['receipt_line_id' => $line->id, 'quantity' => (string) $line->left, 'price' => $line->price]);
            }

            return $lines->count();
        });
    }

    /**
     * What has arrived from this supplier and is in no invoice yet, the lines of this draft included.
     *
     * @param  array<int>  $projectIds
     * @return Collection<int, ReceiptLine> the newest first; "left" is how much
     */
    public function unbilled(Invoice $invoice, array $projectIds): Collection
    {
        $here = $free = [];
        $moves = DB::table('stock_movements')->join('receipt_lines', 'receipt_lines.id', '=', 'stock_movements.receipt_line_id')->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->where('receipts.supplier_id', $invoice->supplier_id)->whereIn('stock_movements.project_id', $projectIds)->where('owner', 'company')->whereIn('kind', ['receipt', 'supplier_return'])
            ->get(['receipt_line_id', 'stock_movements.project_id', 'stock_movements.estimate_line_id', 'stock_movements.extra_material_id', 'stock_movements.quantity', 'to_place']);
        foreach ($moves as $row) {
            $change = $row->to_place !== null ? decimal($row->quantity) : decimal($row->quantity)->negated();
            $here[$row->receipt_line_id] = ($here[$row->receipt_line_id] ?? BigDecimal::zero())->plus($change);
            $key = "{$row->project_id}.".Supply::ref($row);
            $free[$key] = ($free[$key] ?? BigDecimal::zero())->plus($change);
        }
        $billed = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('supplier_id', $invoice->supplier_id)->whereIn('project_id', $projectIds)->where(fn ($query) => $query->where('status', 'posted')->orWhere('invoices.id', $invoice->id))
            ->get(['invoice_lines.*']);
        foreach ($billed as $row) {
            $key = "{$row->project_id}.".Supply::ref($row);
            $free[$key] = ($free[$key] ?? BigDecimal::zero())->minus(decimal($row->quantity));
            if (isset($here[$row->receipt_line_id])) {
                $here[$row->receipt_line_id] = $here[$row->receipt_line_id]->minus(decimal($row->quantity));
            }
        }

        return ReceiptLine::with(['receipt.project', ...ReceiptLine::ITEM])->findMany(array_keys($here))->sortByDesc('id')->values()->filter(function (ReceiptLine $line) use ($here, &$free) {
            $key = "{$line->receipt->project_id}.{$line->ref()}";
            // An invoice without a receipt covers the oldest goods first, so the newest are still to be billed.
            $line->left = BigDecimal::min($here[$line->id], $free[$key]);
            $free[$key] = $free[$key]->minus(BigDecimal::max($line->left, 0));

            return $line->left->isPositive();
        })->values();
    }

    /** @param array<int, array{quantity: string, price: ?string}> $values by line */
    public function saveDraft(Invoice $invoice, array $values): void
    {
        Money::exclusively(function () use ($invoice, $values) {
            $this->mustBeDraft($invoice);
            $this->write($invoice, $values);
        });
    }

    private function write(Invoice $invoice, array $values): void
    {
        foreach ($invoice->lines()->get() as $line) {
            $line->update($values[$line->id] ?? []);
        }
    }

    public function removeLine(Invoice $invoice, InvoiceLine $line): void
    {
        Money::exclusively(function () use ($invoice, $line) {
            $this->mustBeDraft($invoice);
            $line->delete();
            $line->extraMaterial?->dropIfUnused();
        });
    }

    public function dropDraft(Invoice $invoice): void
    {
        Money::exclusively(function () use ($invoice) {
            if (Invoice::whereKey($invoice->id)->doesntExist()) {
                return;
            }
            $this->mustBeDraft($invoice);
            $extras = $invoice->lines()->with('extraMaterial')->get()->pluck('extraMaterial')->filter();
            $invoice->attachments->each->delete();
            $invoice->delete();
            $extras->each->dropIfUnused();
        });
    }

    /** Another invoice of the same supplier with the same number: most likely the same paper once more. */
    public function sameNumber(Invoice $invoice): ?Invoice
    {
        $plain = fn (string $number) => preg_replace('/[\s№#]+/u', '', Text::fold($number));

        return Invoice::where('supplier_id', $invoice->supplier_id)->where('status', 'posted')->whereKeyNot($invoice->id)->orderByDesc('id')->get()
            ->first(fn (Invoice $other) => $plain($other->number) === $plain($invoice->number));
    }

    /**
     * Makes the debt. Posting the same invoice again changes nothing.
     *
     * @return bool false if it was already posted
     */
    public function post(Invoice $invoice, array $values, bool $sameConfirmed): bool
    {
        return Money::exclusively(function () use ($invoice, $values, $sameConfirmed) {
            if (! $invoice->refresh()->isDraft()) {
                return false;
            }
            $this->write($invoice, $values);
            [$lines, $empty] = $invoice->lines()->with([...InvoiceLine::ITEM, 'project'])->get()->partition(fn (InvoiceLine $line) => BigDecimal::of($line->quantity)->isPositive());
            $this->mustBeOpen($lines);
            $this->mustAddUp($invoice, $lines);
            if (! $sameConfirmed && $this->sameNumber($invoice)) {
                throw ValidationException::withMessages(['same' => 'Bu təchizatçının eyni nömrəli invoysu artıq var. Nömrəni düzəldin və ya aşağıda təsdiq edin.']);
            }
            foreach ($empty as $line) {
                $line->delete();
                $line->extraMaterial?->dropIfUnused();
            }
            $sums = $lines->map(fn (InvoiceLine $line) => $line->total())->all();
            [$discounts, $deliveries] = [self::split($invoice->discount, $sums), self::split($invoice->delivery, $sums)];
            foreach ($lines as $index => $line) {
                $line->update(['discount' => (string) $discounts[$index], 'delivery' => (string) $deliveries[$index]]);
            }
            $invoice->status = 'posted';
            $invoice->posted_at = now();
            $invoice->save();
            journal("{$invoice->title()} təsdiqləndi: {$invoice->supplier->name}, {$lines->count()} sətir", $this->onlyProject($lines));

            return true;
        });
    }

    /** @param iterable<InvoiceLine> $lines */
    private function mustBeOpen(iterable $lines): void
    {
        foreach ($lines as $line) {
            if ($line->project->isClosed()) {
                throw ValidationException::withMessages(['project' => "{$line->project->title()}: ".Project::CLOSED]);
            }
        }
    }

    private function mustAddUp(Invoice $invoice, iterable $lines): void
    {
        $refuse = fn (array $problems) => throw ValidationException::withMessages($problems);
        if ($lines->isEmpty()) {
            $refuse(['lines' => 'Heç bir material yoxdur. İnvoysda yazılan materialları əlavə edin.']);
        }
        if (($unknown = $lines->whereNull('price'))->isNotEmpty()) {
            $refuse($unknown->mapWithKeys(fn (InvoiceLine $line) => ["lines.{$line->id}.price" => 'Qiyməti yazın.'])->all());
        }
        $sum = Debts::sum($lines->map(fn (InvoiceLine $line) => $line->total()));
        if ($sum->isLessThan($invoice->discount)) {
            $refuse(['lines' => 'Endirim ('.azn($invoice->discount).' AZN) materialların cəmindən ('.azn($sum).' AZN) çoxdur. İnvoysun məlumatlarını düzəldin.']);
        }
        $counted = $sum->minus($invoice->discount)->plus($invoice->delivery);
        if (! $counted->isEqualTo($invoice->total)) {
            $refuse(['lines' => 'Hesablanan yekun '.azn($counted).' AZN-dir, invoysda isə '.azn($invoice->total).' AZN yazılıb. Fərq: '.azn($counted->minus($invoice->total)->abs()).' AZN. Miqdarı, qiyməti və ya invoysun yekununu düzəldin.']);
        }
    }

    /**
     * In proportion to the sums. What rounding leaves over goes to the largest one, so that the parts always add up to the whole.
     *
     * @param  array<int, BigDecimal>  $sums
     * @return array<int, BigDecimal>
     */
    public static function split(BigDecimal|string $whole, array $sums): array
    {
        [$whole, $all] = [BigDecimal::of($whole)->toScale(2), Debts::sum($sums)];
        $parts = array_map(fn (BigDecimal $sum) => $all->isZero() ? BigDecimal::zero()->toScale(2) : $whole->multipliedBy($sum)->dividedBy($all, 2, RoundingMode::HalfUp), $sums);
        $largest = array_reduce(array_keys($sums), fn (?int $best, int $index) => $best !== null && $sums[$best]->isGreaterThanOrEqualTo($sums[$index]) ? $best : $index);
        $parts[$largest] = $parts[$largest]->plus($whole)->minus(Debts::sum($parts));

        return $parts;
    }

    private function onlyProject(iterable $lines): ?Project
    {
        $projects = $lines->pluck('project')->unique('id');

        return $projects->count() === 1 ? $projects->first() : null;
    }

    /** The debt and the prices it gave go away. What was paid for it becomes an advance. */
    public function cancel(Invoice $invoice, string $reason): void
    {
        Money::exclusively(function () use ($invoice, $reason) {
            if ($invoice->refresh()->status !== 'posted') {
                throw ValidationException::withMessages(['project' => 'Bu invoys artıq ləğv edilib.']);
            }
            $lines = $invoice->lines()->with('project')->get();
            $this->mustBeOpen($lines);
            $invoice->status = 'cancelled';
            $invoice->cancel_reason = $reason;
            $invoice->save();
            journal("{$invoice->title()} ləğv edildi: {$reason}", $this->onlyProject($lines));
        });
    }

    /**
     * How the invoice agrees with what has arrived and with what was ordered.
     *
     * @return array<int, array{billed: BigDecimal, received: BigDecimal, missing: BigDecimal, ordered: ?string}> by line: all invoices of this supplier,
     *                                                                                      all that came from them, the difference, and the price of the order
     */
    public function compare(Invoice $invoice): array
    {
        $lines = $invoice->lines()->with('receiptLine.orderLine')->get();
        $debts = Debts::load($lines->pluck('project_id')->unique()->all(), $invoice->supplier_id);
        $orders = [];
        $rows = DB::table('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.order_id')->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')
            ->where('supplier_id', $invoice->supplier_id)->whereIn('project_id', $lines->pluck('project_id'))->whereNotNull('ordered_at')->where('purchase_orders.status', '!=', 'cancelled')->whereNotNull('price')
            ->orderBy('purchase_orders.id')->get(['project_id', 'estimate_line_id', 'extra_material_id', 'price']);
        foreach ($rows as $row) {
            $orders["{$row->project_id}.".Supply::ref($row)] = (string) decimal($row->price);
        }
        $drafted = $invoice->isDraft() ? $lines->groupBy(fn (InvoiceLine $line) => "{$line->project_id}.{$line->ref()}")->map(fn ($same) => $same->reduce(fn (BigDecimal $sum, InvoiceLine $line) => $sum->plus($line->quantity), BigDecimal::zero())) : collect();
        $found = [];
        foreach ($lines as $line) {
            [$key, $debt] = ["{$line->project_id}.{$line->ref()}", $debts["{$invoice->supplier_id}.{$line->project_id}"] ?? null];
            $received = $debt?->received($line->ref()) ?? BigDecimal::zero();
            $billed = ($debt?->billed($line->ref()) ?? BigDecimal::zero())->plus($drafted[$key] ?? 0);
            $found[$line->id] = ['billed' => $billed, 'received' => $received, 'missing' => BigDecimal::max($billed->minus($received), 0), 'ordered' => $line->receiptLine?->orderLine?->price ?? $orders[$key] ?? null];
        }

        return $found;
    }
}
