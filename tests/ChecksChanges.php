<?php

namespace Tests;

use App\Models\Change;
use App\Models\Contract;
use App\Models\Project;
use App\Models\User;

/** A signed contract and what is asked to be changed in it, step by step as people take them. Goes with BuildsProject. */
trait ChecksChanges
{
    /** 200 000 until 30.06.2027, a Wednesday: the contract of the examples in step 21. */
    protected function signed(array $more = [], ?Project $project = null): Contract
    {
        $project ??= $this->project;
        $this->switchTo('manager')->post(route('contracts.create', $project->id), $this->contractForm(['amount' => '200000', 'ends_on' => '2027-06-30', 'difference_reason' => 'Razılaşma', ...$more]))->assertSessionHasNoErrors();

        return $project->refresh()->contract()->sole();
    }

    /** What the form is filled in with. */
    protected function changeForm(array $more = []): array
    {
        return ['what' => 'Sifarişçi ikinci mərtəbədə daha 40 m² istəyir', 'asked_by' => 'phone', 'form_key' => $this->key(), ...$more];
    }

    /** Written down on the site, as a rule by the foreman. */
    protected function changeAsked(array $more = [], User|string $who = 'foreman', ?Project $project = null): Change
    {
        $project ??= $this->project;
        $this->switchTo($who)->post(route('changes.create', $project->id), $this->changeForm($more))->assertSessionHasNoErrors()->assertSessionHas('success');

        return Change::where('project_id', $project->id)->orderByDesc('id')->firstOrFail();
    }
}
