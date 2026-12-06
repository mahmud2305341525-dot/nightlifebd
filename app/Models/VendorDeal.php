<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VendorDeal extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_claims' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function vendorProfile(): BelongsTo
    {
        return $this->belongsTo(VendorProfile::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(VendorDealClaim::class);
    }

    public function scopeActiveNow(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now());
    }

    public function isAvailableForClaim(): bool
    {
        if (! $this->is_active || $this->starts_at->isFuture() || $this->ends_at->isPast()) {
            return false;
        }

        if ($this->max_claims !== null && $this->claims()->count() >= $this->max_claims) {
            return false;
        }

        return true;
    }
}
