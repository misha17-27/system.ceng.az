<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the customer has to agree to before it is bought: a section of the estimate, one position, or, with nothing filled, the whole project. */
class ApprovalRule extends Model
{
    protected $fillable = ['project_id', 'section', 'estimate_line_id', 'extra_material_id', 'user_id'];

    public function estimateLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    public function extraMaterial(): BelongsTo
    {
        return $this->belongsTo(ExtraMaterial::class);
    }

    public function isWhole(): bool
    {
        return $this->section === null && $this->isOfPosition() === false;
    }

    public function isOfPosition(): bool
    {
        return $this->estimate_line_id !== null || $this->extra_material_id !== null;
    }

    public function item(): EstimateLine|ExtraMaterial
    {
        return $this->estimate_line_id !== null ? $this->estimateLine : $this->extraMaterial;
    }
}
