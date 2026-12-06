<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class NewsIncident extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
            'severity' => 'integer',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public const CATEGORIES = [
        'mugging',
        'harassment',
        'road_accident',
        'traffic_block',
        'waterlogging',
        'fire',
        'protest',
        'other',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        });
    }

    public static function categoryLabel(?string $category): string
    {
        return match ($category) {
            'mugging' => __('Mugging / Snatching'),
            'harassment' => __('Harassment'),
            'road_accident' => __('Road Accident'),
            'traffic_block' => __('Traffic Blockade'),
            'waterlogging' => __('Waterlogging'),
            'fire' => __('Fire Hazard'),
            'protest' => __('Protest / Unrest'),
            default => __('Safety Advisory'),
        };
    }
}
