<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Models\Project;
use App\Models\SiteVisit;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Control\Tasks;
use App\Support\Mobilization\Preparations;
use App\Support\Notices;
use App\Support\Text;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** What has to be ready on the site before the work begins: who answers for it, by which day, and what shows that it is done. */
class PreparationController extends Controller
{
    use TakesFiles;

    /** Files that can be added at once. */
    private const FILES = 10;

    public function __construct(private Preparations $preparations) {}

    /** The site of a tender is only looked at: it is prepared once there is a contract. */
    public function index(Request $request, int $id)
    {
        $user = $request->user();
        $project = $this->project($request, $id, tenders: true);
        Notices::seen($user, "preparations:{$id}/{$user->id}");
        $works = $project->isTender() ? collect() : Preparation::with('responsible')->where('project_id', $id)->orderBy('planned_on')->orderBy('id')->get()->toBase();
        $order = ['late' => 0, 'new' => 1, 'working' => 1, 'done' => 2, 'skipped' => 3];
        $needed = $works->where('status', '!=', 'skipped');

        return view('preparations.index', [
            'project' => $project, 'works' => $works, 'areas' => $works->sortBy(fn (Preparation $work) => $order[$work->state()])->groupBy('area'),
            'counts' => $works->countBy(fn (Preparation $work) => $work->state()),
            'cost' => $user->seesCosts() ? Preparation::costOf($needed) : null, 'unknown' => $needed->whereNull('cost')->count(),
            'edits' => $user->editsPreparations() && ! $project->isTender() && ! $project->isClosed(),
            'visits' => SiteVisit::with('drawing')->withCount('attachments')->where('project_id', $id)->orderByDesc('dated_on')->orderByDesc('id')->get(),
            'notes' => $user->editsPreparations() && $project->isInWork(),
        ]);
    }

    private function find(Request $request, int $id): Preparation
    {
        return Preparation::visibleTo($request->user())->with(['project', 'responsible', 'finisher', 'attachments'])->findOrFail($id);
    }

    public function show(Request $request, int $id)
    {
        $work = $this->find($request, $id);
        $open = ! $work->project->isClosed();

        return view('preparations.show', [
            'work' => $work, 'project' => $work->project, 'files' => self::FILES,
            'moves' => $open && $work->canBeMovedBy($request->user()), 'edits' => $open && $request->user()->editsPreparations(), 'version' => self::version($work->withoutRelations()),
        ]);
    }

    public function create(Request $request, int $id)
    {
        return $this->form($request, $this->openProject($request, $id), new Preparation);
    }

    public function edit(Request $request, int $id)
    {
        $work = $this->find($request, $id);
        $this->mustBeOpen($work->project);
        if (! $work->isOpen()) {
            return redirect()->route('preparations.show', $id)->with('warning', 'Bu iş artıq bağlanıb. Dəyişmək üçün onu yenidən açın.');
        }

        return $this->form($request, $work->project, $work);
    }

    private function form(Request $request, Project $project, Preparation $work)
    {
        return view('preparations.form', ['project' => $project, 'work' => $work, 'people' => Tasks::people($project, 'seesPreparations'), 'costs' => $request->user()->seesCosts(), 'version' => self::version($work->withoutRelations())]);
    }

    /** Whoever does not see the cost neither writes nor loses it. */
    private function validated(Request $request, Project $project, ?Preparation $work = null): array
    {
        $costs = $request->user()->seesCosts();
        [$day, $passed] = self::lastDay($request, 'planned_on', $work, 'responsible_id');
        $data = $request->validate([
            'area' => ['required', Rule::in(array_keys(Preparation::AREAS))], 'title' => 'required|string|max:200', 'resource' => 'nullable|string|max:300',
            'responsible_id' => $this->person(Tasks::people($project, 'seesPreparations')), 'planned_on' => $day,
            ...$costs ? ['cost' => ['nullable', new Amount(allowZero: true, scale: 2)]] : [],
        ], ['area.required' => 'Hansı sahəyə aiddir? Seçin.', 'title.required' => 'Nə hazır olmalıdır? Yazın.', 'planned_on.required' => 'Hansı tarixə hazır olmalıdır? Yazın.', 'planned_on.after_or_equal' => $passed, ...self::personTexts('responsible_id')]);

        return ['resource' => null, ...$data, 'responsible_id' => (int) $data['responsible_id'], ...$costs ? ['cost' => isset($data['cost']) ? (string) Amount::parse($data['cost'])->toScale(2) : null] : []];
    }

    /** @param Collection<int, User> $people */
    private function person(Collection $people): array
    {
        return ['required', 'integer', Rule::in($people->pluck('id'))];
    }

