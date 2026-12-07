<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\EventVendorBooth;
use App\Models\PaymentEvent;
use App\Models\VendorBoothPaymentEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class PaymentStateService
{
    /**
     * Explicit finite state machine for payment_status transitions.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_TRANSITIONS = [
        'pending' => ['processing', 'paid', 'failed', 'cancelled', 'expired'],
        'processing' => ['paid', 'failed', 'cancelled', 'expired'],
        'failed' => ['processing', 'paid', 'cancelled', 'expired'],
        'paid' => ['refund_pending'],
        'refund_pending' => ['refunded'],
        'refunded' => [],
        'cancelled' => [],
        'expired' => [],
        'free' => ['cancelled'],
    ];

    /**
     * Parse a monetary value into exact minor units (paisa / cents) without float comparison errors.
     * Rejects negative values, malformed strings, non-finite floats, and >2 decimal places.
     */
    public static function parseMinorUnits(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value * 100 : null;
        }

        if (is_float($value)) {
            if (! is_finite($value) || $value < 0) {
                return null;
            }
            $normalized = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
            if ($normalized === '') {
                $normalized = '0';
            }

            return self::parseMinorUnits($normalized);
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (! preg_match('/^\d+(?:\.(\d{1,2}))?$/', $trimmed, $matches)) {
            return null;
        }

        $parts = explode('.', $trimmed, 2);
        $whole = (int) $parts[0];
        $frac = isset($parts[1]) ? (int) str_pad($parts[1], 2, '0', STR_PAD_RIGHT) : 0;

        return ($whole * 100) + $frac;
    }

    public static function formatMinorUnits(int $minorUnits): string
    {
        $whole = intdiv($minorUnits, 100);
        $frac = abs($minorUnits % 100);

        return sprintf('%d.%02d', $whole, $frac);
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::ALLOWED_TRANSITIONS[$from] ?? [], true);
    }

    public function markProcessing(
        EventBooking $booking,
        string $provider,
        string $reference,
        ?string $eventId,
        array $payload = []
    ): array {
        return DB::transaction(function () use ($booking, $provider, $reference, $eventId, $payload) {
            $locked = EventBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($eventId && $this->eventAlreadyProcessed($provider, $eventId)) {
                return ['status' => 'already_processed', 'booking_reference' => $locked->booking_reference];
            }

            if ($locked->payment_status === 'processing') {
                return ['status' => 'processing', 'message' => 'Already processing', 'booking_reference' => $locked->booking_reference];
            }

            if ($this->isBookingExpiredOrCancelled($locked) || ! self::canTransition($locked->payment_status, 'processing')) {
                $this->recordRejectedTransition($locked, $provider, $reference, $eventId, 'payment.invalid_transition', 'Cannot transition payment from '.$locked->payment_status.' to processing', $payload);

                return ['status' => 'rejected', 'message' => 'Invalid payment state transition'];
            }

            $this->recordPaymentEvent($locked, $provider, 'payment.processing', $reference, $eventId, 'verified', $locked->total_price, $locked->currency, null, $payload);
            $locked->update(['payment_status' => 'processing']);

            return ['status' => 'processing', 'booking_reference' => $locked->booking_reference];
        }, 3);
    }

    public function confirmPayment(
        EventBooking $booking,
        string $provider,
        string $reference,
        ?string $eventId,
        int $amountMinor,
        array $payload = []
    ): array {
        return DB::transaction(function () use ($booking, $provider, $reference, $eventId, $amountMinor, $payload) {
            $locked = EventBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($eventId && $this->eventAlreadyProcessed($provider, $eventId)) {
                return ['status' => 'already_processed', 'booking_reference' => $locked->booking_reference];
            }

            // Idempotent return if already confirmed paid.
            if ($locked->payment_status === 'paid' && in_array($locked->status, ['confirmed', 'checked_in'], true)) {
                return ['status' => 'confirmed', 'message' => 'Already confirmed', 'booking_reference' => $locked->booking_reference];
            }

            // Explicit rejection for cancelled, expired (including elapsed hold deadline), refunding, or refunded bookings.
            if ($this->isBookingExpiredOrCancelled($locked) || in_array($locked->payment_status, ['refund_pending', 'refunded'], true)) {
                $this->recordRejectedTransition(
                    $locked,
                    $provider,
                    $reference,
                    $eventId,
                    'payment.rejected_late',
                    'Booking expired, cancelled, or in refund lifecycle; manual reconciliation/refund required.',
                    array_merge($payload, [
                        'requires_reconciliation' => true,
                        'captured_amount' => self::formatMinorUnits($amountMinor),
                    ])
                );

                return ['status' => 'rejected', 'message' => 'Booking has expired or was cancelled'];
            }

            if (! self::canTransition($locked->payment_status, 'paid')) {
                $this->recordRejectedTransition(
                    $locked,
                    $provider,
                    $reference,
                    $eventId,
                    'payment.invalid_transition',
                    'Cannot transition payment from '.$locked->payment_status.' to paid',
                    $payload
                );

                return ['status' => 'rejected', 'message' => 'Invalid payment state transition'];
            }

            $this->recordPaymentEvent(
                $locked,
                $provider,
                'payment.confirmed',
                $reference,
                $eventId,
                'verified',
                self::formatMinorUnits($amountMinor),
                $locked->currency,
                null,
                $payload
            );

            $locked->update([
                'payment_status' => 'paid',
                'status' => 'confirmed',
                'webhook_verified_at' => now(),
            ]);

            return ['status' => 'confirmed', 'booking_reference' => $locked->booking_reference];
        }, 3);
    }

    public function failPayment(
        EventBooking $booking,
        string $provider,
        string $reference,
        ?string $eventId,
        string $reason,
        array $payload = []
    ): array {
        return DB::transaction(function () use ($booking, $provider, $reference, $eventId, $reason, $payload) {
            $locked = EventBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($eventId && $this->eventAlreadyProcessed($provider, $eventId)) {
                return ['status' => 'already_processed', 'booking_reference' => $locked->booking_reference];
            }

            // Never downgrade a paid/refunded booking to failed.
            if (! self::canTransition($locked->payment_status, 'failed')) {
                $this->recordRejectedTransition(
                    $locked,
                    $provider,
                    $reference,
                    $eventId,
                    'payment.invalid_transition',
                    'Cannot transition payment from '.$locked->payment_status.' to failed',
                    $payload
                );

                return ['status' => 'rejected', 'message' => 'Invalid payment state transition'];
            }

            $this->recordPaymentEvent(
                $locked,
                $provider,
                'payment.failed',
                $reference,
                $eventId,
                'verified',
                $locked->total_price,
                $locked->currency,
                $reason,
                $payload
            );

            $locked->update(['payment_status' => 'failed']);

            return ['status' => 'failed', 'message' => $reason, 'booking_reference' => $locked->booking_reference];
        }, 3);
    }

    public function confirmRefund(
        EventBooking $booking,
        string $provider,
        string $reference,
        string $refundReference,
        ?string $eventId,
        int $amountMinor,
        array $payload = []
    ): array {
        return DB::transaction(function () use ($booking, $provider, $reference, $refundReference, $eventId, $amountMinor, $payload) {
            $locked = EventBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($eventId && $this->eventAlreadyProcessed($provider, $eventId)) {
                return ['status' => 'already_processed', 'booking_reference' => $locked->booking_reference];
            }

            if ($locked->payment_status === 'refunded') {
                return ['status' => 'refunded', 'message' => 'Already refunded', 'booking_reference' => $locked->booking_reference];
            }

            if (! self::canTransition($locked->payment_status, 'refunded')) {
                $this->recordRejectedTransition(
                    $locked,
                    $provider,
                    $reference,
                    $eventId,
                    'payment.invalid_transition',
                    'Cannot complete refund from '.$locked->payment_status,
                    $payload
                );

                return ['status' => 'rejected', 'message' => 'Booking is not awaiting refund confirmation'];
            }

            $this->recordPaymentEvent(
                $locked,
                $provider,
                'payment.refunded',
                $refundReference,
                $eventId,
                'verified',
                self::formatMinorUnits($amountMinor),
                $locked->currency,
                null,
                array_merge($payload, ['refund_reference' => $refundReference])
            );

            $locked->update([
                'payment_status' => 'refunded',
                'refund_reference' => $refundReference,
                'refunded_at' => now(),
            ]);

            return ['status' => 'refunded', 'booking_reference' => $locked->booking_reference];
        }, 3);
    }

    public function expirePendingBooking(EventBooking $booking): bool
    {
        return DB::transaction(function () use ($booking) {
            // Consistent lock order: EventBooking first, then EventTicketTier.
            $locked = EventBooking::whereKey($booking->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending_payment') {
                return false;
            }
            if (! $locked->payment_expires_at || $locked->payment_expires_at->isFuture()) {
                return false;
            }
            if (! self::canTransition($locked->payment_status, 'expired')) {
                return false;
            }

            $locked->update([
                'status' => 'cancelled',
                'payment_status' => 'expired',
            ]);

            if ($locked->ticket_tier_id) {
                $tier = EventTicketTier::whereKey($locked->ticket_tier_id)->lockForUpdate()->first();
                if ($tier) {
                    $decrement = min($tier->booked_count, $locked->quantity);
                    if ($decrement > 0) {
                        $tier->decrement('booked_count', $decrement);
                    }
                }
            }

            PaymentEvent::create([
                'event_booking_id' => $locked->id,
                'provider' => $locked->payment_method ?? 'system',
                'event_type' => 'payment.expired',
                'provider_reference' => $locked->provider_reference ?? $locked->booking_reference,
                'signature_status' => 'internal',
                'status_reason' => 'Payment window elapsed prior to confirmation.',
                'amount' => $locked->total_price,
                'currency' => $locked->currency ?? 'BDT',
                'payload' => ['expired_at' => now()->toIso8601String()],
            ]);

            return true;
        }, 3);
    }

    /**
     * @return array{outcome: string, refund_initiated: bool, booking: EventBooking}
     */
    public function cancelBooking(EventBooking $booking, int $actorUserId): array
    {
        return DB::transaction(function () use ($booking, $actorUserId) {
            // Consistent lock order: EventBooking first, then EventTicketTier.
            $locked = EventBooking::with('event')->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                return ['outcome' => 'already_cancelled', 'refund_initiated' => false, 'booking' => $locked];
            }

            if ($locked->isCheckedIn()) {
                return ['outcome' => 'checked_in', 'refund_initiated' => false, 'booking' => $locked];
            }

            if ($locked->event && $locked->event->starts_at->isPast()) {
                return ['outcome' => 'event_started', 'refund_initiated' => false, 'booking' => $locked];
            }

            $previousStatus = $locked->status;
            $previousPaymentStatus = $locked->payment_status;
            $isPaid = ((self::parseMinorUnits($locked->getRawOriginal('total_price') ?? $locked->total_price) ?? 0) > 0)
                && $locked->payment_status === 'paid';

            $newPaymentStatus = $isPaid ? 'refund_pending' : 'cancelled';
            if (! self::canTransition($previousPaymentStatus, $newPaymentStatus)) {
                return ['outcome' => 'invalid_state', 'refund_initiated' => false, 'booking' => $locked];
            }

            $locked->update([
                'status' => 'cancelled',
                'payment_status' => $newPaymentStatus,
            ]);

            if ($locked->ticket_tier_id) {
                $tier = EventTicketTier::whereKey($locked->ticket_tier_id)->lockForUpdate()->first();
                if ($tier) {
                    $decrementAmount = min($tier->booked_count, $locked->quantity);
                    if ($decrementAmount > 0) {
                        $tier->decrement('booked_count', $decrementAmount);
                    }
                }
            }

            PaymentEvent::create([
                'event_booking_id' => $locked->id,
                'provider' => $locked->payment_method ?? 'system',
                'event_type' => $isPaid ? 'payment.refund_requested' : 'payment.cancelled',
                'provider_reference' => $locked->provider_reference ?? $locked->booking_reference,
                'signature_status' => 'internal',
                'status_reason' => $isPaid ? 'User cancelled paid booking; refund requested.' : 'User cancelled unpaid/free reservation.',
                'amount' => $locked->total_price,
                'currency' => $locked->currency ?? 'BDT',
                'payload' => [
                    'reason' => 'user_cancelled',
                    'cancelled_by' => $actorUserId,
                    'previous_payment_status' => $previousPaymentStatus,
                    'previous_booking_status' => $previousStatus,
                ],
            ]);

            AuditLog::record(
                $actorUserId,
                'booking.cancelled',
                [
                    'booking_id' => $locked->id,
                    'booking_reference' => $locked->booking_reference,
                    'refund_initiated' => $isPaid,
                    'payment_status' => $newPaymentStatus,
                    'total_price' => $locked->total_price,
                    'quantity' => $locked->quantity,
                ]
            );

            return ['outcome' => 'cancelled', 'refund_initiated' => $isPaid, 'booking' => $locked];
        }, 3);
    }

    public function recordRejectedEvent(
        EventBooking $booking,
        string $provider,
        string $reference,
        ?string $eventId,
        string $eventType,
        string $signatureStatus,
        string $reason,
        mixed $amount = null,
        ?string $currency = null,
        array $payload = []
    ): void {
        $this->recordPaymentEvent(
            $booking,
            $provider,
            $eventType,
            $reference,
            $eventId,
            $signatureStatus,
            $amount,
            $currency,
            $reason,
            $payload
        );
    }

    private function isBookingExpiredOrCancelled(EventBooking $booking): bool
    {
        if (in_array($booking->status, ['cancelled', 'expired'], true)) {
            return true;
        }

        if (in_array($booking->payment_status, ['cancelled', 'expired'], true)) {
            return true;
        }

        return $booking->status === 'pending_payment'
            && $booking->payment_expires_at !== null
            && $booking->payment_expires_at->isPast();
    }

    private function eventAlreadyProcessed(string $provider, string $eventId): bool
    {
        return PaymentEvent::where('provider', $provider)
            ->where('provider_event_id', $eventId)
            ->exists();
    }

    private function recordRejectedTransition(
        EventBooking $booking,
        string $provider,
        string $reference,
        ?string $eventId,
        string $eventType,
        string $reason,
        array $payload
    ): void {
        $this->recordPaymentEvent(
            $booking,
            $provider,
            $eventType,
            $reference,
            $eventId,
            'verified',
            $booking->total_price,
            $booking->currency,
            $reason,
            $payload
        );
    }

    private function recordPaymentEvent(
        EventBooking $booking,
        string $provider,
        string $eventType,
        string $reference,
        ?string $eventId,
        string $signatureStatus,
        mixed $amount,
        ?string $currency,
        ?string $reason,
        array $payload
    ): void {
        try {
            PaymentEvent::create([
                'event_booking_id' => $booking->id,
                'provider' => $provider,
                'event_type' => $eventType,
                'provider_reference' => $reference,
                'provider_event_id' => $signatureStatus === 'verified' ? $eventId : null,
                'signature_status' => $signatureStatus,
                'status_reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
                'amount' => $amount,
                'currency' => $currency ?? $booking->currency,
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Concurrent delivery of the identical provider_event_id; safely deduplicated.
        }
    }

    public function confirmBoothPayment(
        EventVendorBooth $booth,
        string $provider,
        string $reference,
        ?string $eventId,
        int $amountMinor,
        array $payload = []
    ): array {
        return DB::transaction(function () use ($booth, $provider, $reference, $eventId, $amountMinor, $payload) {
            $locked = EventVendorBooth::with('vendorProfile.user')->whereKey($booth->id)->lockForUpdate()->firstOrFail();

            if ($eventId && $this->boothEventAlreadyProcessed($provider, $eventId)) {
                return ['status' => 'already_processed', 'pass_code' => $locked->pass_code];
            }

            if ($locked->status === 'paid' && $locked->payment_status === 'paid') {
                return ['status' => 'confirmed', 'message' => 'Already confirmed', 'pass_code' => $locked->pass_code];
            }

            if ($locked->status !== 'approved' || (int) $locked->fee_bdt <= 0) {
                $this->recordBoothPaymentEvent(
                    $locked,
                    $provider,
                    'booth.payment_invalid_state',
                    $reference,
                    $eventId,
                    'verified',
                    self::formatMinorUnits($amountMinor),
                    $locked->currency ?: 'BDT',
                    'Booth is not in an approved payable state.',
                    $payload
                );

                return ['status' => 'rejected', 'message' => 'Booth is not eligible for payment confirmation'];
            }

            if (app()->isProduction() && ($provider === 'mock' || str_starts_with($reference, 'MOCK-'))) {
                return ['status' => 'rejected', 'message' => 'Mock settlement is blocked in production'];
            }

            $this->recordBoothPaymentEvent(
                $locked,
                $provider,
                'booth.payment_confirmed',
                $reference,
                $eventId,
                'verified',
                self::formatMinorUnits($amountMinor),
                $locked->currency ?: 'BDT',
                null,
                $payload
            );

            $locked->update([
                'status' => 'paid',
                'payment_status' => 'paid',
                'payment_provider' => $provider,
                'payment_reference' => $reference,
                'paid_at' => now(),
                'webhook_verified_at' => now(),
            ]);

            AuditLog::record($locked->vendorProfile?->user_id, 'vendor_booth.paid', [
                'booth_id' => $locked->id,
                'event_id' => $locked->event_id,
                'fee_bdt' => $locked->fee_bdt,
                'provider' => $provider,
                'reference' => $reference,
                'provider_event_id' => $eventId,
            ]);

            return ['status' => 'confirmed', 'pass_code' => $locked->pass_code];
        }, 3);
    }

    public function failBoothPayment(
        EventVendorBooth $booth,
        string $provider,
        string $reference,
        ?string $eventId,
        string $reason,
        array $payload = []
    ): array {
        return DB::transaction(function () use ($booth, $provider, $reference, $eventId, $reason, $payload) {
            $locked = EventVendorBooth::whereKey($booth->id)->lockForUpdate()->firstOrFail();

            if ($eventId && $this->boothEventAlreadyProcessed($provider, $eventId)) {
                return ['status' => 'already_processed', 'pass_code' => $locked->pass_code];
            }

            if ($locked->status === 'paid' || ! self::canTransition($locked->payment_status ?: 'pending', 'failed')) {
                $this->recordBoothPaymentEvent(
                    $locked,
                    $provider,
                    'booth.payment_invalid_state',
                    $reference,
                    $eventId,
                    'verified',
                    self::formatMinorUnits(((int) $locked->fee_bdt) * 100),
                    $locked->currency ?: 'BDT',
                    'Cannot mark settled booth payment as failed.',
                    $payload
                );

                return ['status' => 'rejected', 'message' => 'Invalid booth payment state transition'];
            }

            $this->recordBoothPaymentEvent(
                $locked,
                $provider,
                'booth.payment_failed',
                $reference,
                $eventId,
                'verified',
                self::formatMinorUnits(((int) $locked->fee_bdt) * 100),
                $locked->currency ?: 'BDT',
                $reason,
                $payload
            );

            $locked->update(['payment_status' => 'failed']);

            return ['status' => 'failed', 'message' => $reason, 'pass_code' => $locked->pass_code];
        }, 3);
    }

    public function recordRejectedBoothEvent(
        EventVendorBooth $booth,
        string $provider,
        string $reference,
        ?string $eventId,
        string $eventType,
        string $signatureStatus,
        string $reason,
        mixed $amount = null,
        ?string $currency = null,
        array $payload = []
    ): void {
        $this->recordBoothPaymentEvent(
            $booth,
            $provider,
            $eventType,
            $reference,
            $eventId,
            $signatureStatus,
            $amount,
            $currency,
            $reason,
            $payload
        );
    }

    private function boothEventAlreadyProcessed(string $provider, string $eventId): bool
    {
        return VendorBoothPaymentEvent::where('provider', $provider)
            ->where('provider_event_id', $eventId)
            ->exists();
    }

    private function recordBoothPaymentEvent(
        EventVendorBooth $booth,
        string $provider,
        string $eventType,
        string $reference,
        ?string $eventId,
        string $signatureStatus,
        mixed $amount,
        ?string $currency,
        ?string $reason,
        array $payload
    ): void {
        try {
            VendorBoothPaymentEvent::create([
                'event_vendor_booth_id' => $booth->id,
                'provider' => $provider,
                'event_type' => $eventType,
                'provider_reference' => $reference,
                'provider_event_id' => $signatureStatus === 'verified' ? $eventId : null,
                'signature_status' => $signatureStatus,
                'status_reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
                'amount' => $amount,
                'currency' => $currency ?? ($booth->currency ?: 'BDT'),
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Concurrent delivery of the identical provider_event_id; safely deduplicated.
        }
    }
}
