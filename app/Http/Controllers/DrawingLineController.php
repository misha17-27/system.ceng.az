<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksWorks;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Rules\Amount;
use App\Support\Drawing\Drawings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** How much of what stands in a document: written down one after another. */
class DrawingLineController extends Controller
{
    use PicksWorks;

    public function __construct(private Drawings $drawings) {}

    private function drawing(Request $request, int $id): Drawing
    {
        $drawing = Drawing::with('project')->whereIn('project_id', $request->user()->visibleProjects(tenders: true)->select('projects.id'))->findOrFail($id);
        $this->mustBeInWork($drawing->project);

        return $this->mustBeLast($drawing);
    }

    /** First what it is in the estimate, then how much of it the document has. */
    public function create(Request $request, int $id)
    {
        $drawing = $this->drawing($request, $id);
        // Work that was found on the site is not in the estimate: there is nothing to look for.
        if ($drawing->isVisit()) {
            return $this->form($drawing, new DrawingLine, null);
        }
        $back = ['back' => $drawing->url(), 'backText' => $drawing->title()];
        if ($ref = $this->word($request, 'movqe')) {
            return $this->form($drawing, new DrawingLine, $this->workOf($drawing->project, $ref));
        }
        if ($this->word($request, 'yoxdur') !== '') {
            return $this->form($drawing, new DrawingLine, null);
        }

        return $this->pickWork($request, $drawing->project, [...$back, 'title' => 'Həcm əlavə et', 'intro' => 'Cizgidəki iş və ya material smetada hansı mövqedir? Tapın və üzərinə basın.', 'absent' => "{$request->url()}?yoxdur=1"]);
    }

    private function form(Drawing $drawing, DrawingLine $line, ?EstimateLine $work)
    {
        return view('drawings.line', [
            'drawing' => $drawing, 'project' => $drawing->project, 'line' => $line, 'work' => $work, 'version' => self::version($line->withoutRelations()), 'mark' => $line->exists ? $line->mark() : null, 'sites' => $drawing->project->sites,
            // Lines are written down one after another, mostly from the same sheet and for the same building.
            'last' => $line->exists ? null : $drawing->lines()->reorder()->orderByDesc('position')->first(),
            // A specification often repeats what stands in the drawing.
            'known' => $work ? DrawingLine::with('drawing')->whereIntegerInRaw('drawing_id', Drawing::present($drawing->project)->modelKeys())->where('estimate_line_id', $work->id)->where('is_part', false)->whereKeyNot($line->id)->orderBy('id')->get() : collect(),
        ]);
    }

    /**
     * @param  ?EstimateLine  $work  the line of the estimate that it speaks of: then the name and the building are known
     * @param  bool  $mayBeNone  nobody writes down something new that is nowhere, but a volume can turn out to be zero
     */
    private function validated(Request $request, Drawing $drawing, ?EstimateLine $work, bool $mayBeNone): array
    {
        $data = $request->validate([
            ...$work ? [] : ['name' => 'required|string|max:300', 'site_id' => ['required', 'integer', Rule::exists('sites', 'id')->where('project_id', $drawing->project_id)]],
            'unit' => 'required|string|max:20',
            'quantity' => ['nullable', new Amount(allowZero: $mayBeNone)],
            'place' => 'nullable|string|max:60',
        ], ['site_id.required' => 'Binanı seçin.']);
        $data['quantity'] = isset($data['quantity']) ? (string) Amount::parse($data['quantity']) : null;

        return ['place' => null, ...$data, ...isset($data['site_id']) ? ['site_id' => (int) $data['site_id']] : []];
    }

    public function store(Request $request, int $id)
    {
        $drawing = $this->drawing($request, $id);
        $work = $request->filled('movqe') && ! $drawing->isVisit() ? $this->workOf($drawing->project, $request->input('movqe')) : null;
        $data = [...$this->validated($request, $drawing, $work, mayBeNone: $work !== null), ...$request->validate(['form_key' => 'required|uuid']), 'estimate_line_id' => $work?->id, ...$work ? ['name' => $work->name, 'site_id' => $work->site_id] : []];
        $line = $this->drawings->write($drawing, $data, $request->user());

        return $this->toPart($drawing->url(), 'hecmler')->with(...$line->wasRecentlyCreated ? ['success', "Yazıldı: {$line->name}, {$line->said()}."] : ['warning', $drawing->isVisit() ? 'Bu iş artıq yazılıb, təkrar yazılmadı.' : 'Bu həcm artıq yazılıb, təkrar yazılmadı.']);
    }

