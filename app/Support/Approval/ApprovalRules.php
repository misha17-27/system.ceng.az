<?php

namespace App\Support\Approval;

use App\Models\ApprovalRule;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/** What the customer wants to agree to before it is bought, and who of the customer may answer. */
class ApprovalRules
{
    /**
     * The sections of the estimates that have material in them, in the order of the estimates.
     *
     * @return Collection<int, object{section: string, lines: int}>
     */
    public static function sections(Project $project): Collection
    {
        return EstimateLine::whereIn('estimate_id', $project->estimates()->reorder()->select('id'))->whereNull('removed_in')->where('kind', '!=', 'work')->whereNotNull('section')->where('section', '!=', '')
            ->toBase()->groupBy('section')->selectRaw('section, count(*) as lines, min(estimate_id) as estimate, min(position) as place')->orderBy('estimate')->orderBy('place')->get();
    }

    /**
     * The sections of the rules in which no material stands any more, perhaps because the estimate calls them otherwise now. Such a rule asks for nothing.
     *
     * @return Collection<int, string>
     */
    public static function lost(Project $project): Collection
    {
        $ruled = $project->approvalRules()->whereNotNull('section')->pluck('section');

        return $ruled->isEmpty() ? $ruled : $ruled->diff(self::sections($project)->pluck('section'))->values();
    }

    /**
     * @param  list<string>  $sections  those that are ticked
     * @param  callable  $unchanged  refuses if someone else has changed the rules in the meantime
     */
    public function save(Project $project, User $user, bool $whole, array $sections, callable $unchanged): void
    {
        $project->exclusively(function () use ($project, $user, $whole, $sections, $unchanged) {
            $unchanged();
            $rules = $project->approvalRules()->get()->reject(fn (ApprovalRule $rule) => $rule->isOfPosition());
            // A section that has left the estimate can stay in the rules: the next version may bring it back.
            $known = self::sections($project)->pluck('section')->concat($rules->pluck('section'))->filter()->all();
            $wanted = array_values(array_intersect(array_unique($sections), $known));
            $gone = $rules->filter(fn (ApprovalRule $rule) => $rule->isWhole() ? ! $whole : ! in_array($rule->section, $wanted, true));
            $new = array_diff($wanted, $rules->pluck('section')->all());
            if ($whole && ! $rules->contains(fn (ApprovalRule $rule) => $rule->isWhole())) {
                $new[] = null;
            }
            $gone->each->delete();
            foreach ($new as $section) {
                ApprovalRule::create(['project_id' => $project->id, 'section' => $section, 'user_id' => $user->id]);
            }
            $said = fn (iterable $names) => collect($names)->map(fn (?string $name) => $name ?? 'bütün layihə')->implode(', ');
            foreach (['əlavə edildi' => $new, 'götürüldü' => $gone->map(fn (ApprovalRule $rule) => $rule->section)->all()] as $done => $names) {
                if ($names) {
                    journal("Sifarişçinin təsdiqi lazım olanlar, {$done}: {$said($names)}", $project);
                }
            }
        });
    }

    /** @return bool false if there is such a rule already */
    public function add(Project $project, User $user, EstimateLine|ExtraMaterial $item): bool
    {
        return $project->exclusively(function () use ($project, $user, $item) {
            $of = $item instanceof EstimateLine ? ['estimate_line_id' => $item->id] : ['extra_material_id' => $item->id];
            if ($project->approvalRules()->where($of)->exists()) {
                return false;
            }
            ApprovalRule::create(['project_id' => $project->id, 'user_id' => $user->id, ...$of]);
            journal("Sifarişçinin təsdiqi lazımdır: {$item->code()} {$item->name}", $project);

            return true;
        });
    }

    public function drop(Project $project, ApprovalRule $rule): void
    {
        $project->exclusively(function () use ($project, $rule) {
            $item = $rule->item();
            if ($rule->delete()) {
                journal("Sifarişçinin təsdiqi artıq tələb olunmur: {$item->code()} {$item->name}", $project);
            }
        });
    }

    /**
     * Who answers for the customer. The others see the project and the questions, and no buttons.
     *
     * @param  Collection<int, User>  $people  of the customer in this project
     * @param  list<int>  $ids  those who are ticked
     */
    public function appoint(Project $project, Collection $people, array $ids): void
    {
        $project->exclusively(function () use ($project, $people, $ids) {
            $now = $project->representatives()->modelKeys();
            foreach ($people as $person) {
                $may = in_array($person->id, $ids, true);
                if ($may !== in_array($person->id, $now, true)) {
                    $project->members()->updateExistingPivot($person->id, ['may_approve' => $may]);
                    journal("{$person->full_name}: ".($may ? 'layihədə material təsdiq edə bilər' : 'layihədə artıq material təsdiq etmir'), $project);
                }
            }
        });
    }
}
