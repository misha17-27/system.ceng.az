<?php

namespace App\Support\Supply;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Estimate\Estimates;
use App\Support\Text;
use App\Support\Words;
use Illuminate\Contracts\Database\Query\Builder as Query;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Finds the positions of a project: lines of its estimates and materials outside them. */
class Items
{
    public const REF = 'e?[0-9]{1,15}';

    /** With those that a newer version of the estimate does not have: orders, stock and reports still speak of them. */
    private static function lines(Project $project): Builder
    {
        return EstimateLine::with(['site', 'estimate'])->whereIn('estimate_id', $project->estimates()->reorder()->select('id'));
    }

    /** @param array<int|string> $also lines to offer even though they are not in the estimate any more */
    private static function present(Project $project, array $also, bool $withRemoved = false): Builder
    {
        return self::lines($project)->when(! $withRemoved, fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('removed_in')->orWhereIn('id', $also)))->orderBy('estimate_id')->orderBy('position');
    }

    /** @return array<int> lines that left the estimate after their material was asked for or received: its invoice can still come */
    public static function leftBehind(Project $project): array
    {
        $done = Estimates::operations(self::lines($project)->whereNotNull('removed_in')->pluck('id')->all());

        return array_keys(array_filter($done, fn (array $names) => array_intersect($names, Estimates::SUPPLIED) !== []));
    }

    /** Work without material cannot be ordered or stored, so it is found only for those who ask for it. */
    public static function find(Project $project, string $ref, User $user, bool $withWorks = false): EstimateLine|ExtraMaterial
    {
        abort_unless(preg_match('/^'.self::REF.'$/', $ref) === 1, 404);

        return str_starts_with($ref, 'e')
            ? ExtraMaterial::visibleTo($user)->with('site')->where('project_id', $project->id)->findOrFail((int) substr($ref, 1))
            : self::lines($project)->when(! $withWorks, fn (Builder $query) => $query->where('kind', '!=', 'work'))->findOrFail((int) $ref);
    }

    /**
     * Any line of the estimate can be reported as done, a material one too: it has a sale price and counts in the percent.
     *
     * @param  array<int>  $siteIds
     * @param  array<int>  $also
     */
    public static function works(Project $project, array $siteIds, array $also = []): Builder
    {
        return self::present($project, $also)->whereIn('site_id', $siteIds);
    }

    /** @param array<string> $refs of what this project has had in its stock */
    public static function many(Project $project, array $refs): Collection
    {
        [$extras, $lines] = collect($refs)->map(fn (int|string $ref) => (string) $ref)->partition(fn (string $ref) => str_starts_with($ref, 'e'));

        return collect(EstimateLine::ofProject($project, $lines))->values()
            ->concat($extras->isEmpty() ? [] : ExtraMaterial::with('site')->where('project_id', $project->id)->whereIntegerInRaw('id', $extras->map(fn (string $ref) => (int) substr($ref, 1))->all())->orderBy('id')->get());
    }

    /** Whatever has been in the store, even if nothing is left of it. */
    public static function moved(Project $project): Collection
    {
        $movement = fn (string $column, string $id) => StockMovement::selectRaw('1')->whereColumn($column, $id);

        return self::lines($project)->whereExists($movement('estimate_line_id', 'estimate_lines.id'))->orderBy('estimate_id')->orderBy('position')->orderBy('id')->get()->toBase()
            ->concat(ExtraMaterial::with('site')->where('project_id', $project->id)->whereExists($movement('extra_material_id', 'extra_materials.id'))->orderBy('id')->get());
    }

    /**
     * @param  ?User  $withExtrasFor  also the materials outside the estimate, those that this person may know of
     * @param  array<int>  $also
     * @param  bool  $withWorks  also the lines that have no material of their own
     * @param  bool  $withRemoved  also all lines that are not in the estimate any more: a change of the contract can bring them back
     */
    public static function search(Project $project, string $site, string $text, ?User $withExtrasFor = null, array $also = [], bool $withWorks = false, bool $withRemoved = false): Collection
    {
        $inSite = fn (Builder $query) => $query->whereHas('site', fn (Builder $query) => $query->where('code', $site));
        $found = self::present($project, $also, $withRemoved)->when(! $withWorks, fn (Builder $query) => $query->where('kind', '!=', 'work'))->when($site !== '', $inSite)->get()->toBase();
        if ($withExtrasFor) {
            $found = $found->concat(ExtraMaterial::visibleTo($withExtrasFor)->with('site')->where('project_id', $project->id)->when($site !== '', $inSite)->orderBy('id')->get());
        }

        return self::matching($found, $text);
    }

    /**
     * Whatever has all these words, in all of these projects at once and found by the database. What the estimates do not have any more is there, too: it may have cost something.
     *
     * @param  list<int>  $projectIds
     * @return array{lines: list<int>, extras: list<int>}
     */
    public static function called(array $projectIds, string $text, User $user): array
    {
        $lines = DB::table('estimate_lines')->join('estimates', 'estimates.id', '=', 'estimate_lines.estimate_id')->join('sites', 'sites.id', '=', 'estimate_lines.site_id')->whereIntegerInRaw('estimates.project_id', $projectIds);
        $extras = ExtraMaterial::visibleTo($user)->whereIntegerInRaw('project_id', $projectIds);
        foreach (array_filter(explode(' ', Text::fold($text))) as $word) {
            $lines->where(fn (Query $query) => self::orCalled($query, $word, isPart: true));
            $extras->where(fn (Query $query) => self::orCalled($query, $word, isExtra: true, isPart: true));
        }

        return ['lines' => $lines->pluck('estimate_lines.id')->all(), 'extras' => $extras->pluck('id')->all()];
    }

    /**
     * Adds, with "or", where a position may have the word: its code, its name, its mark or its section. With $isPart it finds what str_contains() finds in "{$line->code()} {$line->name} {$line->spec} {$line->section}".
     *
     * @param  Query  $query  of lines with their buildings joined, or of materials outside the estimate
     */
    public static function orCalled(Query $query, string $word, bool $isExtra = false, bool $isPart = false): Query
    {
        if ($isExtra) {
            return $query->orWhereRaw(...Words::in("((select code from sites where sites.id = extra_materials.site_id) || '-ƏM' || extra_materials.id || ' ' || name)", $word, $isPart));
        }
        // As EstimateLine::codeOf() shows it: 14 in the building B01 is B01-014. The zeros matter only if a number is looked for.
        $shown = preg_match('/\d/', $word) ? "case when length(seq) < 3 and ltrim(seq, '0123456789') = '' then substr('00' || seq, length(seq)) else seq end" : 'seq';

        return $query->orWhereRaw(...Words::in("(estimate_lines.name || ' ' || coalesce(spec, '') || ' ' || section)", $word, $isPart))->orWhereRaw(...Words::in("(sites.code || '-' || {$shown})", $word, $isPart));
    }

    /**
     * The same material in the other places of the project, by its name and its unit.
     *
     * @return Collection<int, EstimateLine|ExtraMaterial>
     */
    public static function alike(Project $project, EstimateLine|ExtraMaterial $item, User $user): Collection
    {
        $called = fn (EstimateLine|ExtraMaterial $one) => Text::key($one->name, $one->unit);

        return self::search($project, '', '', withExtrasFor: $user)->filter(fn (EstimateLine|ExtraMaterial $other) => $called($other) === $called($item) && $other->ref() !== $item->ref())->values();
    }

    /**
     * Whoever does not find a material in the list describes it as a new one. Under two codes it would be counted twice, bought twice and lie in two places.
     *
     * @param  array{site_id: int, name: string, unit: string}  $new
     */
    public static function mustBeNew(Project $project, User $user, array $new): void
    {
        $line = self::present($project, [])->where('kind', '!=', 'work')->where('site_id', $new['site_id'])->get()
            ->first(fn (EstimateLine $line) => Text::plain($line->unit) === Text::plain($new['unit']) && in_array(Text::key($line->site_id, $new['name']), EstimateLine::calls($line), true));
        if ($line) {
            throw ValidationException::withMessages(['name' => "Smetada belə material var: {$line->code()} ".EstimateLine::marked($line->name, $line->spec).'. Onu siyahıdan seçin. Bu başqa markadırsa, markasını da adında yazın.']);
        }
        $known = ExtraMaterial::visibleTo($user)->standing()->with('site')->where('project_id', $project->id)->where('site_id', $new['site_id'])->get()
            ->first(fn (ExtraMaterial $extra) => Text::key($extra->name, $extra->unit) === Text::key($new['name'], $new['unit']));
        if ($known) {
            throw ValidationException::withMessages(['name' => "Bu material siyahıda artıq var: {$known->code()} {$known->name}, {$known->unit}. Onu siyahıdan seçin."]);
        }
    }

    public static function matching(Collection $items, string $text): Collection
    {
        foreach (array_filter(explode(' ', Text::fold($text))) as $word) {
            $items = $items->filter(fn (EstimateLine|ExtraMaterial $item) => str_contains(Text::fold("{$item->code()} {$item->name} {$item->hint()}"), $word));
        }

        return $items->values();
    }
}
