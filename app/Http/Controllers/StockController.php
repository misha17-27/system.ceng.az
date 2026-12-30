<?php

namespace App\Http\Controllers;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\StockMovement;
use App\Rules\Amount;
use App\Support\Approval\Clearance;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use App\Support\Supply\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
        Notices::seen($request->user(), "extras:{$id}", "stock:{$id}");
        $stock = $request->user()->seesCosts() ? Supply::stock($project->id) : Supply::amounts($project->id);
        [$site, $query] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $items = $all = Items::many($project, array_keys($stock));
        if ($site !== '') {
            $items = $items->filter(fn ($item) => $item->site->code === $site);
        }
        $items = Items::matching($items, $query);
        $values = $request->user()->seesCosts() ? $items->map(fn ($item) => $stock[$item->ref()]->value()) : collect();
        $known = $values->whereNotNull();

        return view('stock.index', [
            'project' => $project, 'stock' => $stock, 'items' => $this->paged($items, 'siyahi', self::ITEMS), 'query' => $query, 'chosen' => $site,
            'sites' => $all->unique(fn ($item) => $item->site_id)->map(fn ($item) => $item->site)->sortBy('code'),
            // Not one price is known: the value is unknown too, and not zero.
            'worth' => $known->isEmpty() && $values->isNotEmpty() ? null : $known->reduce(fn (BigDecimal $sum, BigDecimal $value) => $sum->plus($value), BigDecimal::zero()),
            'unknown' => $values->count() - $known->count(),
            'partly' => $known->filter(fn (BigDecimal $value, int $key) => $value->isPositive() && $stock[$items[$key]->ref()]->hasUnpriced())->count(),
            'waiting' => ExtraMaterial::waiting()->with(['site', 'user', 'parent.site'])->where('project_id', $id)->orderBy('id')->get(),
            'receipts' => Receipt::visibleTo($request->user())->with('supplier')->withMaterials()->where('project_id', $id)->orderByRaw('posted_at is null desc')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()->fragment('qebullar'),
        ]);
    }

    public function show(Request $request, int $id, string $item)
    {
        $project = $this->project($request, $id);
        $found = Items::find($project, $item, $request->user());
        Notices::seen($request->user(), "stock:{$id}/{$found->ref()}");
        $column = $found instanceof EstimateLine ? 'estimate_line_id' : 'extra_material_id';

        return view('stock.item', [
            'project' => $project, 'item' => $found, 'clearance' => $clearance = Clearance::in($project, [$found]), 'use' => $clearance->left($project), 'stock' => $stock = Supply::stockOf($found, $id), 'need' => Supply::needs($project, [$found])[$found->ref()],
            'movements' => StockMovement::with(['user', 'reversal', 'receiptLine', 'reportMaterial'])->where('project_id', $id)->where($column, $found->id)->orderByDesc('happened_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sehife')->fragment('hereketler'),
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
        $stock = Supply::stockOf($found, $id);
        if (! $owners = $this->owners($found, $stock, $action)) {
            // The page of an unchecked material says itself why it cannot be handed out.
            return redirect()->route('stock.item', [$id, $item])->with($kind === 'issue' && ! $found->isApproved() ? [] : ['warning' => 'Bu əməliyyat üçün material yoxdur.']);
        }

        return view('stock.move', [
            'project' => $project, 'item' => $found, 'stock' => $stock, 'kind' => $kind, 'title' => $title, 'places' => $places,
            'owners' => array_intersect_key(StockMovement::OWNERS, array_flip($owners)),
            'sources' => $kind === 'supplier_return' ? $this->warehouse->returnable($found, $id) : collect(),
            'people' => $project->members()->where('is_active', true)->orderBy('full_name')->pluck('full_name'),
        ]);
    }

    public function store(Request $request, int $id, string $item, string $action)
    {
        $project = $this->openProject($request, $id);
        $found = Items::find($project, $item, $request->user());
        [$kind, $title] = self::ACTIONS[$action] ?? abort(404);
        $needsReason = in_array($kind, ['write_off', 'supplier_return'], true);
        $data = $request->validate([
            'owner' => ['required', Rule::in($kind === 'supplier_return' ? ['company'] : array_keys(StockMovement::OWNERS))],
            'place' => $kind === 'write_off' ? ['required', Rule::in(array_keys(StockMovement::PLACES))] : 'exclude',
            'receipt_line_id' => $kind === 'supplier_return' ? 'required|integer' : 'exclude',
            'quantity' => ['required', new Amount],
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'given_by' => ($kind === 'write_off' ? 'nullable' : 'required').'|string|max:150',
            'taken_by' => (in_array($kind, ['issue', 'return'], true) ? 'required' : 'nullable').'|string|max:150',
            'reason' => ($needsReason ? 'required' : 'nullable').'|string|max:300',
            'sure' => $kind === 'write_off' ? 'accepted' : 'exclude',
            'form_key' => 'required|uuid',
        ], ['reason.required' => 'Səbəbi yazın.', 'taken_by.required' => 'Kim aldığını yazın.', 'given_by.required' => 'Kim verdiyini yazın.', 'sure.accepted' => 'Silinməni təsdiq edin.']);
        unset($data['sure']);
        $data['quantity'] = (string) Amount::parse($data['quantity']);
        $movement = $this->warehouse->move($project, $found, $kind, $data, $request->user());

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
