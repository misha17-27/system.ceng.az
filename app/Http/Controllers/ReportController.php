<?php

namespace App\Http\Controllers;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\ReportMaterial;
use App\Models\Site;
use App\Models\StockMovement;
use App\Rules\Amount;
use App\Support\Items;
use App\Support\Notices;
use App\Support\Photo;
use App\Support\Progress;
use App\Support\Reporting;
use App\Support\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    /** How many positions are offered at a time. */
    private const SHOWN = 50;

    public function __construct(private Reporting $reporting) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('reports.index', [
            'project' => $project,
            // What still waits for someone comes first.
            'reports' => DailyReport::visibleTo($request->user())->with(['site', 'user', 'corrections'])->withCount('works')->where('project_id', $id)
                ->orderByRaw("case when status = 'approved' then 1 else 0 end")->orderByDesc('work_date')->orderByDesc('id')
                ->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString(),
        ]);
    }

    private function find(Request $request, int $id): DailyReport
    {
        return DailyReport::visibleTo($request->user())->with(['project', 'site'])->findOrFail($id);
    }

    /** With everything the page shows, always the same: the mark of what the person saw is made of it. */
    private function full(DailyReport $report): DailyReport
    {
        return $report->load(['user', 'approver', 'works.line.site', 'works.line.estimate', 'attachments', 'corrects.site', 'corrections.user', ...array_map(fn ($name) => "materials.{$name}", ReportMaterial::ITEM)]);
    }

    /** Only its author changes a report, and only until it is sent. */
    private function editable(Request $request, int $id): DailyReport
    {
        $report = $this->find($request, $id);
        abort_unless($report->user_id === $request->user()->id, 404);
        $this->mustBeOpen($report->project);
        if (! $report->isOpen()) {
            throw new HttpResponseException(redirect()->route('reports.show', $id)->with('warning', 'Bu hesabat artıq göndərilib və dəyişmir.'));
        }

        return $report;
    }

    private function approvable(Request $request, int $id): DailyReport
    {
        $report = $this->find($request, $id);
        abort_unless($report->canBeApprovedBy($request->user()), 403);
        $this->mustBeOpen($report->project);

        return $report;
    }

    public function show(Request $request, int $id)
    {
        $report = $this->full($this->find($request, $id));
        $user = $request->user();
        Notices::seen($user, "report:{$id}");
        $open = ! $report->project->isClosed();
        $lines = $report->works->pluck('estimate_line_id')->all();

        return view('reports.show', [
            'report' => $report, 'project' => $report->project, 'version' => self::version($report),
            'edits' => $open && $report->isOpen() && $report->user_id === $user->id,
            'approves' => $open && $report->status === 'sent' && $report->canBeApprovedBy($user),
            'corrects' => $open && ! $report->isReplaced() && $report->canBeCorrectedBy($user),
            // An approved report is history: it does not compare itself with what came later.
            'before' => $report->status === 'approved' ? null : Progress::volumes($report->project_id, $lines, except: $report->corrects_id),
            'onSite' => $report->status === 'approved' ? null : $this->onSite($report),
        ]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $sites = $project->sites;
        $buildings = $sites->where('code', '!=', Site::GENERAL);
        $last = DailyReport::where('project_id', $id)->where('user_id', $request->user()->id)->orderByDesc('id')->value('site_id');

        return view('reports.form', [
            'project' => $project, 'sites' => $sites,
            'report' => new DailyReport(['site_id' => $last ?? ($buildings->count() === 1 ? $buildings->first()->id : null), 'work_date' => today()]),
        ]);
    }

    private function head(Request $request, array $more = []): array
    {
        $data = $request->validate([
            ...$more,
            'work_date' => 'required|'.self::DAY.'|before_or_equal:today',
            'weather' => ['required', Rule::in(array_keys(DailyReport::WEATHER))],
            'workers' => 'required|integer|min:0|max:10000',
            'idle_reason' => 'nullable|required_with:lost_hours|string|max:300',
            'lost_hours' => ['nullable', new Amount(scale: 2, below: '100000')],
            'plan_tomorrow' => 'nullable|string|max:1000',
        ], [
            'weather.required' => 'Havanın necə olduğunu seçin.', 'site_id.required' => 'Binanı seçin.', 'workers.integer' => 'Tam rəqəm yazın. Məsələn: 12',
            'idle_reason.required_with' => 'İş niyə dayanıb? Səbəbini yazın.',
        ]);
        $data['lost_hours'] = isset($data['lost_hours']) ? (string) Amount::parse($data['lost_hours']) : null;

        return $data;
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = $this->head($request, [
            'site_id' => ['required', 'integer', Rule::exists('sites', 'id')->where('project_id', $project->id)],
            'form_key' => 'required|uuid',
        ]);
        $report = $this->reporting->start($project, $request->user(), $data);

        return redirect()->route('reports.show', $report->id)->with(match (true) {
            $report->wasRecentlyCreated || $report->wasChanged() => [],
            $report->site_id === (int) $data['site_id'] && $report->work_date->format('Y-m-d') === $data['work_date'] => ['warning' => 'Bu bina və tarix üçün hesabatınız artıq var. O açıldı.'],
            default => ['warning' => 'Bu hesabat artıq başlanıb, təkrar yazılmadı. Tarixi və havanı “Düzəliş et” ilə dəyişmək olar.'],
        });
    }

    public function edit(Request $request, int $id)
    {
        $report = $this->editable($request, $id);

        return view('reports.form', ['project' => $report->project, 'report' => $report, 'sites' => collect()]);
    }

    public function update(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $this->reporting->saveHead($report, $this->head($request));

        return redirect()->route('reports.show', $id)->with('success', 'Yadda saxlanıldı.');
    }

    /** The report's own building and what belongs to the whole project. */
    private function siteIds(DailyReport $report): array
    {
        return $report->project->sites()->whereIn('code', [$report->site->code, Site::GENERAL])->pluck('id')->all();
    }

    /**
     * What there is to do. A line that has left the estimate is still offered in the report that speaks of it.
     *
     * @param  array<int>  $also
     */
    private function works(DailyReport $report, array $also = []): Builder
    {
        return Items::works($report->project, $this->siteIds($report), also: [...$report->works()->pluck('estimate_line_id')->all(), ...$also]);
    }

    private function workLine(DailyReport $report, mixed $ref): EstimateLine
    {
        abort_unless(is_string($ref) && preg_match('/^[0-9]{1,15}$/', $ref) === 1, 404);

        // While the form was open, a new version of the estimate may have left this line out. The work is done all the same.
        return $this->works($report, also: [(int) $ref])->findOrFail((int) $ref);
    }

    /** What the pages of choosing a line have in common. */
    private function picking(Request $request, DailyReport $report): array
    {
        return ['report' => $report, 'url' => $request->url(), 'back' => route('reports.show', $report->id), 'backText' => $report->title(), 'to' => fn (EstimateLine|ExtraMaterial $item) => "{$request->url()}?movqe={$item->ref()}"];
    }

    public function pickWork(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $page = $this->picking($request, $report);
        if ($ref = $this->word($request, 'movqe')) {
            $line = $this->workLine($report, $ref);
            $known = $report->works()->firstWhere('estimate_line_id', $line->id);
            $before = Progress::volumes($report->project_id, [$line->id], except: $report->corrects_id)[$line->id] ?? BigDecimal::zero();

            return view('reports.line', [...$page,
                'item' => $line, 'title' => 'Görülən iş', 'other' => 'Başqa iş seç', 'label' => 'Görülən həcm', 'quantity' => $known?->whole(), 'owners' => [],
                'figures' => array_filter([
                    'Smetada' => $line->plan(), 'Əvvəl görülüb' => $before,
                    'Təsdiq gözləyir' => Progress::waiting($report->project_id, [$line->id], except: $report->id)[$line->id] ?? null,
                    'Qalıb' => BigDecimal::max($line->plan()->minus($before), 0),
                ], fn ($figure) => $figure !== null),
            ]);
        }
        $text = $this->word($request, 'q');
        $found = Items::matching($this->works($report)->get()->toBase(), $text);

        return view('items.lines', [...$page,
            'title' => 'Görülən iş', 'intro' => 'İşi tapın və üzərinə basın.', 'empty' => 'Bu binanın smetasında hələ iş yoxdur.',
            'items' => $found->take(self::SHOWN), 'total' => $found->count(), 'query' => $text, 'beside' => $found->mapWithKeys(fn (EstimateLine $line) => [$line->ref() => qty($line->plan()).' '.$line->unit]),
        ]);
    }

    public function saveWork(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $line = $this->workLine($report, $request->input('movqe'));
        $quantity = (string) Amount::parse($request->validate(['quantity' => ['required', new Amount]])['quantity']);
        $this->reporting->putWork($report, $line, $quantity);

        return $this->toPart(route('reports.show', $id), 'isler')->with('success', "{$line->code()} yazıldı: ".qty($quantity)." {$line->unit}.");
    }

    /**
     * What there is to use. For a correction, what the old report took is back on the site already.
     *
     * @return array<string, BigDecimal> by "position.owner"
     */
    private function onSite(DailyReport $report): array
    {
        $here = [];
        foreach (Supply::stock($report->project_id) as $ref => $stock) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                $here["{$ref}.{$owner}"] = $stock->at('site', $owner);
            }
        }
        foreach ($report->corrects?->materials()->get() ?? [] as $line) {
            $key = "{$line->ref()}.{$line->owner}";
            $here[$key] = ($here[$key] ?? BigDecimal::zero())->plus($line->quantity);
        }

        return $here;
    }

    private function material(Request $request, DailyReport $report, mixed $ref): EstimateLine|ExtraMaterial
    {
        abort_unless(is_string($ref), 404);
        $item = Items::find($report->project, $ref, $request->user());
        abort_unless($item->isApproved() && in_array($item->site_id, $this->siteIds($report), true), 404);

        return $item;
    }

    public function pickMaterial(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $onSite = $this->onSite($report);
        $page = $this->picking($request, $report);
        $at = fn (EstimateLine|ExtraMaterial $item, string $owner) => $onSite["{$item->ref()}.{$owner}"] ?? BigDecimal::zero();
        if ($ref = $this->word($request, 'movqe')) {
            $item = $this->material($request, $report, $ref);
            $known = $report->materials()->ofItem($item)->pluck('quantity', 'owner');
            // Whose material it was is asked only when there is a choice.
            $both = $known->has('customer') || Supply::stockOf($item, $report->project_id)->has('customer');
            $owner = $this->word($request, 'kimin') === 'customer' && $both ? 'customer' : 'company';

            return view('reports.line', [...$page,
                'item' => $item, 'title' => 'İstifadə olunan material', 'other' => 'Başqa material seç', 'label' => 'İstifadə olunan miqdar',
                'quantity' => $known[$owner] ?? null, 'owner' => $owner, 'owners' => $both ? ['company' => 'Şirkətin', 'customer' => 'Sifarişçinin'] : [],
                'figures' => $both ? ['Sahədə, şirkətin' => $at($item, 'company'), 'Sahədə, sifarişçinin' => $at($item, 'customer')] : ['Sahədə' => $at($item, 'company')],
            ]);
        }
        $text = $this->word($request, 'q');
        $total = fn (EstimateLine|ExtraMaterial $item) => $at($item, 'company')->plus($at($item, 'customer'));
        $sites = $this->siteIds($report);
        // Material can be left on the site although its line is not in the estimate any more.
        $left = collect($onSite)->filter(fn (BigDecimal $here) => $here->isPositive())->keys()->map(fn (string $key) => strtok($key, '.'))->filter(fn (string $ref) => ctype_digit($ref))->all();
        $found = Items::search($report->project, '', $text, withExtrasFor: $request->user(), also: $left)
            ->filter(fn (EstimateLine|ExtraMaterial $item) => $item->isApproved() && in_array($item->site_id, $sites, true))
            ->sortByDesc(fn (EstimateLine|ExtraMaterial $item) => $total($item)->isPositive())->values();

        return view('items.lines', [...$page,
            'title' => 'İstifadə olunan material', 'intro' => 'Materialı tapın və üzərinə basın. Sahədə olanlar yuxarıdadır.', 'empty' => 'Bu binanın smetasında hələ material yoxdur.',
            'items' => $found->take(self::SHOWN), 'total' => $found->count(), 'query' => $text,
            'beside' => $found->take(self::SHOWN)->mapWithKeys(fn ($item) => [$item->ref() => $total($item)->isPositive() ? 'Sahədə: '.qty($total($item)).' '.$item->unit : 'Sahədə yoxdur']),
        ]);
    }

    public function saveMaterial(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $item = $this->material($request, $report, $request->input('movqe'));
        $data = $request->validate(['owner' => ['required', Rule::in(array_keys(StockMovement::OWNERS))], 'quantity' => ['required', new Amount]]);
        $quantity = (string) Amount::parse($data['quantity']);
        $this->reporting->putMaterial($report, $item, $data['owner'], $quantity);

        return $this->toPart(route('reports.show', $id), 'materiallar')->with('success', "{$item->code()} yazıldı: ".qty($quantity)." {$item->unit}.");
    }

    public function photos(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $limit = DailyReport::PHOTOS;
        $added = $this->inBag('fotolar', fn () => $this->reporting->addPhotos($report, $request->user(), $this->small($request, $limit)));

        return $this->toPart(route('reports.show', $id), 'fotolar')->with(...$added ? ['success', "{$added} foto əlavə edildi."] : ['warning', 'Bu fotolar artıq hesabatdadır.']);
    }

    /** @return array<array{name: string, content: string}> */
    private function small(Request $request, int $limit): array
    {
        $request->validate(['photos' => "required|array|max:{$limit}", 'photos.*' => 'file|mimes:jpg,png|max:10240'], [
            'photos.required' => 'Əvvəlcə foto seçin.', 'photos.max' => "Bir hesabatda ən çox {$limit} foto ola bilər.", 'photos.*.max' => 'Fotolardan biri 10 MB-dan böyükdür.',
            'photos.*.mimes' => 'Yalnız JPG və ya PNG fotosu qəbul edilir.', 'photos.*.uploaded' => 'Fotolardan biri yüklənmədi. Hər fotonun ölçüsü 10 MB-dan çox olmamalıdır.',
        ]);
        $photos = [];
        foreach ($request->file('photos') as $file) {
            // Large photos take a second or two each; this happens before the project is locked.
            set_time_limit(60);
            $name = $file->getClientOriginalName();
            $content = Photo::shrink($file->getRealPath()) ?? throw ValidationException::withMessages(['photos' => "«{$name}» açılmır. Başqa foto seçin."]);
            $photos[] = ['name' => mb_substr(Str::contains($name, '.') ? Str::beforeLast($name, '.') : $name, 0, 190).'.jpg', 'content' => $content];
        }

        return $photos;
    }

    /** @param string $part is, material or foto */
    public function remove(Request $request, int $id, string $part, int $line)
    {
        $report = $this->editable($request, $id);
        $lines = ['is' => $report->works(), 'material' => $report->materials(), 'foto' => $report->attachments()][$part];
        // A second press finds nothing, and that is just what was asked for.
        if ($line = $lines->find($line)) {
            $this->reporting->remove($report, $line);
        }

        return $this->toPart(route('reports.show', $id), ['is' => 'isler', 'material' => 'materiallar', 'foto' => 'fotolar'][$part])->with('success', 'Silindi.');
    }

    public function destroy(Request $request, int $id, int $report)
    {
        $this->openProject($request, $id);
        if (DailyReport::where('project_id', $id)->whereKey($report)->exists()) {
            $this->reporting->drop($this->editable($request, $report));
        }

        return redirect()->route('reports', $id)->with('success', 'Qaralama silindi.');
    }

    public function send(Request $request, int $id)
    {
        $report = $this->find($request, $id);
        abort_unless($report->user_id === $request->user()->id, 404);
        $this->mustBeOpen($report->project);
        $this->inBag('isler', fn () => $this->reporting->send($report));

        return redirect()->route('reports.show', $id)->with('success', 'Hesabat göndərildi.');
    }

    public function approve(Request $request, int $id)
    {
        $report = $this->approvable($request, $id);
        $this->inBag('materiallar', fn () => $this->reporting->approve($report, $request->user(), function () use ($request, $report) {
            if ($request->input('version') !== self::version($this->full($report))) {
                throw ValidationException::withMessages(['project' => 'Siz baxandan sonra hesabat dəyişib. Yenidən yoxlayın və təsdiqləyin.']);
            }
        }));

        return redirect()->route('reports.show', $id)->with('success', 'Hesabat təsdiqləndi.');
    }

    public function sendBack(Request $request, int $id)
    {
        $report = $this->approvable($request, $id);
        $reason = $this->reason($request, 'geri');
        $this->inBag('geri', fn () => $this->reporting->sendBack($report, $reason));

        return redirect()->route('reports.show', $id)->with('success', 'Hesabat geri qaytarıldı.');
    }

    public function correct(Request $request, int $id)
    {
        $report = $this->find($request, $id);
        abort_unless($report->canBeCorrectedBy($request->user()), 403);
        $this->mustBeOpen($report->project);
        $reason = $this->reason($request, 'yeni');
        $new = $this->inBag('yeni', fn () => $this->reporting->correct($report, $request->user(), $reason));

        return redirect()->route('reports.show', $new->id)->with('success', 'Düzəliş üçün yeni hesabat açıldı. Səhvi düzəldin və göndərin.');
    }
}
