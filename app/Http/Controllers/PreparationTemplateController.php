<?php

namespace App\Http\Controllers;

use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Support\Mobilization\Preparations;
use App\Support\Text;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Ready lists of preparations. They belong to the company and not to a project. */
class PreparationTemplateController extends Controller
{
    public function __construct(private Preparations $preparations) {}

    public function index()
    {
        return view('preparations.templates', ['templates' => PreparationTemplate::orderBy('name')->get()]);
    }

    public function create()
    {
        return $this->form(new PreparationTemplate(['works' => []]));
    }

    public function edit(int $id)
    {
        return $this->form(PreparationTemplate::findOrFail($id));
    }

    private function form(PreparationTemplate $template)
    {
        return view('preparations.template', ['template' => $template, 'version' => self::version($template)]);
    }

    /** @return array{string, array<string, list<string>>} the name, and the works by area: every line of a box is one work */
    private function validated(Request $request): array
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'rows' => 'required|array', 'rows.*' => 'nullable|string|max:30000'], ['name.required' => 'Siyahıya ad verin.']);
        $works = [];
        foreach (array_keys(Preparation::AREAS) as $area) {
            $titles = collect(preg_split('/\R/u', $data['rows'][$area] ?? ''))->map(fn (string $title) => Text::clean($title))->filter()->unique(Text::plain(...))->values();
            if ($long = $titles->first(fn (string $title) => mb_strlen($title) > 200)) {
                throw ValidationException::withMessages(["rows.{$area}" => 'Bu sətir çox uzundur, ən çox 200 hərf olmalıdır: “'.mb_substr($long, 0, 60).'…”']);
            }
            if ($titles->isNotEmpty()) {
                $works[$area] = $titles->all();
            }
        }
        if ($works === []) {
            throw ValidationException::withMessages(['rows.'.array_key_first(Preparation::AREAS) => 'Heç olmasa bir iş yazın.']);
        }

        return [Text::clean($data['name']), $works];
    }

    public function store(Request $request)
    {
        $this->preparations->saveTemplate(new PreparationTemplate, ...$this->validated($request));

        return redirect()->route('preparations.templates')->with('success', 'Hazır siyahı saxlanıldı.');
    }

    public function update(Request $request, int $id)
    {
        $template = PreparationTemplate::findOrFail($id);
        [$name, $works] = $this->validated($request);
        $this->preparations->saveTemplate($template, $name, $works, fn () => $this->guardVersion($request, $template, ['name' => $name, 'works' => $works]));

        return redirect()->route('preparations.templates')->with('success', 'Hazır siyahı saxlanıldı.');
    }

    public function destroy(Request $request, int $id)
    {
        try {
            $template = PreparationTemplate::findOrFail($id);
            $this->preparations->dropTemplate($template, function () use ($request, $template) {
                if ($request->input('version') !== self::version($template)) {
                    throw ValidationException::withMessages(['project' => 'Siz baxarkən başqa əməkdaş bu siyahını dəyişib. Heç nə silinmədi: yoxlayın və yenidən silin.']);
                }
            });
        } catch (ModelNotFoundException) {
            // A second press finds nothing, and that is just what was asked for.
        }

        return redirect()->route('preparations.templates')->with('success', 'Hazır siyahı silindi. Layihələrdəki işlər qalır.');
    }
}
