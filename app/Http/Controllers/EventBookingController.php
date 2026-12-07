<?php

namespace App\Http\Controllers;

use App\Contracts\PaymentGateway;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\User;
use App\Services\PaymentStateService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EventBookingController extends Controller
{
    public function store(Request $request, Event $event, PaymentGateway $gateway): RedirectResponse
    {
        $validated = $request->validate([
            'ticket_tier_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:5'],
            'payment_method' => ['required', 'string', 'in:free,mock_bkash,mock_nagad,mock_card'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        if ($event->status !== 'published' || ($event->ends_at && $event->ends_at->isPast())) {
            throw ValidationException::withMessages([
                'ticket_tier_id' => __('Bookings are not available for this event.'),
            ]);
        }

        $userId = (int) auth()->id();
        $idempotencyKey = isset($validated['idempotency_key']) && trim($validated['idempotency_key']) !== ''
            ? trim($validated['idempotency_key'])
            : Str::uuid()->toString();

        $fingerprint = hash('sha256', json_encode([
            'event_id' => (int) $event->id,
            'ticket_tier_id' => (int) $validated['ticket_tier_id'],
            'quantity' => (int) $validated['quantity'],
            'payment_method' => (string) $validated['payment_method'],
        ]));

        $currency = strtoupper((string) config('nightlife.currency', 'BDT'));

        try {
            $result = DB::transaction(function () use ($validated, $event, $userId, $idempotencyKey, $fingerprint, $currency) {
                // Global lock hierarchy: users -> events -> event_bookings -> event_ticket_tiers.
                // Locking the user row serializes concurrent checkout requests by the same user,
                // and locking the parent event row prevents race conditions without locking aggregate SUM().
                User::whereKey($userId)->lockForUpdate()->firstOrFail();
                $lockedEvent = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

                if ($lockedEvent->status !== 'published' || ($lockedEvent->ends_at && $lockedEvent->ends_at->isPast())) {
                    throw ValidationException::withMessages([
                        'ticket_tier_id' => __('Bookings are not available for this event.'),
                    ]);
                }

                $existing = EventBooking::where('user_id', $userId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    if ($existing->request_fingerprint && ! hash_equals($existing->request_fingerprint, $fingerprint)) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => __('Idempotency key cannot be reused with different booking details.'),
                        ]);
                    }

                    return ['existing' => true, 'booking' => $existing];
                }

                $now = now();
                $existingUserTickets = (int) EventBooking::where('user_id', $userId)
                    ->where('event_id', $lockedEvent->id)
                    ->where('ticket_tier_id', (int) $validated['ticket_tier_id'])
                    ->whereIn('status', ['confirmed', 'checked_in', 'pending_payment'])
                    ->whereNotIn('payment_status', ['cancelled', 'refund_pending', 'refunded', 'expired'])
                    ->where(function ($query) use ($now) {
                        $query->where('status', '!=', 'pending_payment')
                            ->orWhereNull('payment_expires_at')
                            ->orWhere('payment_expires_at', '>', $now);
                    })
                    ->sum('quantity');

                /** @var EventTicketTier|null $tier */
                $tier = EventTicketTier::where('id', $validated['ticket_tier_id'])
                    ->where('event_id', $lockedEvent->id)
                    ->lockForUpdate()
                    ->first();

                if (! $tier) {
                    throw ValidationException::withMessages([
                        'ticket_tier_id' => __('Invalid ticket tier selected for this event.'),
                    ]);
                }

                $requestedQty = (int) $validated['quantity'];
                $maxPerUser = (int) $tier->max_per_user;
                $remainingAllowed = max(0, $maxPerUser - $existingUserTickets);

                if (($existingUserTickets + $requestedQty) > $maxPerUser) {
                    $message = $remainingAllowed > 0
                        ? __('You can only book :remaining more ticket(s) for this tier (limit :max per user).', [
                            'remaining' => $remainingAllowed,
                            'max' => $maxPerUser,
                        ])
                        : __('You have reached the maximum cumulative limit of :max tickets per user for this tier.', [
                            'max' => $maxPerUser,
                        ]);

                    throw ValidationException::withMessages([
                        'quantity' => $message,
                    ]);
                }

                if (($tier->booked_count + $requestedQty) > $tier->capacity) {
                    $remaining = max(0, $tier->capacity - $tier->booked_count);
                    throw ValidationException::withMessages([
                        'quantity' => __('Only :count tickets remaining for this tier.', ['count' => $remaining]),
                    ]);
                }

                $unitMinor = PaymentStateService::parseMinorUnits($tier->getRawOriginal('price') ?? $tier->price);
                if ($unitMinor === null) {
                    throw ValidationException::withMessages([
                        'ticket_tier_id' => __('Invalid ticket tier pricing configuration.'),
                    ]);
                }

                $totalMinor = $unitMinor * $requestedQty;
                if ($totalMinor > 0 && $validated['payment_method'] === 'free') {
                    throw ValidationException::withMessages([
                        'payment_method' => __('Paid ticket tiers require a configured payment method.'),
                    ]);
                }
                if ($totalMinor > 0 && config('nightlife.payments_driver', 'none') === 'none') {
                    throw ValidationException::withMessages([
                        'payment_method' => __('Paid ticketing is not enabled. This event cannot be booked until a verified payment provider is configured.'),
                    ]);
                }

                $paymentStatus = $totalMinor <= 0 ? 'free' : 'pending';
                $status = $totalMinor <= 0 ? 'confirmed' : 'pending_payment';

                $tier->increment('booked_count', $requestedQty);

                $booking = EventBooking::create([
                    'user_id' => $userId,
                    'event_id' => $event->id,
                    'ticket_tier_id' => $tier->id,
                    'quantity' => $requestedQty,
                    'unit_price' => PaymentStateService::formatMinorUnits($unitMinor),
                    'total_price' => PaymentStateService::formatMinorUnits($totalMinor),
                    'payment_method' => $validated['payment_method'],
                    'payment_status' => $paymentStatus,
                    'status' => $status,
                    'currency' => $currency,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'payment_expires_at' => $totalMinor > 0 ? now()->addMinutes(10) : null,
                ]);

                return ['existing' => false, 'booking' => $booking];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Concurrent request inserted the same (user_id, idempotency_key); return cleanly without leaking DB exceptions.
            $existing = EventBooking::where('user_id', $userId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if ($existing->request_fingerprint && ! hash_equals($existing->request_fingerprint, $fingerprint)) {
                    return redirect()->back()->withInput()->withErrors([
                        'idempotency_key' => __('Idempotency key cannot be reused with different booking details.'),
                    ]);
                }

                return redirect()->route('events.bookings.show', $existing->booking_reference)
                    ->with('status', __('Existing booking returned.'));
            }

            return redirect()->back()->withInput()->withErrors([
                'ticket_tier_id' => __('Could not complete booking due to a concurrent submission. Please try again.'),
            ]);
        }

        /** @var EventBooking $booking */
        $booking = $result['booking'];

        if ($result['existing']) {
            return redirect()->route('events.bookings.show', $booking->booking_reference)
                ->with('status', __('Existing booking returned.'));
        }

        $totalMinor = PaymentStateService::parseMinorUnits($booking->getRawOriginal('total_price') ?? $booking->total_price) ?? 0;

        if ($totalMinor > 0) {
            $gatewayResult = $gateway->createPending($booking);
            if (($gatewayResult['status'] ?? null) === 'ticketing_not_enabled') {
                DB::transaction(function () use ($booking) {
                    $locked = EventBooking::whereKey($booking->id)->lockForUpdate()->first();
                    if (! $locked || $locked->isCancelled()) {
                        return;
                    }
                    $locked->update(['status' => 'cancelled', 'payment_status' => 'cancelled']);
                    if ($locked->ticket_tier_id) {
                        $tier = EventTicketTier::whereKey($locked->ticket_tier_id)->lockForUpdate()->first();
                        if ($tier) {
                            $decrement = min($tier->booked_count, $locked->quantity);
                            if ($decrement > 0) {
                                $tier->decrement('booked_count', $decrement);
                            }
                        }
                    }
                }, 3);

                return redirect()->back()->withErrors([
                    'payment_method' => __('Paid ticketing is not enabled. This event cannot be booked until a verified payment provider is configured.'),
                ]);
            }

            return redirect()
                ->route('events.bookings.show', $booking->booking_reference)
                ->with('status', __('Reservation created. Payment is pending confirmation before your pass becomes active.'));
        }

        return redirect()
            ->route('events.bookings.show', $booking->booking_reference)
            ->with('status', __('Ticket confirmed! Here is your NightLifeBD Event Pass.'));
    }

    public function show(string $reference): View
    {
        $booking = EventBooking::where('booking_reference', $reference)
            ->with(['event.venue.scores', 'ticketTier', 'user'])
            ->firstOrFail();

        $user = auth()->user();
        $isOwner = $user && $user->id === $booking->user_id;
        $isOrganizer = $user && $booking->event->organizer_id === $user->id;
        $isStaff = $user && $user->isStaff();

        abort_unless($isOwner || $isOrganizer || $isStaff, 403);

        return view('events.pass', [
            'booking' => $booking,
            'event' => $booking->event,
            'tier' => $booking->ticketTier,
        ]);
    }

    public function mockWebhook(Request $request, PaymentGateway $gateway)
    {
        if (app()->isProduction() || ! config('nightlife.demo_enabled') || config('nightlife.payments_driver') !== 'mock') {
            return response()->json(['status' => 'rejected', 'message' => 'Mock payments unavailable'], 404);
        }

        $result = $gateway->handleWebhook($request);

        return response()->json($result, ($result['status'] ?? null) === 'rejected' ? 422 : 200);
    }

    public function mine(): View
    {
        $bookings = auth()->user()
            ->eventBookings()
            ->with(['event.venue', 'ticketTier'])
            ->latest()
            ->paginate(10);

        return view('events.my-bookings', [
            'bookings' => $bookings,
        ]);
    }

    public function cancel(Request $request, EventBooking $booking, PaymentStateService $states): RedirectResponse
    {
        abort_unless(auth()->id() === $booking->user_id, 403);

        $outcome = $states->cancelBooking($booking, (int) ($request->user()?->id ?? auth()->id()));

        return match ($outcome['outcome']) {
            'already_cancelled' => back()->with('error', __('Booking is already cancelled.')),
            'checked_in' => back()->with('error', __('Cannot cancel a ticket that has already been checked in.')),
            'event_started' => back()->with('error', __('Cannot cancel ticket for an event that has already started.')),
            'invalid_state' => back()->with('error', __('Booking cannot be cancelled in its current payment state.')),
            'cancelled' => $outcome['refund_initiated']
                ? back()->with('status', __('Ticket reservation cancelled. Refund is pending payment provider confirmation.'))
                : back()->with('status', __('Ticket reservation cancelled successfully.')),
            default => back()->with('error', __('Unable to cancel booking.')),
        };
    }
}
