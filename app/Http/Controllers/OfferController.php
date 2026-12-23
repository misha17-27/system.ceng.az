<?php

namespace App\Http\Controllers;

use App\Models\EstimateLine;
use App\Models\Offer;
use App\Models\Site;
use App\Rules\Amount;
use App\Support\Notices;
use App\Support\Offers;
use App\Support\OfferSheet;
use App\Support\Text;
use App\Support\Totals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class OfferController extends Controller
{
    /** Each line has a box to type in, and a phone cannot open thousands of them at once. */
    private const LINES = 100;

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
        $sites = $offer->project->sites->whereIn('id', $rows->pluck('site_id')->unique())->keyBy('id');
        $found = $rows->filter($this->chosen($request, $offer->project->sites))->values();
        $page = $this->paged($found, size: self::LINES);
        $shown = Offers::mark($page->getCollection());
        $page->setCollection(EstimateLine::hydrate($page->items())->each(fn (EstimateLine $line) => $line->setRelation('site', $sites[$line->site_id]))->toBase());
        $total = Totals::ofRows($rows);
        $versions = $offer->project->offers()->get();
        $previous = $versions->firstWhere('version', '<', $offer->version);
        $open = $offer->project->tender->outcome === null;

        return view('offers.show', [
            'offer' => $offer, 'project' => $offer->project, 'total' => $total, 'sites' => $sites, 'filter' => $this->filter($request), 'found' => $found->count(), 'lines' => $page,
            'previous' => $previous, 'change' => $previous ? $total->sale->minus($previous->amount) : null,
            'open' => $open, 'edits' => $open && $offer->isOpen() && $user->editsOffers(), 'shown' => $shown, 'whole' => Offers::mark($rows),
            'outdated' => $open && $offer->isApproved() && $offer->is($versions->first()) && ! Offers::matches($offer),
        ]);
    }

    /** What the list shows, from the address line or from the form under it. */
    private function filter(Request $request): array
    {
        $text = fn (string $key) => is_string($request->input($key)) ? trim(mb_substr($request->input($key), 0, 100)) : '';

        return array_filter(['q' => $text('q'), 'bina' => $text('bina'), 'qiymetsiz' => $text('qiymetsiz')], fn (string $value) => $value !== '');
    }

    /** @param Collection<int, Site> $sites */
    private function chosen(Request $request, Collection $sites): Closure
    {
        [$filter, $codes] = [$this->filter($request), $sites->pluck('code', 'id')];
        $words = array_filter(explode(' ', Text::fold($filter['q'] ?? '')));

        return fn (object $row) => (! isset($filter['bina']) || $codes[$row->site_id] === $filter['bina'])
            && (! isset($filter['qiymetsiz']) || $row->sale_price === null)
            && ($words === [] || collect($words)->every(fn (string $word) => str_contains(Text::fold(EstimateLine::codeOf($codes[$row->site_id], $row->seq)." {$row->name} {$row->spec} {$row->section}"), $word)));
    }

    /** One form, several buttons: whatever is pressed, the typed prices are kept. */
    public function save(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $this->offers->setPrices($offer, $this->typed($request), fn (Collection $rows) => $this->mustBeSeen($request, $rows));
        $back = redirect()->route('offers.show', [$id, ...$this->filter($request), ...array_filter(['sehife' => $request->integer('sehife')], fn (int $page) => $page > 1)]);
        if ($request->input('action') === 'count') {
            return $back->with($this->count($request, $offer));
        }
        if ($request->input('action') === 'send') {
            $this->offers->send($offer);

            return redirect()->route('offers.show', $id)->with('success', $request->user()->isDirector() ? 'Təklif hazırdır. Rəqəmləri yoxlayın və təsdiqləyin.' : 'Təklif rəhbərə göndərildi.');
        }

        return $back->with('success', 'Qiymətlər saxlanıldı.');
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
        [$counted, $unknown] = $this->offers->countPrices($offer, $this->chosen($request, $offer->project->sites), $data['way'], Amount::parse($data['more']));

        return array_filter([
            'success' => $counted ? "{$counted} mövqenin qiyməti hesablandı." : null,
            'warning' => $unknown ? "{$unknown} mövqenin alış və ya işçilik qiyməti məlum deyil. Onların satış qiyməti hesablanmadı, əl ilə yazın." : null,
        ]);
    }

    public function approve(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $this->offers->approve($offer, $request->user(), function (Collection $rows) use ($request) {
            if ($request->input('version') !== Offers::mark($rows)) {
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
        $book = $sheet->book();

        return response()->streamDownload(fn () => (new Xlsx($book))->setPreCalculateFormulas(false)->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function print(Request $request, int $id)
    {
        return view('offers.print', ['sheet' => $this->sheet($request, $id)]);
    }
}
