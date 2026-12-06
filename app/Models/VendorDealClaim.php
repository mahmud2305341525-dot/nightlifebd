<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VendorDealClaim extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'redeemed_at' => 'datetime',
        ];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(VendorDeal::class, 'vendor_deal_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function generateUniqueCode(): string
    {
        do {
            $code = 'VND-'.strtoupper(Str::random(6));
        } while (static::where('claim_code', $code)->exists());

        return $code;
    }
}
