<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    public const SECTORS = ['private' => 'Özəl', 'state' => 'Dövlət'];

    protected $fillable = ['name', 'sector', 'voen', 'contact', 'phone', 'email', 'address', 'form_key'];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }
}
