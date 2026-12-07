<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class EventVendorBooth extends Model
{
    protected $guarded = [];

    public const STATUSES = ['pending', 'approved', 'paid', 'rejected', 'cancelled'];

    public const PAYMENT_STATUSES = ['unpaid', 'free', 'pending', 'processing', 'paid', 'failed'];

    protected function casts(): array
    {
        return [
            'fee_bdt' => 'integer',
            'paid_at' => 'datetime',
            'webhook_verified_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withTrashed();
    }

    public function vendorProfile(): BelongsTo
    {
        return $this->belongsTo(VendorProfile::class)->withTrashed();
    }

    public function paymentEvents(): HasMany
    {
        return $this->hasMany(VendorBoothPaymentEvent::class, 'event_vendor_booth_id');
    }

    public static function generateUniquePassCode(): string
    {
        do {
            $code = 'VBOOTH-'.strtoupper(Str::random(8));
        } while (static::where('pass_code', $code)->exists());

        return $code;
    }

    public function hasRealSettlement(): bool
    {
        if ((int) $this->fee_bdt <= 0) {
            return in_array($this->status, ['approved', 'paid'], true);
        }

        if ($this->status !== 'paid' || $this->payment_status !== 'paid' || $this->webhook_verified_at === null) {
            return false;
        }

        $ref = (string) ($this->payment_reference ?? '');
        if ($ref === '' || str_starts_with($ref, 'VPAY-')) {
            return false;
        }

        $isMock = $this->payment_provider === 'mock' || str_starts_with($ref, 'MOCK-');
        if ($isMock) {
            return ! app()->isProduction()
                && (bool) config('nightlife.demo_enabled')
                && config('nightlife.payments_driver') === 'mock';
        }

        return true;
    }

    public function canCheckIn(): bool
    {
        return $this->checked_in_at === null && $this->hasRealSettlement();
    }
}
