<?php

namespace App\Models;

use App\Support\Text;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    protected $fillable = ['name', 'voen', 'contact', 'phone', 'email', 'address', 'categories', 'payment_days', 'note', 'form_key'];

    /** Those that have all the words in the name, the tax number or in what they sell; without words all of them. */
    public static function matching(string $text): Builder
    {
        $found = self::orderBy('name')->orderBy('id');
        foreach (array_filter(explode(' ', Text::fold($text))) as $word) {
            $found->whereRaw(...Words::in("name || ' ' || coalesce(voen, '') || ' ' || coalesce(categories, '')", $word, isPart: true));
        }

        return $found;
    }
}
