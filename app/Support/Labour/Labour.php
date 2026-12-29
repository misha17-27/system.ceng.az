<?php

namespace App\Support\Labour;

use App\Models\Project;
use Illuminate\Support\Arr;
use Ramsey\Uuid\Uuid;

/** What all operations about masters, crews and contractors have in common. */
class Labour
{
    /** Whatever is written about them in a project is written through here. Neither the schedule nor the stock nor the purchases follow from it, so their warnings are not counted again. */
    public static function change(Project $project, callable $work): mixed
    {
        return $project->exclusively($work, warns: false);
    }

    /** Somebody who goes back to a form and writes the next man in it means another one. The same form sent twice is one. */
    public static function key(array $data): string
    {
        return Uuid::uuid5($data['form_key'], json_encode(Arr::except($data, 'form_key')))->toString();
    }
}
