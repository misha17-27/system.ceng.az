<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Drawing;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Drawings;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The documents that the estimate is checked against: files with their versions. */
class DrawingController extends Controller
{
    use TakesFiles;

    /** Files that can be added at once. */
    private const FILES = 10;

    public function __construct(private Drawings $drawings) {}

    /** Drawings are large files. The server may have been told to take less, see start.bat. */
    private static function megabytes(): int
    {
        return min(50, intdiv((int) UploadedFile::getMaxFilesize(), 1024 * 1024));
    }

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id, tenders: true);

        return view('drawings.index', [
            'project' => $project, 'files' => self::FILES, 'megabytes' => self::megabytes(), 'edits' => $project->isInWork(),
            'drawings' => $this->paged(Drawing::present($project)->load(['user', 'attachments'])->loadCount('lines')->toBase()),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $project = $this->mustBeInWork($this->project($request, $id, tenders: true));
        [$rules, $texts] = $this->fileRules($request, self::FILES, self::megabytes());
        $data = $request->validate([...$rules, 'kind' => ['required', Rule::in(array_keys(Drawing::KINDS))], 'dated_on' => 'nullable|'.self::DAY, 'form_key' => 'required|uuid'], $texts);
        $added = $this->drawings->add($project, $data['files'], $request->user(), ['dated_on' => null, ...$request->only(['kind', 'dated_on', 'form_key'])]);
        if (! $added->contains->wasRecentlyCreated) {
            return redirect()->route('drawings', $id)->with('warning', 'Bu fayllar artıq yüklənib, təkrar yazılmadı.');
        }

        // The next thing to do with one document is to write down what is in it.
        return $added->count() === 1
            ? redirect()->route('drawings.show', $added[0]->id)->with('success', 'Sənəd yükləndi. İndi oradakı həcmləri yazın.')
            : redirect()->route('drawings', $id)->with('success', "{$added->count()} sənəd yükləndi. Hər birini açın və oradakı həcmləri yazın.");
    }

    private function find(Request $request, int $id): Drawing
    {
        return Drawing::with(['project', 'user', 'checker', 'attachments'])->where('kind', '!=', Drawing::VISIT)->whereIn('project_id', $request->user()->visibleProjects(tenders: true)->select('projects.id'))->findOrFail($id);
    }

    /** A former version is only looked at. */
    private function editable(Request $request, int $id): Drawing
    {
        $drawing = $this->find($request, $id);
        $this->mustBeInWork($drawing->project);

        return $this->mustBeLast($drawing);
    }

    public function show(Request $request, int $id)
    {
        $drawing = $this->find($request, $id);
        $versions = $drawing->versions();
        $last = $versions->first();
        // Only the last version is compared. A former one shows what was in it.
        $results = $last->is($drawing) ? (new DrawingCheck($drawing->project))->byLine() : [];

        return view('drawings.show', [
            'drawing' => $drawing, 'project' => $drawing->project, 'versions' => $versions, 'last' => $last, 'results' => $results,
            'edits' => $last->is($drawing) && $drawing->project->isInWork(),
            'lines' => $drawing->lines()->with(['site', 'estimateLine.site'])->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString(), 'count' => $drawing->lines()->count(),
        ]);
    }

    public function edit(Request $request, int $id)
    {
        $drawing = $this->editable($request, $id);

        return view('drawings.edit', ['drawing' => $drawing, 'project' => $drawing->project, 'version' => self::version($drawing->withoutRelations())]);
    }

    public function update(Request $request, int $id)
    {
        $drawing = $this->editable($request, $id);
        $data = ['dated_on' => null, 'note' => null, ...$request->validate([
            'name' => ['required', 'string', 'max:200'], 'kind' => ['required', Rule::in(array_keys(Drawing::KINDS))],
            'dated_on' => 'nullable|'.self::DAY, 'note' => 'nullable|string|max:300',
        ])];
        $this->drawings->describe($drawing, $data, fn () => $this->guardVersion($request, $drawing->withoutRelations(), $data));

        return redirect()->route('drawings.show', $id)->with('success', 'Sənəd saxlanıldı.');
    }

    public function read(Request $request, int $id)
    {
        $drawing = $this->editable($request, $id);
        $done = $request->validate(['done' => 'required|in:0,1'])['done'] === '1';
        $this->drawings->read($drawing, $request->user(), $done);

        // A new version begins with the volumes of the former one: what they have become is known when all of them are corrected.
        return redirect()->route('drawings.show', $id)->with('success', $done ? 'Sənəd yoxlanılmış kimi qeyd edildi.'.DrawingCheck::again($drawing->project) : 'Qeyd silindi: sənəd hələ yoxlanılır.');
    }

    public function renew(Request $request, int $id)
    {
        $drawing = $this->editable($request, $id);

        return view('drawings.renew', ['drawing' => $drawing, 'project' => $drawing->project, 'megabytes' => self::megabytes(), 'count' => $drawing->lines()->count()]);
    }

    public function storeVersion(Request $request, int $id)
    {
        $last = $this->find($request, $id);
        $this->mustBeInWork($last->project);
        [$rules, $texts] = $this->fileRules($request, 1, self::megabytes());
        $data = $request->validate([...$rules, 'dated_on' => 'nullable|'.self::DAY, 'note' => 'nullable|string|max:300', 'form_key' => 'required|uuid'], $texts);
        $drawing = $this->drawings->renew($last, $data['files'][0], $request->user(), ['dated_on' => null, 'note' => null, ...$request->only(['dated_on', 'note', 'form_key'])]);

        return redirect()->route('drawings.show', $drawing->id)->with(...$drawing->wasRecentlyCreated
            ? ['success', "Versiya {$drawing->version} yükləndi. Dəyişən həcmləri düzəldin, sonra sənədi yoxlanılmış kimi qeyd edin."]
            : ['warning', 'Bu versiya artıq yüklənib, təkrar yazılmadı.']);
    }

    public function destroy(Request $request, int $id)
    {
        // A second press finds nothing, and that is just what was asked for.
        if (! Drawing::whereKey($id)->exists()) {
            return redirect()->route('home')->with('success', 'Sənəd silindi.');
        }
        $drawing = $this->editable($request, $id);
        $this->drawings->drop($drawing, function () use ($request, $drawing) {
            if ($request->input('version') !== $drawing->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən bu sənəddə həcm yazılıb və ya dəyişib. Heç nə silinmədi: həcmlərə baxın və yenidən silin.']);
            }
        });
        $former = $drawing->version > 1 ? $drawing->versions()->first() : null;

        return ($former ? redirect()->route('drawings.show', $former->id) : redirect()->route('drawings', $drawing->project_id))->with('success', $former ? "Versiya {$drawing->version} silindi. Hazırkı versiya: {$former->version}." : 'Sənəd silindi.');
    }
}
