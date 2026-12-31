<?php

namespace App\Support\Approval;

use App\Models\ApprovalRule;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** What the customer wants to agree to before it is bought, and who of the customer may answer. */
class ApprovalRules
{
    /** What a representative of the customer may do in a project, see Project::representatives(): what the journal says when the right is given, and when it is taken away. */
    private const RIGHTS = [
        'may_approve' => ['layihədə material təsdiq edə bilər', 'layihədə artıq material təsdiq etmir'],
        'may_agree' => ['layihədə qiymət və müddət dəyişikliyinə razılıq verə bilər', 'layihədə artıq qiymət və müddət dəyişikliyinə razılıq vermir'],
    ];

    /**
     * What a representative answers for, as the card of the customer says it beside a project of theirs. Null: there they only look.
     *
     * @param  Project  $project  with both rights of this person in its pivot
     */
    public static function answersFor(User $person, Project $project): ?string
    {
        $what = $person->is_active && $person->isOutsider() ? array_filter(['materialları' => $project->pivot->may_approve, 'qiymət və müddət dəyişikliyini' => $project->pivot->may_agree]) : [];

        return $what ? implode(', ', array_keys($what)).' təsdiqləyir' : null;
    }

    /**
     * The sections of the estimates that have material in them, in the order of the estimates.
     *
     * @return Collection<int, object{section: string, lines: int}>
     */
    public static function sections(Project $project): Collection
    {
        return EstimateLine::whereIn('estimate_id', $project->estimates()->reorder()->select('id'))->whereNull('removed_in')->where(fn (Builder $query) => $query->where('kind', '!=', 'work')->orWhereIn('id', ExtraMaterial::where('project_id', $project->id)->whereNotNull('parent_line_id')->select('parent_line_id')))->whereNotNull('section')->where('section', '!=', '')
            ->toBase()->groupBy('section')->selectRaw('section, count(*) as lines, min(estimate_id) as estimate, min(position) as place')->orderBy('estimate')->orderBy('place')->get();
    }

    /**
     * The sections of the rules in which the estimate has no material any more, perhaps because it calls them otherwise now. Beside a rule for the whole project that does not matter.
     *
     * @return Collection<int, string>
     */
    public static function lost(Project $project): Collection
    {
        $rules = $project->approvalRules()->get();
        $ruled = $rules->contains(fn (ApprovalRule $rule) => $rule->isWhole()) ? collect() : $rules->pluck('section')->filter()->toBase();

        return $ruled->isEmpty() ? $ruled : $ruled->diff(self::sections($project)->pluck('section'))->values();
    }

    /**
     * Both lists of the page at once: what has to be agreed to, and who of the customer may answer.
     *
     * @param  list<string>  $sections  those that are ticked
     * @param  ?array{Collection<int, User>, array<string, list<int>>}  $people  of the customer in this project, and by right the ids of those who are ticked. Null leaves them as they are
     * @param  callable  $unchanged  refuses if someone else has changed one of the lists in the meantime
     */
    public function save(Project $project, User $user, bool $whole, array $sections, ?array $people, callable $unchanged): void
    {
        $project->exclusively(function () use ($project, $user, $whole, $sections, $people, $unchanged) {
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
            if ($people) {
                $this->appoint($project, ...$people);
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
     * Who answers for the customer about materials, and who about another price and another last day of the contract: that need not be the same person. The others see the project and the questions, and no buttons.
     *
     * @param  Collection<int, User>  $people  of the customer in this project
     * @param  array<string, list<int>>  $ticked  those who are ticked, by right
     */
    private function appoint(Project $project, Collection $people, array $ticked): void
    {
        foreach (self::RIGHTS as $right => $words) {
            $now = $project->representatives($right)->modelKeys();
            foreach ($people as $person) {
                $may = in_array($person->id, $ticked[$right], true);
                if ($may !== in_array($person->id, $now, true)) {
                    $project->members()->updateExistingPivot($person->id, [$right => $may]);
                    journal("{$person->full_name}: {$words[$may ? 0 : 1]}", $project);
                }
            }
        }
    }
}
