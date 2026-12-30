<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Site;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Rules\Amount;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Supply\Transfers;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** One building gives its material to another. */
class TransferController extends Controller
{
    use PicksItems;

    public function __construct(private Transfers $transfers) {}

    /** What waits for a decision first, then the newest. */
    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('transfers.index', [
            'project' => $project, 'transfers' => Transfer::with(Transfer::PLACES)->where('project_id', $id)
                ->orderByRaw("case when status = 'waiting' then 0 else 1 end")->orderByDesc('number')->simplePaginate(self::PAGE, pageName: 'sehife'),
        ]);
    }

    private function find(Request $request, int $id, bool $isOpen = true): Transfer
    {
        $transfer = Transfer::with(['project', 'user', 'decider', 'canceller', ...Transfer::PLACES])->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))->findOrFail($id);
        if ($isOpen) {
            $this->mustBeOpen($transfer->project);
        }

        return $transfer;
    }

    public function show(Request $request, int $id)
    {
        $transfer = $this->find($request, $id, isOpen: false);
        Notices::seen($request->user(), "transfer:{$id}");
        [$project, $user] = [$transfer->project, $request->user()];
        $decides = ! $project->isClosed() && $user->decidesTransfers();
        // Only whoever has to decide looks at what the building that gives it has and needs.
        $asks = $decides && $transfer->isWaiting();

        return view('transfers.show', [
            'transfer' => $transfer, 'project' => $project, 'item' => $transfer->item(), 'target' => $transfer->target(), 'decides' => $decides,
            'withdraws' => ! $project->isClosed() && $transfer->isWaiting() && $transfer->user_id === $user->id && $user->reservesStock(),
            'here' => $asks ? $this->here($project, $transfer->item(), [$transfer->owner]) : null,
            'products' => $asks && $transfer->owner === 'company' ? Transfers::products($project, $transfer->item(), $transfer->target()) : null,
        ]);
    }

    /** What the building that gives it has, how much of that it may give, and how much it still needs itself. @return array{kept: Kept, most: array<string, BigDecimal>, left: ?BigDecimal} */
    private function here(Project $project, EstimateLine|ExtraMaterial $item, array $owners): array
    {
        $kept = Kept::ofItem($item, $project->id);
        $most = array_map(fn (string $owner) => Transfers::most($project, $item, $kept, $owner), array_combine($owners, $owners));

        $need = Supply::needs($project, [$item])[$item->ref()];

        // Of what stands under other codes it is not known how much is used up already.
        return ['kept' => $kept, 'most' => $most, 'left' => $need->elsewhere()->isZero() ? $need->left() : null];
    }

    /** One question per screen: which building, what it is called there, and how much. */
    public function create(Request $request, int $id, string $item)
    {
        $project = $this->openProject($request, $id);
        $found = Items::find($project, $item, $request->user());
        // The page of the material says itself that the estimator has not confirmed it yet.
        if (! $found->isApproved()) {
            return redirect()->route('stock.item', [$id, $item]);
        }
        $here = $this->here($project, $found, array_keys(StockMovement::OWNERS));
        $owners = array_keys($here['most'] = array_filter($here['most'], fn (BigDecimal $most) => $most->isPositive()));
        if (! $owners) {
            return redirect()->route('stock.item', [$id, $item])->with('warning', $here['kept']->stock->at('stock')->isPositive() ? 'Anbarda sərbəst material yoxdur: hamısı binalara ayrılıb. Əvvəlcə rezervi azaldın.' : 'Anbarda bu material yoxdur. Sahədədirsə, əvvəlcə onu anbara qaytarın.');
        }
        $page = ['project' => $project, 'item' => $found, 'url' => route('transfers.create', [$id, $item])];
        if (! $site = $project->sites->firstWhere('code', $this->word($request, 'hara'))) {
            return view('transfers.site', [...$page, 'sites' => $project->sites->sortBy(fn (Site $site) => $site->id === $found->site_id)]);
        }
        $page += ['site' => $site, 'back' => "{$page['url']}?".http_build_query(['hara' => $site->code, 'siyahi' => 1])];
        if ($this->word($request, 'elave') !== '') {
            $parent = $this->word($request, 'esas');
            if ($parent === '' || $parent === 'sec') {
                return $this->pick($request, $project, ['title' => 'Başqa binaya ver', 'back' => $page['back'], 'backText' => 'Siyahıya qayıt', 'list' => $page['back'], 'fields' => '', 'keep' => ['hara' => $site->code]]);
            }
            $parent = $parent === 'yox' ? null : $this->parent($request, $project, $parent);
            $new = new ExtraMaterial(['project_id' => $id, 'site_id' => $site->id, 'name' => mb_substr(Transfers::called($found), 0, 300), 'unit' => $found->unit, 'parent_line_id' => $parent?->id]);

            return $this->form($page, $new->setRelation('site', $site), $here, $owners, $parent);
        }
        if ($target = $this->word($request, 'movqe')) {
            return $this->form($page, Items::find($project, $target, $request->user()), $here, $owners);
        }
        [$same, $others] = Transfers::targets($project, $found, $site, $request->user());
        if ($same->count() === 1 && $this->word($request, 'siyahi') === '') {
            return $this->form($page, $same[0], $here, $owners);
        }

        return $this->choice($page, $same, $others, $this->word($request, 'q'));
    }

    private function choice(array $page, Collection $same, Collection $others, string $query)
    {
        $found = Items::matching($same->concat($others), $query);

        return view('transfers.target', [...$page, 'same' => $same->count(), 'targets' => $found->take(self::SHOWN), 'total' => $found->count(), 'query' => $query]);
    }

    /** @param EstimateLine|ExtraMaterial $target one that is not saved yet is described in the form */
    private function form(array $page, EstimateLine|ExtraMaterial $target, array $here, array $owners, ?EstimateLine $parent = null)
    {
        return view('transfers.form', [
            ...$page, 'target' => $target, 'parent' => $parent, ...$here, 'owners' => array_intersect_key(StockMovement::OWNERS, array_flip($owners)),
            'products' => in_array('company', $owners, true) ? Transfers::products($page['project'], $page['item'], $target) : null,
        ]);
    }

    public function store(Request $request, int $id, string $item)
    {
        $project = $this->openProject($request, $id);
        $found = Items::find($project, $item, $request->user());
        if (! $request->filled('movqe')) {
            $site = $project->sites->firstWhere('code', $request->input('hara')) ?? abort(404);
            // It is the same material, counted in the same unit, and it is there for the reason that it is given for.
            $request->merge(['site_id' => $site->id, 'unit' => $found->unit, 'extra_reason' => $request->input('reason')]);
        }
        [$target, $data] = $this->chosen($request, $project, [
            'owner' => ['required', Rule::in(array_keys(StockMovement::OWNERS))],
            'quantity' => ['required', new Amount],
            'reason' => 'required|string|max:300',
            'happened_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'sure' => 'nullable|string|max:100',
            'form_key' => 'required|uuid',
        ], ['reason.required' => 'Səbəbi yazın.', 'quantity.required' => 'Nə qədər verildiyini yazın.']);
        $sure = $data['sure'] ?? null;
        unset($data['sure']);
        $data['quantity'] = (string) Amount::parse($data['quantity']);
        $transfer = $this->transfers->ask($project, $found, $target, $request->user(), $data, $sure);

        return redirect()->route('transfers.show', $transfer->id)->with(...match (true) {
            ! $transfer->wasRecentlyCreated => ['warning', 'Bu köçürmə artıq yazılıb, təkrar yazılmadı.'],
            $transfer->isWaiting() => ['success', 'Təsdiqə göndərildi. Layihə rəhbəri qərar verəndən sonra material köçürüləcək.'],
            default => ['success', "Köçürüldü: {$transfer->amount()}, {$transfer->way()}."],
        });
    }

    public function confirm(Request $request, int $id)
    {
        $transfer = $this->find($request, $id);
        $sure = $request->validate(['sure' => 'nullable|string|max:100'])['sure'] ?? null;

        return $this->done($transfer, $this->transfers->confirm($transfer, $sure, $request->user()), "Təsdiqləndi. {$transfer->amount()} köçürüldü.");
    }

    public function refuse(Request $request, int $id)
    {
        $transfer = $this->find($request, $id);
        $reason = $this->reason($request, 'imtina');

        return $this->done($transfer, $this->inBag('imtina', fn () => $this->transfers->refuse($transfer, $reason, $request->user())), 'Köçürmə rədd edildi. Material yerində qalır.');
    }

    /** Only by whoever has asked for it. */
    public function withdraw(Request $request, int $id)
    {
        $transfer = $this->find($request, $id);
        abort_unless($transfer->user_id === $request->user()->id, 403);

        return $this->done($transfer, $this->transfers->withdraw($transfer), 'Köçürmə geri götürüldü. Material yerində qalır.');
    }

    public function cancel(Request $request, int $id)
    {
        $transfer = $this->find($request, $id);
        $reason = $this->reason($request, 'legv');

        return $this->done($transfer, $this->inBag('legv', fn () => $this->transfers->cancel($transfer, $reason, $request->user())), "Köçürmə ləğv edildi. {$transfer->amount()} əvvəlki yerinə qaytarıldı.");
    }

    private function done(Transfer $transfer, bool $isDone, string $text)
    {
        return redirect()->route('transfers.show', $transfer->id)->with(...$isDone ? ['success', $text] : ['warning', 'Bu artıq edilib, təkrar yazılmadı.']);
    }
}
