<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesPhotos;
use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ReportMaterial;
use App\Models\ReportWork;
use App\Models\Site;
use App\Models\StockMovement;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Change\Unagreed;
use App\Support\Control\Cabinet;
use App\Support\Control\Duties;
use App\Support\Labour\Attendance;
use App\Support\Money\Wages;
use App\Support\Notices;
use App\Support\Report\Doers;
use App\Support\Report\MachineTime;
use App\Support\Report\Progress;
use App\Support\Report\Reporting;
use App\Support\Supply\DirectUse;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    use TakesPhotos;

    /** How many positions are offered at a time. */
    private const SHOWN = 50;

    public function __construct(private Reporting $reporting, private Cabinet $cabinet) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);

        return view('reports.index', [
            'project' => $project,
            // What still waits for someone comes first.
            'reports' => DailyReport::visibleTo($request->user())->with(['site', 'user', 'corrections'])->withCount('works')->withExists(['labours as has_machines' => fn ($rows) => $rows->where('quantity', '>', 0)])->where('project_id', $id)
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
        return $report->load([
            'user', 'approver', 'works.line.site', 'works.line.estimate', 'works.labours', 'attachments', 'corrects.site', 'corrections.user', ...array_map(fn ($name) => "materials.{$name}", ReportMaterial::ITEM),
            // Who has done a work stands beside it, so here are only the machines.
            'labours' => fn ($rows) => $rows->whereNull('report_work_id'),
        ]);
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
        $isApproved = $report->status === 'approved';
        $before = $isApproved ? null : Progress::volumes($report->project_id, $lines, except: $report->corrects_id);
        // What went over the estimate has to be agreed to, or it belongs to a line that goes on with this one. What a correction has taken the place of says nothing about that any more.
        $over = $report->isReplaced() ? [] : $report->works->filter(fn (ReportWork $work) => $work->over($isApproved ? null : $before[$work->estimate_line_id] ?? 0)->isPositive())->pluck('estimate_line_id')->all();
        $doers = Doers::in($report);
        $came = Attendance::present($report->project_id, $report->work_date);
        // Whose work it was may have been decided by hand since: then the report asks for nothing any more.
        $unsaid = $open && $isApproved && ! $report->isReplaced() && $user->editsTerms() && collect($doers)->flatten()->contains(fn (object $about) => $about->unsaid !== null);

        $edits = $open && $report->isOpen() && $report->user_id === $user->id;
        $approves = $open && $report->status === 'sent' && $report->canBeApprovedBy($user);
        [$machines, $asksMachines] = [MachineTime::in($report, $approves), $edits && MachineTime::isAsked($report)];

        return view('reports.show', [
            'report' => $report, 'project' => $report->project, 'version' => self::version($report), 'edits' => $edits, 'machines' => $machines, 'asksMachines' => $asksMachines, 'elsewhere' => $edits && ! $asksMachines && $machines->isEmpty() ? MachineTime::elsewhere($report) : [],
            'approves' => $approves, 'approvalMark' => self::version($report).($this->tells($user, $report->project) ? self::notedBefore($report) : ''),
            'corrects' => $open && ! $report->isReplaced() && $report->canBeCorrectedBy($user),
            'tells' => $open && ! $report->isReplaced() && $this->tells($user, $report->project), 'noted' => self::noted($report),
            // An approved report is history: it does not compare itself with what came later.
            'before' => $before, 'beyond' => $isApproved ? Unagreed::works($report->project, $over) : null, 'asks' => $user->asksChanges() && $report->project->takesChanges(),
            'following' => Unagreed::following($report->project, $over, $isApproved ? null : $report),
            'onSite' => $isApproved ? null : Reporting::onSite($report, $report->materials->map->ref()->all()),
            'direct' => DirectUse::in($report),
            'came' => $came, 'isKept' => Attendance::isKept($report->project_id, $report->work_date, $came), 'doers' => $doers,
            'waits' => $unsaid ? array_filter((new Wages([$report->project_id]))->jobs, fn (object $job) => $job->left->isPositive()) : [],
        ]);
    }

    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $sites = $project->sites;
        $buildings = $sites->where('code', '!=', Site::GENERAL);
        $last = DailyReport::where('project_id', $id)->where('user_id', $request->user()->id)->orderByDesc('id')->value('site_id');
        // Whoever has been told that a day is missing comes to write about that day, see Notices::reports().
        $day = $this->word($request, 'gun') === ($missing = Duties::lastWorkday()) ? Carbon::parse($missing) : today();

        return view('reports.form', [
            'project' => $project, 'sites' => $sites, 'people' => Attendance::reported($id, $day),
            'report' => new DailyReport(['site_id' => $last ?? ($buildings->count() === 1 ? $buildings->first()->id : null), 'work_date' => $day]),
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

        return view('reports.form', ['project' => $report->project, 'report' => $report, 'sites' => collect(), 'people' => Attendance::reported($report->project_id, $report->work_date, $report)]);
    }

    public function update(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $again = $this->reporting->saveHead($report, $this->head($request));

        $lost = implode(' ', array_filter([
            $again['works'] ? 'Bu tarixdə razılaşması olmayan usta var, ona görə işi kimin gördüyünü yenidən yazın: '.implode(', ', $again['works']).'.' : null,
            $again['machines']['gone'] ? 'Bu tarixdə ərazidə olmayan texnikanın vaxtı silindi: '.implode('; ', $again['machines']['gone']).'.' : null,
            $again['machines']['anew'] ? 'Bu tarixdə başqa cür hesablanan texnikanın vaxtını yenidən yazın: '.implode('; ', $again['machines']['anew']).'.' : null,
        ]));

        return redirect()->route('reports.show', $id)->with(...$lost !== '' ? ['warning', "Yadda saxlanıldı. {$lost}"] : ['success', 'Yadda saxlanıldı.']);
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
            $known = $report->works()->with('labours')->firstWhere('estimate_line_id', $line->id);
            $before = Progress::volumes($report->project_id, [$line->id], except: $report->corrects_id)[$line->id] ?? BigDecimal::zero();
            $waiting = Progress::waiting($report->project_id, [$line->id], except: $report->id)[$line->id] ?? null;

            return view('reports.line', [...$page,
                'next' => $before->plus($waiting ?? 0)->isLessThan($line->plan()) ? null : Unagreed::following($report->project, [$line->id], $report)[$line->id] ?? null,
                'item' => $line, 'title' => 'Görülən iş', 'other' => 'Başqa iş seç', 'label' => 'Görülən həcm', 'quantity' => $known?->whole(), 'owners' => [],
                'figures' => array_filter([
                    'Smetada' => $line->plan(), 'Əvvəl görülüb' => $before,
                    'Təsdiq gözləyir' => $waiting,
                    'Qalıb' => BigDecimal::max($line->plan()->minus($before), 0),
                ], fn ($figure) => $figure !== null),
                'questions' => Doers::questions($report, $line), 'said' => $known?->labours->pluck('quantity', 'deal_id')->all() ?? [],
            ]);
        }
        $text = $this->word($request, 'q');
        $found = Items::matching($this->works($report)->get()->toBase(), $text);

        return view('items.lines', [...$page,
            'title' => 'Görülən iş', 'intro' => 'İşi tapın və üzərinə basın.', 'empty' => 'Bu binanın smetasında hələ iş yoxdur. Smetanı smeta mühəndisi yükləyir.',
            'items' => $found->take(self::SHOWN), 'total' => $found->count(), 'query' => $text, 'beside' => $found->take(self::SHOWN)->mapWithKeys(fn (EstimateLine $line) => [$line->ref() => qty($line->plan()).' '.$line->unit]),
        ]);
    }

    public function saveWork(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $line = $this->workLine($report, $request->input('movqe'));
        $data = $request->validate(['quantity' => ['required', new Amount], 'rows' => 'nullable|array', 'rows.*' => ['nullable', new Amount(allowZero: true)], 'ticked' => 'nullable|array', 'ticked.*' => 'in:0,1']);
        $quantity = (string) Amount::parse($data['quantity']);
        $this->reporting->putWork($report, $line, $quantity, $data['rows'] ?? [], $data['ticked'] ?? []);

        return $this->toPart(route('reports.show', $id), 'isler')->with('success', "{$line->code()} yazıldı: ".qty($quantity)." {$line->unit}.");
    }

    /** "Texnika": how long each machine has worked, all of them on one page. */
    public function machines(Request $request, int $id)
    {
        $report = $this->editable($request, $id);

        $rows = MachineTime::asked($report);

        return view('reports.machines', ['report' => $report, 'rows' => $rows, 'elsewhere' => $rows->isEmpty() ? MachineTime::elsewhere($report) : []]);
    }

    public function saveMachines(Request $request, int $id)
    {
        $report = $this->editable($request, $id);
        $typed = $request->validate(['rows' => 'nullable|array', 'rows.*' => ['nullable', new Amount(allowZero: true)], 'units' => 'nullable|array', 'units.*' => 'nullable|string|max:20']);
        $this->reporting->putMachines($report, array_map(Amount::parse(...), $typed['rows'] ?? []), $typed['units'] ?? []);

        return $this->toPart(route('reports.show', $id), 'texnika')->with('success', 'Texnikanın vaxtı yazıldı.');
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
        $ref = $this->word($request, 'movqe');
        $onSite = Reporting::onSite($report, $ref ? [$ref] : null);
        $page = $this->picking($request, $report);
        $direct = DirectUse::in($report)->groupBy(fn (DirectUse $use) => $use->item->ref());
        $at = fn (EstimateLine|ExtraMaterial $item, string $owner) => $onSite["{$item->ref()}.{$owner}"] ?? BigDecimal::zero();
        if ($ref) {
            $item = $this->material($request, $report, $ref);
            $known = $report->materials()->ofItem($item)->pluck('quantity', 'owner');
            // Whose material it was is asked only when there is a choice.
            $both = $known->has('customer') || Supply::stockOf($item, $report->project_id)->has('customer');
            $owner = $this->word($request, 'kimin') === 'customer' && $both ? 'customer' : 'company';

            return view('reports.line', [...$page,
                'item' => $item, 'title' => 'İstifadə olunan material', 'other' => 'Başqa material seç', 'label' => 'İstifadə olunan miqdar',
                'quantity' => $known[$owner] ?? null, 'owner' => $owner, 'owners' => $both ? ['company' => 'Şirkətin', 'customer' => 'Sifarişçinin'] : [],
                'figures' => $both ? ['Sahədə, şirkətin' => $at($item, 'company'), 'Sahədə, sifarişçinin' => $at($item, 'customer')] : ['Sahədə' => $at($item, 'company')],
                'direct' => $direct->get($ref, collect()),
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
            'title' => 'İstifadə olunan material', 'intro' => 'Materialı tapın və üzərinə basın. Sahədə olanlar yuxarıdadır.', 'empty' => 'Bu binanın smetasında hələ material yoxdur. Smetanı smeta mühəndisi yükləyir.',
            'items' => $found->take(self::SHOWN), 'total' => $found->count(), 'query' => $text,
            'beside' => $found->take(self::SHOWN)->mapWithKeys(fn ($item) => [$item->ref() => $total($item)->isPositive() ? 'Sahədə: '.qty($total($item)).' '.$item->unit : 'Sahədə yoxdur']),
            'notes' => $direct->map(fn ($uses) => $uses->map->text()),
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
        $added = $this->inBag('fotolar', fn () => $this->reporting->addPhotos($report, $request->user(), $this->small($request, $limit, 'Bir hesabatda')));

        return $this->toPart(route('reports.show', $id), 'fotolar')->with(...$added ? ['success', "{$added} foto əlavə edildi."] : ['warning', 'Bu fotolar artıq hesabatdadır.']);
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
        // Whoever was not asked says nothing about it, and a correction takes over what stands in the old report.
        $told = $request->has('customer_note') && $this->tells($request->user(), $report->project) ? $this->told($request) : [];
        $this->inBag('materiallar', fn () => $this->reporting->approve($report, $request->user(), function () use ($request, $report, $told) {
            if ($request->input('version') !== self::version($this->full($report)).($request->has('customer_note') ? self::notedBefore($report) : '')) {
                throw ValidationException::withMessages(['project' => 'Siz baxandan sonra hesabat dəyişib. Yenidən yoxlayın və təsdiqləyin.']);
            }
        }, $told));
        // The customer does not see the old report any more, and its photos do not go over to the new one by themselves.
        $closed = $report->corrects?->attachments()->where('visible_to_customer', true)->count();

        return redirect()->route('reports.show', $id)->with(array_filter(['success' => 'Hesabat təsdiqləndi.', 'warning' => $closed ? "Köhnə hesabatın {$closed} fotosu sifarişçi üçün bağlandı. Lazımdırsa, onları yeni hesabata əlavə edin." : null]));
    }

    /** Whether this person is asked what the customer reads. As long as the reports are closed to him nobody is. */
    private function tells(User $user, Project $project): bool
    {
        return $project->opens('hesabatlar') && $user->opensCabinet($project);
    }

    /** @return array{visible_to_customer: bool, customer_note: ?string} */
    private function told(Request $request): array
    {
        return ['visible_to_customer' => $request->boolean('visible'), 'customer_note' => $request->validate(['customer_note' => 'nullable|string|max:'.DailyReport::NOTE])['customer_note'] ?? null];
    }

    /** The mark of what stands there for the customer. The rest of an approved report does not change. */
    private static function noted(DailyReport $report): string
    {
        return self::version($report->withoutRelations()->setRawAttributes(Arr::only($report->getAttributes(), ['id', 'visible_to_customer', 'customer_note'])));
    }

    /** Whoever approves a correction finds in his form what stands in the old report, so that is part of what he has seen. */
    private static function notedBefore(DailyReport $report): string
    {
        return $report->corrects ? self::noted($report->corrects) : '';
    }

    /** The tick and the comment of a report that is approved already. */
    public function note(Request $request, int $id, int $line)
    {
        $project = $this->openProject($request, $id);
        abort_unless($request->user()->opensCabinet($project), 403);
        $report = DailyReport::where('project_id', $id)->where('status', 'approved')->findOrFail($line);
        $told = $this->told($request);
        $this->cabinet->note($report, $told, function () use ($request, $report, $told) {
            if ($request->input('version') !== self::noted($report) && ! is_written($report, $told)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bunu dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });

        return $this->toPart(route('reports.show', $line), 'sifarisci')->with('success', $told['visible_to_customer'] ? 'Yadda saxlanıldı. Sifarişçi bu hesabatı görür.' : 'Yadda saxlanıldı. Sifarişçi bu hesabatı görmür.');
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
