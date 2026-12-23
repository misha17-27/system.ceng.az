<?php

namespace App\Http\Controllers;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\PriceChange;
use App\Rules\Amount;
use App\Support\Estimates;
use App\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The lines of an estimate after it is here: typed in by hand in a tender, and the purchase and labour prices of any of them. */
class EstimateLineController extends Controller
{
    private const PRICES = ['purchase' => 'purchase_price', 'labor' => 'labor_price'];

    /** Every line has two boxes to type in. */
    private const LINES = 100;

    public function __construct(private Estimates $estimates) {}

    /** A file that somebody has sent never changes. Only what was typed here does, and only until the customer has answered. */
    private function handmade(Request $request, int $id): Estimate
    {
        $estimate = $this->estimate($request, $id);
        abort_unless($estimate->isHandmade(), 404);
        $this->mustBeUndecided($estimate->project);

        return $estimate;
    }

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
        return view('estimates.line', ['estimate' => $estimate, 'project' => $estimate->project, 'line' => $line, 'sites' => $estimate->project->sites, 'version' => self::version($line->withoutRelations())]);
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
            'sale_price' => $price, 'purchase_price' => $price, 'labor_price' => $price,
        ]);
        foreach (['quantity', 'sale_price', 'purchase_price', 'labor_price'] as $field) {
            $data[$field] = isset($data[$field]) ? (string) Amount::parse($data[$field]) : null;
        }

        return ['spec' => null, ...$data, 'site_id' => (int) $data['site_id']];
    }

    public function store(Request $request, int $id)
    {
        $estimate = $this->handmade($request, $id);
        $line = $this->estimates->add($estimate, $this->validated($request, $estimate));

        return redirect()->route('estimates.show', $id)->with(...$line->wasRecentlyCreated ? ['success', "{$line->code()} əlavə edildi."] : ['warning', "{$line->code()} artıq əlavə edilib, təkrar yazılmadı."]);
    }

    public function update(Request $request, int $id, int $line)
    {
        $estimate = $this->handmade($request, $id);
        $found = $estimate->lines()->findOrFail($line);
        $this->estimates->change($found, $this->validated($request, $estimate), $request->user(), fn () => $this->guardVersion($request, $found->withoutRelations()));

        return redirect()->route('estimates.show', $id)->with('success', 'Dəyişiklik saxlanıldı.');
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
        $words = array_filter(explode(' ', Text::fold($filter['q'] ?? '')));
        $found = $lines->filter(fn (EstimateLine $line) => (! isset($filter['bina']) || $line->site->code === $filter['bina']) && (! isset($filter['natamam']) || $line->unitCost() === null)
            && ($words === [] || collect($words)->every(fn (string $word) => str_contains(Text::fold("{$line->code()} {$line->name} {$line->spec} {$line->section}"), $word))));
        $page = $this->paged($found->values(), size: self::LINES);

        return view('estimates.prices', [
            'estimate' => $estimate, 'project' => $estimate->project, 'lines' => $page, 'found' => $found->count(), 'incomplete' => $lines->filter(fn (EstimateLine $line) => $line->unitCost() === null)->count(),
            'sites' => $lines->pluck('site')->unique('id')->sortBy('code'), 'filter' => $filter, 'version' => self::mark($page->getCollection()), 'edits' => ! $estimate->project->isClosed() && $estimate->project->status !== 'lost',
            'changes' => PriceChange::with(['user', 'line.site'])->whereIn('estimate_line_id', $estimate->lines()->reorder()->select('id'))->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'tarixce')->withQueryString()->fragment('tarixce'),
        ]);
    }

    private function filter(Request $request): array
    {
        $text = fn (string $key) => is_string($request->input($key)) ? trim(mb_substr($request->input($key), 0, 100)) : '';

        return array_filter(['q' => $text('q'), 'bina' => $text('bina'), 'natamam' => $text('natamam')], fn (string $value) => $value !== '');
    }

    /** @param Collection<int, EstimateLine> $lines */
    private static function mark(Collection $lines): string
    {
        return md5(json_encode($lines->map(fn (EstimateLine $line) => [$line->id, $line->purchase_price, $line->labor_price])->values()));
    }

    public function savePrices(Request $request, int $id)
    {
        $estimate = $this->estimate($request, $id);
        $this->mustBeOpen($estimate->project);
        $changed = $this->estimates->setCosts($estimate, $this->typed($request, $estimate), $request->user(), function (Collection $lines) use ($request) {
            if ($request->input('version') !== self::mark($lines)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bu qiymətləri dəyişib. Yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });
        $back = [$id, ...$this->filter($request), ...array_filter(['sehife' => $request->integer('sehife')], fn (int $page) => $page > 1)];

        return redirect()->route('estimates.prices', $back)->with('success', $changed ? "{$changed} mövqenin qiyməti dəyişdi." : 'Heç bir qiymət dəyişmədi.');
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
