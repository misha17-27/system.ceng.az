<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksWorks;
use App\Models\Accrual;
use App\Models\AccrualShare;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Site;
use App\Rules\Amount;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use App\Support\Money\Debts;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Report\MachineTime;
use App\Support\Report\Reporting;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** What masters, crews, contractors and whoever rents out a machine have earned: who writes it, who decides about it, and which works it belongs to. The volumes are for everybody who sees the people, the sums only for seesWages(). */
class AccrualController extends Controller
{
    use PicksWorks;

    /** So many works and buildings one pay is divided between at most. */
    private const PARTS = 50;

    public function __construct(private Accruing $accruing) {}

    private function deal(Request $request, int $id): Deal
    {
        $deal = Deal::visibleTo($request->user())->with(['project', 'rates', 'stages', ...Deal::NAMED])->findOrFail($id);
        $this->mustBeOpen($deal->project);

        return $deal;
    }

    private function find(Request $request, int $id, bool $isOpen = true): Accrual
    {
        $accrual = Accrual::visibleTo($request->user())->with(['project', 'stage', ...array_map(fn (string $name) => "deal.{$name}", Deal::NAMED)])->findOrFail($id);
        if ($isOpen) {
            $this->mustBeOpen($accrual->project);
        }

        return $accrual;
    }

    public function show(Request $request, int $id)
    {
        [$accrual, $user] = [$this->find($request, $id, isOpen: false)->load(['user', 'decider', 'canceller', 'report.site']), $request->user()];
        Notices::seen($user, "accrual:{$id}");
        [$open, $waits] = [! $accrual->project->isClosed(), $accrual->status === 'waiting'];
        // What belongs to a line of the estimate belongs to it completely.
        $isDivided = $user->seesWages() && $accrual->deal->line === null && $accrual->amount !== null;
        $shares = $isDivided ? $accrual->shares()->with(['line.site', 'site'])->get() : collect();

        return view('accruals.show', [
            'beside' => $open && $waits ? MachineTime::beside($accrual) : [], 'accrual' => $accrual, 'deal' => $accrual->deal, 'project' => $accrual->project, 'open' => $open, 'sees' => $user->seesWages(), 'version' => Accruing::version($accrual),
            'decides' => $open && $waits && $accrual->canBeDecidedBy($user), 'withdraws' => $open && $waits && $accrual->user_id === $user->id, 'cancels' => $open && $accrual->status === 'confirmed' && $user->approvesReports(),
            'shares' => $shares, 'rest' => $isDivided ? BigDecimal::of($accrual->amount)->minus(Debts::sum($shares->pluck('amount')->all())) : null, 'divides' => $isDivided && $open && $accrual->isLive() && $user->editsPrices(),
        ]);
    }

