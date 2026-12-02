<?php

namespace App\Services;

use App\Contracts\PaymentGateway;
use App\Models\EventBooking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Mock Payment Gateway — strictly isolated to local development and automated testing.
 * Never represents a real MFS/card settlement.
 */
class MockPaymentGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'X-NightLifeBD-Mock-Signature';

    public const TIMESTAMP_TOLERANCE_SECONDS = 300;

    public function __construct(private readonly PaymentStateService $states) {}

    public function createPending(EventBooking $booking): array
    {
        $this->assertMockAllowed();

        $booking->update([
            'payment_status' => 'pending',
            'status' => 'pending_payment',
            'payment_expires_at' => now()->addMinutes(10),
            'provider_reference' => 'MOCK-'.$booking->booking_reference,
        ]);

        return [
            'status' => 'pending_payment',
            'provider_reference' => $booking->provider_reference,
            'confirm_url' => route('payments.mock.webhook'),
        ];
    }

    public function handleWebhook(Request $request): array
    {
        $this->assertMockAllowed();

        $reference = self::scalarString($request->input('provider_reference'));
        if ($reference === '') {
            return ['status' => 'rejected', 'message' => 'Missing provider reference'];
        }

        // Strict provider_reference lookup: if booking has an assigned provider_reference it must match exactly.
        $booking = EventBooking::where('provider_reference', $reference)->first();
        if (! $booking) {
            return ['status' => 'rejected', 'message' => 'Unknown booking'];
        }

        $eventType = self::scalarString($request->input('event_type', 'payment.confirmed'));
        $eventId = self::scalarString($request->input('event_id') ?: $request->header('X-NightLifeBD-Mock-Event-Id'));
        $timestampRaw = $request->input('timestamp', $request->header('X-NightLifeBD-Mock-Timestamp'));
        $amountRaw = $request->input('amount');
        $currencyRaw = self::scalarString($request->input('currency'));
        $refundRef = self::scalarString($request->input('refund_reference'));

        $amountMinor = PaymentStateService::parseMinorUnits($amountRaw);
        $canonicalAmount = $amountMinor !== null
            ? PaymentStateService::formatMinorUnits($amountMinor)
            : (is_scalar($amountRaw) ? trim((string) $amountRaw) : 'invalid');
        $currencyUpper = strtoupper($currencyRaw);
        $timestampStr = self::scalarString($timestampRaw);

        $signature = self::scalarString($request->header(self::SIGNATURE_HEADER));
        $expectedSignature = self::signPayload([
            'provider_reference' => $reference,
            'amount' => $canonicalAmount,
            'currency' => $currencyUpper,
            'event_type' => $eventType,
            'event_id' => $eventId,
            'timestamp' => $timestampStr,
            'refund_reference' => $refundRef,
        ]);

        $verified = $signature !== '' && hash_equals($expectedSignature, $signature);
        if (! $verified) {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                null,
                'payment.failed',
                'unverified',
                'Webhook signature verification failed.',
                $booking->total_price,
                $booking->currency,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Signature not verified'];
        }

        if ($eventId === '') {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                null,
                'payment.rejected_malformed',
                'verified',
                'Missing required event_id.',
                $booking->total_price,
                $booking->currency,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Missing event identifier'];
        }

        if ($timestampStr === '' || ! ctype_digit($timestampStr)) {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                $eventId,
                'payment.rejected_malformed',
                'verified',
                'Missing or invalid webhook timestamp.',
                $booking->total_price,
                $booking->currency,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Invalid webhook timestamp'];
        }

        $timestamp = (int) $timestampStr;
        if (abs(now()->timestamp - $timestamp) > self::TIMESTAMP_TOLERANCE_SECONDS) {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                $eventId,
                'payment.rejected_replay',
                'verified',
                'Webhook timestamp outside tolerance window.',
                $booking->total_price,
                $booking->currency,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Webhook timestamp expired'];
        }

        if ($amountRaw === null || $amountRaw === '' || $amountMinor === null) {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                $eventId,
                'payment.amount_mismatch',
                'verified',
                'Missing or malformed payment amount.',
                null,
                $currencyUpper ?: $booking->currency,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Payment amount missing or malformed'];
        }

        $expectedMinor = PaymentStateService::parseMinorUnits($booking->getRawOriginal('total_price') ?? $booking->total_price);
        if ($expectedMinor === null || $amountMinor !== $expectedMinor) {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                $eventId,
                'payment.amount_mismatch',
                'verified',
                sprintf('Expected %s minor units, received %d.', (string) $expectedMinor, $amountMinor),
                PaymentStateService::formatMinorUnits($amountMinor),
                $currencyUpper ?: $booking->currency,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Payment amount mismatch'];
        }

        $expectedCurrency = strtoupper((string) ($booking->currency ?: config('nightlife.currency', 'BDT')));
        $configuredCurrency = strtoupper((string) config('nightlife.currency', 'BDT'));
        if ($currencyUpper === '' || $currencyUpper !== $expectedCurrency || $currencyUpper !== $configuredCurrency) {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                $eventId,
                'payment.currency_mismatch',
                'verified',
                'Currency mismatch or missing currency.',
                PaymentStateService::formatMinorUnits($amountMinor),
                $currencyUpper ?: null,
                $this->sanitizedAuditPayload($request)
            );

            return ['status' => 'rejected', 'message' => 'Payment currency mismatch'];
        }

        $auditPayload = $this->sanitizedAuditPayload($request);

        return match ($eventType) {
            'payment.processing' => $this->states->markProcessing($booking, 'mock', $reference, $eventId, $auditPayload),
            'payment.confirmed' => $this->states->confirmPayment($booking, 'mock', $reference, $eventId, $amountMinor, $auditPayload),
            'payment.failed' => $this->states->failPayment(
                $booking,
                'mock',
                $reference,
                $eventId,
                mb_substr(self::scalarString($request->input('reason', 'Provider reported payment failure')), 0, 200),
                $auditPayload
            ),
            'payment.refunded' => $this->handleRefundWebhook($booking, $reference, $eventId, $amountMinor, $refundRef, $auditPayload),
            default => ['status' => 'rejected', 'message' => 'Unsupported payment event type'],
        };
    }

    /**
     * Build canonical HMAC-SHA256 signature for mock webhook tests and demo flows.
     */
    public static function signPayload(array $payload, ?string $secret = null): string
    {
        $signingKey = (string) ($secret ?? (config('nightlife.mock_webhook_secret') ?: config('app.key')));
        $reference = self::scalarString($payload['provider_reference'] ?? null);
        $amountMinor = PaymentStateService::parseMinorUnits($payload['amount'] ?? null);
        $amount = $amountMinor !== null
            ? PaymentStateService::formatMinorUnits($amountMinor)
            : (is_scalar($payload['amount'] ?? null) ? trim((string) $payload['amount']) : 'invalid');
        $currency = strtoupper(self::scalarString($payload['currency'] ?? null));
        $eventType = self::scalarString($payload['event_type'] ?? 'payment.confirmed');
        $eventId = self::scalarString($payload['event_id'] ?? null);
        $timestamp = self::scalarString($payload['timestamp'] ?? null);
        $refundRef = self::scalarString($payload['refund_reference'] ?? null);

        $canonical = implode('|', [$reference, $amount, $currency, $eventType, $eventId, $timestamp, $refundRef]);

        return hash_hmac('sha256', $canonical, $signingKey);
    }

    private function handleRefundWebhook(
        EventBooking $booking,
        string $reference,
        string $eventId,
        int $amountMinor,
        string $refundRef,
        array $auditPayload
    ): array {
        if ($refundRef === '') {
            $this->states->recordRejectedEvent(
                $booking,
                'mock',
                $reference,
                $eventId,
                'payment.rejected_malformed',
                'verified',
                'Missing refund_reference on refund webhook.',
                PaymentStateService::formatMinorUnits($amountMinor),
                $booking->currency,
                $auditPayload
            );

            return ['status' => 'rejected', 'message' => 'Missing refund reference'];
        }

        return $this->states->confirmRefund($booking, 'mock', $reference, $refundRef, $eventId, $amountMinor, $auditPayload);
    }

    private static function scalarString(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function sanitizedAuditPayload(Request $request): array
    {
        return $request->only([
            'provider_reference',
            'event_type',
            'event_id',
            'amount',
            'currency',
            'timestamp',
            'refund_reference',
            'reason',
        ]);
    }

    private function assertMockAllowed(): void
    {
        if (app()->isProduction() || ! config('nightlife.demo_enabled') || config('nightlife.payments_driver') !== 'mock') {
            Log::warning('Security: Blocked unauthorized mock payment gateway invocation.', [
                'environment' => app()->environment(),
                'demo_enabled' => (bool) config('nightlife.demo_enabled'),
                'driver' => config('nightlife.payments_driver'),
            ]);

            throw new \RuntimeException('Mock payment gateway is unavailable outside configured demo/testing mode.');
        }
    }
}
