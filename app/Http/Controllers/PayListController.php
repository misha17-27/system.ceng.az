<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Rules\Amount;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\Money;
use App\Support\Money\PayList;
use App\Support\Notices;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Siyahı ilə ödə": the masters of one project on one page, with a box beside each of them. The same page is printed for their signatures. */
class PayListController extends Controller
{
    /** Buttons that write nothing: they put the debts into the empty boxes, or only count what stands in them. */
    private const HELPS = ['fill', 'count'];

    private const NOBODY = 'Heç kimə məbləğ yazılmayıb. Ödədiyiniz adamın qarşısında məbləği yazın.';

    public function __construct(private Money $money) {}

    public function show(Request $request, int $id)
    {
        $list = new PayList($this->project($request, $id));
        Notices::seen($request->user(), "wages:{$id}");

        return view('payments.list', ['project' => $list->project, 'list' => $list, 'accounts' => Cash::choices(), 'advances' => $list->project->isClosed() ? [] : $list->advances(self::sums($request->old('rows')))]);
    }

    /** @return array<int, BigDecimal> what is to be paid, by performer. What is wrong with any other sum is told at its box */
    private static function sums(mixed $rows): array
    {
        return collect(is_array($rows) ? $rows : [])->filter(fn (mixed $typed, int|string $who) => preg_match('/^\d{1,15}$/D', (string) $who) === 1)
            ->map(fn (mixed $typed) => Amount::money($typed))->filter()->all();
    }

    public function store(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        $rule = new Amount(allowZero: true, scale: 2);
        // One by one: "rows.*" is told after all the other fields, and the browser goes to the first mistake.
        $boxes = array_map(fn (int|string $who) => "rows.{$who}", is_array($request->input('rows')) ? array_keys($request->input('rows')) : []);
        $rows = array_fill_keys($boxes, ['nullable', $rule]);
        if (in_array($request->input('action'), self::HELPS, true)) {
            $request->validate(['rows' => 'nullable|array', ...$rows]);

            return $this->help($request, new PayList($project));
        }
        $data = $request->validate([
            'rows' => ['bail', 'required', 'array', function (string $field, array $typed, Closure $fail) use ($rule): void {
                // Whatever is no sum has its own text, at its own box.
                if (self::sums($typed) === [] && ! collect($typed)->contains(fn (mixed $sum) => $sum !== null && $rule->problem($sum) !== null)) {
                    $fail(self::NOBODY);
                }
            }],
            ...$rows,
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'account_id' => 'required|integer|exists:accounts,id',
            'advance' => 'nullable|string', 'version' => 'nullable|string',
            'photo' => Attachment::RULES,
            'form_key' => 'required|uuid',
        ], ['rows.required' => self::NOBODY, ...Attachment::TEXTS]);
        $payments = $this->money->payList($project, $request->user(), ['from_account_id' => (int) $data['account_id'], 'happened_on' => $data['happened_on'], 'form_key' => $data['form_key']], self::sums($data['rows']), $data['version'] ?? '', $data['advance'] ?? null, $request->file('photo'));

        return redirect()->route('deals', $id)->with($payments === null
            ? ['warning' => 'Bu siyahı artıq yazılıb, təkrar yazılmadı. Səhv varsa, həmin ödənişi geri alın.']
            : array_filter(['success' => "{$payments->count()} nəfərə ödəniş yazıldı, cəmi ".azn(Debts::sum($payments->pluck('amount'))).' AZN.', 'warning' => $this->money->warning($payments[0])]));
    }

    /** Back to the page with everything that was typed, and with the sum of it. The page will show the debts of now, so whoever has typed beside others is told first. */
    private function help(Request $request, PayList $list): RedirectResponse
    {
        $rows = $request->input('rows') ?? [];
        $list->mustBeAs($request->input('version') ?? '', self::sums($rows));
        if ($request->input('action') === 'fill') {
            foreach ($list->rows as $who => $row) {
                if (blank($rows[$who] ?? null) && $row->sums->debt->isPositive()) {
                    $rows[$who] = str_replace("\u{00A0}", '', azn($row->sums->debt));
                }
            }
        }
        $sums = self::sums($rows);
        // A browser gives no file away twice.
        $again = $request->hasFile('photo') ? ' Siyahının fotosunu yenidən seçin.' : '';

        return redirect()->route('payments.list', $list->project->id)->withInput([...$request->except(['_token', 'action', 'photo']), 'rows' => $rows])->with('warning', ($sums === []
            ? ($request->input('action') === 'fill' ? 'Heç kimə borc yoxdur. Avans verirsinizsə, məbləği özünüz yazın.' : self::NOBODY)
            : count($sums).' nəfər üçün cəmi '.azn(Debts::sum($sums)).' AZN yazılıb. Ödəniş hələ yazılmayıb: aşağıda tarixi və hesabı yoxlayın, sonra “Ödənişləri yaz” düyməsini basın.').$again);
    }
}
