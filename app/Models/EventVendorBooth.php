<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class EventVendorBooth extends Model
{
    protected $guarded = [];

    public const STATUSES = ['pending', 'approved', 'paid', 'rejected', 'cancelled'];

    protected function casts(): array
    {
        return [
            'fee_bdt' => 'integer',
            'paid_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function vendorProfile(): BelongsTo
    {
        return $this->belongsTo(VendorProfile::class);
    }

    public static function generateUniquePassCode(): string
    {
        do {
            $code = 'VBOOTH-'.strtoupper(Str::random(8));
        } while (static::where('pass_code', $code)->exists());

        return $code;
    }

    public function canCheckIn(): bool
    {
        return $this->checked_in_at === null && ($this->status === 'paid' || ($this->status === 'approved' && $this->fee_bdt === 0));
    }
}
