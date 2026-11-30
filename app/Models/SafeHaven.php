<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SafeHaven extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float', 'last_verified_at' => 'datetime'];
    }
}
