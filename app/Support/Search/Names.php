<?php

namespace App\Support\Search;

use App\Models\Approval;
use App\Models\Change;
use App\Models\Drawing;
use App\Models\Expense;
use App\Models\ExtraMaterial;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\Task;
use App\Models\User;
use App\Support\Text;
use App\Support\Words;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every word of every name that the person may see: of projects, buildings, materials, works, suppliers, masters and people. They are read only when nothing was found
 * with the words as they were said. Thousands of lines of estimates have a few hundred different names.
 */
class Names
{
    /** @var array<string, string> a word without its capitals and dots => as it is written */
    private array $words = [];

    private string $all;

    /** @var ?array<string, string> a word of more than two consonants => how it sounds */
    private ?array $sounds = null;

    /** @param Collection<int, Project> $projects the person's own, by id, with their customers */
    public function __construct(User $user, Collection $projects)
    {
        $ids = $projects->keys()->all();
        $lines = fn (string $column) => DB::table('estimate_lines')->whereNull('removed_in')->whereNotNull($column)
            ->whereIn('estimate_id', fn (Builder $query) => $query->select('id')->from('estimates')->whereIntegerInRaw('project_id', $ids))->distinct()->pluck($column);
        $called = fn (Project $project) => "{$project->title()} {$project->customer->name} {$project->address}";
        $texts = collect([
            $projects->map($called), DB::table('sites')->whereIntegerInRaw('project_id', $ids)->distinct()->pluck('name'), $lines('name'), $lines('spec'), $lines('section'),
            ExtraMaterial::visibleTo($user)->whereIntegerInRaw('project_id', $ids)->distinct()->pluck('name'),
            DB::table('users')->whereIn('id', fn (Builder $query) => $query->select('user_id')->from('project_user')->whereIntegerInRaw('project_id', $ids))->pluck('full_name'),
            ...$user->seesPurchases() ? [DB::table('suppliers')->pluck('name'), DB::table('suppliers')->whereNotNull('categories')->distinct()->pluck('categories')] : [],
            ...$user->seesWorkers() ? [DB::table('performers')->pluck('name'), DB::table('performers')->whereNotNull('speciality')->distinct()->pluck('speciality'), DB::table('machines')->distinct()->pluck('kind')] : [],
            ...$user->seesTenders() ? [$user->visibleProjects(tenders: true)->whereIn('projects.status', array_keys(Project::TENDERS))->with('customer')->get()->toBase()->map($called)] : [],
            ...$user->seesChanges() ? [Change::visibleTo($user)->distinct()->pluck('what')] : [],
            ...$user->seesApprovals() ? [DB::table('approval_options')->whereIn('approval_id', Approval::visibleTo($user)->select('approvals.id'))->selectRaw("name || ' ' || coalesce(brand, '') || ' ' || coalesce(model, '') as called")->distinct()->pluck('called')] : [],
            ...$user->checksDrawings() ? [Drawing::where('kind', '!=', Drawing::VISIT)->whereIn('project_id', $user->visibleProjects(tenders: true)->select('projects.id'))->distinct()->pluck('name')] : [],
            ...$user->seesCash() ? [DB::table('accounts')->pluck('name')] : [],
            ...$user->seesTasks() ? [Task::visibleTo($user)->distinct()->pluck('title')] : [],
            ...$user->seesSchedule() ? [ScheduleTask::visibleTo($user)->distinct()->pluck('title'), ScheduleTask::visibleTo($user)->whereNotNull('executor')->distinct()->pluck('executor')] : [],
            ...$user->seesPreparations() ? [Preparation::visibleTo($user)->distinct()->pluck('title')] : [],
            ...$user->seesMoney() ? [Expense::visibleTo($user)->whereNotNull('payee')->distinct()->pluck('payee'), DB::table('expense_categories')->pluck('name')] : [],
            ...$user->managesUsers() ? [DB::table('users')->pluck('full_name')] : [],
            ...$user->editsProjects() ? [DB::table('customers')->pluck('name')] : [],
        ])->flatten()->unique();
        foreach ($texts as $text) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', (string) $text, flags: PREG_SPLIT_NO_EMPTY) as $word) {
                $this->words[Text::fold($word)] ??= $word;
            }
        }
        $this->all = ' '.implode(' ', array_keys($this->words)).' ';
    }

    /** The word as it stands in a name: "sementin" is "sement", "Əlinin" is "Əli" and not a part of "təməlin". */
    public function form(string $word): ?string
    {
        $forms = [$word, ...Phrase::stems($word)];
        foreach ([' %s ', ' %s', '%s'] as $place) {
            foreach ($forms as $index => $form) {
                // Three letters are somewhere in the middle of almost everything.
                if (($place !== '%s' || $index === 0 || strlen($form) > 4) && Words::has($this->all, sprintf($place, $form))) {
                    return $form;
                }
            }
        }

        return null;
    }

    /** @return ?array{string, string} the name that is one letter away, or two in a long word, and how it is written: speech and hurried fingers miss some */
    public function near(string $word): ?array
    {
        [$best, $least] = [null, PHP_INT_MAX];
        foreach ([strtolower($word), ...array_map(strtolower(...), Phrase::stems($word))] as $form) {
            $most = preg_match('/^[a-z]{4,}$/', $form) ? (strlen($form) < 8 ? 1 : 2) : 0;
            foreach ($most ? $this->words : [] as $name => $written) {
                $name = (string) $name;
                if (abs(strlen($name) - strlen($form)) > $most || preg_match('/^[a-z]{4,}$/', $name) !== 1 || ($far = levenshtein($form, $name)) > $most) {
                    continue;
                }
                // The first letter is heard best.
                $cost = $far * 4 + ($name[0] === $form[0] ? 0 : 3) + abs(strlen($name) - strlen($form));
                [$best, $least] = $cost < $least ? [[$name, $written], $cost] : [$best, $least];
            }
        }

        return $best;
    }

    /** @return ?array{string, string} the name that sounds the same, and how it is written: see Phrase::sound() */
    public function alike(string $word): ?array
    {
        // Many short words sound the same.
        $this->sounds ??= preg_grep('/^a?[b-z]{3,}$/', array_map(fn (int|string $name) => Phrase::sound((string) $name), array_combine(array_keys($this->words), array_keys($this->words))));
        [$best, $least] = [null, PHP_INT_MAX];
        foreach ([strtolower($word), ...array_map(strtolower(...), Phrase::stems($word))] as $form) {
            foreach (array_keys($this->sounds, Phrase::sound($form), true) as $name) {
                $far = levenshtein($form, (string) $name);
                [$best, $least] = $far < $least && $far <= intdiv(strlen($form), 2) ? [[(string) $name, $this->words[$name]], $far] : [$best, $least];
            }
        }

        return $best;
    }
}
