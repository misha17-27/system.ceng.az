<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PricesLines;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\PriceChange;
use App\Rules\Amount;
use App\Support\Estimate\Estimates;
use App\Support\Text;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The lines of an estimate after it is here: typed in by hand in a tender, and the purchase and labour prices of any of them. */
class EstimateLineController extends Controller
{
    use PricesLines;

    private const PRICES = ['purchase' => 'purchase_price', 'labor' => 'labor_price'];

    public function __construct(private Estimates $estimates) {}

    public function create(Request $request, int $id)
    {
        $estimate = $this->handmade($request, $id);
        $last = $estimate->lines()->reorder()->orderByDesc('position')->first();
        // Lines are typed one after another, mostly for the same building and section.
        $line = (new EstimateLine)->forceFill(['site_id' => $last?->site_id, 'section' => $last?->section, 'kind' => $last?->kind ?? 'both', 'unit' => $last?->unit]);

        return $this->form($estimate, $line);
    }

    public function edit(Request $request, int $id, int $line)
    {
        $estimate = $this->handmade($request, $id);

        return $this->form($estimate, $estimate->lines()->findOrFail($line));
    }

    private function form(Estimate $estimate, EstimateLine $line)
    {
        return view('estimates.line', [
            'estimate' => $estimate, 'project' => $estimate->project, 'line' => $line, 'sites' => $estimate->project->sites, 'version' => self::version($line->withoutRelations()),
            'offer' => $estimate->project->offers()->first(),
        ]);
    }

    private function validated(Request $request, Estimate $estimate): array
    {
        $price = ['nullable', new Amount(allowZero: true)];
        $data = $request->validate([
            'site_id' => ['required', 'integer', Rule::exists('sites', 'id')->where('project_id', $estimate->project_id)],
            'section' => 'required|string|max:200',
            'name' => 'required|string|max:300',
            'spec' => 'nullable|string|max:300',
            'kind' => ['required', Rule::in(array_keys(EstimateLine::KINDS))],
            'unit' => 'required|string|max:20',
            'quantity' => ['required', new Amount],
            'note' => 'nullable|string|max:300',
            'sale_price' => $price, 'purchase_price' => $price, 'labor_price' => $price,
        ]);
        foreach (['quantity', 'sale_price', 'purchase_price', 'labor_price'] as $field) {
            $data[$field] = isset($data[$field]) ? (string) Amount::parse($data[$field]) : null;
        }
        // A text pasted from elsewhere brings its double spaces along. The estimate goes to Excel and back, and there they are lost.
        foreach (['section', 'name', 'spec', 'unit', 'note'] as $field) {
            $data[$field] = isset($data[$field]) ? Text::clean($data[$field]) : null;
        }
        // Once there is an offer, the sale price is written there. In two places it would soon be two prices.
        if ($estimate->project->offers()->exists()) {
            unset($data['sale_price']);
        }

        return [...$data, 'site_id' => (int) $data['site_id']];
    }

    /** @param array<string, string> $said */
    private function saved(Request $request, Estimate $estimate, array $said): RedirectResponse
    {
        // The offer was started while the form was open, so the box for the sale price was still there.
        $lost = $request->filled('sale_price') && $estimate->project->offers()->exists() ? ['warning' => 'Satış qiyməti yazılmadı: təklif artıq hazırlanır. Onu təklifdə yazın.'] : [];

        return redirect()->route('estimates.show', $estimate->id)->with([...$said, ...$lost]);
    }

    public function store(Request $request, int $id)
    {
        $estimate = $this->handmade($request, $id);
        $line = $this->estimates->add($estimate, $this->validated($request, $estimate));

        return $this->saved($request, $estimate, $line->wasRecentlyCreated ? ['success' => "{$line->code()} əlavə edildi."] : ['warning' => "{$line->code()} artıq əlavə edilib, təkrar yazılmadı."]);
    }

