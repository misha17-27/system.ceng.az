<?php

namespace App\Models;

use App\Support\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Supplier extends Model
{
    protected $fillable = ['name', 'voen', 'contact', 'phone', 'email', 'address', 'categories', 'payment_days', 'note', 'form_key'];

    /** @return Collection<int, self> those that have all the words in the name, the tax number or in what they sell; without words all of them */
    public static function matching(string $text): Collection
    {
        $words = array_filter(explode(' ', Text::fold($text)));

        return self::orderBy('name')->get()->toBase()->filter(fn (self $one) => collect($words)->every(fn (string $word) => str_contains(Text::fold("{$one->name} {$one->voen} {$one->categories}"), $word)))->values();
    }
}
