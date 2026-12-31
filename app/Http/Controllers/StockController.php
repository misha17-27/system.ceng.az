<?php

namespace App\Http\Controllers;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Rules\Amount;
use App\Support\Approval\Clearance;
use App\Support\Change\Source;
use App\Support\Estimate\Estimates;
use App\Support\Notices;
use App\Support\Supply\ExtraRecord;
use App\Support\Supply\Handed;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Supply\Transfers;
use App\Support\Supply\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockController extends Controller
{
    /** Address => [kind, title, where the material leaves from] */
    private const ACTIONS = [
        'ver' => ['issue', 'Sahəyə ver', ['stock']],
        'qaytar' => ['return', 'Anbara qaytar', ['site']],
        'techizatciya' => ['supplier_return', 'Təchizatçıya qaytar', ['stock']],
        'silinme' => ['write_off', 'Silinmə', ['stock', 'site']],
    ];

    /** How many positions the page shows at a time. Few buildings have more, and a page with thousands of them is slow on a phone. */
    private const ITEMS = 200;

    public function __construct(private Warehouse $warehouse) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        Notices::seen($request->user(), "extras:{$id}", "handouts:{$id}", "stock:{$id}//");
        $stock = $request->user()->seesCosts() ? Supply::stock($project->id) : Supply::amounts($project->id);
        [$site, $query] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $items = $all = Items::many($project, array_keys($stock));
        if ($site !== '') {
            $items = $items->filter(fn ($item) => $item->site->code === $site);
        }
        $items = Items::matching($items, $query);
        // What is not there any more is worth nothing, and that says nothing about the rest.
        $values = $request->user()->seesCosts() ? $items->filter(fn ($item) => ! $stock[$item->ref()]->onHand('company')->isZero())->map(fn ($item) => $stock[$item->ref()]->value()) : collect();
        $known = $values->whereNotNull();

        $kept = Kept::of($project->id, $stock, isWhole: true);
        $claims = array_replace([], ...array_values(array_map(fn (Kept $item) => $item->claims(), array_filter($kept, fn (Kept $item) => $item->claims() !== []))));

        return view('stock.index', [
            'project' => $project, 'stock' => $stock, 'items' => $this->paged($items, 'siyahi', self::ITEMS), 'kept' => $kept, 'query' => $query, 'chosen' => $site,
            'claims' => $claims, 'toHandOut' => $claims && ! $project->isClosed() ? MaterialRequestLine::with(['request', 'forSite', ...MaterialRequestLine::ITEM])->whereIntegerInRaw('id', array_keys($claims))->orderBy('needed_on')->orderBy('id')->limit(self::PAGE)->get() : collect(),
            'sites' => $all->unique(fn ($item) => $item->site_id)->map(fn ($item) => $item->site)->sortBy('code'),
            // Not one price is known: the value is unknown too, and not zero.
            'worth' => $known->isEmpty() && $values->isNotEmpty() ? null : $known->reduce(fn (BigDecimal $sum, BigDecimal $value) => $sum->plus($value), BigDecimal::zero()),
            'unknown' => $values->count() - $known->count(),
            'partly' => $known->filter(fn (BigDecimal $value, int $key) => $value->isPositive() && $stock[$items[$key]->ref()]->hasUnpriced())->count(),
            'waiting' => $waiting = ExtraMaterial::waiting()->with(['site', 'user', 'parent.site'])->where('project_id', $id)->orderBy('id')->get(), 'records' => ExtraRecord::of($waiting, $request->user(), $stock),
            'hasExtras' => $waiting->isNotEmpty() || collect($stock)->keys()->contains(fn (int|string $ref) => str_starts_with((string) $ref, 'e')),
            'receipts' => Receipt::visibleTo($request->user())->with('supplier')->withMaterials()->where('project_id', $id)->orderByRaw('posted_at is null desc')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()->fragment('qebullar'),
        ]);
    }

    public function show(Request $request, int $id, string $item)
    {
        $project = $this->project($request, $id);
        $found = Items::find($project, $item, $request->user());
        Notices::seen($request->user(), "stock:{$id}/{$found->ref()}/");
        $column = $found instanceof EstimateLine ? 'estimate_line_id' : 'extra_material_id';
        $stock = Supply::stockOf($found, $id);
        $kept = Kept::of($id, [$found->ref() => $stock])[$found->ref()];

        return view('stock.item', [
            'project' => $project, 'item' => $found, 'clearance' => $clearance = Clearance::in($project, [$found]), 'use' => $clearance->left($project), 'stock' => $stock, 'need' => Supply::needs($project, [$found])[$found->ref()], 'atFirst' => Estimates::atFirst($found),
            'records' => $found instanceof ExtraMaterial ? ExtraRecord::of(collect([$found]), $request->user(), [$found->ref() => $stock]) : [],
            'way' => $found instanceof ExtraMaterial ? Source::on($project, $request->user(), fn () => Source::material($project, $found)) : null,
            'kept' => $kept, 'isShared' => $project->shares($found), 'handed' => $project->shares($found) ? Handed::of($id, [$found->ref() => $stock])[$found->ref()] : null,
            'claims' => $kept->claims(), 'asked' => MaterialRequestLine::with('request')->findMany(array_keys($kept->claims()))->keyBy('id'),
            'movements' => StockMovement::with(['user', 'reversal', 'receiptLine' => fn ($line) => $line->withExists('usesOfReceipt'), 'reportMaterial', 'forSite', 'transfer.site', 'transfer.toSite'])->where('project_id', $id)->where($column, $found->id)->orderByDesc('happened_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->fragment('hereketler'),
            'moved' => Transfers::sums($found), 'offered' => $project->isClosed() ? collect() : Transfer::about($found)->where('status', 'waiting')->with(Transfer::PLACES)->orderBy('number')->get(),
            'gives' => $request->user()->reservesStock() && ! $project->isClosed() && $found->isApproved() && $stock->at('stock')->isPositive(),
            'actions' => $request->user()->keepsStock() && ! $project->isClosed() ? array_filter(self::ACTIONS, fn (string $slug) => $this->owners($found, $stock, $slug) !== [], ARRAY_FILTER_USE_KEY) : [],
        ]);
    }

    /** Whose material there is to move. Only the company's own goes back to a supplier, and nothing unchecked goes to the site. */
    private function owners(EstimateLine|ExtraMaterial $item, ItemStock $stock, string $slug): array
    {
        [$kind, , $places] = self::ACTIONS[$slug];
        if ($kind === 'issue' && ! $item->isApproved()) {
            return [];
        }
        $owners = $kind === 'supplier_return' ? ['company'] : array_keys(StockMovement::OWNERS);

        return array_values(array_filter($owners, fn (string $owner) => collect($places)->contains(fn (string $place) => $stock->at($place, $owner)->isPositive())));
    }

    public function form(Request $request, int $id, string $item, string $action)
    {
        $project = $this->openProject($request, $id);
        $found = Items::find($project, $item, $request->user());
        [$kind, $title, $places] = self::ACTIONS[$action] ?? abort(404);
        $stock = ($kept = Kept::ofItem($found, $id))->stock;
        if (! $owners = $this->owners($found, $stock, $action)) {
            // The page of an unchecked material says itself why it cannot be handed out.
            return redirect()->route('stock.item', [$id, $item])->with($kind === 'issue' && ! $found->isApproved() ? [] : ['warning' => 'Bu əməliyyat üçün material yoxdur.']);
        }

        $line = $kind === 'issue' ? $this->asked($request, $project, $found) : null;

        return view('stock.move', [
            'version' => $line ? self::mark($kept, $line) : null, 'served' => $line && ! isset($kept->claims()[$line->id]) ? $line->request->title() : null,
            'project' => $project, 'item' => $found, 'stock' => $stock, 'kind' => $kind, 'title' => $title, 'places' => $places,
            'owners' => array_intersect_key(StockMovement::OWNERS, array_flip($owners)),
            'sources' => $kind === 'supplier_return' ? $this->warehouse->returnable($found, $id) : collect(),
            'borrowed' => $kind === 'supplier_return' ? Transfers::borrowed($project, $found) : collect(),
            'preset' => $line ? self::wanted($kept, $line, $owners) : [],
            'kept' => $kept, 'isShared' => $project->shares($found), 'parts' => $project->shares($found) && $kind !== 'supplier_return' ? self::parts($project, $found, $kept, $kind, $owners) : [],
            'people' => $project->members()->where('is_active', true)->orderBy('full_name')->pluck('full_name'),
        ]);
    }

    /** The line of a request that somebody comes to hand something out for, from the list of what has to be handed out. It stands in the address. */
    private function asked(Request $request, Project $project, EstimateLine|ExtraMaterial $item): ?MaterialRequestLine
    {
        $line = $this->word($request, 'sifaris');

        return ctype_digit($line) ? MaterialRequestLine::ofItem($item)->with('request')->whereHas('request', fn (Builder $query) => $query->where('project_id', $project->id)->where('status', '!=', 'draft'))->find((int) $line) : null;
    }

    /** What stands in the boxes already for this request. If some of it is the customer's, that is handed out after the company's own. */
    private static function wanted(Kept $kept, MaterialRequestLine $line, array $owners): array
    {
        foreach ($owners as $owner) {
            if ($left = $kept->claims('any', $owner)[$line->id] ?? null) {
                return ['owner' => $owner, 'quantity' => box($left), 'for_site_id' => $kept->siteOf($line->id) ?? 'none', 'reason' => $line->request->title()];
            }
        }

        return [];
    }

    /** How much lies there for the request. Once a colleague has handed it out, nobody hands out the same once more from a page of the morning. */
    private static function mark(Kept $kept, MaterialRequestLine $line): string
    {
        return seen([$line->id, array_map(fn (string $owner) => (string) ($kept->claims('any', $owner)[$line->id] ?? 0), array_keys(StockMovement::OWNERS))]);
    }

    /**
     * If a project has several buildings, it has to be said which one general material is for, or whose part of it goes away.
     *
     * @return array<string, string> the answers, with how much there is, see part(). If there are several, none of them is chosen yet
     */
    private static function parts(Project $project, EstimateLine|ExtraMaterial $item, Kept $kept, string $kind, array $owners): array
    {
        // "80 kisə", or for material of both "şirkətin 60, sifarişçinin 20 kisə".
        $say = function (callable $of) use ($owners, $item): string {
            $some = array_filter(array_combine($owners, array_map($of, $owners)), fn (BigDecimal $quantity) => $quantity->isPositive());
            $texts = array_map(fn (string $owner) => (count($owners) === 1 ? '' : ($owner === 'company' ? 'şirkətin ' : 'sifarişçinin ')).qty($some[$owner]), array_keys($some));

            return $texts ? implode(', ', $texts)." {$item->unit}" : '';
        };
        $names = $project->sites->pluck('name', 'id')->all();
        $kepts = array_map(fn (int $site) => $say(fn (string $owner) => $kept->forSite($site, $owner)), array_combine(array_keys($names), array_keys($names)));
        if ($kind === 'issue') {
            foreach ($kepts as $site => $some) {
                $names[$site] .= $some === '' ? '' : " (ayrılıb: {$some})";
            }

            return ['' => 'Binanı seçin'] + $names + ['none' => 'Hələ bilinmir'];
        }
        $handed = Handed::of($project->id, [$item->ref() => $kept->stock])[$item->ref()];
        $parts = [];
        if ($kind === 'write_off') {
            $parts['stock:free'] = ['Anbardan, sərbəst', $say($kept->free(...))];
            foreach ($kepts as $site => $some) {
                $parts["stock:{$site}"] = ["Anbardan, {$project->sites->firstWhere('id', $site)->purpose()} ayrılmış", $some];
            }
            $parts['stock:none'] = ['Anbardan, binası bilinməyən sifarişlər üçün ayrılmış', $say(fn (string $owner) => $kept->forSite(null, $owner))];
        }
        $where = $kind === 'write_off' ? ['site:', 'Sahədən, '] : ['', ''];
        foreach ($names + ['none' => 'binası bilinməyən'] as $site => $name) {
            $parts["{$where[0]}{$site}"] = [$where[1].($where[1] || $site !== 'none' ? $name : 'Binası bilinməyən'), $say(fn (string $owner) => $handed->held($site === 'none' ? null : $site, $owner))];
        }

        $parts = array_map(fn (array $part) => "{$part[0]}: {$part[1]}", array_filter($parts, fn (array $part) => $part[1] !== ''));

        return count($parts) > 1 ? ['' => $kind === 'write_off' ? 'Haradan silindiyini seçin' : 'Binanı seçin'] + $parts : $parts;
    }

    /**
     * The answer that was chosen, see parts(). How much there is of it Warehouse::move() says itself.
     *
     * @return array{for_site_id: ?int, place?: string, kept?: bool}
     */
    private static function part(Project $project, string $chosen): array
    {
        [$place, $site] = str_contains($chosen, ':') ? explode(':', $chosen) : [null, $chosen];
        $data = ['for_site_id' => ctype_digit($site) ? $project->sites->firstWhere('id', (int) $site)->id : null];

        return $place === null ? $data : [...$data, 'place' => $place, 'kept' => $place === 'stock' && $site !== 'free'];
    }

    public function store(Request $request, int $id, string $item, string $action)
    {
        $project = $this->openProject($request, $id);
        $found = Items::find($project, $item, $request->user());
        [$kind, $title] = self::ACTIONS[$action] ?? abort(404);
        $needsReason = in_array($kind, ['write_off', 'supplier_return'], true);
        $isShared = $project->shares($found) && $kind !== 'supplier_return';
        $sites = ['none', ...$project->sites->pluck('id')];
        $places = $isShared ? ['stock:free', ...array_map(fn ($site) => "stock:{$site}", $sites), ...array_map(fn ($site) => "site:{$site}", $sites)] : array_keys(StockMovement::PLACES);
        $data = $request->validate([
            'owner' => ['required', Rule::in($kind === 'supplier_return' ? ['company'] : array_keys(StockMovement::OWNERS))],
            'place' => $kind === 'write_off' ? ['required', Rule::in($places)] : 'exclude',
            'for_site_id' => $isShared && $kind !== 'write_off' ? ['required', Rule::in($sites)] : 'exclude',
            'receipt_line_id' => $kind === 'supplier_return' ? 'required|integer' : 'exclude',
            'quantity' => ['required', new Amount],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'given_by' => ($kind === 'write_off' ? 'nullable' : 'required').'|string|max:150',
            'taken_by' => (in_array($kind, ['issue', 'return'], true) ? 'required' : 'nullable').'|string|max:150',
            'reason' => ($needsReason ? 'required' : 'nullable').'|string|max:300',
            'sure' => $kind === 'write_off' ? 'accepted' : 'exclude',
            'form_key' => 'required|uuid',
        ], ['reason.required' => 'Səbəbi yazın.', 'taken_by.required' => 'Kim aldığını yazın.', 'given_by.required' => 'Kim verdiyini yazın.', 'sure.accepted' => 'Silinməni təsdiq edin.', 'for_site_id.required' => 'Binanı seçin.', 'place.required' => 'Haradan silindiyini seçin.']);
        unset($data['sure']);
        $data['quantity'] = (string) Amount::parse($data['quantity']);
        if ($isShared) {
            $data = [...$data, ...self::part($project, $data[$kind === 'write_off' ? 'place' : 'for_site_id'])];
        }
        $line = $kind === 'issue' ? $this->asked($request, $project, $found) : null;
        $movement = $this->warehouse->move($project, $found, $kind, [...$data, ...$line ? ['request_line_id' => $line->id] : []], $request->user(), function (Kept $kept) use ($request, $line, $found) {
            if ($line && $request->input('version') !== self::mark($kept, $line)) {
                throw ValidationException::withMessages(['project' => "Siz yazarkən {$line->request->title()} üçün anbarda ayrılmış miqdar dəyişib, indi ".qty($kept->claims()[$line->id] ?? 0)." {$found->unit}. Material artıq verilibsə, ikinci dəfə yazmayın."]);
            }
        });

        return redirect()->route('stock.item', [$id, $item])->with(...$movement->wasRecentlyCreated
            ? ['success', "{$title}: ".qty($data['quantity'])." {$found->unit}. Yadda saxlanıldı."]
            : ['warning', 'Bu əməliyyat artıq saxlanılıb, təkrar yazılmadı.']);
    }

    public function reverse(Request $request, int $id)
    {
        $movement = StockMovement::with(StockMovement::ITEM)->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))->findOrFail($id);
        $this->mustBeOpen(Project::findOrFail($movement->project_id));
        $reason = $this->reason($request, "back{$id}");
        $this->inBag("back{$id}", fn () => $this->warehouse->reverse($movement, $reason, $request->user()));

        return redirect()->route('stock.item', [$movement->project_id, $movement->ref()])->with('success', 'Əməliyyat geri alındı.');
    }

    public function approve(Request $request, int $id)
    {
        $extra = ExtraMaterial::visibleTo($request->user())->with('site')->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))->findOrFail($id);
        $project = $this->mustBeOpen(Project::findOrFail($extra->project_id));
        $project->exclusively(function () use ($extra, $project, $request) {
            if (! $extra->refresh()->isApproved()) {
                $extra->approved_by = $request->user()->id;
                $extra->approved_at = now();
                $extra->save();
                journal("Smetadan kənar material təsdiqləndi: {$extra->code()} {$extra->name}", $project);
                Notices::extrasChecked($project->id);
            }
        }, warns: false);

        return back()->with('success', "{$extra->name} təsdiqləndi. İndi onu sahəyə vermək olar.");
    }
}