    public function update(Request $request, int $id, int $line)
    {
        $estimate = $this->handmade($request, $id);
        try {
            $found = $estimate->lines()->findOrFail($line);
            $this->estimates->change($found, $this->validated($request, $estimate), $request->user(), fn () => $this->guardVersion($request, $found->withoutRelations()));
        } catch (ModelNotFoundException) {
            // A colleague has just deleted it. What was typed is not lost: it stands in the form for a new line.
            abort_if(EstimateLine::whereKey($line)->exists(), 404);

            return redirect()->route('estimates.line', $id)->withInput($request->except(['_method', 'version']))->with('warning', 'Bu sətir siz yazarkən silinib. Yazdıqlarınız aşağıda qalıb: lazımdırsa, onu yeni mövqe kimi əlavə edin.');
        }

        return $this->saved($request, $estimate, ['success' => 'Dəyişiklik saxlanıldı.']);
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $estimate = $this->handmade($request, $id);
        // A second press finds nothing, and that is just what was asked for.
        if ($found = $estimate->lines()->find($line)) {
            $this->estimates->drop($found);
        }

        return redirect()->route('estimates.show', $id)->with('success', 'Sətir silindi.');
    }

    public function prices(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id);
        $lines = $estimate->lines()->with('site')->get()->toBase();
        $filter = $this->filter($request);
        $found = $lines->filter($this->estimated($estimate, $filter));
        $page = $this->paged($found->values(), size: self::LINES);

        return view('estimates.prices', [
            'estimate' => $estimate, 'project' => $estimate->project, 'lines' => $page, 'found' => $found->count(), 'incomplete' => $lines->filter(fn (EstimateLine $line) => $line->unitCost() === null)->count(),
            'sites' => $lines->pluck('site')->unique('id')->sortBy('code'), 'filter' => $filter, 'version' => self::mark($page->getCollection()), 'edits' => ! $estimate->project->isClosed() && $estimate->project->status !== 'lost',
            'changes' => PriceChange::with(['user', 'line.site'])->whereIn('estimate_line_id', EstimateLine::where('estimate_id', $estimate->id)->select('id'))->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'tarixce')->withQueryString()->fragment('tarixce'),
        ]);
    }

    private function estimated(Estimate $estimate, array $filter): Closure
    {
        return $this->chosen($filter, $estimate->project->sites, fn (EstimateLine $line) => $line->unitCost() === null);
    }

    /** @param Collection<int, EstimateLine> $lines */
    private static function mark(Collection $lines): string
    {
        return seen($lines->map(fn (EstimateLine $line) => [$line->id, $line->purchase_price, $line->labor_price])->values());
    }

    public function savePrices(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id);
        $this->mustBeOpen($estimate->project);
        $typed = $this->typed($request, $estimate);
        $changed = $this->estimates->setCosts($estimate, $typed, $request->user(), function (Collection $lines) use ($request, $typed) {
            if ($request->input('version') !== self::mark($lines) && ! $lines->every(fn (EstimateLine $line) => is_written($line, $typed[$line->id]))) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bu qiymətləri dəyişib. Yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });
        $said = match (true) {
            $changed > 0 => ['success' => "{$changed} mövqenin qiyməti dəyişdi."],
            $this->onTheWay($request) => [],
            default => ['success' => 'Heç bir qiymət dəyişmədi.'],
        };
        $lines = $estimate->lines()->get();
        $found = $lines->filter($this->estimated($estimate, $this->nextFilter($request)));

        return redirect()->route('estimates.prices', [$id, ...$this->onward($request, collect($lines->modelKeys()), collect($found->modelKeys()), array_keys($typed))])->with($said);
    }

    /** @return array<int, array<string, ?string>> an empty box means that the price is not known, and zero means zero */
    private function typed(Request $request, Estimate $estimate): array
    {
        $prices = $problems = [];
        foreach ((array) $request->input('lines', []) as $line => $boxes) {
            foreach (array_intersect_key(self::PRICES, (array) $boxes) as $box => $field) {
                $text = trim((string) $boxes[$box]);
                $problems["lines.{$line}.{$box}"] = $text === '' ? null : (new Amount(allowZero: true))->problem($text);
                $prices[(int) $line][$field] = $text === '' ? null : Amount::parse($text)?->__toString();
            }
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }

        return $prices;
    }
}
