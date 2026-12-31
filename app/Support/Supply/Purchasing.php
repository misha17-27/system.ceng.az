<?php

namespace App\Support\Supply;

use App\Models\Attachment;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Gap;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Orders;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Requests from the site, the buyer's decisions and orders to suppliers. */
class Purchasing
{
    public function __construct(private Reserves $reserves) {}

    /** Lines of sent requests in the open projects that this person sees. */
    public function asked(User $user): Builder
    {
        return MaterialRequestLine::with(['request.project', 'request.user', 'attachments', 'forSite', ...MaterialRequestLine::ITEM])->where('status', '!=', 'cancelled')
            // From the few open requests to their lines. The other way round every line that was ever written would be looked at.
            ->whereIn('request_id', MaterialRequest::whereIn('status', MaterialRequest::OPEN)
                ->whereIn('project_id', $user->visibleProjects()->where('status', '!=', 'closed')->select('projects.id'))->select('id'));
    }

    /** Adds "left": what is decided to be bought and is not in any order yet. */
    public function toOrder(Collection $lines, ?int $exceptOrder = null): Collection
    {
        $ordered = Supply::ordered($lines->pluck('id')->all(), withDrafts: true, exceptOrder: $exceptOrder);

        return $lines->each(fn (MaterialRequestLine $line) => $line->left = BigDecimal::max($line->toBuy()->minus($ordered[$line->id] ?? 0), 0));
    }

    /**
     * Adds "needed" to what toOrder() has found: since somebody asked, the estimate may have become smaller, and what it does not need any more is bought only with a reason.
     * Whoever has asked for more than was needed gave the reason already. If that was ordered first, it takes nothing away from the older requests.
     *
     * @param  Collection<int, MaterialRequestLine>  $lines  of this project
     * @param  array<int, string>  $bought  how much of each is bought now, if it is known: the rest is there for the next line of the same material
     */
    public function stillNeeded(Project $project, Collection $lines, array $bought = []): Collection
    {
        $silent = $lines->filter(fn (MaterialRequestLine $line) => blank($line->excess_reason));
        $count = Supply::counting($project, $silent->map(fn (MaterialRequestLine $line) => $line->item()), isAsked: true);
        // Of a material outside the estimate nobody has said how much is needed.
        $needs = array_filter($count([]), fn (Need $need) => $need->toBuy() !== null);
        // One material may be asked for under several codes, see Shares.
        $codes = array_map(fn (Need $need, int|string $ref) => [$ref, ...array_keys($need->others)], $needs, array_keys($needs));
        $explained = $this->explained($project, array_unique(array_merge(...$codes)));
        $lines->each(fn (MaterialRequestLine $line) => $line->needed = $line->left);
        $taken = [];
        foreach ($silent as $line) {
            if (! $need = $needs[$ref = $line->ref()] ?? null) {
                continue;
            }
            $more = $taken;
            foreach (array_intersect_key($explained, [$ref => true] + $need->others) as $code => $later) {
                $later = array_filter($later, fn (int $id) => $id > $line->id, ARRAY_FILTER_USE_KEY);
                $more[$code] = BigDecimal::sum($more[$code] ?? 0, ...array_map(fn (BigDecimal $quantity) => $quantity->negated(), $later));
            }
            $now = $need->others && $more ? $count($more)[$ref]->toBuy() : $need->toBuy()->minus($more[$ref] ?? 0);
            $line->needed = BigDecimal::max(BigDecimal::min($line->left, $now), 0);
            $taken[$ref] = BigDecimal::sum($taken[$ref] ?? 0, $bought[$line->id] ?? $line->needed);
        }

        return $lines;
    }

    /**
     * What was ordered by the requests that say why they want more than is needed. They were compared with the estimate of that day, so after its new version nobody knows any more how much of it is too much.
     *
     * @param  list<string>  $refs
     * @return array<string, array<int, BigDecimal>> by position and request line
     */
    private function explained(Project $project, array $refs): array
    {
        if ($refs === []) {
            return [];
        }
        // A material outside the estimate may have got its line in any of them.
        $changed = fn (Query $query) => $query->from('estimate_versions')->whereIn('estimate_id', $project->estimates()->reorder()->select('id'))
            ->whereColumn('estimate_versions.created_at', '>=', 'material_request_lines.created_at')
            ->where(fn (Query $query) => $query->whereNull('material_request_lines.estimate_line_id')
                ->orWhere('estimate_id', fn (Query $query) => $query->select('estimate_id')->from('estimate_lines')->whereColumn('estimate_lines.id', 'material_request_lines.estimate_line_id')));
        $lines = Supply::only(DB::table('material_request_lines')->whereNotNull('excess_reason')->whereNotExists($changed), 'material_request_lines', $refs)->get(['id', 'estimate_line_id', 'extra_material_id']);
        $ordered = $lines->isEmpty() ? [] : Supply::ordered($lines->pluck('id')->all(), withDrafts: false);

        return $lines->groupBy(Supply::ref(...))->map(fn (Collection $some) => array_intersect_key($ordered, $some->pluck('id', 'id')->all()))->all();
    }

