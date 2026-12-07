<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class EventBooking extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'total_price' => 'decimal:2',
            'checked_in_at' => 'datetime',
            'payment_expires_at' => 'datetime',
            'webhook_verified_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public static function boot(): void
    {
        parent::boot();

        static::creating(function (EventBooking $booking) {
            if (empty($booking->booking_reference)) {
                $booking->booking_reference = 'NL-EVT-'.strtoupper(Str::random(6));
            }
            if (empty($booking->qr_token)) {
                $payload = ($booking->booking_reference ?? '').'|'.(string) ($booking->event_id ?? '').'|'.(string) ($booking->ticket_tier_id ?? '');
                $booking->qr_token = hash_hmac('sha256', $payload, (string) config('app.key'));
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withTrashed();
    }

    public function ticketTier(): BelongsTo
    {
        return $this->belongsTo(EventTicketTier::class, 'ticket_tier_id');
    }

    public function checkedInByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function paymentEvents(): HasMany
    {
        return $this->hasMany(PaymentEvent::class, 'event_booking_id');
    }

    public function isCheckedIn(): bool
    {
        return $this->status === 'checked_in';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isPendingPayment(): bool
    {
        return $this->status === 'pending_payment' || in_array($this->payment_status, ['pending', 'processing'], true);
    }

    public function isPaymentFailed(): bool
    {
        return $this->payment_status === 'failed';
    }

    public function isPaid(): bool
    {
        return in_array($this->payment_status, ['paid', 'free'], true);
    }

    public function isRefundPending(): bool
    {
        return $this->payment_status === 'refund_pending';
    }

    public function isRefunded(): bool
    {
        return $this->payment_status === 'refunded';
    }

    public function isExpired(): bool
    {
        return $this->payment_status === 'expired';
    }

    public function isActivePass(): bool
    {
        return $this->status === 'confirmed' && $this->isPaid();
    }

    public function markCheckedIn(User $officer): void
    {
        $this->update([
            'status' => 'checked_in',
            'checked_in_at' => now(),
            'checked_in_by' => $officer->id,
        ]);
    }
}
