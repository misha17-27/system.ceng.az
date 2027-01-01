<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The instruction of a role. One text serves the site and the paper: docs/tehvil/menbe holds it with its pictures, docs/tehvil/telimat the PDF printed from it.
 * Whoever changes the name of a button changes it there too and prints the PDF again: GuideTest looks for every button by its name.
 */
class Guide
{
    /** @return Collection<int, Role> one person may do the work of several roles */
    public static function own(User $user): Collection
    {
        return collect(Role::cases())->filter(fn (Role $role) => $user->hasRole($role))->values();
    }

    /** @return Collection<int, Role> whoever gives out accounts hands out the instructions with them */
    public static function others(User $user): Collection
    {
        return $user->managesUsers() ? collect(Role::cases())->reject(fn (Role $role) => $user->hasRole($role))->values() : collect();
    }

    public static function pdf(Role $role): string
    {
        return base_path("docs/tehvil/telimat/{$role->guide()}.pdf");
    }

    public static function picture(Role $role, int $number): string
    {
        return base_path("docs/tehvil/menbe/sekil/{$role->guide()}-{$number}.png");
    }

    /** @return object{tasks: array<string, string>, text: HtmlString} the tasks by their place on the page, and the whole text */
    public static function read(Role $role): object
    {
        $text = Str::between(File::get(base_path("docs/tehvil/menbe/{$role->guide()}.html")), '</h1>', '</html>');
        // On paper some lines are filled in by hand: who the person is, and at the end whom to call. The page knows both.
        $text = preg_split('~<section class="task plain">\s*<h2>Kömək lazımdırsa</h2>~u', $text)[0];
        $text = preg_replace('~<div class="fill">.*?</div>~s', '', $text);
        $text = preg_replace_callback('~<img src="sekil/[a-z-]+-(\d+)\.png" (alt="[^"]*")>~', function (array $found) use ($role): string {
            $file = self::picture($role, (int) $found[1]);
            $url = e(route('guide.picture', [$role->guide(), $found[1], 'v' => filemtime($file)]));
            // A picture of a known size keeps its place until it has come. Without that a link to a task further down would miss it.
            [$width, $height] = getimagesize($file);

            return "<a href=\"{$url}\"><img src=\"{$url}\" {$found[2]} width=\"{$width}\" height=\"{$height}\" loading=\"lazy\"></a>";
        }, $text);
        $tasks = [];
        $text = preg_replace_callback('~<h2>(.*?)</h2>~', function (array $found) use (&$tasks): string {
            $place = 'is'.(count($tasks) + 1);
            $tasks[$place] = html_entity_decode(strip_tags($found[1]));

            return "<h2 id=\"{$place}\">{$found[1]}</h2>";
        }, $text);

        return (object) ['tasks' => $tasks, 'text' => new HtmlString($text)];
    }

    /** @return Collection<int, User> whom this person calls: staff whoever gives out accounts, a customer whom the cabinet names, see Project::contact() */
    public static function helpers(User $user): Collection
    {
        if ($user->isOutsider()) {
            return $user->visibleProjects()->with(['contract.manager', 'members.roles'])->get()->map->contact()->filter()->unique('id')->values();
        }
        $people = fn (Role $role): Collection => User::where('is_active', true)->whereKeyNot($user->id)->with('roles')->orderBy('full_name')
            ->whereHas('roles', fn (Builder $query) => $query->where('role', $role->value))->get();

        return $people(Role::Admin)->whenEmpty(fn () => $people(Role::Director));
    }
}
