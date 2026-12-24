<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A list of preparations that the company uses again on other sites. */
class PreparationTemplate extends Model
{
    protected $fillable = ['name', 'works'];

    protected function casts(): array
    {
        return ['works' => 'array'];
    }

    /** @return list<array{area: string, title: string}> in the order of the areas */
    public function rows(): array
    {
        $rows = [];
        foreach (array_keys(Preparation::AREAS) as $area) {
            foreach ($this->works[$area] ?? [] as $title) {
                $rows[] = ['area' => $area, 'title' => $title];
            }
        }

        return $rows;
    }
}
