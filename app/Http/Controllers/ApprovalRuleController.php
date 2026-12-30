<?php

namespace App\Http\Controllers;

use App\Models\ApprovalRule;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Support\Approval\ApprovalRules;
use App\Support\Supply\Items;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** What the customer has to agree to before it is bought, and who of the customer may answer. */
class ApprovalRuleController extends Controller
{
    private const OFFERED = 50;

    /** The two ticks beside each person of the customer: field of the form => right, see Project::representatives() */
    private const TICKS = ['people' => 'may_approve', 'agreed' => 'may_agree'];

    public function __construct(private ApprovalRules $rules) {}

    private static function mark(Project $project): string
    {
        return seen([...$project->approvalRules()->get(['id', 'section'])->toArray(), ...array_values(self::chosen($project))]);
    }

    /** @return array<string, list<int>> who has each of the ticks now, by field of the form */
    private static function chosen(Project $project): array
    {
        return array_map(fn (string $right) => $project->representatives($right)->modelKeys(), self::TICKS);
    }

    /** @return Collection<int, User> who of the customer is in this project */
    private static function customers(Project $project): Collection
    {
        return $project->members()->with('roles')->where('is_active', true)->orderBy('full_name')->get()->filter(fn (User $person) => $person->isOutsider())->values()->toBase();
    }

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        $rules = $project->approvalRules()->with(['estimateLine.site', 'estimateLine.estimate', 'extraMaterial.site'])->get();
        [$positions, $rest] = $rules->partition(fn (ApprovalRule $rule) => $rule->isOfPosition());
        $sections = ApprovalRules::sections($project);

        return view('approvals.rules', [
            'project' => $project, 'edits' => ! $project->isClosed(), 'whole' => $rest->contains(fn (ApprovalRule $rule) => $rule->isWhole()), 'ticked' => $rest->pluck('section')->filter()->all(),
            'sections' => $sections, 'gone' => $rest->pluck('section')->filter()->diff($sections->pluck('section'))->values(), 'positions' => $positions,
            'people' => self::customers($project), 'chosen' => self::chosen($project), 'version' => self::mark($project),
        ]);
    }

    public function update(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $data = $request->validate(['ticked' => 'array', 'ticked.*' => 'required|string|max:200', 'people' => 'array', 'people.*' => 'integer', 'agreed' => 'array', 'agreed.*' => 'integer']);
        $may = [];
        foreach (self::TICKS as $field => $right) {
            $may[$right] = array_map(intval(...), array_values($data[$field] ?? []));
        }
        // Without anybody of the customer in the project the page has nobody to tick.
        $people = $request->boolean('named') ? [self::customers($project), $may] : null;
        $this->rules->save($project, $request->user(), $request->boolean('whole'), array_values($data['ticked'] ?? []), $people, function () use ($request, $project) {
            if ($request->input('version') !== self::mark($project)) {
                throw ValidationException::withMessages(['project' => 'Bu arada başqa əməkdaş siyahını dəyişib. Sizin seçiminiz aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });

        return redirect()->route('approvals.rules', $id)->with('success', 'Saxlanıldı.');
    }

    /** Any line of the estimate, and any material outside of it. For a work it is about everything that is bought for it. */
    public function pick(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        if (($ref = $this->word($request, 'movqe')) !== '') {
            return view('approvals.rule', ['project' => $project, 'item' => Items::find($project, $ref, $request->user(), withWorks: true)]);
        }
        [$site, $text] = [$this->word($request, 'bina'), $this->word($request, 'q')];
        $found = Items::search($project, $site, $text, withExtrasFor: $request->user(), withWorks: true);

        return view('items.lines', [
            'title' => 'Hansı mövqe təsdiq olunmalıdır?', 'intro' => 'Mövqeyi tapın və üzərinə basın. Sırf iş seçsəniz, bu iş üçün alınan bütün materiallar təsdiq tələb edəcək.', 'back' => route('approvals.rules', $id), 'backText' => 'Nə təsdiq olunmalıdır',
            'sites' => $project->sites, 'chosen' => $site, 'query' => $text, 'items' => $found->take(self::OFFERED), 'total' => $found->count(), 'empty' => 'Bu layihənin smetasında hələ mövqe yoxdur.',
            'to' => fn (EstimateLine|ExtraMaterial $item) => "{$request->url()}?movqe={$item->ref()}", 'beside' => $found->take(self::OFFERED)->mapWithKeys(fn (EstimateLine|ExtraMaterial $item) => [$item->ref() => $item instanceof EstimateLine ? qty($item->plan())." {$item->unit}" : $item->unit]),
        ]);
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $new = $this->rules->add($project, $request->user(), Items::find($project, $request->string('movqe')->toString(), $request->user(), withWorks: true));

        return $this->toPart(route('approvals.rules', $id), 'movqeler')->with(...$new ? ['success', 'Əlavə edildi.'] : ['warning', 'Bu mövqe artıq siyahıdadır.']);
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $project = $this->openProject($request, $id);
        // Pressing the button twice is no mistake.
        if ($rule = $project->approvalRules()->find($line)) {
            abort_unless($rule->isOfPosition(), 404);
            $this->rules->drop($project, $rule);
        }

        return $this->toPart(route('approvals.rules', $id), 'movqeler')->with('success', 'Siyahıdan çıxarıldı.');
    }
}
