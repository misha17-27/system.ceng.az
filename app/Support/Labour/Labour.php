<?php

namespace App\Support\Labour;

use App\Models\Deal;
use App\Models\Project;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** What all operations about masters, crews and contractors have in common. */
class Labour
{
    /** Whatever is written about them in a project is written through here. Neither the schedule nor the stock nor the purchases follow from it, so of all warnings only those about them are counted again. */
    public static function change(Project $project, callable $work): mixed
    {
        return $project->exclusively(function () use ($work) {
            Project::labourChanged();

            return $work();
        }, warns: false);
    }

    /**
     * What is left to do about them has changed, see Undone, but whoever has done that holds another lock: that of the money, or of a card. It is counted again when everything is written, and nobody waits for a project meanwhile.
     *
     * @param  iterable<int>  $projectIds
     */
    public static function recount(iterable $projectIds): void
    {
        DB::afterCommit(function () use ($projectIds) {
            foreach (Project::whereIn('id', $projectIds)->where('status', '!=', 'closed')->whereExists(Deal::selectRaw('1')->whereColumn('deals.project_id', 'projects.id'))->orderBy('id')->get() as $project) {
                rescue(fn () => self::change($project, fn () => null));
            }
        });
    }

    /** Somebody who goes back to a form and writes the next man in it means another one. The same form sent twice is one. */
    public static function key(array $data): string
    {
        return Uuid::uuid5($data['form_key'], json_encode(Arr::except($data, 'form_key')))->toString();
    }
}