    /** "Hesabla" */
    public function create(Request $request, int $id)
    {
        $deal = $this->deal($request, $id);
        $wages = new Wages([$deal->project_id]);
        $room = Accruing::room($deal, $wages);
        if ($why = Accruing::obstacle($deal, $room)) {
            return redirect()->route('deals.show', $id)->with('warning', $why);
        }
        $left = $deal->isCompared() ? $wages->jobs[$deal->job_id]->left : BigDecimal::zero();

        return view('accruals.create', [
            'deal' => $deal, 'room' => $room, 'most' => $room ? qty($room->free)." {$deal->unit}" : null, 'quantity' => $left->isPositive() ? box($left) : '', 'day' => Reporting::lastDayOf($deal) ?? ($deal->ends_on?->isPast() ? $deal->ends_on : today()),
            // Accepted work is up to the manager. Whatever the reports do not know waits for the director.
            'waits' => ! $request->user()->isDirector() && ! $deal->isCompared(),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $deal = $this->deal($request, $id);
        $data = $request->validate([
            'quantity' => in_array($deal->kind, Deal::COUNTED, true) ? ['required', new Amount] : 'exclude', 'day' => ['required', ...explode('|', self::DAY), 'before:2100-01-01'], 'note' => 'nullable|string|max:300', 'way' => 'nullable|string|max:40', 'form_key' => 'required|uuid',
        ], ['quantity.required' => $deal->kind === 'volume' ? 'Həcmi yazın.' : (Deal::TIMES[$deal->kind] ?? '').' Yazın.', 'day.required' => 'Günü yazın.', 'day.before' => 'İli düzgün yazın.']);
        $quantity = isset($data['quantity']) ? (string) Amount::parse($data['quantity']) : null;
        $accrual = $this->accruing->byHand($deal, $request->user(), [...$data, 'quantity' => $quantity, 'note' => isset($data['note']) ? Text::clean($data['note']) : null]);

        $beside = $accrual->wasRecentlyCreated ? MachineTime::beside($accrual->setRelation('deal', $deal)) : [];
        $same = $beside ? ' Bu texnika üçün həmin gün başqa vaxt da yazılıb: '.MachineTime::said($beside).'. Eyni vaxtdırsa, bu hesablamanı '.($accrual->status === 'waiting' ? 'geri götürün.' : 'ləğv edin.') : '';

        return $this->toPart(route('deals.show', $id), 'hesablamalar')->with(...match (true) {
            ! $accrual->wasRecentlyCreated => ['warning', $this->known($accrual, 'Bu hesablama artıq yazılıb, təkrar yazılmadı.', '“Hesabla” düyməsini yenidən basın.')],
            $accrual->status === 'waiting' => ['success', "Hesablama yazıldı. Şirkət rəhbəri təsdiqləyəndən sonra sayılacaq.{$same}"],
            $quantity !== null => ['success', 'Hesablandı: '.qty($quantity)." {$deal->unit}.{$same}"],
            default => ['success', 'Bütün işin haqqı hesablandı.'],
        });
    }

    /** What an old page is told whose button was pressed before. It may have been taken back since, and then it has to be pressed on a new page. */
    private function known(Accrual $accrual, string $isThere, string $again): string
    {
        return $accrual->isLive() ? $isThere : "Bu düymə artıq bir dəfə basılıb: {$accrual->title()} “".Accrual::STATUSES[$accrual->status]."”. Lazımdırsa, {$again}";
    }

    /** "Bitib" beside a stage. */
    public function finish(Request $request, int $id, int $line)
    {
        $deal = $this->deal($request, $id);
        $key = $request->validate(['form_key' => 'required|uuid'])['form_key'];
        $stage = $deal->stages->find($line) ?? throw ValidationException::withMessages(['project' => 'Razılaşma dəyişdirilib, bu mərhələ artıq yoxdur. Aşağıda yenidən baxın.']);
        $accrual = $this->accruing->finishStage($stage->setRelation('deal', $deal), $request->user(), $key);

        return $this->toPart(route('deals.show', $id), 'merheleler')->with(...match (true) {
            ! $accrual->wasRecentlyCreated => ['warning', $this->known($accrual, 'Bu mərhələ artıq yazılıb, təkrar yazılmadı.', '“Bitib” düyməsini yenidən basın.')],
            $accrual->status === 'waiting' => ['success', "“{$stage->name}” mərhələsi bitdi. ".($request->user()->approvesReports() ? 'Şirkət' : 'Layihə').' rəhbəri təsdiqləyəndən sonra haqqı sayılacaq.'],
            default => ['success', "“{$stage->name}” mərhələsinin haqqı hesablandı."],
        });
    }

    /** "Öz işçilərimiz görüb": how much of the accepted work. */
    public function ours(Request $request, int $id)
    {
        $deal = $this->deal($request, $id);
        $wages = new Wages([$deal->project_id]);
        $room = $deal->isCompared() ? Accruing::room($deal, $wages) : null;
        if ($room?->free->isPositive() !== true) {
            return redirect()->route('deals.show', $id)->with('warning', $room?->text ?? 'Bu razılaşma hesabatlarla tutuşdurulmur.');
        }

        return view('accruals.ours', ['deal' => $deal, 'room' => $room, 'quantity' => ($left = $wages->jobs[$deal->job_id]->left)->isPositive() ? box($left) : '', 'version' => Deals::version($deal)]);
    }

    public function settle(Request $request, int $id)
    {
        $deal = $this->deal($request, $id);
        $data = $request->validate(['quantity' => ['required', new Amount], 'before' => ['required', new Amount(allowZero: true)]], ['quantity.required' => 'Həcmi yazın.']);
        [$quantity, $before] = [Amount::parse($data['quantity']), Amount::parse($data['before'])];
        $this->accruing->settle($deal, $quantity, function () use ($request, $deal, $quantity, $before) {
            // The second press of the button finds what the first one has written, and no colleague is to blame.
            if (decimal($deal->settled_quantity)->isEqualTo($before->plus($quantity))) {
                throw new HttpResponseException(redirect()->route('deals.show', $deal->id)->with('warning', 'Bu həcm artıq yazılıb, təkrar yazılmadı.'));
            }
            if ($request->input('version') !== Deals::version($deal)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bu razılaşmanı dəyişib. Aşağıda yoxlayın və yenidən saxlayın.']);
            }
        });

        return redirect()->route('deals.show', $id)->with('success', 'Yazıldı: '.qty($quantity)." {$deal->unit} işi öz işçilərimiz görüb.");
    }

    public function confirm(Request $request, int $id)
    {
        $accrual = $this->undecided($request, $id);
        $this->accruing->decide($accrual, $request->user(), true, version: (string) $request->input('version'));

        return redirect()->route('accruals.show', $id)->with('success', 'Təsdiqləndi.');
    }

    public function refuse(Request $request, int $id)
    {
        $accrual = $this->undecided($request, $id);
        $reason = $this->reason($request, 'imtina');
        $this->accruing->decide($accrual, $request->user(), false, $reason);

        return redirect()->route('accruals.show', $id)->with('success', 'Hesablama rədd edildi.');
    }

    private function undecided(Request $request, int $id): Accrual
    {
        $accrual = $this->find($request, $id);
        abort_unless($accrual->canBeDecidedBy($request->user()), 403);

        return $this->still($accrual, 'waiting');
    }

    /** Only by whoever has written it. */
    public function withdraw(Request $request, int $id)
    {
        $accrual = $this->find($request, $id);
        abort_unless($accrual->user_id === $request->user()->id, 403);
        $this->accruing->withdraw($this->still($accrual, 'waiting'));

        return redirect()->route('accruals.show', $id)->with('success', 'Hesablama geri götürüldü.');
    }

    public function cancel(Request $request, int $id)
    {
        $accrual = $this->still($this->find($request, $id), 'confirmed');
        $this->accruing->cancel($accrual, $request->user(), $this->reason($request, 'legv'));

        return redirect()->route('accruals.show', $id)->with('success', 'Hesablama ləğv edildi.');
    }

    /** Whoever presses twice, or has an old page, only reads how it stands. */
    private function still(Accrual $accrual, string $status): Accrual
    {
        return $accrual->status === $status ? $accrual : throw new HttpResponseException($this->back($accrual, "{$accrual->title()} artıq “".Accrual::STATUSES[$accrual->status].'” vəziyyətindədir.'));
    }

    private function back(Accrual $accrual, string $warning): RedirectResponse
    {
        return redirect()->route('accruals.show', $accrual->id)->with('warning', $warning);
    }

    /** "Smeta sətirlərinə böl". A work or a building is chosen on a page of its own, and comes back with an empty box. */
    public function parts(Request $request, int $id)
    {
        $accrual = $this->find($request, $id);
        if ($why = Accruing::undividable($accrual)) {
            return $this->back($accrual, $why);
        }
        [$project, $url, $adds] = [$accrual->project, route('accruals.divide', $id), $this->word($request, 'sec')];
        if ($adds === 'is') {
            return $this->pickWork($request, $project, [
                'title' => 'Hansı işə aiddir?', 'intro' => 'Haqqın aid olduğu işi seçin. Məbləği növbəti səhifədə yazacaqsınız.', 'back' => $url, 'backText' => 'Geri', 'kept' => ['sec' => 'is'], 'to' => fn (EstimateLine $line) => "{$url}?movqe={$line->ref()}",
            ]);
        }
        $sites = $project->sites->where('code', '!=', Site::GENERAL)->sortBy('code');
        if ($adds === 'bina') {
            return view('accruals.building', ['accrual' => $accrual, 'sites' => $sites, 'url' => $url]);
        }
        $shares = $accrual->shares()->with(['line.site', 'site'])->get()->toBase();
        $isFormer = $shares->isEmpty() && ($shares = Accruing::former($accrual))->isNotEmpty();
        $rows = $shares->mapWithKeys(fn (AccrualShare $share) => $share->line ? $this->row($share->line, box($share->amount)) : $this->row($share->site, box($share->amount)));
        $new = $request->query('movqe') !== null ? $this->workOf($project, $request->query('movqe')) : ($this->word($request, 'bina') === '' ? null : $sites->firstWhere('code', $this->word($request, 'bina')) ?? abort(404));

        return view('accruals.divide', ['accrual' => $accrual, 'deal' => $accrual->deal, 'rows' => $new ? $rows->union($this->row($new)) : $rows, 'isFormer' => $isFormer, 'hasSites' => $sites->isNotEmpty(), 'version' => Accruing::version($accrual)]);
    }

    /** @return array<string, object{name: string, amount: string}> by the name of the box */
    private function row(EstimateLine|Site $place, string $amount = ''): array
    {
        return $place instanceof Site ? ["bina{$place->id}" => (object) ['name' => "{$place->code} {$place->name}", 'amount' => $amount]] : ["is{$place->id}" => (object) ['name' => "{$place->code()} {$place->name}", 'amount' => $amount]];
    }

    public function divide(Request $request, int $id)
    {
        $accrual = $this->find($request, $id);
        $typed = $request->validate(['rows' => 'nullable|array|max:'.self::PARTS, 'rows.*' => ['nullable', new Amount(allowZero: true, scale: 2)]], ['rows.max' => 'Ən çox '.self::PARTS.' sətir yazmaq olar.'])['rows'] ?? [];
        $rows = [];
        foreach ($typed as $box => $amount) {
            abort_unless(preg_match('/^(is|bina)([0-9]{1,15})$/', (string) $box, $found) === 1, 404);
            // An empty box takes the row away.
            if ($amount !== null && ($amount = Amount::parse($amount))->isPositive()) {
                $rows[$box] = [$found[1] === 'is' ? 'estimate_line_id' : 'site_id' => (int) $found[2], 'amount' => (string) $amount];
            }
        }
        $this->accruing->divide($accrual, $request->user(), $rows, (string) $request->input('version'));
        $adds = $request->input('add');

        return in_array($adds, ['is', 'bina'], true) ? redirect()->route('accruals.divide', [$id, 'sec' => $adds]) : redirect()->route('accruals.show', $id)->with('success', 'Yadda saxlanıldı.');
    }
}
