<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesPhotos;
use App\Models\Project;
use App\Models\SiteVisit;
use App\Support\Drawing\DrawingCheck;
use App\Support\Mobilization\Visits;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** A visit to the site before the work: what it looks like, what is in the way and what was found besides. */
class VisitController extends Controller
{
    use TakesPhotos;

    public function __construct(private Visits $visits) {}

    private function find(Request $request, int $id): SiteVisit
    {
        return SiteVisit::with(['project', 'user', 'drawing', 'attachments'])->whereIn('project_id', $request->user()->visibleProjects(tenders: true)->select('projects.id'))->findOrFail($id);
    }

    private function editable(Request $request, int $id): SiteVisit
    {
        $visit = $this->find($request, $id);
        $this->mustBeInWork($visit->project);

        return $visit;
    }

    public function show(Request $request, int $id)
    {
        $visit = $this->find($request, $id);
        // What was found is a matter of the estimate, and not everybody who sees the visit works with that.
        $checks = $request->user()->checksDrawings();

        return view('visits.show', [
            'visit' => $visit, 'project' => $visit->project, 'edits' => $request->user()->editsPreparations() && $visit->project->isInWork(),
            'checks' => $checks, 'notes' => $checks && $visit->project->isInWork(),
            'lines' => $checks ? $visit->drawing->lines()->with('site')->get() : collect(), 'results' => $checks ? (new DrawingCheck($visit->project))->byLine() : [],
        ]);
    }

    public function create(Request $request, int $id)
    {
        return $this->form($this->mustBeInWork($this->project($request, $id, tenders: true)), new SiteVisit);
    }

    public function edit(Request $request, int $id)
    {
        $visit = $this->editable($request, $id);

        return $this->form($visit->project, $visit);
    }

    private function form(Project $project, SiteVisit $visit)
    {
        return view('visits.form', ['project' => $project, 'visit' => $visit, 'version' => self::version($visit->withoutRelations())]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'dated_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'participants' => 'required|string|max:500',
            'state' => 'required|string|max:3000', 'access_limits' => 'nullable|string|max:3000', 'measurements' => 'nullable|string|max:3000',
        ], [
            'dated_on.required' => 'Baxış nə vaxt olub? Tarixi yazın.', 'dated_on.before_or_equal' => 'Bu tarix hələ gəlməyib. Baxış olan günü yazın.',
            'participants.required' => 'Baxışda kimlər olub? Yazın.', 'state.required' => 'Obyekt indi nə vəziyyətdədir? Yazın.',
        ]);

        return ['access_limits' => null, 'measurements' => null, ...$data];
    }

    public function store(Request $request, int $id)
    {
        $project = $this->mustBeInWork($this->project($request, $id, tenders: true));
        $visit = $this->visits->write($project, $request->user(), [...$this->validated($request), ...$request->validate(['form_key' => 'required|uuid'])]);

        return redirect()->route('visits.show', $visit->id)->with(...$visit->wasRecentlyCreated ? ['success', 'Baxış yazıldı. İndi fotoları və aşkar edilən əlavə işləri yazın.'] : ['warning', 'Bu baxış artıq yazılıb, təkrar yazılmadı.']);
    }

    public function update(Request $request, int $id)
    {
        $visit = $this->editable($request, $id);
        $data = $this->validated($request);
        $this->visits->correct($visit, $data, fn () => $this->guardVersion($request, $visit->withoutRelations(), $data));

        return redirect()->route('visits.show', $id)->with('success', 'Baxış saxlanıldı.');
    }

    public function photos(Request $request, int $id)
    {
        $visit = $this->editable($request, $id);
        $added = $this->inBag('fotolar', fn () => $this->visits->addPhotos($visit, $request->user(), $this->small($request, SiteVisit::PHOTOS, 'Bir baxışda')));

        return $this->toPart(route('visits.show', $id), 'fotolar')->with(...$added ? ['success', "{$added} foto əlavə edildi."] : ['warning', 'Bu fotolar artıq əlavə edilib.']);
    }

    public function removePhoto(Request $request, int $id, int $line)
    {
        $visit = $this->editable($request, $id);
        // A second press finds nothing, and that is just what was asked for.
        if ($photo = $visit->attachments->find($line)) {
            $this->visits->removePhoto($visit, $photo);
        }

        return $this->toPart(route('visits.show', $id), 'fotolar')->with('success', 'Foto silindi.');
    }

    public function destroy(Request $request, int $id)
    {
        if (SiteVisit::whereKey($id)->doesntExist()) {
            return redirect()->route('home')->with('success', 'Baxış silindi.');
        }
        $visit = $this->editable($request, $id);
        try {
            $this->visits->drop($visit, function () use ($request, $visit) {
                if ($request->input('version') !== $visit->mark()) {
                    throw ValidationException::withMessages(['project' => 'Siz baxarkən bu baxış dəyişib və ya ona iş, qərar, foto əlavə edilib. Heç nə silinmədi: baxın və yenidən silin.']);
                }
            });
        } catch (ModelNotFoundException) {
            // The first of two presses has just deleted it.
        }

        return $this->toPart(route('preparations', $visit->project_id), 'baxis')->with('success', 'Baxış silindi.');
    }
}
