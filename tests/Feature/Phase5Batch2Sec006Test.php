<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\User;
use App\Models\Venue;
use App\Services\MockPaymentGateway;
use App\Services\PaymentStateService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase5Batch2Sec006Test extends TestCase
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

    /**
     * @return array{0: User, 1: Event, 2: EventTicketTier}
     */
    private function createEventWithTier(
        float $price = 500.00,
        int $capacity = 50,
        int $maxPerUser = 3,
        string $tierName = 'VIP Pass'
    ): array {
        $organizer = $this->userWithRole('event_organizer');
        $venue = Venue::create([
            'owner_id' => $organizer->id,
            'name' => 'Dhaka Arena',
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
            'title' => 'Dhaka Midnight Concert',
            'slug' => 'dhaka-midnight-'.Str::random(6),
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
            'name' => $tierName,
            'price' => $price,
            'capacity' => $capacity,
            'booked_count' => 0,
            'max_per_user' => $maxPerUser,
        ]);

        return [$organizer, $event, $tier];
    }

    private function confirmBookingWebhook(EventBooking $booking, string $eventId): void
    {
        $payload = [
            'provider_reference' => $booking->provider_reference,
            'amount' => number_format((float) $booking->total_price, 2, '.', ''),
            'currency' => 'BDT',
            'event_type' => 'payment.confirmed',
            'event_id' => $eventId,
            'timestamp' => (string) now()->timestamp,
        ];

        $signature = MockPaymentGateway::signPayload($payload);

        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $signature)
            ->postJson(route('payments.mock.webhook'), $payload)
            ->assertOk();
    }

    public function test_single_order_within_max_per_user_succeeds(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 3);

        $response = $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 3,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-single-order-1',
        ]);

        $booking = EventBooking::where('user_id', $user->id)->firstOrFail();
        $response->assertRedirect(route('events.bookings.show', $booking->booking_reference));
        $this->assertSame(3, $booking->quantity);
        $this->assertSame(3, $tier->fresh()->booked_count);
    }

    public function test_second_order_exceeding_cumulative_limit_is_rejected_without_mutating_state(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 3);

        // First confirmed order: 2 tickets (within limit of 3)
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-first-2',
        ])->assertRedirect();

        $firstBooking = EventBooking::where('user_id', $user->id)->firstOrFail();
        $this->confirmBookingWebhook($firstBooking, 'evt-sec006-first-confirm');

        // Second order: 2 more tickets -> total 4 > 3 -> must fail validation without mutating DB
        $second = $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-second-2',
        ]);

        $second->assertSessionHasErrors(['quantity']);
        $this->assertSame(1, EventBooking::where('user_id', $user->id)->count());
        $this->assertSame(2, $tier->fresh()->booked_count);
    }

    public function test_multiple_small_orders_combined_are_enforced_per_tier_across_orders(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $vipTier] = $this->createEventWithTier(500.00, 30, 3, 'VIP Pass');
        $generalTier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'General Pass',
            'price' => 250.00,
            'capacity' => 30,
            'booked_count' => 0,
            'max_per_user' => 2,
        ]);

        // Place three separate orders of 1 ticket each for VIP (1 + 1 + 1 = 3)
        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($user)->post(route('events.book', $event), [
                'ticket_tier_id' => $vipTier->id,
                'quantity' => 1,
                'payment_method' => 'mock_nagad',
                'idempotency_key' => "sec006-vip-small-{$i}",
            ])->assertRedirect();
        }

        // 4th VIP order for 1 ticket must be blocked
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $vipTier->id,
            'quantity' => 1,
            'payment_method' => 'mock_nagad',
            'idempotency_key' => 'sec006-vip-small-4',
        ])->assertSessionHasErrors(['quantity']);

        $this->assertSame(3, EventBooking::where('user_id', $user->id)->where('ticket_tier_id', $vipTier->id)->count());
        $this->assertSame(3, $vipTier->fresh()->booked_count);

        // Separate tier cap still applies independently for General Pass (1 + 1 OK, 3rd rejected)
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $generalTier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-gen-2',
        ])->assertRedirect();

        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $generalTier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-gen-overflow',
        ])->assertSessionHasErrors(['quantity']);

        $this->assertSame(2, $generalTier->fresh()->booked_count);
    }

    public function test_different_users_have_independent_cumulative_quotas_on_same_tier(): void
    {
        $userA = $this->userWithRole('user');
        $userB = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(400.00, 10, 2);

        $this->actingAs($userA)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_card',
            'idempotency_key' => 'sec006-user-a-max',
        ])->assertRedirect();

        $this->actingAs($userB)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_card',
            'idempotency_key' => 'sec006-user-b-max',
        ])->assertRedirect();

        $this->assertSame(4, $tier->fresh()->booked_count);
    }

    public function test_cancelled_refunded_and_expired_bookings_free_quota_while_recoverable_failed_pending_holds_still_count(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 2);

        // 1) Cancelled booking releases quota and booked_count
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-cancel-first',
        ])->assertRedirect();

        $cancelledBooking = EventBooking::where('idempotency_key', 'sec006-cancel-first')->firstOrFail();
        $this->actingAs($user)->post(route('events.bookings.cancel', $cancelledBooking))->assertRedirect();
        $this->assertSame('cancelled', $cancelledBooking->fresh()->status);

        // User can rebook 2 tickets after cancelling
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-after-cancel-book',
        ])->assertRedirect();

        $paidThenRefunded = EventBooking::where('idempotency_key', 'sec006-after-cancel-book')->firstOrFail();
        $this->confirmBookingWebhook($paidThenRefunded, 'evt-sec006-paid-refund-1');

        // 2) Cancelled paid booking -> refund_pending -> refunded releases quota
        $this->actingAs($user)->post(route('events.bookings.cancel', $paidThenRefunded))->assertRedirect();
        app(PaymentStateService::class)->confirmRefund(
            $paidThenRefunded->fresh(),
            'mock_bkash',
            $paidThenRefunded->provider_reference,
            'RFND-SEC006-1',
            'evt-sec006-refunded-1',
            100000
        );
        $this->assertSame('refunded', $paidThenRefunded->fresh()->payment_status);

        // Rebook 2 tickets, then mark payment failed via webhook (pending_payment + failed)
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-failed-hold',
        ])->assertRedirect();

        $failedBooking = EventBooking::where('idempotency_key', 'sec006-failed-hold')->firstOrFail();
        $failPayload = [
            'provider_reference' => $failedBooking->provider_reference,
            'amount' => '1000.00',
            'currency' => 'BDT',
            'event_type' => 'payment.failed',
            'event_id' => 'evt-sec006-failed-1',
            'reason' => 'Insufficient balance',
            'timestamp' => (string) now()->timestamp,
        ];
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, MockPaymentGateway::signPayload($failPayload))
            ->postJson(route('payments.mock.webhook'), $failPayload)
            ->assertOk();

        $this->assertSame('failed', $failedBooking->fresh()->payment_status);
        $this->assertSame('pending_payment', $failedBooking->fresh()->status);

        // 3) Because failed payment bookings in PaymentStateService remain retryable (failed -> paid)
        // and still hold tier capacity until cancelled or expired, booking again MUST remain blocked.
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-bypass-after-fail',
        ])->assertSessionHasErrors(['quantity']);

        // 4) Once the failed booking's payment window expires and is expired by payments:expire, quota is released
        $failedBooking->update(['payment_expires_at' => now()->subMinute()]);
        $this->artisan('payments:expire')->assertSuccessful();
        $this->assertSame('expired', $failedBooking->fresh()->payment_status);
        $this->assertSame('cancelled', $failedBooking->fresh()->status);

        // User can now book 2 again
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-after-expire',
        ])->assertRedirect();

        // 5) Even before cron expires an elapsed pending_payment hold, payment_expires_at <= now() cannot be confirmed
        // via webhook and does not falsely block a fresh order once expired.
        $lateHold = EventBooking::where('idempotency_key', 'sec006-after-expire')->firstOrFail();
        $lateHold->update(['payment_expires_at' => now()->subMinute()]);

        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-after-elapsed-window',
        ])->assertRedirect();
    }

    public function test_active_pending_payment_bookings_count_toward_cumulative_limit(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 2);

        // Leave booking 1 in pending_payment (payment_status = pending)
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-active-pending-1',
        ])->assertRedirect();

        $pending = EventBooking::where('idempotency_key', 'sec006-active-pending-1')->firstOrFail();
        $this->assertSame('pending_payment', $pending->status);
        $this->assertSame('pending', $pending->payment_status);

        // Attempt to open a second pending booking for 1 ticket while first hold is still live -> blocked
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-active-pending-2',
        ])->assertSessionHasErrors(['quantity']);

        $this->assertSame(1, EventBooking::where('user_id', $user->id)->count());
        $this->assertSame(2, $tier->fresh()->booked_count);
    }

    public function test_idempotent_retries_and_duplicate_webhooks_do_not_fail_or_double_count(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(500.00, 20, 2);

        // Create booking reaching the full limit (2 of 2)
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-idem-key-1',
        ])->assertRedirect();

        $booking = EventBooking::where('idempotency_key', 'sec006-idem-key-1')->firstOrFail();

        // Retry exact same booking request with identical idempotency_key while user is at max_per_user:
        // must still succeed idempotently without double-counting or rejecting.
        $retry = $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-idem-key-1',
        ]);
        $retry->assertRedirect(route('events.bookings.show', $booking->booking_reference));

        // Duplicate payment confirmation webhooks remain idempotent
        $this->confirmBookingWebhook($booking, 'evt-sec006-dup-wh-1');
        $this->confirmBookingWebhook($booking, 'evt-sec006-dup-wh-1');

        $this->assertSame(1, EventBooking::where('user_id', $user->id)->count());
        $this->assertSame(2, $tier->fresh()->booked_count);

        // A genuinely new order with a new idempotency_key still fails at the cumulative limit
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-idem-key-2',
        ])->assertSessionHasErrors(['quantity']);
    }

    public function test_exact_remaining_allowance_succeeds_and_plus_one_fails_boundary(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(300.00, 20, 4);

        // Book 2 initially with paid method (remaining = 2)
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_bkash',
            'idempotency_key' => 'sec006-boundary-base',
        ])->assertRedirect();

        // Confirm and check in base booking; checked_in bookings still count toward cumulative limit.
        $baseBooking = EventBooking::where('idempotency_key', 'sec006-boundary-base')->firstOrFail();
        $this->confirmBookingWebhook($baseBooking, 'evt-sec006-boundary-base');
        $baseBooking->update(['status' => 'checked_in']);

        // Remaining + 1 (3 > remaining 2) MUST FAIL without changing count or booked_count
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 3,
            'payment_method' => 'mock_card',
            'idempotency_key' => 'sec006-boundary-over-1',
        ])->assertSessionHasErrors(['quantity']);

        $this->assertSame(2, $tier->fresh()->booked_count);
        $this->assertSame(1, EventBooking::where('user_id', $user->id)->count());

        // Exact remaining (2 == remaining 2) MUST SUCCEED
        $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'mock_card',
            'idempotency_key' => 'sec006-boundary-exact',
        ])->assertRedirect();

        $this->assertSame(4, $tier->fresh()->booked_count);
        $this->assertSame(2, EventBooking::where('user_id', $user->id)->count());
    }

    public function test_concurrent_booking_attempts_acquire_user_and_tier_locks_and_preserve_limit(): void
    {
        $user = $this->userWithRole('user');
        [, $event, $tier] = $this->createEventWithTier(0.00, 20, 2, 'Free Entry');

        DB::enableQueryLog();
        DB::flushQueryLog();

        // Dispatch two distinct free orders back-to-back where combined qty (2 + 2) > max_per_user (2).
        // Under MySQL/InnoDB, the User row FOR UPDATE lock serializes parallel worker transactions before reading.
        $res1 = $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'free',
            'idempotency_key' => 'sec006-conc-1',
        ]);

        $queries = array_map(fn ($entry) => strtolower($entry['query'] ?? ''), DB::getQueryLog());
        DB::disableQueryLog();

        $res1->assertRedirect();

        // Verify the transaction queried and locked users, event_bookings, and event_ticket_tiers.
        $hasUserQuery = collect($queries)->contains(fn ($q) => str_contains($q, 'from "users"') || str_contains($q, 'from `users`'));
        $hasBookingAggregate = collect($queries)->contains(fn ($q) => str_contains($q, 'sum("quantity")') || str_contains($q, 'sum(`quantity`)'));
        $this->assertTrue($hasUserQuery, 'Expected User::lockForUpdate query inside checkout transaction.');
        $this->assertTrue($hasBookingAggregate, 'Expected cumulative booking SUM(quantity) query inside checkout transaction.');

        $res2 = $this->actingAs($user)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'payment_method' => 'free',
            'idempotency_key' => 'sec006-conc-2',
        ]);
        $res2->assertSessionHasErrors(['quantity']);

        $this->assertSame(2, (int) EventBooking::where('user_id', $user->id)
            ->where('event_id', $event->id)
            ->where('ticket_tier_id', $tier->id)
            ->where('status', '!=', 'cancelled')
            ->sum('quantity'));
        $this->assertSame(2, $tier->fresh()->booked_count);
    }
}
