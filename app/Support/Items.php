<?php

namespace App\Support;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Finds the positions of a project: lines of its estimates and materials outside them. */
class Items
{
    public const REF = 'e?[0-9]{1,15}';

    private static function lines(Project $project): Builder
    {
        return EstimateLine::with(['site', 'estimate'])->whereIn('estimate_id', $project->estimates()->reorder()->select('id'));
    }

    /** Work without material cannot be ordered or stored. */
    public static function find(Project $project, string $ref, User $user): EstimateLine|ExtraMaterial
    {
        abort_unless(preg_match('/^'.self::REF.'$/', $ref) === 1, 404);

        return str_starts_with($ref, 'e')
            ? ExtraMaterial::visibleTo($user)->with('site')->where('project_id', $project->id)->findOrFail((int) substr($ref, 1))
            : self::lines($project)->where('kind', '!=', 'work')->findOrFail((int) $ref);
    }

    /**
     * Any line of the estimate can be reported as done, a material one too: it has a sale price and counts in the percent.
     *
     * @param  array<int>  $siteIds
     */
    public static function works(Project $project, array $siteIds): Builder
    {
        return self::lines($project)->whereIn('site_id', $siteIds)->orderBy('estimate_id')->orderBy('position');
    }

    /** @param array<string> $refs */
    public static function many(Project $project, array $refs): Collection
    {
        [$extras, $lines] = collect($refs)->map(fn (int|string $ref) => (string) $ref)->partition(fn (string $ref) => str_starts_with($ref, 'e'));

        return self::lines($project)->whereIn('id', $lines->all())->orderBy('estimate_id')->orderBy('position')->get()->toBase()
            ->concat(ExtraMaterial::with('site')->where('project_id', $project->id)->whereIn('id', $extras->map(fn (string $ref) => (int) substr($ref, 1))->all())->orderBy('id')->get());
    }

    /** @param ?User $withExtrasFor also the materials outside the estimate, those that this person may know of */
    public static function search(Project $project, string $site, string $text, ?User $withExtrasFor = null): Collection
    {
        $inSite = fn (Builder $query) => $query->whereHas('site', fn (Builder $query) => $query->where('code', $site));
        $found = self::lines($project)->where('kind', '!=', 'work')->when($site !== '', $inSite)->orderBy('estimate_id')->orderBy('position')->get()->toBase();
        if ($withExtrasFor) {
            $found = $found->concat(ExtraMaterial::visibleTo($withExtrasFor)->with('site')->where('project_id', $project->id)->when($site !== '', $inSite)->orderBy('id')->get());
        }

        return self::matching($found, $text);
    }

    public static function matching(Collection $items, string $text): Collection
    {
        foreach (array_filter(explode(' ', Text::fold($text))) as $word) {
            $items = $items->filter(fn (EstimateLine|ExtraMaterial $item) => str_contains(Text::fold("{$item->code()} {$item->name} {$item->hint()}"), $word));
        }

        return $items->values();
    }
}