    private function line(Drawing $drawing, int $id): DrawingLine
    {
        return $drawing->lines()->with('estimateLine.site')->findOrFail($id)->setRelation('drawing', $drawing);
    }

    public function edit(Request $request, int $id, int $line)
    {
        $drawing = $this->drawing($request, $id);
        $line = $this->line($drawing, $line);

        return $this->form($drawing, $line, $this->workBehind($line));
    }

    /** A part of a work and a line that the estimate has lost keep their own name. */
    private function workBehind(DrawingLine $line): ?EstimateLine
    {
        return $line->is_part ? null : $line->planned();
    }

    public function update(Request $request, int $id, int $line)
    {
        $drawing = $this->drawing($request, $id);
        try {
            $line = $this->line($drawing, $line);
            $data = $this->validated($request, $drawing, $this->workBehind($line), mayBeNone: true);
            $this->drawings->correct($line, $data, $request->user(), fn () => $this->guardVersion($request, $line->withoutRelations(), $data));
        } catch (ModelNotFoundException) {
            return $this->back($drawing)->with('warning', $drawing->isVisit() ? 'Bu iş siz yazarkən silinib.' : 'Bu həcm siz yazarkən silinib.');
        }

        return $this->toPart($drawing->url(), 'hecmler')->with('success', "Saxlanıldı: {$line->name}, {$line->said()}.");
    }

    /** To the lines of this document. It may be gone itself by now, and then to the list where it was. */
    private function back(Drawing $drawing): RedirectResponse
    {
        return match (true) {
            Drawing::whereKey($drawing->id)->exists() => $this->toPart($drawing->url(), 'hecmler'),
            $drawing->isVisit() => $this->toPart(route('preparations', $drawing->project_id), 'baxis'),
            default => redirect()->route('drawings', $drawing->project_id),
        };
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $drawing = $this->drawing($request, $id);
        try {
            $line = $this->line($drawing, $line);
            $this->drawings->erase($line, function () use ($request, $drawing, $line) {
                if ($request->input('version') !== $line->mark()) {
                    // What it is now and what was decided stands in the document itself.
                    throw new HttpResponseException($this->back($drawing)->with('warning', 'Siz baxarkən bu '.($drawing->isVisit() ? 'iş' : 'həcm').' dəyişib və ya onun üzrə qərar yazılıb. Heç nə silinmədi: baxın və yenidən silin.'));
                }
            });
        } catch (ModelNotFoundException) {
            // A second press finds nothing, and that is just what was asked for.
        }

        return $this->back($drawing)->with('success', $drawing->isVisit() ? 'İş silindi.' : 'Həcm silindi.');
    }

    /** It is not that line of the estimate after all. */
    public function part(Request $request, int $id, int $line)
    {
        $drawing = $this->drawing($request, $id);
        $what = $drawing->isVisit() ? 'iş' : 'həcm';
        try {
            $line = $this->line($drawing, $line);
            $this->drawings->unlink($line, function () use ($request, $drawing, $line, $what) {
                if ($request->input('version') !== $line->mark()) {
                    throw new HttpResponseException(redirect()->route('drawings.line.edit', [$drawing->id, $line->id])->with('warning', "Siz baxarkən bu {$what} dəyişib. Heç nə ayrılmadı: baxın və lazımdırsa, yenidən ayırın."));
                }
            });
        } catch (ModelNotFoundException) {
            return $this->back($drawing)->with('warning', "Bu {$what} artıq silinib.");
        }

        return redirect()->route('gaps.show', [$drawing->project_id, "c{$line->root()}"])->with('success', 'Ayrıldı. İndi bu, smetada olmayan '.($drawing->isVisit() ? 'iş' : 'material').' kimi sayılır.');
    }
}
