<?php

namespace App\Http\Controllers\Concerns;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Support\Supply\Items;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Choosing a material, one question per screen: find it in the estimate, or describe a new one.
 * A new one is always asked about: is it an extra part of something that is in the estimate?
 */
trait PicksItems
{
    private const SHOWN = 50;

    /**
     * What is in "keep" goes from screen to screen in the address, and what is in "preset" stands in the boxes already.
     *
     * @param  array{title: string, back: string, backText: string, fields: string, also?: array<int>, keep?: array<string, string>, preset?: array<string, mixed>}  $page
     */
    protected function pick(Request $request, Project $project, array $page)
    {
        $page += ['project' => $project, 'url' => $request->url(), 'keep' => [], 'preset' => []];
        // What was looked for in vain is the name of the new material.
        if (($name = $this->word($request, 'ad')) !== '') {
            $page['keep']['ad'] = $name;
            $page['preset'] += ['name' => $name];
        }
        $extra = $this->word($request, 'elave') !== '';
        $parent = $this->word($request, 'esas');
        if ($ref = $this->word($request, 'movqe')) {
            return view('items.form', [...$page, 'item' => Items::find($project, $ref, $request->user()), 'parent' => null]);
        }
        if ($extra && $parent === '') {
            return view('items.question', $page);
        }
        if ($extra && $parent !== 'sec') {
            return view('items.form', [...$page, 'item' => null, 'parent' => $parent === 'yox' ? null : $this->parent($request, $project, $parent), 'sites' => $project->sites]);
        }
        [$site, $text] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $found = Items::search($project, $site, $text, withExtrasFor: $extra ? null : $request->user(), also: $extra ? [] : $page['also'] ?? []);

        return view('items.pick', [...$page, 'items' => $found->take(self::SHOWN), 'total' => $found->count(), 'sites' => $project->sites, 'chosen' => $site, 'query' => $text, 'forParent' => $extra]);
    }

    private function parent(Request $request, Project $project, string $ref): EstimateLine
    {
        $line = Items::find($project, $ref, $request->user());
        abort_unless($line instanceof EstimateLine, 404);

        return $line;
    }

    /**
     * Checks the whole form in one go, so that every mistake shows at once.
     *
     * @param  array|Closure(EstimateLine|ExtraMaterial|null): array  $rules  if they depend on what was chosen. Null: a new material
     * @return array{EstimateLine|ExtraMaterial|array, array} the chosen position, or the description
     *                                                        of a new material that is not saved yet; then the other fields
     */
    protected function chosen(Request $request, Project $project, array|Closure $rules, array $texts = []): array
    {
        $item = $request->filled('movqe') ? Items::find($project, $request->string('movqe')->toString(), $request->user()) : null;
        $rules = $rules instanceof Closure ? $rules($item) : $rules;
        if ($item) {
            return [$item, $request->validate($rules, $texts)];
        }
        $about = [
            'esas' => 'required|string|max:16',
            'name' => 'required|string|max:300', 'unit' => 'required|string|max:20',
            'site_id' => ['required', 'integer', Rule::exists('sites', 'id')->where('project_id', $project->id)],
            'extra_reason' => 'required|string|max:300',
        ];
        $data = $request->validate([...$about, ...$rules], ['esas.required' => 'Bu əlavə detaldır? Cavab verin.', ...$texts]);

        return [[
            'name' => $data['name'], 'unit' => $data['unit'], 'reason' => $data['extra_reason'], 'site_id' => (int) $data['site_id'],
            'parent_line_id' => $data['esas'] === 'yox' ? null : $this->parent($request, $project, $data['esas'])->id,
        ], array_diff_key($data, $about)];
    }
}
