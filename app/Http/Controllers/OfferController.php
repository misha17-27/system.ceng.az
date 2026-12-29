<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PricesLines;
use App\Models\EstimateLine;
use App\Models\Offer;
use App\Rules\Amount;
use App\Support\Drawing\DrawingCheck;
use App\Support\Estimate\Totals;
use App\Support\Notices;
use App\Support\Tender\Offers;
use App\Support\Tender\OfferSheet;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OfferController extends Controller
{
    use PricesLines;

    /** How a price is counted from the cost of a unit. */
    public const WAYS = ['sum' => 'Vahid maya dəyəri + məbləğ, AZN', 'percent' => 'Vahid maya dəyəri + faiz, %'];

    public function __construct(private Offers $offers) {}

    private function find(Request $request, int $id): Offer
    {
        return Offer::with(['project.customer', 'project.tender', 'user', 'approver'])->whereIn('project_id', $request->user()->visibleProjects(tenders: true)->select('projects.id'))->findOrFail($id);
    }

    public function start(Request $request, int $id)
    {
        $project = $this->project($request, $id, tenders: true);
        abort_if($project->tender === null, 404);
        $offer = $this->offers->start($project, $request->user(), $request->validate(['form_key' => 'required|uuid'])['form_key']);

        return redirect()->route('offers.show', $offer->id);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        Notices::seen($user, "offer:{$id}");
        $offer = $this->find($request, $id);
        $rows = Offers::rows($offer)->get();
        $sites = Offers::sites($offer, $rows);
        $filter = $this->filter($request);
        $found = $rows->filter($this->offered($offer, $filter))->values();
        $page = $this->paged($found, size: self::LINES);
        $shown = Offers::mark($page->getCollection());
        $page->setCollection(EstimateLine::hydrate($page->items())->each(fn (EstimateLine $line) => $line->setRelation('site', $sites[$line->site_id]))->toBase());
        $total = Totals::ofRows($rows);
        $versions = $offer->project->offers()->get();
        $previous = $versions->firstWhere('version', '<', $offer->version);
        $open = $offer->project->tender->outcome === null;

        return view('offers.show', [
            'offer' => $offer, 'project' => $offer->project, 'total' => $total, 'sites' => $sites, 'filter' => $filter, 'found' => $found->count(), 'lines' => $page,
            'previous' => $previous, 'change' => $previous ? $total->sale->minus($previous->amount) : null,
            'heading' => Offers::heading($offer), 'estimates' => $rows->unique('estimate_id')->map(fn (object $row) => "Smeta {$row->estimate_number}, {$row->estimate_vat}"),
            'open' => $open, 'edits' => $open && $offer->isOpen() && $user->editsOffers(), 'shown' => $shown, 'whole' => Offers::mark($rows, $offer),
            'check' => $open ? DrawingCheck::of($offer->project) : null,
            'outdated' => $open && $offer->isApproved() && $offer->is($versions->first()) && ! Offers::matches($offer),
        ]);
    }

    private function offered(Offer $offer, array $filter): Closure
    {
        return $this->chosen($filter, $offer->project->sites, fn (object $row) => $row->sale_price === null);
    }

    /** One form, several buttons: whatever is pressed, the typed prices are kept. */
    public function save(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $changed = $this->offers->setPrices($offer, $typed = $this->typed($request), function (Collection $rows, bool $isNew) use ($request) {
            // The second press brings the same prices, but whoever sends them on has to know what they are for.
            if ($isNew || in_array($request->input('action'), ['send', 'count'], true)) {
                $this->mustBeSeen($request, $rows);
            }
        });
        // They are saved now, whatever is wrong below. The old mark would say that a colleague has changed them, see partials/mark.
        unset($request['version']);
        if ($request->input('action') === 'send') {
            $this->offers->send($offer);

            return redirect()->route('offers.show', $id)->with('success', $request->user()->isDirector() ? 'Təklif hazırdır. Rəqəmləri yoxlayın və təsdiqləyin.' : 'Təklif rəhbərə göndərildi.');
        }

        $said = match (true) {
            $request->input('action') === 'count' => $this->count($request, $offer),
            $changed > 0 || ! $this->onTheWay($request) => ['success' => 'Qiymətlər saxlanıldı.'],
            default => [],
        };
        $rows = Offers::rows($offer)->get();
        $found = $rows->filter($this->offered($offer, $this->nextFilter($request)));

        return redirect()->route('offers.show', [$id, ...$this->onward($request, $rows->pluck('id'), $found->pluck('id'), array_keys($typed))])->with($said);
    }

    /** @return array<int, ?string> an empty box means that there is no price yet, and zero means zero */
    private function typed(Request $request): array
    {
        $prices = $problems = [];
        foreach ((array) $request->input('rows', []) as $line => $text) {
            $text = trim((string) $text);
            $problems["rows.{$line}"] = $text === '' ? null : (new Amount(allowZero: true))->problem($text);
            $prices[(int) $line] = $text === '' ? null : Amount::parse($text)?->__toString();
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }

        return $prices;
    }

    private function mustBeSeen(Request $request, Collection $rows): void
    {
        if ($request->input('version') !== Offers::mark($rows)) {
            throw ValidationException::withMessages(['project' => 'Siz yazarkən smeta və ya qiymətlər dəyişib. Yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
        }
    }

    private function count(Request $request, Offer $offer): array
    {
        $data = $request->validate(['way' => ['required', Rule::in(array_keys(self::WAYS))], 'more' => ['required', new Amount(allowZero: true)]]);
        [$counted, $unknown] = $this->offers->countPrices($offer, $this->offered($offer, $this->filter($request)), $data['way'], Amount::parse($data['more']));

        return array_filter([
            'success' => $counted ? "{$counted} mövqenin qiyməti hesablandı." : null,
            'warning' => $unknown ? "{$unknown} mövqenin alış və ya işçilik qiyməti məlum deyil. Onların satış qiyməti hesablanmadı, əl ilə yazın." : null,
        ]);
    }

    public function approve(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $this->offers->approve($offer, $request->user(), function (Collection $rows) use ($request, $offer) {
            if ($request->input('version') !== Offers::mark($rows, $offer)) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən smeta və ya qiymətlər dəyişib. Yeni rəqəmləri yoxlayın və yenidən təsdiqləyin.']);
            }
        });

        return redirect()->route('offers.show', $id)->with('success', 'Təklif təsdiqləndi. İndi onu Excel-də və ya PDF-də sifarişçiyə göndərə bilərsiniz.');
    }

    public function sendBack(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $reason = $this->reason($request, 'geri');
        $this->offers->sendBack($offer, $reason);

        return redirect()->route('offers.show', $id)->with('success', 'Təklif geri qaytarıldı.');
    }

    public function destroy(Request $request, int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        $offer = Offer::whereKey($id)->exists() ? $this->find($request, $id) : null;
        if ($offer) {
            $this->offers->drop($offer);
        }

        return ($offer ? redirect()->route('tenders.show', $offer->project_id) : redirect()->route('tenders'))->with('success', 'Versiya silindi.');
    }

    public function submit(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $this->offers->submit($offer, $request->validate(['submitted_on' => 'required|'.self::DAY.'|before_or_equal:today'])['submitted_on']);

        return redirect()->route('offers.show', $id)->with('success', 'Təklif sifarişçiyə təqdim edilib. Cavab gələndə nəticəni yazın.');
    }

    public function takeBack(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $reason = $this->reason($request, 'teqdim');
        $this->offers->takeBack($offer, $reason);

        return redirect()->route('offers.show', $id)->with('success', 'Təqdim edilmə qeydi silindi.');
    }

    /** Only what the director has approved leaves the company. */
    private function sheet(Request $request, int $id): OfferSheet
    {
        $offer = $this->find($request, $id);
        abort_unless($offer->isApproved(), 404);

        return new OfferSheet($offer);
    }

    public function excel(Request $request, int $id)
    {
        $sheet = $this->sheet($request, $id);
        $table = $sheet->table();

        return response()->streamDownload(fn () => $table->setPreCalculateFormulas(false)->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function print(Request $request, int $id)
    {
        return view('offers.print', ['sheet' => $this->sheet($request, $id)]);
    }
}
