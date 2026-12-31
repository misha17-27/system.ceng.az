<?php

namespace App\Support\Labour;

use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineLabour;
use App\Models\MontageAnswer;
use App\Models\Project;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\Money\Wages;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Installation that a supplier has sold together with his goods: how much of a price it is, and whether a master is paid for the same work. */
class Mounting
{
    /** What is written as the sum once somebody has said that there is no installation in a price after all. */
    public const NONE = '0';

    /**
     * How much of the price of goods is their installation. The invoice, its debt, its payments and its file stay as they are, so it may be written after the invoice was posted, too.
     *
     * @param  array{amount: ?string, quantity: ?string, estimate_line_id: ?int, reason?: ?string, form_key: string}  $data  amount: null while nobody knows it; estimate_line_id: null for the line of the goods themselves
     * @param  callable(InvoiceLine): void  $unchanged  refuses if the line is not what the person saw
     * @return bool false if just that is written there already
     */
    public function put(InvoiceLine $row, User $user, array $data, callable $unchanged): bool
    {
        return Money::exclusively(function () use ($row, $user, $data, $unchanged) {
            // Read again behind the lock: somebody may have posted or cancelled the invoice, or divided this very price.
            $row = InvoiceLine::with([...InvoiceLine::ITEM, 'invoice', 'project', 'labour'])->findOrFail($row->id);
            if ($row->invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['project' => 'Bu invoys ləğv edilib. Onun qiymətləri dəyişmir.']);
            }
            if ($row->project->isClosed()) {
                throw ValidationException::withMessages(['project' => "{$row->project->title()}: ".Project::CLOSED]);
            }
            [$last, $isPosted] = [$row->labour, ! $row->invoice->isDraft()];
            // Nobody but its author has read a draft, so there is nothing to give a reason for.
            $data = [...$data, 'estimate_line_id' => $data['estimate_line_id'] === $row->estimate_line_id ? null : $data['estimate_line_id'], 'reason' => $isPosted ? $data['reason'] ?? null : null];
            if ($last ? self::isSaid($last, $data) : $data['amount'] === self::NONE) {
                return false;
            }
            $unchanged($row);
            if (! self::leavesGoods($row, $data['amount'])) {
                throw ValidationException::withMessages(['amount' => 'Montaj sətrin məbləğindən ('.azn($row->total() ?? '0').' AZN) az olmalıdır: qalanı materialın öz qiymətidir.']);
            }
            if ($isPosted && $last && $data['reason'] === null && self::changes($last, $data)) {
                throw ValidationException::withMessages(['reason' => 'Əvvəl yazılanı dəyişirsiniz. Səbəbini yazın.']);
            }
            $row->labours()->create([...$data, 'user_id' => $user->id, 'form_key' => Labour::key([...$data, 'last' => $last?->id])]);
            if ($isPosted) {
                $said = $data['amount'] === self::NONE ? 'qiymətdə montaj yoxdur' : ($last ? 'qiymətin montaj hissəsi dəyişdirildi' : 'qiymətə montaj da daxildir');
                // Without the reason: it usually says a sum, so it stands next to the sums, see before().
                journal("{$row->invoice->title()}, {$row->item()->name}: {$said}", $row->project);
                self::tell([$row->project_id]);
            }

            return true;
        });
    }

    private static function isSaid(InvoiceLineLabour $last, array $data): bool
    {
        $same = fn (?string $old, ?string $new) => $old === null || $new === null ? $old === $new : BigDecimal::of($old)->isEqualTo($new);

        return $same($last->amount, $data['amount']) && $same($last->quantity, $data['quantity']) && $last->estimate_line_id === $data['estimate_line_id'];
    }

    /** Whether something that was known is different now. Whoever adds what nobody knew before has no reason to give. */
    private static function changes(InvoiceLineLabour $last, array $data): bool
    {
        // Until the sum is known, the line of the goods themselves stands there because nobody has chosen another one.
        $chosen = $last->amount !== null || $last->estimate_line_id !== null;

        return ! self::isSaid($last, [
            'amount' => $last->amount === null ? null : $data['amount'], 'quantity' => $last->quantity === null ? null : $data['quantity'], 'estimate_line_id' => $chosen ? $data['estimate_line_id'] : null,
        ]);
    }

    /** Whether the goods have cost something, too. What is nothing but installation is a line of its own. */
    public static function leavesGoods(InvoiceLine $row, ?string $amount): bool
    {
        return $amount === null || BigDecimal::of($amount)->isZero() || BigDecimal::of($amount)->isLessThan($row->total() ?? 0);
    }

    /** What stood there before the last change, and only what is different now. The line needs all its labours with their lines. */
    public static function before(InvoiceLine $row): string
    {
        [$was, $now, $item] = [$row->labours->slice(-2, 1)->first(), $row->labours->last(), $row->item()];
        if ($was->is($now)) {
            return '';
        }

        return implode(', ', array_filter([
            $was->amount === $now->amount ? null : match ($was->amount) {
                null => 'montajın məbləği yazılmayıb', '0.00' => 'montaj yoxdur', default => 'montaj '.azn($was->amount).' AZN'
            },
            $was->quantity === $now->quantity || $was->quantity === null ? null : qty($was->quantity).' '.($was->line ?? $item)->unit,
            $was->estimate_line_id === $now->estimate_line_id ? null : ($was->line ?? $item)->code().' '.($was->line ?? $item)->name,
        ]));
    }

    /** A mark of what stood in the form: the sum of the line, and what was known of the installation in it. */
    public static function version(InvoiceLine $row): string
    {
        return seen([$row->id, $row->quantity, $row->price, $row->labour?->id, $row->invoice->status]);
    }

    /**
     * "Eyni işdir?": whether the installation in this invoice is what the master is paid for. The last answer counts.
     *
     * @param  callable(): void  $unchanged  refuses if somebody has answered since
     * @return bool false if this was the answer already
     */
    public function answer(Deal $deal, InvoiceLine $row, User $user, string $answer, callable $unchanged): bool
    {
        return Labour::change($deal->project, function () use ($deal, $row, $user, $answer, $unchanged) {
            // Meanwhile the invoice may have been cancelled, or the installation in it is another work now.
            if (! array_key_exists("{$deal->id}.{$row->id}", $met = (new Wages([$deal->project_id]))->met)) {
                throw ValidationException::withMessages(['project' => 'Bu montaj daha bu razılaşmaya aid deyil: invoys ləğv edilib və ya dəyişdirilib.']);
            }
            if ($met["{$deal->id}.{$row->id}"] === $answer) {
                return false;
            }
            $unchanged();
            MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $row->id, 'answer' => $answer, 'user_id' => $user->id]);
            journal("{$deal->said()}. {$row->invoice->title()}, montaj: ".MontageAnswer::QUESTION.' '.MontageAnswer::ANSWERS[$answer], $deal->project);

            return true;
        });
    }

    /**
     * What the page of the terms asks and shows: the installation in posted invoices on the same line of the estimate.
     *
     * @return Collection<int, object{row: InvoiceLine, volume: BigDecimal, amount: ?BigDecimal, back: BigDecimal, answer: ?MontageAnswer, version: string}> the oldest invoice first; amount: null while nobody has divided the price; back: see Wages::$montage
     */
    public static function of(Deal $deal, Wages $wages): Collection
    {
        $found = array_filter($wages->montage, fn (object $montage) => array_key_exists("{$deal->id}.{$montage->id}", $wages->met));
        if ($found === []) {
            return collect();
        }
        $rows = InvoiceLine::with(['invoice.supplier', ...InvoiceLine::ITEM])->findMany(array_keys($found))->keyBy('id');
        $answers = MontageAnswer::with('user')->where('deal_id', $deal->id)->whereIntegerInRaw('invoice_line_id', array_keys($found))->orderBy('id')->get()->keyBy('invoice_line_id');

        return collect($found)->map(fn (object $montage) => (object) [
            'row' => $rows[$montage->id], 'volume' => $montage->volume, 'amount' => $montage->amount, 'back' => $montage->back, 'answer' => $answers->get($montage->id), 'version' => self::seenAnswer($answers->get($montage->id)),
        ])->values();
    }

    /** @return Builder<Deal> the terms that somebody still has to say this about: the same as Wages::$asked, for a list that takes them out of the database */
    public static function unanswered(): Builder
    {
        $line = 'case when invoice_lines.is_labour then invoice_lines.estimate_line_id else coalesce(part.estimate_line_id, invoice_lines.estimate_line_id) end';
        // The marks are few, and the terms and the lines of all invoices are many, so it goes from the marks to the terms and not the other way round.
        $asked = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->leftJoin('invoice_line_labours as part', fn ($join) => $join->on('part.invoice_line_id', '=', 'invoice_lines.id')->whereRaw('part.id = (select max(id) from invoice_line_labours where invoice_line_id = invoice_lines.id)'))
            ->join('deals as terms', fn ($join) => $join->whereRaw("terms.estimate_line_id = {$line}")->on(aside('terms.project_id'), '=', 'invoice_lines.project_id'))
            ->whereRaw('invoice_lines.id in (select id from invoice_lines where is_labour union select invoice_line_id from invoice_line_labours)')->where('invoices.status', 'posted')
            ->where(fn (Query $montage) => $montage->where('invoice_lines.is_labour', true)->orWhereNull('part.amount')->orWhere('part.amount', '>', 0))
            ->whereNotExists(fn (Query $answer) => $answer->selectRaw('1')->from('montage_answers')->whereColumn('montage_answers.deal_id', 'terms.id')->whereColumn('montage_answers.invoice_line_id', 'invoice_lines.id'));

        // Terms that end before they begin are in force on no day.
        return Deal::whereIn('deals.id', $asked->select('terms.id'))->where(fn (Builder $days) => $days->whereNull('deals.ends_on')->orWhereColumn('deals.ends_on', '>=', 'deals.starts_on'));
    }

    /** A mark of the answer that stood on the page. */
    public static function seenAnswer(?MontageAnswer $answer): string
    {
        return seen(['montage', $answer?->id]);
    }

    /**
     * Whose work is in this invoice, too. If it is cancelled, what they have earned counts again, so the page names them before.
     *
     * @return Collection<int, Deal> with their performers and lines
     */
    public static function linked(Invoice $invoice): Collection
    {
        $lines = DB::table('invoice_lines')->where('invoice_id', $invoice->id)
            ->where(fn (Query $montage) => $montage->where('is_labour', true)->orWhereExists(fn (Query $part) => $part->selectRaw('1')->from('invoice_line_labours')->whereColumn('invoice_line_labours.invoice_line_id', 'invoice_lines.id')))->pluck('project_id', 'id');
        if ($lines->isEmpty()) {
            return collect();
        }
        $wages = new Wages($lines->unique()->values()->all());
        $found = [];
        foreach ($wages->met as $pair => $answer) {
            [$deal, $line] = array_map(intval(...), explode('.', $pair));
            // As long as nobody has divided the price, whatever he has earned waits for it, unless it is another work.
            if ($lines->has($line) && ($answer === 'same' || $wages->montage[$line]->amount === null && $answer === null && $wages->deals[$deal]->held->isPositive())) {
                $found[] = $deal;
            }
        }

        return $found === [] ? collect() : Deal::with(Deal::NAMED)->whereIntegerInRaw('id', $found)->orderBy('id')->get()->toBase();
    }

    /**
     * What an invoice says about installation changes what masters are owed and what is asked about them. Whoever follows that hears of it when the money is written:
     * the project has a lock of its own, and nobody waits for it while he holds that of the money.
     *
     * @param  iterable<int>  $projectIds
     */
    public static function tell(iterable $projectIds): void
    {
        DB::afterCommit(function () use ($projectIds) {
            foreach (Project::whereIn('id', $projectIds)->where('status', '!=', 'closed')->whereExists(Deal::selectRaw('1')->whereColumn('deals.project_id', 'projects.id'))->get() as $project) {
                rescue(fn () => Labour::change($project, fn () => null));
            }
        });
    }
}
