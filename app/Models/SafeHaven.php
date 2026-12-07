<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SafeHaven extends Model
{
    public const TYPES = ['police', 'hospital', 'pharmacy', 'fire_station', 'transit_hub'];

    protected $fillable = [
        'osm_id',
        'type',
        'name',
        'lat',
        'lng',
        'phone',
        'source',
        'last_verified_at',
    ];

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float', 'last_verified_at' => 'datetime'];
    }
}
