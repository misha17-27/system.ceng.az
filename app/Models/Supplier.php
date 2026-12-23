<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    protected $fillable = ['name', 'voen', 'contact', 'phone', 'email', 'address', 'categories', 'payment_days', 'note', 'form_key'];
}