    /**
     * What has to be bought first stands first. The schedule knows that best: when it changes, so does this order, whatever day was written in the request.
     * What no schedule asks for goes by that day. Adds "need": what the schedule says about it, or null. What is asked for one building goes by the works of that building.
     *
     * @param  Collection<int, MaterialRequestLine>  $lines
     */
    public function inOrder(Collection $lines): Collection
    {
        $projects = $lines->groupBy('request.project_id');
        $speaking = array_flip(Schedule::speaking($projects->keys()->all(), $lines->map(fn (MaterialRequestLine $line) => $line->ref())->unique()->values()->all()));
        foreach ($projects as $id => $some) {
            $project = $some->first()->request->project;
            $needs = ! isset($speaking[$id]) ? [] : Schedule::firstNeeds($project, $some->map(fn (MaterialRequestLine $line) => $line->item())->unique(fn (EstimateLine|ExtraMaterial $item) => $item->ref()));
            $some->each(fn (MaterialRequestLine $line) => $line->need = $needs[$line->ref()][$project->shares($line->item()) ? (int) $line->for_site_id : 0] ?? null);
        }

        return $lines->sortBy(fn (MaterialRequestLine $line) => [$line->need?->buyBy()->format('Y-m-d') ?? $line->day('needed_on'), $line->day('needed_on'), $line->id])->values();
    }

