<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VendorPickupOrder extends Model
{
    protected $guarded = [];

    public const STATUSES = ['queued', 'preparing', 'ready', 'picked_up', 'cancelled'];

    public const ACTIVE_STATUSES = ['queued', 'preparing', 'ready'];

    public const PAYMENT_METHODS = [
        'pay_at_stall' => 'Pay at Stall',
        'bangla_qr' => 'Bangla QR',
    ];

    protected function casts(): array
    {
        return [
            'items_json' => 'array',
            'total_bdt' => 'integer',
            'estimated_minutes' => 'integer',
            'ready_at' => 'datetime',
            'picked_up_at' => 'datetime',
        ];
    }

    public function vendorProfile(): BelongsTo
    {
        return $this->belongsTo(VendorProfile::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function generateUniqueToken(): string
    {
        for ($i = 0; $i < 8; $i++) {
            $code = 'PKP-'.random_int(1000, 9999);
            if (! static::where('token_code', $code)->exists()) {
                return $code;
            }
        }

        do {
            $code = 'PKP-'.strtoupper(Str::random(6));
        } while (static::where('token_code', $code)->exists());

        return $code;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'queued' => __('Queued'),
            'preparing' => __('Preparing'),
            'ready' => __('Ready for Pickup'),
            'picked_up' => __('Picked Up'),
            'cancelled' => __('Cancelled'),
            default => __(ucfirst((string) $this->status)),
        };
    }

    public function paymentMethodLabel(): string
    {
        return __(self::PAYMENT_METHODS[$this->payment_method] ?? ucfirst(str_replace('_', ' ', (string) $this->payment_method)));
    }
}
