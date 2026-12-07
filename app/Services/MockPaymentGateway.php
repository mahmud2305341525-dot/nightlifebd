<?php

namespace App\Services;

use App\Contracts\PaymentGateway;
use App\Models\EventBooking;
use App\Models\EventVendorBooth;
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

    public function createPendingBooth(EventVendorBooth $booth): array
    {
        $this->assertMockAllowed();

        $currency = strtoupper((string) config('nightlife.currency', 'BDT'));
        $reference = 'MOCK-VBOOTH-'.$booth->pass_code;

        $booth->update([
            'payment_status' => 'pending',
            'payment_provider' => 'mock',
            'payment_reference' => $reference,
            'currency' => $currency,
        ]);

        return [
            'status' => 'pending_payment',
            'provider_reference' => $reference,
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

        if (str_starts_with($reference, 'MOCK-VBOOTH-')) {
            return $this->handleBoothWebhook($request, $reference);
        }

        // Strict provider_reference lookup: if booking has an assigned provider_reference it must match exactly.
        $booking = EventBooking::where('provider_reference', $reference)->first();
        if (! $booking) {
            return ['status' => 'rejected', 'message' => 'Unknown booking'];
        }

        $expectedMinor = PaymentStateService::parseMinorUnits($booking->getRawOriginal('total_price') ?? $booking->total_price);
        $expectedCurrency = strtoupper((string) ($booking->currency ?: config('nightlife.currency', 'BDT')));

        $verification = $this->verifySignedWebhookRequest(
            $request,
            $reference,
            $expectedMinor,
            $expectedCurrency,
            function (string $eventType, string $sigStatus, string $reason, mixed $amount, ?string $currency, ?string $eventId) use ($booking, $reference, $request) {
                $this->states->recordRejectedEvent(
                    $booking,
                    'mock',
                    $reference,
                    $eventId,
                    $eventType,
                    $sigStatus,
                    $reason,
                    $amount,
                    $currency,
                    $this->sanitizedAuditPayload($request)
                );
            },
            $booking->total_price
        );

        if (! $verification['ok']) {
            return $verification['response'];
        }

        $auditPayload = $this->sanitizedAuditPayload($request);
        $eventType = $verification['event_type'];
        $eventId = $verification['event_id'];
        $amountMinor = $verification['amount_minor'];
        $refundRef = $verification['refund_reference'];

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

    private function handleBoothWebhook(Request $request, string $reference): array
    {
        $booth = EventVendorBooth::with('vendorProfile.user')
            ->where('payment_reference', $reference)
            ->first();

        if (! $booth) {
            return ['status' => 'rejected', 'message' => 'Unknown vendor booth'];
        }

        $expectedMinor = ((int) $booth->fee_bdt) * 100;
        $expectedCurrency = strtoupper((string) ($booth->currency ?: config('nightlife.currency', 'BDT')));
        $defaultAmount = PaymentStateService::formatMinorUnits($expectedMinor);

        $verification = $this->verifySignedWebhookRequest(
            $request,
            $reference,
            $expectedMinor,
            $expectedCurrency,
            function (string $eventType, string $sigStatus, string $reason, mixed $amount, ?string $currency, ?string $eventId) use ($booth, $reference, $request) {
                $this->states->recordRejectedBoothEvent(
                    $booth,
                    'mock',
                    $reference,
                    $eventId,
                    $eventType,
                    $sigStatus,
                    $reason,
                    $amount,
                    $currency,
                    $this->sanitizedAuditPayload($request)
                );
            },
            $defaultAmount
        );

        if (! $verification['ok']) {
            return $verification['response'];
        }

        $auditPayload = $this->sanitizedAuditPayload($request);
        $eventId = $verification['event_id'];
        $amountMinor = $verification['amount_minor'];
        $eventType = $verification['event_type'];

        if ($request->has('vendor_profile_id') && (int) $request->input('vendor_profile_id') !== (int) $booth->vendor_profile_id) {
            $this->states->recordRejectedBoothEvent(
                $booth,
                'mock',
                $reference,
                $eventId,
                'booth.ownership_mismatch',
                'verified',
                'Webhook vendor_profile_id does not match booth owner.',
                PaymentStateService::formatMinorUnits($amountMinor),
                $expectedCurrency,
                $auditPayload
            );

            return ['status' => 'rejected', 'message' => 'Booth ownership mismatch'];
        }

        if ($request->has('booth_id') && (int) $request->input('booth_id') !== (int) $booth->id) {
            $this->states->recordRejectedBoothEvent(
                $booth,
                'mock',
                $reference,
                $eventId,
                'booth.ownership_mismatch',
                'verified',
                'Webhook booth_id does not match target booth.',
                PaymentStateService::formatMinorUnits($amountMinor),
                $expectedCurrency,
                $auditPayload
            );

            return ['status' => 'rejected', 'message' => 'Booth ownership mismatch'];
        }

        if (! $booth->vendorProfile || $booth->vendorProfile->user?->is_banned) {
            $this->states->recordRejectedBoothEvent(
                $booth,
                'mock',
                $reference,
                $eventId,
                'booth.ownership_invalid',
                'verified',
                'Vendor profile missing or account suspended.',
                PaymentStateService::formatMinorUnits($amountMinor),
                $expectedCurrency,
                $auditPayload
            );

            return ['status' => 'rejected', 'message' => 'Booth vendor account unavailable'];
        }

        return match ($eventType) {
            'payment.confirmed' => $this->states->confirmBoothPayment($booth, 'mock', $reference, $eventId, $amountMinor, $auditPayload),
            'payment.failed' => $this->states->failBoothPayment(
                $booth,
                'mock',
                $reference,
                $eventId,
                mb_substr(self::scalarString($request->input('reason', 'Provider reported payment failure')), 0, 200),
                $auditPayload
            ),
            default => ['status' => 'rejected', 'message' => 'Unsupported payment event type'],
        };
    }

    /**
     * Validate HMAC signature, event identifier, timestamp window, minor-unit amount, and currency.
     *
     * @param  callable(string, string, string, mixed, ?string, ?string): void  $recordRejection
     */
    private function verifySignedWebhookRequest(
        Request $request,
        string $reference,
        ?int $expectedMinor,
        string $expectedCurrency,
        callable $recordRejection,
        mixed $defaultAmount
    ): array {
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

        if ($signature === '' || ! hash_equals($expectedSignature, $signature)) {
            $recordRejection('payment.failed', 'unverified', 'Webhook signature verification failed.', $defaultAmount, $expectedCurrency, null);

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Signature not verified']];
        }

        if ($eventId === '') {
            $recordRejection('payment.rejected_malformed', 'verified', 'Missing required event_id.', $defaultAmount, $expectedCurrency, null);

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Missing event identifier']];
        }

        if ($timestampStr === '' || ! ctype_digit($timestampStr)) {
            $recordRejection('payment.rejected_malformed', 'verified', 'Missing or invalid webhook timestamp.', $defaultAmount, $expectedCurrency, $eventId);

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Invalid webhook timestamp']];
        }

        if (abs(now()->timestamp - (int) $timestampStr) > self::TIMESTAMP_TOLERANCE_SECONDS) {
            $recordRejection('payment.rejected_replay', 'verified', 'Webhook timestamp outside tolerance window.', $defaultAmount, $expectedCurrency, $eventId);

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Webhook timestamp expired']];
        }

        if ($amountRaw === null || $amountRaw === '' || $amountMinor === null) {
            $recordRejection('payment.amount_mismatch', 'verified', 'Missing or malformed payment amount.', null, $currencyUpper ?: $expectedCurrency, $eventId);

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Payment amount missing or malformed']];
        }

        if ($expectedMinor === null || $amountMinor !== $expectedMinor) {
            $recordRejection(
                'payment.amount_mismatch',
                'verified',
                sprintf('Expected %s minor units, received %d.', (string) $expectedMinor, $amountMinor),
                PaymentStateService::formatMinorUnits($amountMinor),
                $currencyUpper ?: $expectedCurrency,
                $eventId
            );

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Payment amount mismatch']];
        }

        $configuredCurrency = strtoupper((string) config('nightlife.currency', 'BDT'));
        if ($currencyUpper === '' || $currencyUpper !== $expectedCurrency || $currencyUpper !== $configuredCurrency) {
            $recordRejection(
                'payment.currency_mismatch',
                'verified',
                'Currency mismatch or missing currency.',
                PaymentStateService::formatMinorUnits($amountMinor),
                $currencyUpper ?: null,
                $eventId
            );

            return ['ok' => false, 'response' => ['status' => 'rejected', 'message' => 'Payment currency mismatch']];
        }

        return [
            'ok' => true,
            'event_type' => $eventType,
            'event_id' => $eventId,
            'amount_minor' => $amountMinor,
            'refund_reference' => $refundRef,
        ];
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
            'vendor_profile_id',
            'booth_id',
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