    /**
     * Adds a line to a draft request, starting the draft when there is none.
     *
     * @param  EstimateLine|ExtraMaterial|array  $item  an array describes a new material outside the estimate
     * @param  list<int>  $drawn  the volumes of the drawings that it is ordered for and that the estimate does not have, see Gap::roots()
     */
    public function addLine(Project $project, ?MaterialRequest $request, User $user, EstimateLine|ExtraMaterial|array $item, array $data, ?UploadedFile $photo, array $drawn = []): MaterialRequestLine
    {
        return $project->exclusively(function () use ($project, $request, $user, $item, $data, $photo, $drawn) {
            if ($known = MaterialRequestLine::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            if ($request && $request->refresh()->status !== 'draft') {
                throw ValidationException::withMessages(['quantity' => 'Bu sifariş artıq göndərilib. Yeni sifariş yaradın.']);
            }
            // What the drawings have has been compared with the estimate already, see missing().
            if (is_array($item) && $drawn === []) {
                Items::mustBeNew($project, $user, $item);
            }
            $need = match (true) {
                ! is_array($item) => Supply::needs($project, [$item])[$item->ref()],
                $drawn !== [] => $this->missing($project, $drawn[0], $item['unit']),
                default => null,
            };
            if ($need && blank($data['excess_reason'] ?? null)) {
                $same = [...is_array($item) ? [] : [$item->ref()], ...array_map(strval(...), array_keys($need->others))];
                $twice = $request?->lines()->get()->contains(fn (MaterialRequestLine $line) => in_array($line->ref(), $same, true)) ?? false;
                if ($problem = $this->excess($need, is_array($item) ? $item['unit'] : $item->unit, $data['quantity'], $twice)) {
                    throw ValidationException::withMessages(['excess_reason' => $problem]);
                }
            }
            if (is_array($item)) {
                $item = ExtraMaterial::create([...$item, 'project_id' => $project->id, 'user_id' => $user->id, 'drawing_lines' => $drawn ?: null])->load('site');
            } elseif ($drawn && $item instanceof ExtraMaterial) {
                // Somebody has asked for it by hand. From now on it is known what it is for, whatever it will be called.
                $item->update(['drawing_lines' => array_values(array_unique([...$item->drawing_lines ?? [], ...$drawn]))]);
            }
            $request ??= MaterialRequest::create([
                'project_id' => $project->id, 'number' => 1 + (int) MaterialRequest::where('project_id', $project->id)->max('number'),
                'user_id' => $user->id, 'status' => 'draft',
            ]);
            $line = new MaterialRequestLine([...$data, 'for_site_id' => $project->shares($item) ? $data['for_site_id'] ?? null : null]);
            $line->request_id = $request->id;
            $line->setItem($item)->save();
            Attachment::keep($photo, $line, $user);

            return $line;
        }, warns: $drawn !== [] || is_array($item));
    }

    /**
     * What the drawings have and the estimate does not gets a code of its own once. Since the page was opened the decision may have changed, or a colleague was quicker.
     *
     * @param  int  $line  of the drawings, see Gap::roots()
     * @return ?Need how much of it is still to be bought: a part may lie on the site under the code that it had while the estimate had it. Null in another unit
     */
    private function missing(Project $project, int $line, string $unit): ?Need
    {
        $check = new DrawingCheck($project);
        $gap = $check->find("c{$line}");
        if (! $gap?->isOutside() || ! $gap->isShortage()) {
            throw ValidationException::withMessages(['project' => Gap::CHANGED]);
        }
        $known = $check->materials($gap)->map(fn (ExtraMaterial $material) => $material->id)->all();
        if ($same = ExtraMaterial::with('user')->wanted(withDrafts: true)->whereKey($known)->first()) {
            throw ValidationException::withMessages(['project' => "Cizgidəki bu materialı {$same->user->full_name} artıq sifarişə yazıb. Təkrar sifariş olunmasın deyə, əvvəlcə onunla danışın."]);
        }

        return $gap->isIn($unit) ? Supply::needs($project, [$gap], $check)[$gap->ref] : null;
    }

    /** More than is needed, or asked for again: allowed, but only with a reason. */
    private function excess(Need $need, string $unit, string $quantity, bool $twice = false): ?string
    {
        $toBuy = $need->toBuy();
        if ($toBuy !== null && $toBuy->isLessThan($quantity)) {
            return 'Alınmalıdır: '.qty(BigDecimal::max($toBuy, 0))." {$unit}, siz ".qty($quantity)." {$unit} yazmısınız. Miqdarı azaldın və ya səbəbini yazın.";
        }

        return $twice || $need->asked()->isPositive() ? 'Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.' : null;
    }

    public function removeLine(MaterialRequest $request, MaterialRequestLine $line): void
    {
        $request->project->exclusively(function () use ($request, $line) {
            if ($request->refresh()->status !== 'draft') {
                throw ValidationException::withMessages(['project' => 'Göndərilmiş sifarişdən sətir silinmir. Onu səbəb yazaraq ləğv edin.']);
            }
            $line->attachments->each->delete();
            $line->delete();
            $line->extraMaterial?->dropIfUnused();
        }, warns: false);
    }

    public function dropDraft(MaterialRequest $request): void
    {
        $request->project->exclusively(function () use ($request) {
            if (MaterialRequest::whereKey($request->id)->doesntExist()) {
                return;
            }
            if ($request->refresh()->status !== 'draft') {
                throw ValidationException::withMessages(['project' => 'Bu sifariş artıq göndərilib. Onu səbəb yazaraq ləğv edin.']);
            }
            $lines = $request->lines()->with(['attachments', 'extraMaterial'])->get();
            $lines->pluck('attachments')->flatten()->each->delete();
            $request->delete();
            $lines->pluck('extraMaterial')->filter()->each->dropIfUnused();
        }, warns: false);
    }

    /**
     * Since a line was written, someone else may have asked for the same, so the need is compared once more.
     *
     * @param  array<int, ?string>  $reasons  by request line, for those that turned out to be too much
     */
    public function send(MaterialRequest $request, array $reasons): void
    {
        $request->project->exclusively(function () use ($request, $reasons) {
            $request->refresh();
            if ($request->status !== 'draft') {
                return;
            }
            $lines = $request->lines()->with(MaterialRequestLine::ITEM)->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['project' => 'Əvvəlcə material əlavə edin.']);
            }
            $lines = $lines->filter(fn (MaterialRequestLine $line) => blank($line->excess_reason));
            $needs = Supply::needs($request->project, $lines->map(fn (MaterialRequestLine $line) => $line->item()));
            $problems = [];
            foreach ($lines as $line) {
                if (! $problem = $this->excess($needs[$line->ref()], $line->item()->unit, $line->quantity)) {
                    continue;
                }
                if (filled($reasons[$line->id] ?? null)) {
                    $line->update(['excess_reason' => $reasons[$line->id]]);
                } else {
                    $problems["reasons.{$line->id}"] = $problem;
                }
            }
            if ($problems) {
                throw ValidationException::withMessages($problems);
            }
            $request->update(['status' => 'sent', 'sent_at' => now()]);
            journal("{$request->title()} göndərildi", $request->project);
            Notices::tell('request', "request:{$request->id}", $request->project, $request->project->inCharge(Role::Buyer), "{$request->title()}, {$request->user->full_name}");
            Notices::extras($request->project, $request->lines()->with('extraMaterial')->get()->pluck('extraMaterial'));
        }, warns: false);
    }

    /** @param ?MaterialRequestLine $only null cancels the whole request */
    public function cancel(MaterialRequest $request, ?MaterialRequestLine $only, User $user, string $reason): void
    {
        $request->project->exclusively(function () use ($request, $only, $user, $reason) {
            $request->refresh();
            $lines = $request->lines()->with(MaterialRequestLine::ITEM)->when($only, fn ($query) => $query->whereKey($only->id))->whereNotIn('status', ['cancelled', 'done'])->get();
            if (! in_array($request->status, MaterialRequest::OPEN, true) || $lines->isEmpty()) {
                throw ValidationException::withMessages(['project' => 'Bunu artıq ləğv etmək olmur: sifariş bağlanıb.']);
            }
            $busy = PurchaseOrder::whereIn('status', ['draft', ...PurchaseOrder::OPEN])->whereHas('lines', fn ($query) => $query->whereIn('request_line_id', $lines->pluck('id')));
            if ($number = $busy->value('number')) {
                $advice = $user->editsPurchases() ? 'Əvvəlcə həmin sifarişi ləğv edin.' : 'Həmin sifarişi yalnız satınalma mütəxəssisi və ya şirkət rəhbəri ləğv edə bilər, ona müraciət edin.';
                throw ValidationException::withMessages(['reason' => "Material artıq təchizatçıya sifariş olunub (№ {$number}). {$advice}"]);
            }
            foreach ($lines as $line) {
                $line->status = 'cancelled';
                $line->cancel_reason = $reason;
                $line->save();
            }
            $this->free($request->project, $lines, $reason);
            $this->refresh([$request->id]);
            Notices::extrasChecked($request->project_id);
            journal($request->title().($only ? ', bir sətir' : '')." ləğv edildi: {$reason}", $request->project);
        }, warns: false);
    }

    /** Nobody needs what is still kept for these lines of requests. */
    private function free(Project $project, Collection $lines, string $reason): void
    {
        $kept = Kept::of($project->id, Supply::amounts($project->id, $lines->map(fn (MaterialRequestLine $line) => $line->ref())->unique()->all()));
        $lines = $lines->filter(fn (MaterialRequestLine $line) => isset(($kept[$line->ref()] ?? null)?->claims()[$line->id]));
        if ($lines->isNotEmpty()) {
            $this->reserves->release($kept, $lines, $project->id, $reason);
            // As in decide(): only what several buildings share is there for others now.
            if ($lines->contains(fn (MaterialRequestLine $line) => $project->shares($line->item()))) {
                Project::mustWarn();
            }
        }
        Notices::handouts($project);
    }

    /** @param list<int> $requestIds a part of what was kept for them is there no more, see Reserves::take(). It has to be bought, and the buyer has to know that */
    public function cut(array $requestIds): void
    {
        if ($requestIds === []) {
            return;
        }
        $this->refresh($requestIds);
        foreach (MaterialRequest::with('project')->findMany($requestIds) as $request) {
            Notices::tell('request', "request:{$request->id}", $request->project, $request->project->inCharge(Role::Buyer), "{$request->title()}: anbarda bu sifariş üçün ayrılmış material azalıb, çatışmayan hissə alınmalıdır");
        }
    }

    /**
     * What was lost, returned or given to another building is there again. What that had cut off a decision is kept for the request once more, and nobody has to buy anything instead, unless something else of the request was lost as well.
     *
     * @param  list<int>  $requestIds  requests that have it again
     * @param  list<int>  $late  lines of requests for which the buyer has ordered something instead already, or has begun to. As long as it has not come he may still give that up
     */
    public function mend(array $requestIds, array $late): void
    {
        $lines = $late ? MaterialRequestLine::with(MaterialRequestLine::ITEM)->findMany($late) : collect();
        if (! $all = array_values(array_unique([...$requestIds, ...$lines->pluck('request_id')]))) {
            return;
        }
        foreach (MaterialRequest::with('user')->findMany(array_diff($all, $this->stillCut($all))) as $request) {
            // If another line of it still waits, that is what the notification was about at first.
            Notices::reword('request', "request:{$request->id}", "{$request->title()}, {$request->user->full_name}");
        }
        $this->refresh($all);
        $orders = $late ? PurchaseOrder::with(['project', 'lines' => fn ($query) => $query->whereIntegerInRaw('request_line_id', $late)])->whereIn('status', ['draft', ...PurchaseOrder::OPEN])->whereIn('id', PurchaseOrderLine::whereIntegerInRaw('request_line_id', $late)->select('order_id'))->orderBy('id')->get() : [];
        foreach ($orders as $order) {
            $names = $order->lines->map(fn (PurchaseOrderLine $line) => $lines->find($line->request_line_id)->item()->name)->unique()->values()->all();
            Notices::tell('order_check', "order:{$order->id}", $order->project, $order->project->inCharge(Role::Buyer), "{$order->title()}: ".Text::some($names, 2).' yenə anbardadır. Bu sifariş hələ lazımdırmı, yoxlayın');
        }
    }

    /**
     * @param  array<int>  $requestIds
     * @return list<int> requests of which something in the store was lost, see Reserves::cut(), and nobody has ordered it yet. The buyer still has to read that
     */
    private function stillCut(array $requestIds): array
    {
        $lost = DB::table('material_request_lines')->join('stock_reserves', 'stock_reserves.request_line_id', '=', 'material_request_lines.id')->whereIntegerInRaw('request_id', $requestIds)->where('cause', 'cut')
            ->groupBy('material_request_lines.id')->havingRaw('sum(stock_reserves.quantity) < -0.00001')->pluck('material_request_lines.id');
        if ($lost->isEmpty()) {
            return [];
        }
        $lines = MaterialRequestLine::whereNotNull('stock_quantity')->where('status', '!=', 'cancelled')->findMany($lost);
        $ordered = Supply::ordered($lines->modelKeys(), withDrafts: true);

        return $lines->filter(fn (MaterialRequestLine $line) => $line->toBuy()->isGreaterThan($ordered[$line->id] ?? 0))->pluck('request_id')->unique()->values()->all();
    }

    /**
     * Another building has given some of this material or has taken it back, so the buyer has decided about a stock that is another one now. What he has not ordered yet waits for him again.
     * What stands in an order or in its draft, and what was handed out, stays as he has decided.
     *
     * @param  bool  $isMore  there is more of it than before. Then nobody is asked anew about what all comes from the store: nothing is bought for that anyway
     */
    public function reconsider(Project $project, EstimateLine|ExtraMaterial $item, bool $isMore): void
    {
        $lines = MaterialRequestLine::with(MaterialRequestLine::ITEM)->ofItem($item)->whereNotNull('stock_quantity')->where('status', '!=', 'cancelled')
            ->whereIn('request_id', MaterialRequest::where('project_id', $project->id)->whereIn('status', [...MaterialRequest::OPEN, 'done'])->select('id'))->orderBy('id')->get();
        $settled = fn (array $some): array => array_keys(array_filter($some, fn (BigDecimal $quantity) => $quantity->isPositive()));
        $lines = $lines->except([
            ...$isMore ? $lines->filter(fn (MaterialRequestLine $line) => $line->toBuy()->isZero())->modelKeys() : [],
            ...$settled(Supply::ordered($lines->modelKeys(), withDrafts: true)), ...$settled($this->reserves->handedOutOf($lines->modelKeys())),
        ]);
        if ($lines->isEmpty()) {
            return;
        }
        $this->free($project, $lines, 'Binalar arası köçürmə: qərar yenidən verilməlidir');
        $this->reserves->decideAnew($lines, $project->id);
        MaterialRequestLine::whereKey($lines->modelKeys())->update(['stock_quantity' => null]);
        $this->refresh($requestIds = $lines->pluck('request_id')->unique()->values()->all());
        [$requests, $buyers] = [MaterialRequest::whereKey($requestIds)->orderBy('number')->get(), $project->inCharge(Role::Buyer)];
        foreach ($requests as $request) {
            Notices::tell('request', "request:{$request->id}", $project, $buyers, "{$request->title()}: binalar arası köçürmədən sonra anbarda qalıq dəyişib, qərarı yenidən verin. {$item->name}");
        }
        journal($requests->map(fn (MaterialRequest $request) => $request->title())->implode(', ').": {$item->code()} üzrə qərar geri götürüldü, çünki material binalar arasında köçürüldü", $project);
    }

    /** The buyer takes a part from the store, and it is kept for this line; the rest is to be bought. Null takes the decision back. */
    public function decide(MaterialRequestLine $line, ?BigDecimal $fromStock): void
    {
        $line->request->project->exclusively(function () use ($line, $fromStock) {
            $line->refresh();
            $request = $line->request;
            if ($line->status === 'cancelled' || ! in_array($request->status, [...MaterialRequest::OPEN, 'done'], true)) {
                throw ValidationException::withMessages(['project' => "{$line->item()->code()}: bu sətir artıq bağlanıb."]);
            }
            // Pressed twice, or a colleague has done the same.
            if ($fromStock === null ? $line->stock_quantity === null : $line->stock_quantity !== null && $fromStock->isEqualTo($line->stock_quantity)) {
                return;
            }
            // The page may be open since before a colleague decided.
            if ($fromStock !== null && $line->stock_quantity !== null) {
                throw ValidationException::withMessages(['project' => "{$line->item()->code()}: bu material üzrə qərar artıq verilib, anbardan ".qty($line->stock_quantity)." {$line->item()->unit}. Dəyişmək üçün material sifarişini açın və qərarı geri götürün."]);
            }
            if ((Supply::ordered([$line->id], withDrafts: true)[$line->id] ?? BigDecimal::zero())->isPositive()) {
                throw ValidationException::withMessages(['project' => "{$line->item()->code()}: bu material artıq təchizatçıya sifariş olunub."]);
            }
            $kept = Kept::ofItem($line->item(), $request->project_id);
            $unit = $line->item()->unit;
            if ($fromStock !== null) {
                if ($fromStock->isGreaterThan($line->quantity)) {
                    throw ValidationException::withMessages(['stock' => 'Sifarişdə cəmi '.qty($line->quantity)." {$unit} var."]);
                }
                if ($fromStock->isGreaterThan($here = $kept->forRequest($line->building()))) {
                    throw ValidationException::withMessages(['stock' => $kept->total()->isZero() ? 'Anbarda cəmi '.qty($here)." {$unit} var." : 'Bu sifariş üçün anbardan ən çox '.qty($here)." {$unit} götürmək olar. {$kept->told($request->project, isShared: $request->project->shares($line->item()))}"]);
                }
                $this->reserves->claim($kept, $line, $request->project_id, $fromStock);
            } elseif (($gone = $this->reserves->handedOut($line))->isPositive()) {
                throw ValidationException::withMessages(['project' => "{$line->item()->code()}: bu qərara görə ".qty($gone)." {$unit} artıq sahəyə verilib.".match (true) {
                    ! isset($kept->claims()[$line->id]) => '',
                    auth()->user()->reservesStock() => ' Qalanı lazım deyilsə, onu material səhifəsində sərbəst buraxın.',
                    default => ' Qalanı lazım deyilsə, onu anbardar və ya layihə rəhbəri material səhifəsində sərbəst buraxa bilər.',
                }]);
            } else {
                $this->reserves->release([$line->ref() => $kept], collect([$line]), $request->project_id, 'Qərar geri götürüldü');
                $this->reserves->decideAnew($line->newCollection([$line]), $request->project_id);
            }
            Notices::handouts($request->project, isNew: $fromStock?->isPositive() ?? false);
            // What is kept for one building the works of the others do not have any more.
            if ($request->project->shares($line->item())) {
                Project::mustWarn();
            }
            $line->stock_quantity = $fromStock === null ? null : (string) $fromStock;
            $line->save();
            $this->refresh([$request->id]);
            journal("{$request->title()}: {$line->item()->code()} üzrə qərar ".($fromStock === null ? 'geri götürüldü' : 'verildi'), $request->project);
        }, warns: false);
    }

    /**
     * Saves a draft order, or places it. As long as the customer has not agreed to all of it, it stays a draft, and says why: see PurchaseOrder::$objections.
     *
     * @param  array<int, array{quantity: string, price: ?string, excess_reason: ?string, former?: bool}>  $lines  by request line. "former": the product that was agreed to is meant, although the customer has been asked about another one since then
     * @param  ?callable  $unchanged  refuses if someone else has saved this draft in the meantime
     */
    public function saveOrder(Project $project, ?PurchaseOrder $order, User $user, array $head, array $lines, bool $place, ?callable $unchanged = null): PurchaseOrder
    {
        return $project->exclusively(function () use ($project, $order, $user, $head, $lines, $place, $unchanged) {
            if (! $order && $known = PurchaseOrder::firstWhere('form_key', $head['form_key'])) {
                return $known;
            }
            if ($order && $order->refresh()->status !== 'draft') {
                throw ValidationException::withMessages(['project' => PurchaseOrder::FIXED]);
            }
            $isSame = $order && self::isWritten($order, $head, $lines);
            if ($order && $unchanged && ! $isSame) {
                $unchanged();
            }
            $asked = MaterialRequestLine::with(MaterialRequestLine::ITEM)->whereKey(array_keys($lines))->whereNotNull('stock_quantity')->where('status', '!=', 'cancelled')
                ->whereHas('request', fn ($query) => $query->where('project_id', $project->id)->whereIn('status', MaterialRequest::OPEN))->orderBy('needed_on')->orderBy('id')->get();
            $wanted = $this->stillNeeded($project, $this->toOrder($asked, $order?->id), array_map(fn (array $line) => $line['quantity'], $lines))->keyBy('id');
            $problems = [];
            foreach ($lines as $id => $line) {
                if (! $need = $wanted->get($id)) {
                    $problems['lines'] = 'Seçdiyiniz materiallardan biri artıq bağlanıb və siyahıdan çıxarılıb. Qalanlarını yoxlayın və yenidən saxlayın.';

                    continue;
                }
                if (blank($line['excess_reason']) && BigDecimal::of($line['quantity'])->isGreaterThan($need->needed)) {
                    $problems["lines.{$id}.excess_reason"] = 'Almaq lazımdır: '.qty($need->needed)." {$need->item()->unit}. Artıq alırsınızsa, səbəbini yazın.";
                }
            }
            if ($problems) {
                throw ValidationException::withMessages($problems);
            }
            $clearance = Clearance::in($project, $place ? $wanted->map(fn (MaterialRequestLine $line) => $line->item()) : []);
            // Nothing that was typed may be lost while the customer is asked.
            $place = $place && ! $objections = $clearance->objections($project, $wanted, $lines, $user->seesAgreedPrices());
            $order ??= new PurchaseOrder(['project_id' => $project->id, 'user_id' => $user->id, 'status' => 'draft', 'number' => 1 + (int) PurchaseOrder::where('project_id', $project->id)->max('number')]);
            $order->fill($head);
            if ($place) {
                $order->status = 'ordered';
                $order->ordered_at = now();
                $order->user_id = $user->id;
            }
            $order->save();
            if (! $isSame || $place) {
                $order->lines()->delete();
                foreach ($lines as $id => $line) {
                    $order->lines()->create(['request_line_id' => $id, 'approval_id' => $place ? $clearance->inForce($wanted[$id]->item())?->id : null, ...Arr::except($line, ['former', 'agreed'])]);
                }
            }
            if ($place) {
                journal("{$order->title()} verildi: {$order->supplier()->value('name')}", $project);
                // Whoever has bought all that was lacking does not have to read that it is.
                $this->refresh($asked->pluck('request_id')->unique()->all());
            }
            $order->objections = $objections ?? [];

            return $order;
        }, warns: $place);
    }

    /** Whether the draft says all this already: the button was pressed twice. */
    private static function isWritten(PurchaseOrder $order, array $head, array $lines): bool
    {
        $saved = $order->lines()->get();

        return is_written($order, $head) && $saved->count() === count($lines)
            && $saved->every(fn (PurchaseOrderLine $line) => isset($lines[$line->request_line_id]) && is_written($line, Arr::except($lines[$line->request_line_id], ['former', 'agreed'])));
    }

    /** The supplier has named another day. Nothing else of a placed order changes, and the schedule and the reminders follow the new day. */
    public function expect(PurchaseOrder $order, string $day, callable $unchanged): void
    {
        $order->project->exclusively(function () use ($order, $day, $unchanged) {
            if (! $order->refresh()->isOpen()) {
                throw ValidationException::withMessages(['project' => 'Bu sifariş artıq bağlanıb.']);
            }
            // Pressed twice, or a colleague has written the same.
            if ($order->expected_on?->format('Y-m-d') === $day) {
                return;
            }
            $unchanged();
            $before = $order->expected_on?->format('d.m.Y') ?? 'yazılmayıb';
            $order->update(['expected_on' => $day]);
            journal("{$order->title()}: gəlmə tarixi {$before}, yeni tarix {$order->expected_on->format('d.m.Y')}", $order->project);
        });
    }

    public function cancelOrder(PurchaseOrder $order, string $reason): void
    {
        $order->project->exclusively(function () use ($order, $reason) {
            $order->refresh();
            if (! in_array($order->status, ['draft', ...PurchaseOrder::OPEN], true)) {
                throw ValidationException::withMessages(['project' => 'Bu sifariş artıq bağlanıb.']);
            }
            if ($order->isOpen()) {
                Project::mustWarn();
            }
            $order->status = 'cancelled';
            $order->cancel_reason = $reason;
            $order->save();
            Notices::settle("order:{$order->id}", 'order_check');
            $this->refresh($this->requestsOf($order->lines()->get()));
            Notices::surplus($order->project);
            journal("{$order->title()} ləğv edildi: {$reason}", $order->project);
        }, warns: false);
    }

    /**
     * After goods arrive, or an arrival is turned back.
     *
     * @param  Orders<int, PurchaseOrder>  $orders  one waybill may be about many
     */
    public function received(Orders $orders): void
    {
        $lines = $orders->load('lines')->pluck('lines')->flatten();
        $received = Supply::received($lines->pluck('id')->all());
        foreach ($orders->where('status', '!=', 'cancelled') as $order) {
            $order->status = match (true) {
                $order->lines->every(fn ($line) => ! isset($received[$line->id])) => 'ordered',
                $order->lines->every(fn ($line) => ($received[$line->id] ?? BigDecimal::zero())->isGreaterThanOrEqualTo($line->quantity)) => 'received',
                default => 'partial',
            };
            $order->save();
        }
        // What has come can only be sent back.
        Notices::settle($orders->where('status', 'received')->map(fn (PurchaseOrder $order) => "order:{$order->id}")->values()->all(), 'order_check');
        $this->refresh($this->requestsOf($lines));
    }

    /** @param Collection<int, PurchaseOrderLine> $lines */
    private function requestsOf(Collection $lines): array
    {
        return MaterialRequestLine::whereKey($lines->pluck('request_line_id'))->distinct()->pluck('request_id')->all();
    }

    /** Works out the status of every line and of the whole request again. */
    private function refresh(array $requestIds): void
    {
        $requests = MaterialRequest::with('lines')->whereKey($requestIds)->where('status', '!=', 'draft')->get();
        $ids = $requests->pluck('lines')->flatten()->pluck('id')->all();
        [$provided, $elsewhere, $cut] = [$this->provided($ids), DirectUse::elsewhere($ids), $this->stillCut($requests->modelKeys())];
        $undecided = $requests->pluck('lines')->flatten()->filter(fn (MaterialRequestLine $line) => $line->stock_quantity === null && $line->status !== 'cancelled')->pluck('id')->all();
        $ordered = $undecided ? Supply::ordered($undecided, withDrafts: true) : [];
        foreach ($requests as $request) {
            $active = $request->lines->where('status', '!=', 'cancelled');
            foreach ($active as $line) {
                // Another building had used up all of its order, so the decision could be taken back. That receipt was wrong, and the order is for this line again: this is the decision.
                if (($ordered[$line->id] ?? null)?->isPositive()) {
                    $line->stock_quantity = '0';
                }
                $have = BigDecimal::of($line->stock_quantity ?? 0)->plus($provided[$line->id] ?? 0)->minus($elsewhere[$line->id] ?? 0);
                $line->status = match (true) {
                    $line->stock_quantity === null => 'waiting',
                    $have->isGreaterThanOrEqualTo($line->quantity) => 'done',
                    $have->isPositive() => 'partial',
                    default => 'progress',
                };
                $line->save();
            }
            $request->status = match (true) {
                $active->isEmpty() => 'cancelled',
                $active->every(fn ($line) => $line->status === 'done') => 'done',
                $active->contains(fn ($line) => in_array($line->status, ['done', 'partial'], true)) => 'partial',
                default => 'sent',
            };
            $request->save();
            if ($active->doesntContain('status', 'waiting') && ! in_array($request->id, $cut, true)) {
                Notices::settle("request:{$request->id}");
            }
        }
    }

    /** @return array<int, BigDecimal> arrived from suppliers, by request line */
    public function provided(array $requestLineIds): array
    {
        $orderLines = PurchaseOrderLine::whereIn('request_line_id', $requestLineIds)->pluck('request_line_id', 'id');
        $sums = [];
        foreach (Supply::received($orderLines->keys()->all()) as $id => $quantity) {
            $sums[$orderLines[$id]] = ($sums[$orderLines[$id]] ?? BigDecimal::zero())->plus($quantity);
        }

        return $sums;
    }
}
