<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Models\Venue;
use App\Services\MockPaymentGateway;
use App\Services\PaymentStateService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase2PaymentAndBookingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nightlife.demo_enabled' => true,
            'nightlife.payments_driver' => 'mock',
            'nightlife.currency' => 'BDT',
        ]);
        $this->seed(RoleSeeder::class);
    }

    private function createEventWithTier(float $price = 500.00, int $capacity = 50, int $booked = 0): array
    {
        $organizer = $this->userWithRole('event_organizer');
        $venue = Venue::create([
            'owner_id' => $organizer->id,
            'name' => 'Bangabandhu Hall',
            'category' => 'event',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'status' => 'approved',
            'lighting' => 4,
            'has_cctv' => true,
            'has_guard' => true,
        ]);

        $event = Event::create([
            'venue_id' => $venue->id,
            'organizer_id' => $organizer->id,
            'title' => 'Dhaka Electronic Showcase',
            'slug' => 'dhaka-electronic-'.Str::random(6),
            'description' => 'Safety-verified night event.',
            'category' => 'concert',
            'area' => 'Banani',
            'address' => 'Banani, Dhaka',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(4),
            'status' => 'published',
        ]);

        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'VIP Pass',
            'price' => $price,
            'capacity' => $capacity,
            'booked_count' => $booked,
            'max_per_user' => 5,
        ]);

        return [$organizer, $event, $tier];
    }

    private function makePendingBooking(User $user, Event $event, EventTicketTier $tier, float|string $totalPrice = '500.00', int $qty = 1): EventBooking
    {
        $ref = 'MOCK-NL-EVT-'.strtoupper(Str::random(6));

        return EventBooking::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => $qty,
            'unit_price' => $tier->price,
            'total_price' => $totalPrice,
            'payment_method' => 'mock_bkash',
            'payment_status' => 'pending',
            'status' => 'pending_payment',
            'currency' => 'BDT',
            'provider_reference' => $ref,
            'payment_expires_at' => now()->addMinutes(10),
        ]);
    }

    private function signedWebhook(array $overrides): array
    {
        $payload = array_merge([
            'currency' => 'BDT',
            'event_type' => 'payment.confirmed',
            'event_id' => 'evt-'.Str::random(10),
            'timestamp' => (string) now()->timestamp,
        ], $overrides);

        $sig = MockPaymentGateway::signPayload($payload);

        return [$payload, $sig];
    }

    /* =========================================================================
     * 1. Amount & Currency Validation (Decimal-safe exact match)
     * ========================================================================= */

    public function test_decimal_safe_amount_parser_prevents_float_issues_and_rejects_malformed_inputs(): void
    {
        $this->assertSame(12345, PaymentStateService::parseMinorUnits('123.45'));
        $this->assertSame(50000, PaymentStateService::parseMinorUnits(500));
        $this->assertSame(1050, PaymentStateService::parseMinorUnits('10.5'));
        $this->assertNull(PaymentStateService::parseMinorUnits('-50.00'));
        $this->assertNull(PaymentStateService::parseMinorUnits('10.123'));
        $this->assertNull(PaymentStateService::parseMinorUnits('abc'));
        $this->assertNull(PaymentStateService::parseMinorUnits(INF));
        $this->assertNull(PaymentStateService::parseMinorUnits(null));
    }

    public function test_webhook_requires_exact_amount_and_rejects_underpayment_overpayment_missing_and_malformed(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.50);
        $booking = $this->makePendingBooking($customer, $event, $tier, '500.50');

        // 1. Underpayment
        [$underPayload, $underSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.49',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $underSig)
            ->postJson(route('payments.mock.webhook'), $underPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment amount mismatch']);

        // 2. Overpayment
        [$overPayload, $overSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.51',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $overSig)
            ->postJson(route('payments.mock.webhook'), $overPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment amount mismatch']);

        // 3. Missing amount
        [$missingPayload, $missingSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $missingSig)
            ->postJson(route('payments.mock.webhook'), $missingPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment amount missing or malformed']);

        // 4. Invalid format (>2 decimal places)
        [$badPayload, $badSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.501',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $badSig)
            ->postJson(route('payments.mock.webhook'), $badPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment amount missing or malformed']);

        $this->assertSame('pending', $booking->fresh()->payment_status);

        // 5. Exact decimal amount succeeds
        [$exactPayload, $exactSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.50',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $exactSig)
            ->postJson(route('payments.mock.webhook'), $exactPayload)
            ->assertOk()
            ->assertJson(['status' => 'confirmed']);

        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame('confirmed', $booking->fresh()->status);
    }

    public function test_webhook_rejects_wrong_currency_missing_currency_and_invalid_provider_reference(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00);
        $booking = $this->makePendingBooking($customer, $event, $tier, '500.00');

        // Wrong currency
        [$usdPayload, $usdSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'currency' => 'USD',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $usdSig)
            ->postJson(route('payments.mock.webhook'), $usdPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment currency mismatch']);

        // Missing currency
        [$noCurrPayload, $noCurrSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'currency' => '',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $noCurrSig)
            ->postJson(route('payments.mock.webhook'), $noCurrPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment currency mismatch']);

        // Passing booking_reference instead of provider_reference is rejected when provider_reference differs
        [$wrongRefPayload, $wrongRefSig] = $this->signedWebhook([
            'provider_reference' => $booking->booking_reference,
            'amount' => '500.00',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $wrongRefSig)
            ->postJson(route('payments.mock.webhook'), $wrongRefPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Unknown booking']);

        $this->assertSame('pending', $booking->fresh()->payment_status);
    }

    /* =========================================================================
     * 2. Signature Verification, Tampered Fields, Replay & Isolation
     * ========================================================================= */

    public function test_webhook_rejects_missing_signature_tampered_signed_fields_and_expired_timestamp(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(700.00);
        $booking = $this->makePendingBooking($customer, $event, $tier, '700.00');

        // Missing signature header
        [$payload, $sig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '700.00',
        ]);
        $this->postJson(route('payments.mock.webhook'), $payload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Signature not verified']);

        // Tampered amount after signing -> fails signature verification
        $tamperedPayload = array_merge($payload, ['amount' => '1.00']);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $sig)
            ->postJson(route('payments.mock.webhook'), $tamperedPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Signature not verified']);

        // Expired timestamp outside 300s tolerance window
        [$oldPayload, $oldSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '700.00',
            'timestamp' => (string) now()->subMinutes(10)->timestamp,
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $oldSig)
            ->postJson(route('payments.mock.webhook'), $oldPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Webhook timestamp expired']);

        // Unverified forged attempts did NOT poison event_id uniqueness
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $sig)
            ->postJson(route('payments.mock.webhook'), $payload)
            ->assertOk()
            ->assertJson(['status' => 'confirmed']);
    }

    /* =========================================================================
     * 3. Payment State Machine & Lifecycle Transitions
     * ========================================================================= */

    public function test_payment_state_machine_enforces_valid_transitions_and_blocks_downgrades(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00);
        $booking = $this->makePendingBooking($customer, $event, $tier, '500.00');

        // 1. pending -> processing
        [$procPayload, $procSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.processing',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $procSig)
            ->postJson(route('payments.mock.webhook'), $procPayload)
            ->assertOk()
            ->assertJson(['status' => 'processing']);
        $this->assertSame('processing', $booking->fresh()->payment_status);

        // 2. processing -> failed -> retry -> paid
        [$failPayload, $failSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.failed',
            'reason' => 'Insufficient mobile wallet balance',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $failSig)
            ->postJson(route('payments.mock.webhook'), $failPayload)
            ->assertOk()
            ->assertJson(['status' => 'failed']);
        $this->assertSame('failed', $booking->fresh()->payment_status);

        [$okPayload, $okSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.confirmed',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $okSig)
            ->postJson(route('payments.mock.webhook'), $okPayload)
            ->assertOk()
            ->assertJson(['status' => 'confirmed']);
        $this->assertSame('paid', $booking->fresh()->payment_status);

        // 3. Cannot downgrade paid -> failed or processing
        [$downgradePayload, $downgradeSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.failed',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $downgradeSig)
            ->postJson(route('payments.mock.webhook'), $downgradePayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Invalid payment state transition']);
        $this->assertSame('paid', $booking->fresh()->payment_status);

        // 4. Duplicate webhook with exact same event_id is deduplicated idempotently
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $okSig)
            ->postJson(route('payments.mock.webhook'), $okPayload)
            ->assertOk()
            ->assertJson(['status' => 'already_processed']);

        $this->assertSame(1, PaymentEvent::where('provider_event_id', $okPayload['event_id'])->count());
    }

    /* =========================================================================
     * 4. Booking Idempotency Scoping, Fingerprint Conflicts & Concurrency
     * ========================================================================= */

    public function test_booking_idempotency_is_user_scoped_and_detects_mismatched_payload(): void
    {
        $userA = $this->userWithRole('user');
        $userB = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(400.00, 50, 0);

        $key = 'order-key-12345';

        // User A creates booking with key
        $this->actingAs($userA)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => $key,
        ])->assertRedirect();

        $this->assertSame(1, EventBooking::where('user_id', $userA->id)->count());
        $this->assertSame(1, $tier->fresh()->booked_count);

        // User A retries identical request -> returns existing booking without double-decrementing seats
        $this->actingAs($userA)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => $key,
        ])->assertRedirect();

        $this->assertSame(1, EventBooking::where('user_id', $userA->id)->count());
        $this->assertSame(1, $tier->fresh()->booked_count);

        // User A reuses the same key with DIFFERENT quantity -> rejected cleanly
        $this->actingAs($userA)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => $key,
        ])->assertSessionHasErrors('idempotency_key');

        $this->assertSame(1, $tier->fresh()->booked_count);

        // User B using the same key string succeeds cleanly because key is scoped per user
        $this->actingAs($userB)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => $key,
        ])->assertRedirect();

        $this->assertSame(1, EventBooking::where('user_id', $userB->id)->count());
        $this->assertSame(3, $tier->fresh()->booked_count);
    }

    /* =========================================================================
     * 5. Expiration vs Payment Race & Refund Confirmation Lifecycle
     * ========================================================================= */

    public function test_expired_payment_window_cannot_be_confirmed_and_expire_job_respects_paid_bookings(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 2);

        // Booking A: payment_expires_at already passed, cron hasn't run yet -> late payment webhook rejected
        $expiredHold = $this->makePendingBooking($customer, $event, $tier, '500.00', 1);
        $expiredHold->update(['payment_expires_at' => now()->subMinute()]);

        [$latePayload, $lateSig] = $this->signedWebhook([
            'provider_reference' => $expiredHold->provider_reference,
            'amount' => '500.00',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $lateSig)
            ->postJson(route('payments.mock.webhook'), $latePayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Booking has expired or was cancelled']);

        $this->assertSame('pending_payment', $expiredHold->fresh()->status);
        $this->assertDatabaseHas('payment_events', [
            'event_booking_id' => $expiredHold->id,
            'event_type' => 'payment.rejected_late',
        ]);

        // Running payments:expire expires Booking A and releases its seat
        $this->artisan('payments:expire')->assertSuccessful();
        $this->assertSame('expired', $expiredHold->fresh()->payment_status);
        $this->assertSame('cancelled', $expiredHold->fresh()->status);
        $this->assertSame(1, $tier->fresh()->booked_count);

        // Booking B: confirmed paid just before expire job executes -> payments:expire will NOT cancel it
        $paidBooking = EventBooking::create([
            'user_id' => $customer->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => '500.00',
            'total_price' => '500.00',
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
            'currency' => 'BDT',
            'payment_expires_at' => now()->subMinute(),
        ]);

        app(PaymentStateService::class)->expirePendingBooking($paidBooking);
        $this->assertSame('confirmed', $paidBooking->fresh()->status);
        $this->assertSame('paid', $paidBooking->fresh()->payment_status);
        $this->assertSame(1, $tier->fresh()->booked_count);
    }

    public function test_refund_lifecycle_transitions_only_via_authoritative_gateway_confirmation(): void
    {
        $customer = $this->userWithRole('user');
        $other = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(600.00, 20, 1);

        $booking = $this->makePendingBooking($customer, $event, $tier, '600.00', 1);

        // Confirm payment first
        [$confirmPayload, $confirmSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '600.00',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $confirmSig)
            ->postJson(route('payments.mock.webhook'), $confirmPayload)
            ->assertOk();

        // Refund webhook rejected while booking is still active (not refund_pending)
        [$prematureRefund, $prematureSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '600.00',
            'event_type' => 'payment.refunded',
            'refund_reference' => 'RFND-EARLY-1',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $prematureSig)
            ->postJson(route('payments.mock.webhook'), $prematureRefund)
            ->assertStatus(422);

        // Unauthorized user cannot cancel
        $this->actingAs($other)->post(route('events.bookings.cancel', $booking->id))->assertForbidden();

        // Owner cancels -> transitions to refund_pending (NOT refunded)
        $this->actingAs($customer)->post(route('events.bookings.cancel', $booking->id))
            ->assertRedirect()
            ->assertSessionHas('status', 'Ticket reservation cancelled. Refund is pending payment provider confirmation.');

        $this->assertSame('refund_pending', $booking->fresh()->payment_status);

        // Authoritative gateway refund webhook completes refund
        [$refundPayload, $refundSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '600.00',
            'event_type' => 'payment.refunded',
            'refund_reference' => 'RFND-BKASH-9988',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $refundSig)
            ->postJson(route('payments.mock.webhook'), $refundPayload)
            ->assertOk()
            ->assertJson(['status' => 'refunded']);

        $fresh = $booking->fresh();
        $this->assertSame('refunded', $fresh->payment_status);
        $this->assertSame('RFND-BKASH-9988', $fresh->refund_reference);
        $this->assertNotNull($fresh->refunded_at);

        // Refunded payment CANNOT transition back to paid
        [$revivePayload, $reviveSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '600.00',
            'event_type' => 'payment.confirmed',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $reviveSig)
            ->postJson(route('payments.mock.webhook'), $revivePayload)
            ->assertStatus(422);
        $this->assertSame('refunded', $booking->fresh()->payment_status);
    }

    /* =========================================================================
     * 6. Accurate Booking Messages & Pass Status Badges
     * ========================================================================= */

    public function test_pending_paid_booking_does_not_show_confirmed_ticket_message_or_active_pass_badge(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 10, 0);

        $res = $this->actingAs($customer)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
        ]);

        $booking = EventBooking::firstOrFail();
        $res->assertRedirect(route('events.bookings.show', $booking->booking_reference));
        $res->assertSessionHas('status', 'Reservation created. Payment is pending confirmation before your pass becomes active.');

        // Pass page shows pending status instead of "Confirmed · Ready for Scan"
        $passPage = $this->actingAs($customer)->get(route('events.bookings.show', $booking->booking_reference));
        $passPage->assertOk();
        $passPage->assertSee('Payment Pending');
        $passPage->assertDontSee('Confirmed · Ready for Scan');

        // My bookings page shows Payment Pending badge
        $minePage = $this->actingAs($customer)->get(route('events.bookings.mine'));
        $minePage->assertOk();
        $minePage->assertSee('Payment Pending');
    }

    public function test_free_rsvp_booking_shows_confirmed_message_immediately(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(0.00, 20, 0);

        $res = $this->actingAs($customer)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'free',
        ]);

        $booking = EventBooking::firstOrFail();
        $res->assertRedirect(route('events.bookings.show', $booking->booking_reference));
        $res->assertSessionHas('status', 'Ticket confirmed! Here is your NightLifeBD Event Pass.');
    }

    public function test_duplicate_refund_webhook_is_idempotent_and_mock_webhook_is_blocked_when_disabled(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 1);
        $booking = $this->makePendingBooking($customer, $event, $tier, '500.00', 1);
        $booking->update(['status' => 'cancelled', 'payment_status' => 'refund_pending']);

        [$refundPayload, $refundSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.refunded',
            'refund_reference' => 'RFND-DUP-1',
        ]);

        // First refund webhook succeeds
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $refundSig)
            ->postJson(route('payments.mock.webhook'), $refundPayload)
            ->assertOk()
            ->assertJson(['status' => 'refunded']);

        // Second refund webhook with a new event_id is still idempotent and creates no second refund event
        [$refundPayload2, $refundSig2] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.refunded',
            'refund_reference' => 'RFND-DUP-1',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $refundSig2)
            ->postJson(route('payments.mock.webhook'), $refundPayload2)
            ->assertOk()
            ->assertJson(['status' => 'refunded', 'message' => 'Already refunded']);

        $this->assertSame(1, PaymentEvent::where('event_booking_id', $booking->id)->where('event_type', 'payment.refunded')->count());

        // Mock webhook returns 404 when demo mode is disabled
        config(['nightlife.demo_enabled' => false]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $refundSig)
            ->postJson(route('payments.mock.webhook'), $refundPayload)
            ->assertStatus(404);
    }

    public function test_malformed_non_scalar_webhook_fields_tampered_refund_ref_and_unpublished_event_are_rejected(): void
    {
        $customer = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 1);
        $booking = $this->makePendingBooking($customer, $event, $tier, '500.00', 1);

        // 1. Non-scalar array inputs do not trigger HTTP 500 Array-to-string errors
        $this->postJson(route('payments.mock.webhook'), [
            'provider_reference' => $booking->provider_reference,
            'amount' => ['500.00'],
            'currency' => ['BDT'],
            'timestamp' => ['12345'],
        ])->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Signature not verified']);

        // 2. Tampering refund_reference breaks HMAC verification
        $booking->update(['status' => 'cancelled', 'payment_status' => 'refund_pending']);
        [$refundPayload, $refundSig] = $this->signedWebhook([
            'provider_reference' => $booking->provider_reference,
            'amount' => '500.00',
            'event_type' => 'payment.refunded',
            'refund_reference' => 'RFND-ORIG',
        ]);
        $tamperedRefund = array_merge($refundPayload, ['refund_reference' => 'RFND-TAMPERED']);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $refundSig)
            ->postJson(route('payments.mock.webhook'), $tamperedRefund)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Signature not verified']);
        $this->assertSame('refund_pending', $booking->fresh()->payment_status);

        // 3. Cannot book a cancelled or already-ended event
        $event->update(['status' => 'cancelled']);
        $this->actingAs($customer)->post(route('events.book', $event->id), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
        ])->assertSessionHasErrors('ticket_tier_id');
    }
}
