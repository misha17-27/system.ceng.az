<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Rules\Amount;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeRows;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Change\ChangeTable;
use App\Support\Change\Entry;
use App\Support\Drawing\DrawingCheck;
use App\Support\Role;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** What a request changes in the estimates: its rows, the sum, and what becomes of the material that is too much then. */
class ChangeLineController extends Controller
{
    use FindsChanges;

    /** So many lines are offered at a time. The others are found by their name. */
    private const OFFERED = 50;

    /** A colleague has dropped it from the request. */
    private const GONE = 'Bu mövqe sorğudan artıq silinib.';

    public function __construct(private Changes $changes) {}

    /** Its numbers can be written only while it is counted: what the director or the customer reads must not change under their eyes. */
    private function countable(Request $request, int $id): Change
    {
        $change = $this->undecidedChange($request, $id);
        if (! $change->isCounting()) {
            throw new HttpResponseException($this->back($change)->with('warning', 'Bu sorğunun hesabı bitib. Rəqəmləri dəyişmək üçün onu əvvəlcə yenidən hesablamağa qaytarmaq lazımdır.'.$this->typedLine($request)));
        }

        return $change;
    }

    /** A contract can be signed before the first estimate is loaded, and until then a line has no place to go to. The list says what to do. */
    private function mustHaveEstimate(Change $change): void
    {
        if ($change->project->estimates->isEmpty()) {
            throw new HttpResponseException(redirect()->route('changes.line', $change->id)->with('warning', 'Smeta olmadan mövqe yazmaq olmaz.'));
        }
    }

    /** A line of the estimate, a new one, or first the list of all that can be changed. */
    public function create(Request $request, int $id)
    {
        $change = $this->countable($request, $id);
        if ($request->query('setir') !== null) {
            $row = $this->ownRow($request, $change);

            return $row ? $this->newForm($request, $change, $row) : $this->back($change)->with('warning', self::GONE);
        }
        $ref = $this->word($request, 'movqe');
        if ($ref === '') {
            return $request->query('yeni') === null ? $this->pick($request, $change) : $this->newForm($request, $change, $this->blank($change));
        }
        $item = Items::find($change->project, $ref, $request->user(), withWorks: true);
        if ($item instanceof EstimateLine) {
            return $this->lineForm($change, $item);
        }
        // It may be a line of the estimate by now, or stand in this request already.
        $known = $item->line_id === null ? $change->lines()->firstWhere('extra_material_id', $item->id) : null;
        if ($item->line_id !== null || $known) {
            return redirect()->route('changes.line', [$id, ...$known ? ['setir' => $known->id] : ['movqe' => $item->line_id]]);
        }

        return $this->newForm($request, $change, $this->bought($change, $item));
    }

    /** A new line of this request, by the address. Null: it is not there any more. */
    private function ownRow(Request $request, Change $change): ?ChangeLine
    {
        abort_unless(preg_match('/^[0-9]{1,15}$/', $id = $this->word($request, 'setir')) === 1, 404);

        return $change->lines()->with('extraMaterial.site')->whereNull('estimate_line_id')->whereNull('from_line_id')->find((int) $id);
    }

