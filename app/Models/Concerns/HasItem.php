<?php

namespace App\Models\Concerns;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A row about one position: a line of the estimate or a material outside it, never both. */
trait HasItem
{
    use QuickRows;

    public const ITEM = ['estimateLine.site', 'estimateLine.estimate', 'extraMaterial.site'];

    protected static function bootHasItem(): void
    {
        static::saving(function (self $row) {
            if (($row->estimate_line_id === null) === ($row->extra_material_id === null)) {
                throw new LogicException('Exactly one of estimate_line_id and extra_material_id must be filled.');
            }
        });
    }

    /**
     * What with(self::ITEM) does, for thousands of rows of one project.
     *
     * @param  Project  $project  with its buildings and estimates
     * @param  iterable<self>  $rows
     * @param  array<int, EstimateLine>  $known  by id, what EstimateLine::ofProject() has read already
     */
    public static function loadItems(Project $project, iterable $rows, array $known = []): void
    {
        [$lines, $extras] = [[], []];
        foreach ($rows as $row) {
            [$lines[], $extras[]] = [$row->attributes['estimate_line_id'], $row->attributes['extra_material_id']];
        }
        relate($rows, 'estimateLine', 'estimate_line_id', $known + EstimateLine::ofProject($project, array_diff($lines, array_keys($known)), isLoaded: true));
        relate($rows, 'extraMaterial', 'extra_material_id', array_filter($extras) ? ExtraMaterial::with('site')->whereIntegerInRaw('id', array_unique(array_filter($extras)))->get() : []);
    }

    public function estimateLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    public function extraMaterial(): BelongsTo
    {
        return $this->belongsTo(ExtraMaterial::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function scopeOfItem(Builder $query, EstimateLine|ExtraMaterial $item): void
    {
        $query->where($item instanceof EstimateLine ? 'estimate_line_id' : 'extra_material_id', $item->id);
    }

    public function item(): EstimateLine|ExtraMaterial
    {
        return $this->estimate_line_id !== null ? $this->estimateLine : $this->extraMaterial;
    }

    /** The building always comes from the position, so equal numbers in different buildings cannot mix. */
    public function setItem(EstimateLine|ExtraMaterial $item): static
    {
        $this->site_id = $item->site_id;
        $this->estimate_line_id = $item instanceof EstimateLine ? $item->id : null;
        $this->extra_material_id = $item instanceof ExtraMaterial ? $item->id : null;

        return $this->setRelation($item instanceof EstimateLine ? 'estimateLine' : 'extraMaterial', $item);
    }

    /** "12" for a line of the estimate, "e5" for a material outside it. */
    public function ref(): string
    {
        return $this->estimate_line_id !== null ? (string) $this->estimate_line_id : 'e'.$this->extra_material_id;
    }
}
