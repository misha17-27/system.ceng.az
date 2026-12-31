<?php

namespace App\Support\Money;

use App\Models\Attachment;
use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\User;
use App\Support\Labour\Mounting;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use App\Support\Text;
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

    public function saveHead(Invoice $invoice, array $head, ?UploadedFile $file, User $user): void
    {
        Money::exclusively(function () use ($invoice, $head, $file, $user) {
            $this->mustBeDraft($invoice);
            $this->correct($invoice, $head);
            Attachment::keep($file, $invoice, $user);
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
            if (is_array($item)) {
                Items::mustBeNew($project, $user, $item);
                $item = ExtraMaterial::create([...$item, 'project_id' => $project->id, 'user_id' => $user->id]);
                // See ExtraMaterial::dropIfUnused().
                Project::mustWarn($project->id);
            }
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
        $left = [];
        foreach (Coverage::load($projectIds, $invoice->supplier_id, draft: $invoice->id) as $coverage) {
            $left += array_filter($coverage->open, fn (BigDecimal $quantity) => $quantity->isPositive());
        }

        return ReceiptLine::with(['receipt.project', ...ReceiptLine::ITEM])->findMany(array_keys($left))->sortByDesc('id')->values()->each(fn (ReceiptLine $line) => $line->left = $left[$line->id]);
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
            [$lines, $empty] = $invoice->lines()->with([...InvoiceLine::ITEM, 'project', 'labour'])->get()->partition(fn (InvoiceLine $line) => BigDecimal::of($line->quantity)->isPositive());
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
            foreach ($lines->groupBy('project_id') as $same) {
                Notices::extras($same->first()->project, $same->pluck('extraMaterial'));
            }
            Notices::payments($invoice->supplier_id);
            Mounting::tell($lines->pluck('project_id')->unique()->all());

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
            $refuse(['lines' => 'Heç nə yazılmayıb. İnvoysda yazılan materialı və ya montajı əlavə edin.']);
        }
        if (($unknown = $lines->whereNull('price'))->isNotEmpty()) {
            $refuse($unknown->mapWithKeys(fn (InvoiceLine $line) => ["lines.{$line->id}.price" => 'Qiyməti yazın.'])->all());
        }
        // The price or the quantity may have been corrected since somebody has said how much of it is installation.
        if (($wrong = $lines->reject(fn (InvoiceLine $line) => Mounting::leavesGoods($line, $line->labour?->amount)))->isNotEmpty()) {
            $refuse($wrong->mapWithKeys(fn (InvoiceLine $line) => [
                "lines.{$line->id}.price" => 'Bu qiymətdə '.azn($line->labour->amount).' AZN montaj yazılıb, sətrin məbləği isə '.azn($line->total()).' AZN-dir. Qiyməti və ya montajı düzəldin.',
            ])->all());
        }
        $sum = Debts::sum($lines->map(fn (InvoiceLine $line) => $line->total()));
        if ($sum->isLessThan($invoice->discount)) {
            $refuse(['lines' => 'Endirim ('.azn($invoice->discount).' AZN) '.($lines->contains('is_labour', true) ? 'materialların və montajın' : 'materialların').' cəmindən ('.azn($sum).' AZN) çoxdur. İnvoysun məlumatlarını düzəldin.']);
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

    /** @return bool false if the same file is there already */
    public function attach(Invoice $invoice, UploadedFile $file, User $user): bool
    {
        return Money::exclusively(function () use ($invoice, $file, $user) {
            if ($invoice->refresh()->status !== 'posted') {
                throw ValidationException::withMessages(['project' => 'Bu invoys ləğv edilib. Ona fayl əlavə edilmir.']);
            }
            if ($added = Attachment::keep($file, $invoice, $user)) {
                journal("{$invoice->title()}: fayl əlavə edildi: {$file->getClientOriginalName()}", $this->onlyProject($invoice->lines()->with('project')->get()));
            }

            return $added;
        });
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
            $linked = Mounting::linked($invoice);
            $invoice->status = 'cancelled';
            $invoice->cancel_reason = $reason;
            $invoice->save();
            $lines->pluck('project_id')->unique()->each(fn (int $id) => Notices::extrasChecked($id));
            Notices::payments($invoice->supplier_id);
            Notices::montageOff($invoice, $linked);
            Mounting::tell($lines->pluck('project_id')->unique()->all());
            journal("{$invoice->title()} ləğv edildi: {$reason}", $this->onlyProject($lines));
        });
    }

    /**
     * How the invoice agrees with what has arrived and with the prices the same goods have in earlier documents. Installation never arrives, so there is nothing to compare it with.
     *
     * @return array<int, array{billed: BigDecimal, received: BigDecimal, missing: BigDecimal, agreed: array<string, string>, elsewhere: array<string, BigDecimal>}> by line of goods: all invoices of this supplier,
     *                                                                                      all that came from them, the difference, other prices with the place they stand in, and elsewhere()
     */
    public function compare(Invoice $invoice): array
    {
        $lines = $invoice->lines()->where('is_labour', false)->get();
        $coverage = Coverage::load($lines->pluck('project_id')->unique()->values()->all(), $invoice->supplier_id, draft: $invoice->isDraft() ? $invoice->id : null, refs: $lines->map->ref()->unique()->values()->all());
        $of = fn (InvoiceLine $line) => $coverage["{$invoice->supplier_id}.{$line->project_id}.{$line->ref()}"] ?? null;
        $about = $lines->mapWithKeys(fn (InvoiceLine $line) => [$line->id => $of($line)?->receipts($line->id) ?: array_filter([$line->receipt_line_id])]);
        $priced = ReceiptLine::with('orderLine')->findMany($about->flatten()->unique())->whereNotNull('price');
        $orders = $this->orderPrices($invoice, $lines);
        $found = [];
        foreach ($lines as $line) {
            [$billed, $received] = [$of($line)?->billed() ?? BigDecimal::zero(), $of($line)?->received() ?? BigDecimal::zero()];
            // A price that somebody has typed at the receipt is not the one of the order.
            $agreed = $priced->only($about[$line->id])->mapWithKeys(fn (ReceiptLine $receipt) => [$receipt->price => $receipt->price === $receipt->orderLine?->price ? 'sifarişdə' : 'qəbulda'])->all();
            // Nothing has come yet, or no price was written then: the last order says what was agreed.
            $agreed = $agreed ?: ($orders["{$line->project_id}.{$line->ref()}"] ?? []);
            $found[$line->id] = [
                'billed' => $billed, 'received' => $received, 'missing' => BigDecimal::max($billed->minus($received), 0),
                'agreed' => $line->price === null ? [] : array_filter($agreed, fn (string $price) => ! BigDecimal::of($price)->isEqualTo($line->price), ARRAY_FILTER_USE_KEY),
                'elsewhere' => [],
            ];
        }
        foreach ($this->elsewhere($invoice, $lines->filter(fn (InvoiceLine $line) => $found[$line->id]['missing']->isPositive())) as $id => $goods) {
            $found[$id]['elsewhere'] = $goods;
        }

        return $found;
    }

    /**
     * The rest of a line that goes on at another price looks just like it, and whoever types an invoice by hand easily takes the wrong one of them. Then the goods have come from this supplier, only under another code.
     *
     * @param  Collection<int, InvoiceLine>  $lines  for which too little has come
     * @return array<int, array<string, BigDecimal>> by line the codes, and how much came under them that is in no invoice yet
     */
    private function elsewhere(Invoice $invoice, Collection $lines): array
    {
        $alike = $lines->isEmpty() ? [] : ChangeLine::alike($projectIds = $lines->pluck('project_id')->unique()->values()->all());
        if (! $refs = $lines->flatMap(fn (InvoiceLine $line) => $alike[$line->ref()] ?? [])->unique()->values()->all()) {
            return [];
        }
        $left = [];
        foreach (Coverage::load($projectIds, $invoice->supplier_id, draft: $invoice->isDraft() ? $invoice->id : null, refs: $refs) as $coverage) {
            $left += array_filter($coverage->open, fn (BigDecimal $quantity) => $quantity->isPositive());
        }
        $goods = [];
        foreach (ReceiptLine::with(ReceiptLine::ITEM)->findMany(array_keys($left)) as $came) {
            [$ref, $code] = [$came->ref(), $came->item()->code()];
            $goods[$ref][$code] = $left[$came->id]->plus($goods[$ref][$code] ?? 0);
        }

        return $lines->mapWithKeys(fn (InvoiceLine $line) => [$line->id => array_replace([], ...array_values(array_intersect_key($goods, array_flip($alike[$line->ref()] ?? []))))])->all();
    }

    /** @return array<string, array<string, string>> the price in the last order of this supplier, by "project.position" */
    private function orderPrices(Invoice $invoice, Collection $lines): array
    {
        return DB::table('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.order_id')->join('material_request_lines', 'material_request_lines.id', '=', 'purchase_order_lines.request_line_id')
            ->where('supplier_id', $invoice->supplier_id)->whereIn('project_id', $lines->pluck('project_id'))->whereNotNull('ordered_at')->where('purchase_orders.status', '!=', 'cancelled')->whereNotNull('price')
            ->orderBy('purchase_orders.id')->get(['project_id', 'estimate_line_id', 'extra_material_id', 'price'])
            ->mapWithKeys(fn (object $row) => ["{$row->project_id}.".Supply::ref($row) => [(string) decimal($row->price) => 'sifarişdə']])->all();
    }
}
