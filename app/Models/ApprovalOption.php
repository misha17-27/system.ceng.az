<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One product that the customer may agree to. */
class ApprovalOption extends Model
{
    /** Photos and papers of one product. */
    public const FILES = 10;

    protected $fillable = ['name', 'brand', 'model', 'spec', 'colour', 'size', 'price', 'form_key'];

    protected function casts(): array
    {
        return ['price' => 'decimal:4', 'is_chosen' => 'boolean'];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** @return Collection<int, Attachment> */
    public function photos(): Collection
    {
        return $this->attachments->where('mime', 'image/jpeg')->values();
    }

    /** @return Collection<int, Attachment> */
    public function papers(): Collection
    {
        return $this->attachments->where('mime', '!=', 'image/jpeg')->values();
    }

    /** "Kafel, Marazzi X-200, ağ, 60 × 60 sm": two products of one question may differ only in the colour. */
    public function label(): string
    {
        return implode(', ', array_filter([$this->name, trim("{$this->brand} {$this->model}"), $this->colour, $this->size], filled(...)));
    }

    /** @return array<string, string> what is known of it, by its name on the page */
    public function facts(): array
    {
        return array_filter(['Marka' => $this->brand, 'Model' => $this->model, 'Rəng' => $this->colour, 'Ölçü' => $this->size, 'Texniki göstəricilər' => $this->spec], filled(...));
    }
}