    private function pick(Request $request, Change $change)
    {
        $project = $change->project->load('sites');
        [$site, $text] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $chosen = $project->sites->firstWhere('code', '===', $site)?->code ?? '';
        $isEmpty = $project->estimates->isEmpty();
        $nothing = 'Layihənin smetası hələ yüklənməyib. '.($request->user()->importsEstimates() ? 'Əvvəlcə layihənin səhifəsində “Smeta yüklə” düyməsini basın. ' : '')
            .($request->user()->editsSchedule() ? 'Yalnız məbləğ və ya müddət dəyişirsə, bunu sorğunun səhifəsində yazın.' : 'Yalnız məbləğ dəyişirsə, bunu sorğunun səhifəsində yazın. Müddəti layihə rəhbəri yazır.');
        $found = $isEmpty ? collect() : Items::search($project, $chosen, $text, withExtrasFor: $request->user(), withWorks: true, withRemoved: true)->reject(fn (EstimateLine|ExtraMaterial $item) => $item instanceof ExtraMaterial && $item->line_id !== null)
            // Most of all something is changed that is there. What was taken out is found among the last ones.
            ->sortBy(fn (EstimateLine|ExtraMaterial $item) => match (true) { $item instanceof ExtraMaterial => 1, $item->isRemoved() => 2, default => 0 })->values();
        $items = $found->take(self::OFFERED);
        $said = $change->lines()->get()->groupBy(fn (ChangeLine $row) => (string) ($row->estimate_line_id ?? $row->from_line_id ?? "e{$row->extra_material_id}"));

        return view('items.lines', [
            'title' => 'Hansı mövqe dəyişir?', 'intro' => 'Mövqeni tapın və üzərinə basın. Əvvəllər smetadan çıxarılan mövqelər və smetadan kənar materiallar da buradadır.', 'back' => route('changes.show', $change->id), 'backText' => $change->title(),
            'button' => $isEmpty ? null : ['Yeni mövqe', route('changes.line', [$change->id, 'yeni' => 1])], 'sites' => $project->sites, 'chosen' => $chosen, 'query' => $text, 'items' => $items, 'total' => $found->count(),
            'empty' => $isEmpty ? $nothing : 'Bu layihənin smetasında hələ mövqe yoxdur.', 'unfound' => $isEmpty ? $nothing : 'Uyğun mövqe tapılmadı. Başqa söz yazın. Smetada belə iş yoxdursa, “Yeni mövqe” düyməsini basın.',
            'to' => fn (EstimateLine|ExtraMaterial $item) => route('changes.line', [$change->id, 'movqe' => $item->ref()]),
            'beside' => $items->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => $item instanceof ExtraMaterial || $item->isRemoved() ? 'smetada yoxdur' : qty($item->plan())." {$item->unit}"]),
            'notes' => $items->filter(fn (EstimateLine|ExtraMaterial $item) => isset($said[$item->ref()]))->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => ['Bu sorğuda: '.ChangeRows::words($said[$item->ref()])]]),
        ]);
    }

    /** What this request says about a line, or another open one: with the part that goes on with it at another price. */
    private static function about(EstimateLine $line): callable
    {
        return fn ($query) => $query->where(fn (Builder $query) => $query->where('estimate_line_id', $line->id)->orWhere('from_line_id', $line->id));
    }

    /** What stood on the page about the line, in the estimate and in this request. */
    private static function mark(Change $change, EstimateLine $line): string
    {
        $rows = $change->lines()->where(self::about($line))->get()->map(fn (ChangeLine $row) => $row->only(['what', 'quantity', 'sale_price']));

        return seen([$line->only(['quantity', 'sale_price', 'removed_in']), $rows->all()]);
    }

    private function lineForm(Change $change, EstimateLine $line)
    {
        $project = $change->project;
        $rows = $change->lines()->where(self::about($line))->get()->toBase();
        // It was taken out or has come back since this was written: the number there is not the one that the form asks for now.
        $isFitting = $rows->isNotEmpty() && $rows->contains(fn (ChangeLine $row) => $row->isNew() && $row->estimate_line_id !== null) === $line->isRemoved();
        $done = ChangeCheck::done($project, [$line->id])[$line->id] ?? BigDecimal::zero();
        // A line and what goes on with it at another price are one work, and are compared with what is done together.
        [$kin, $mains] = DrawingCheck::kin($project);
        $main = $mains[$line->id] ?? $line->id;

        return view('changes.line', [
            'change' => $change, 'project' => $project, 'line' => $line, 'rows' => $rows, 'said' => $isFitting ? ChangeRows::said($rows) : null, 'signed' => ChangeTable::signed([$line])[$line->id] ?? null,
            'touched' => $rows->isEmpty() ? [] : array_column(array_filter((new ChangeCheck($change))->touched(), fn (object $one) => $one->url === ChangeCheck::urlOf($rows->first())), 'text'),
            'done' => $done, 'isWorked' => $done->isPositive() || ChangeCheck::used($project, [$line->id]) !== [], 'version' => self::mark($change, $line),
            'parts' => collect(EstimateLine::ofProject($project, array_diff([$main, ...array_keys($kin[$main] ?? [])], [$line->id]))),
            'others' => Change::open()->where('project_id', $project->id)->whereKeyNot($change->id)->whereHas('lines', self::about($line))->with(['lines' => self::about($line)])->orderBy('number')->get(),
        ]);
    }

    /** Lines are typed one after another, mostly for the same building and the same section. */
    private function blank(Change $change): ChangeLine
    {
        $last = $change->lines()->whereNull('estimate_line_id')->whereNull('from_line_id')->reorder()->orderByDesc('id')->first();

        return new ChangeLine(['estimate_id' => $last?->estimate_id, 'site_id' => $last?->site_id ?? $change->site_id, 'section' => $last?->section, 'kind' => $last?->kind ?? 'both']);
    }

    /** A material outside the estimate: what is known of it stands in the form already, with as much as was bought or ordered. */
    private function bought(Change $change, ExtraMaterial $extra): ChangeLine
    {
        $need = Supply::needs($change->project, [$extra])[$extra->ref()];
        $quantity = $need->provided()->isPositive() ? $need->provided() : $need->requested;
        $parent = $extra->parent;

        return (new ChangeLine([
            'estimate_id' => $parent?->estimate_id, 'site_id' => $extra->site_id, 'section' => $parent?->section, 'name' => $extra->name, 'unit' => $extra->unit, 'kind' => 'material',
            'extra_material_id' => $extra->id, 'quantity' => $quantity->isPositive() ? (string) $quantity : null,
        ]))->setRelation('extraMaterial', $extra);
    }

    private function newForm(Request $request, Change $change, ChangeLine $row)
    {
        $this->mustHaveEstimate($change);
        $project = $change->project;
        $sections = EstimateLine::whereIn('estimate_id', $project->estimates->modelKeys())->whereNull('removed_in')->distinct()->orderBy('section')->limit(200)->pluck('section');

        return view('changes.new', [
            'change' => $change, 'project' => $project, 'row' => $row, 'material' => $row->extraMaterial, 'estimates' => $project->estimates, 'sites' => $project->sites, 'sections' => $sections, 'version' => $row->exists ? self::version($row->withoutRelations()) : null,
            'action' => route('changes.line', [$change->id, ...match (true) { $row->exists => ['setir' => $row->id], $row->extra_material_id !== null => ['movqe' => "e{$row->extra_material_id}"], default => ['yeni' => 1] }]),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $change = $this->countable($request, $id);
        $ref = $this->word($request, 'movqe');
        if ($request->query('setir') !== null) {
            return $this->storeNew($request, $change, $this->ownRow($request, $change), null);
        }
        $item = $ref === '' ? null : Items::find($change->project, $ref, $request->user(), withWorks: true);

        return $item instanceof EstimateLine ? $this->storeLine($request, $change, $item) : $this->storeNew($request, $change, new ChangeLine, $item);
    }

    private function storeLine(Request $request, Change $change, EstimateLine $line): RedirectResponse
    {
        // Of a line that is there the form asks for the difference, and of one that is gone for the whole volume.
        if ($request->has('whole') !== $line->isRemoved()) {
            return redirect()->route('changes.line', [$change->id, 'movqe' => $line->ref()])->with('warning', ($line->isRemoved() ? 'Bu mövqe artıq smetadan çıxarılıb.' : 'Bu mövqe artıq smetaya qaytarılıb.').' Yazdıqlarınız saxlanılmadı: həcmi yenidən yoxlayın.');
        }
        $sum = $change->amount;
        $isWritten = $this->changes->put($change, $request->user(), $line, $this->difference($request, $change, $line), function () use ($request, $change, $line): void {
            if ($request->input('version') !== self::mark($change, $line)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bu mövqeni dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });

        return $this->toRow($change, $sum, fn (ChangeLine $row) => in_array($line->id, [$row->estimate_line_id, $row->from_line_id], true))
            ->with(...$isWritten ? ['success', "{$line->code()} sorğuya yazıldı. Smeta yalnız təsdiqdən sonra dəyişəcək."] : ['warning', "{$line->code()} haqqında bu artıq yazılıb, heç nə dəyişmədi."]);
    }

    /** @return array{quantity?: ?string, price?: ?string, isOut?: bool} what was said about a line that the estimate has or had, see Changes::put() */
    private function difference(Request $request, Change $change, EstimateLine $line): array
    {
        if ($request->query('cixar') !== null) {
            return ['isOut' => true];
        }
        $number = fn (array $data, string $field) => isset($data[$field]) ? (string) Amount::parse($data[$field]) : null;
        if ($line->isRemoved()) {
            $data = $request->validate(['quantity' => ['required', new Amount], 'price' => ['required', new Amount(allowZero: true)]], ['quantity.required' => 'Smetada nə qədər olacaq? Rəqəm yazın.', 'price.required' => 'Satış qiymətini yazın.']);

            return ['quantity' => $number($data, 'quantity'), 'price' => $number($data, 'price')];
        }
        $this->dropLeftOver($request, 'quantity', ChangeRows::said($change->lines()->where(self::about($line))->get())['quantity']->abs());
        $data = $request->validate([
            'way' => ['required', Rule::in(['more', 'less', 'same'])],
            'quantity' => [Rule::when($request->input('way') === 'same', 'nullable|prohibited', 'required'), new Amount], 'price' => ['nullable', 'required_if:way,same', new Amount(allowZero: true)],
        ], [
            'way.required' => 'Həcm artır, yoxsa azalır? Seçin.', 'quantity.required' => 'Nə qədər? Fərqi rəqəmlə yazın.', 'quantity.prohibited' => 'Həcm dəyişmirsə, bu xananı boşaldın. Dəyişirsə, “Artır” və ya “Azalır” seçin.',
            'price.required_if' => 'Həcm dəyişmirsə, yeni qiyməti yazın.',
        ]);
        $quantity = $number($data, 'quantity');

        return ['quantity' => $data['way'] === 'less' ? "-{$quantity}" : $quantity, 'price' => $number($data, 'price')];
    }

    /** @param ?ChangeLine $row null: a colleague has dropped it while the form was open */
    private function storeNew(Request $request, Change $change, ?ChangeLine $row, ?ExtraMaterial $extra): RedirectResponse
    {
        if ($row === null) {
            return redirect()->route('changes.line', [$change->id, 'yeni' => 1])->withInput($request->except('version'))->with('warning', 'Bu mövqe siz yazarkən sorğudan silinib. Yazdıqlarınız aşağıda qalıb: lazımdırsa, onu yeni mövqe kimi əlavə edin.');
        }
        $this->mustHaveEstimate($change);
        [$said, $sum] = [$this->newLine($request, $change, $row, $row->exists ? $row->extraMaterial : $extra), $change->amount];
        if ($row->exists) {
            // Read once more under the lock: what was found before it may be old by now.
            $isWritten = $this->changes->put($change, $request->user(), $row, $said, fn () => $this->guardVersion($request, $change->lines()->findOrFail($row->id)));
        } else {
            $said += $request->validate(['form_key' => 'required|uuid']);
            $isWritten = $this->changes->put($change, $request->user(), null, $said, fn () => null);
            $row = $change->lines()->firstWhere('form_key', $said['form_key']);
        }

        return $this->toRow($change, $sum, fn (ChangeLine $one) => $one->id === $row->id)
            ->with(...$isWritten ? ['success', "“{$said['name']}” sorğuya yazıldı. Smetaya yalnız təsdiqdən sonra düşəcək."] : ['warning', "“{$said['name']}” artıq yazılıb, təkrar yazılmadı."]);
    }

    /** @return array<string, mixed> a line that the estimate does not have, see Changes::put(). Of a material that was bought already the building and the unit are known */
    private function newLine(Request $request, Change $change, ChangeLine $row, ?ExtraMaterial $extra): array
    {
        $project = $change->project;
        [$price, $estimates] = [['nullable', new Amount(allowZero: true)], $project->estimates];
        $data = $request->validate([
            ...$estimates->count() > 1 ? ['estimate_id' => ['required', 'integer', Rule::in($estimates->modelKeys())]] : [],
            ...$extra ? [] : ['site_id' => ['required', 'integer', Rule::in($project->sites->modelKeys())], 'unit' => 'required|string|max:20'],
            'section' => 'required|string|max:200', 'name' => 'required|string|max:300', 'spec' => 'nullable|string|max:300', 'kind' => ['required', Rule::in(array_keys(EstimateLine::KINDS))],
            'quantity' => ['required', new Amount], 'price' => ['required', new Amount(allowZero: true)],
            // Whoever does not see the costs has no boxes for them, and does not write over what a colleague has written there.
            ...$request->user()->seesCosts() ? ['purchase_price' => $price, 'labor_price' => $price, 'note' => 'nullable|string|max:300'] : [],
        ], ['section.required' => 'Bölməni yazın.', 'name.required' => 'İşin və ya materialın adını yazın.', 'unit.required' => 'Nə ilə ölçülür? Məsələn: m², m³, ədəd.', 'quantity.required' => 'Nə qədər lazımdır? Rəqəm yazın.', 'price.required' => 'Satış qiymətini yazın. Sifarişçi bunun üçün pul vermirsə, 0 yazın.', 'site_id.required' => 'Binanı seçin.']);
        foreach (['quantity', 'price', 'purchase_price', 'labor_price'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = isset($data[$field]) ? (string) Amount::parse($data[$field]) : null;
            }
        }
        // A text pasted from elsewhere brings its double spaces along. The estimate goes to Excel and back, and there they are lost.
        foreach (['section', 'name', 'spec', 'unit', 'note'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = isset($data[$field]) ? Text::clean($data[$field]) : null;
            }
        }
        $line = [
            'spec' => null, 'estimate_id' => (int) ($data['estimate_id'] ?? $estimates->sole()->id), 'site_id' => $extra?->site_id ?? (int) $data['site_id'], 'unit' => $extra?->unit ?? $data['unit'], 'extra_material_id' => $extra?->id, 'sale_price' => $data['price'],
            ...Arr::except($data, ['estimate_id', 'site_id', 'unit', 'price']),
        ];
        $this->mustBeNew($change, $row, $line, $request->input('form_key'));

        return $line;
    }

    /**
     * The same work in the same section stands in the estimate already, or in this request: under two numbers it would be counted twice.
     *
     * @param  ?string  $key  of the form: what it has written with the first press is not another line
     */
    private function mustBeNew(Change $change, ChangeLine $row, array $line, ?string $key): void
    {
        $isSame = fn (EstimateLine|ChangeLine $one) => EstimateLine::thing((object) $line) === EstimateLine::thing($one) && Text::key($one->section) === Text::key($line['section']);
        $known = EstimateLine::with('site')->where('estimate_id', $line['estimate_id'])->where('site_id', $line['site_id'])->whereNull('removed_in')->get()->first($isSame);
        if ($known) {
            throw ValidationException::withMessages(['name' => "Smetada belə mövqe var: {$known->code()}. Onun həcmini və ya qiymətini dəyişmək üçün siyahıdan onu seçin."]);
        }
        $others = $change->lines()->whereNull('estimate_line_id')->whereNull('from_line_id')->whereKeyNot($row->id ?? 0)->where('estimate_id', $line['estimate_id'])->where('site_id', $line['site_id'])->get();
        if ($others->contains(fn (ChangeLine $one) => $one->form_key !== $key && $isSame($one))) {
            throw ValidationException::withMessages(['name' => 'Bu mövqe bu sorğuda artıq var. Həcmini və qiymətini orada düzəldin.']);
        }
    }

    /**
     * To the list of the request, to the page where this row stands now.
     *
     * @param  ?string  $sum  that was typed before instead of what the rows add up to
     */
    private function toRow(Change $change, ?string $sum, callable $isIt): RedirectResponse
    {
        $entries = ChangeTable::of(new ChangeSums($change->refresh()));
        $page = intdiv((int) $entries->search(fn (Entry $entry) => $isIt($entry->row)), self::PAGE) + 1;

        return $this->dropped($change, $sum, $this->toPart(route('changes.show', [$change->id, ...$page > 1 ? ['sehife' => $page] : []]), 'movqeler'));
    }

    /** A sum that was typed by hand was about the former rows, and goes with them. Nobody should find that out by chance. */
    private function dropped(Change $change, ?string $sum, RedirectResponse $answer): RedirectResponse
    {
        return $sum !== null && $change->amount === null ? $answer->with('warning', 'Əvvəl əl ilə yazılan məbləğ ('.azn($sum).' AZN) silindi: o, əvvəlki mövqelərə aid idi. Lazımdırsa, onu yenidən yazın.') : $answer;
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $change = $this->countable($request, $id);
        $sum = $change->amount;
        // A second press finds nothing, and that is just what was asked for.
        if ($row = $change->lines()->find($line)) {
            $this->changes->drop($change, $request->user(), $row);
        }

        return $this->dropped($change->refresh(), $sum, $change->lines()->exists() ? $this->toPart(route('changes.show', $id), 'movqeler') : $this->back($change))->with('success', 'Mövqe sorğudan silindi. Smeta dəyişmir.');
    }

    /** The contract changes by another sum than the rows add up to. */
    public function amount(Request $request, int $id)
    {
        $change = $this->countable($request, $id);
        $this->dropLeftOver($request, 'amount', $change->amount === null ? null : BigDecimal::of($change->amount)->abs());
        $isWritten = $this->inBag('mebleg', function () use ($request, $change): bool {
            $data = $request->validate([
                'way' => ['required', Rule::in(['rows', 'more', 'less', 'same'])],
                'amount' => [Rule::when(in_array($request->input('way'), ['same', 'rows'], true), 'nullable|prohibited', 'required'), new Amount(scale: 2)], 'amount_reason' => 'nullable|string|max:300',
            ], [
                'way.required' => 'Müqavilənin məbləği necə dəyişir? Seçin.', 'amount.required' => 'Nə qədər? Məbləği yazın.', 'amount.prohibited' => $request->input('way') === 'rows' ? 'Yuxarıda mövqelərin cəmi seçilib. Başqa məbləğ lazımdırsa, “Artır” və ya “Azalır” seçin, yoxsa bu xananı boşaldın.' : 'Məbləğ dəyişmirsə, bu xananı boşaldın. Dəyişirsə, “Artır” və ya “Azalır” seçin.',
            ]);
            $sum = match ($data['way']) {
                'rows' => null,
                'same' => '0',
                default => ($data['way'] === 'less' ? '-' : '').Amount::parse($data['amount']),
            };

            return $this->changes->setAmount($change, $request->user(), $sum, isset($data['amount_reason']) ? Text::clean($data['amount_reason']) : null, function () use ($request, $change): void {
                if ($request->input('version') !== (new ChangeSums($change))->mark()) {
                    throw ValidationException::withMessages(['moved' => 'Siz yazarkən bu sorğunun mövqeləri və ya məbləği dəyişib. Yuxarıdakı rəqəmlərə baxın və yenidən saxlayın.']);
                }
            });
        });

        return $this->toPart(route('changes.show', $id), 'mebleg')->with(...$isWritten ? ['success', 'Məbləğ yazıldı.'] : ['warning', 'Bu məbləğ artıq belədir, heç nə dəyişmədi.']);
    }

    /** What becomes of the material that nobody needs then. */
    public function surplus(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $isWritten = $this->inBag('artiq', function () use ($request, $change): bool {
            $text = $request->validate(['surplus' => 'required|string|max:300'], ['surplus.required' => 'Bu material nə olacaq? Cavabı yazın.'])['surplus'];

            return $this->changes->setSurplus($change, $request->user(), $text, function () use ($request, $change): void {
                if ($request->input('version') !== seen($change->surplus)) {
                    throw ValidationException::withMessages(['moved' => "Siz yazarkən başqa əməkdaş belə cavab yazıb: “{$change->surplus}”. Sizin cavabınız aşağıda qalıb: yoxlayın və yenidən saxlayın."]);
                }
            });
        });

        return $this->toPart(route('changes.show', $id), 'artiq')->with(...$isWritten ? ['success', 'Cavab yazıldı.'] : ['warning', 'Bu cavab artıq yazılıb.']);
    }

    public function ready(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);

        if (! $this->changes->ready($change, $request->user())) {
            return $this->back($change)->with('warning', 'Bu artıq qeyd olunub.');
        }
        $next = $change->turn();

        // The page itself says so to whoever goes on with it.
        return $this->back($change)->with('success', 'Hesab hazırdır.'.($request->user()->hasRole($next) ? '' : ' İndi növbə '.($next === Role::Manager ? 'layihə' : 'şirkət').' rəhbərindədir.'));
    }
}