    private static function personTexts(string $field): array
    {
        return ["{$field}.required" => 'Kim cavab verəcək? Əməkdaşı seçin.', "{$field}.in" => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.'];
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $work = $this->preparations->add($project, $request->user(), [...$this->validated($request, $project), ...$request->validate(['form_key' => 'required|uuid'])]);

        return $this->toPart(route('preparations', $id), Preparation::PARTS[$work->area])->with(...$work->wasRecentlyCreated ? ['success', "Yazıldı: {$work->title}. Məsul şəxs: {$work->responsible->full_name}."] : ['warning', 'Bu iş artıq yazılıb, təkrar yazılmadı.']);
    }

    public function update(Request $request, int $id)
    {
        $work = $this->find($request, $id);
        $this->mustBeOpen($work->project);
        $data = $this->validated($request, $work->project, $work);
        $this->preparations->change($work, $data, fn () => $this->guardVersion($request, $work->withoutRelations(), $data));

        return redirect()->route('preparations.show', $id)->with('success', 'Saxlanıldı.');
    }

    private function movable(Request $request, int $id): Preparation
    {
        $work = $this->find($request, $id);
        abort_unless($work->canBeMovedBy($request->user()), 403);
        $this->mustBeOpen($work->project);

        return $work;
    }

    /** The one who answers for it says that it is begun or ready. */
    public function move(Request $request, int $id)
    {
        $work = $this->movable($request, $id);
        if ($request->validate(['action' => 'required|in:start,done'])['action'] === 'start') {
            $this->preparations->start($work, $request->user());

            return redirect()->route('preparations.show', $id)->with('success', 'İş icradadır.');
        }
        [$rules, $texts] = $this->fileRules($request, self::FILES, 10);
        $data = $request->validate([...$rules, 'files' => 'nullable|array|max:'.self::FILES, 'done_on' => 'required|'.self::DAY.'|before_or_equal:today', 'proof' => 'nullable|string|max:1000|required_without:files'], [
            ...$texts, 'done_on.required' => 'Nə vaxt hazır olub? Tarixi yazın.', 'done_on.before_or_equal' => 'Bu tarix hələ gəlməyib. İşin hazır olduğu günü yazın.',
            'proof.required_without' => 'Hazır olduğunu nə göstərir? Qısa yazın və ya sənəd, foto əlavə edin.',
        ]);
        $proof = $data['proof'] ?? null;

        return redirect()->route('preparations.show', $id)->with(...$this->preparations->finish($work, $request->user(), ['done_on' => $data['done_on'], 'proof' => $proof], $data['files'] ?? [])
            ? ['success', 'İş hazırdır.'] : ['warning', 'Bu iş artıq bağlanıb, yazdığınız saxlanılmadı'.($proof === null ? '' : ": “{$proof}”").(empty($data['files']) ? '' : '. Seçdiyiniz fayllar isə sənədlərin yanındadır.')]);
    }

    public function attach(Request $request, int $id)
    {
        $work = $this->movable($request, $id);
        $files = $this->inBag('fayllar', fn () => $request->validate(...$this->fileRules($request, self::FILES, 10)))['files'];
        $added = $this->preparations->attach($work, $request->user(), $files);

        return $this->toPart(route('preparations.show', $id), 'fayllar')->with(...$added ? ['success', $added === 1 ? 'Fayl əlavə edildi.' : "{$added} fayl əlavə edildi."] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    public function detach(Request $request, int $id, int $line)
    {
        $work = $this->movable($request, $id);
        // Pressing the button twice is no mistake.
        if ($file = $work->attachments->find($line)) {
            $this->preparations->detach($work, $request->user(), $file);
        }

        return $this->toPart(route('preparations.show', $id), 'fayllar')->with('success', 'Fayl silindi.');
    }

    private function planned(Request $request, int $id): Preparation
    {
        $work = $this->find($request, $id);
        $this->mustBeOpen($work->project);

        return $work;
    }

    public function skip(Request $request, int $id)
    {
        $work = $this->planned($request, $id);
        $reason = $this->reason($request, 'lazim-deyil');
        $this->inBag('lazim-deyil', fn () => $this->preparations->skip($work, $reason, fn () => $this->guardAnswer($request, $work)));

        return redirect()->route('preparations.show', $id)->with('success', 'Qeyd edildi: bu iş lazım deyil.');
    }

    public function reopen(Request $request, int $id)
    {
        $work = $this->planned($request, $id);
        $reason = $this->reason($request, 'ac');
        $this->inBag('ac', fn () => $this->preparations->reopen($work, $reason, fn () => $this->guardAnswer($request, $work)));

        return redirect()->route('preparations.show', $id)->with('success', 'İş yenidən açıldı. Plan tarixini yoxlayın.');
    }

    /** First which list, if there are several; then what of it this site needs, who answers for each area and by when. */
    public function pick(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $templates = PreparationTemplate::orderBy('name')->get();
        $chosen = $templates->find((int) $this->word($request, 'siyahi')) ?? ($templates->count() === 1 ? $templates->first() : null);
        if (! $chosen) {
            return view('preparations.lists', ['project' => $project, 'templates' => $templates]);
        }
        $here = self::here($project, $chosen);

        return view('preparations.pick', [
            'project' => $project, 'template' => $chosen, 'several' => $templates->count() > 1, 'people' => Tasks::people($project, 'seesPreparations'), 'version' => self::version($chosen), 'here' => seen($here),
            'rows' => collect($chosen->rows())->map(fn (array $row, int $number) => (object) [...$row, 'here' => in_array($number, $here, true)])->groupBy('area', preserveKeys: true),
            'day' => $project->starts_on?->isFuture() ? $project->starts_on->format('Y-m-d') : '',
        ]);
    }

    /** @return list<int> which works of this list the project has already */
    private static function here(Project $project, PreparationTemplate $template): array
    {
        $same = fn (string $area, string $title) => "{$area}|".Text::plain($title);
        $works = Preparation::where('project_id', $project->id)->get(['area', 'title'])->map(fn (Preparation $work) => $same($work->area, $work->title))->flip();

        return array_keys(array_filter($template->rows(), fn (array $row) => $works->has($same($row['area'], $row['title']))));
    }

    public function take(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = $request->validate(['siyahi' => 'required|integer', 'form_key' => 'required|uuid', 'version' => 'required|string', 'here' => 'required|string', 'ticked' => 'required|array', 'ticked.*' => 'required|integer'], ['ticked.required' => 'Lazım olan işləri qeyd edin.']);
        $template = PreparationTemplate::find((int) $data['siyahi']);
        if (! $template || $data['version'] !== self::version($template)) {
            throw new HttpResponseException(redirect()->route('preparations.pick', $id)->with('warning', 'Siz seçərkən bu siyahı dəyişib və ya silinib. Yenidən seçin.'));
        }
        $rows = array_intersect_key($template->rows(), array_flip(array_map(intval(...), $data['ticked'])));
        if ($rows === []) {
            throw ValidationException::withMessages(['ticked' => 'Lazım olan işləri qeyd edin.']);
        }
        $rules = $texts = [];
        $person = $this->person(Tasks::people($project, 'seesPreparations'));
        foreach (array_unique(array_column($rows, 'area')) as $area) {
            [$day, $passed] = self::lastDay($request, "lines.{$area}.planned_on");
            $rules += ["lines.{$area}.responsible_id" => $person, "lines.{$area}.planned_on" => $day];
            $texts += [...self::personTexts("lines.{$area}.responsible_id"), "lines.{$area}.planned_on.required" => 'Hansı tarixə hazır olmalıdır? Yazın.', "lines.{$area}.planned_on.after_or_equal" => $passed];
        }
        $areas = $request->validate($rules, $texts)['lines'];
        $works = array_values(array_map(fn (array $row) => [...$row, 'responsible_id' => (int) $areas[$row['area']]['responsible_id'], 'planned_on' => $areas[$row['area']]['planned_on']], $rows));
        $new = $this->preparations->take($project, $request->user(), $template, $works, $data['form_key'], function () use ($request, $project, $template, $data) {
            if ($data['here'] !== seen(self::here($project, $template))) {
                // The people and the days stay as they were chosen; what is there already is not ticked any more.
                throw new HttpResponseException(redirect()->route('preparations.pick', [$project->id, 'siyahi' => $template->id])->withInput($request->only('lines'))->with('warning', 'Siz seçərkən bu layihəyə iş əlavə edilib. Siyahıda artıq olan işlərin işarəsi götürülüb: yoxlayın və yenidən basın.'));
            }
        });

        return redirect()->route('preparations', $id)->with(...$new ? ['success', "{$new} iş siyahıya əlavə edildi. Hər işi açıb məsul şəxsi və tarixi dəyişmək olar."] : ['warning', 'Bu işlər artıq əlavə edilib, təkrar yazılmadı.']);
    }

    /** The list of this project under a name, for the next ones. */
    public function keep(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        $this->inBag('saxla', function () use ($request, $project) {
            $name = $request->validate(['name' => 'required|string|max:100'], ['name.required' => 'Siyahıya ad verin.'])['name'];
            if (! $works = Preparations::listOf($project)) {
                throw ValidationException::withMessages(['name' => 'Bu layihədə saxlamağa hazırlıq işi yoxdur.']);
            }
            $this->preparations->saveTemplate(new PreparationTemplate, Text::clean($name), $works);
        });

        return $this->toPart(route('preparations', $id), 'saxla')->with('success', 'Hazır siyahı saxlanıldı. Onu başqa layihədə götürmək olar.');
    }
}
