<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;

class Trip extends Model
{
    protected $guarded = [];

    protected $hidden = ['share_pin'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
            'last_ping_at' => 'datetime',
            'last_lat' => 'float',
            'last_lng' => 'float',
            'low_confidence' => 'boolean',
        ];
    }

    /**
     * Automatically store share_pin as a one-way hash when set.
     */
    protected function sharePin(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                $info = password_get_info($value);

                return ($info['algoName'] ?? 'unknown') !== 'unknown'
                    ? $value
                    : Hash::make($value);
            }
        );
    }

    public function verifySharePin(string $pin): bool
    {
        if (! filled($this->share_pin)) {
            return true;
        }

        $info = password_get_info((string) $this->share_pin);
        if (($info['algoName'] ?? 'unknown') === 'unknown') {
            return hash_equals((string) $this->share_pin, $pin);
        }

        return Hash::check($pin, (string) $this->share_pin);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pings(): HasMany
    {
        return $this->hasMany(TripPing::class);
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }
}
