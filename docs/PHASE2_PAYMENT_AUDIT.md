# NightLifeBD — Phase 2 Payment & Event Booking Baseline Audit

**Date**: December 1, 2026  
**Scope**: `PaymentGateway`, `MockPaymentGateway`, `NonePaymentGateway`, `EventBookingController`, `EventModerationController`, `ExpirePaymentBookings`, `ProfileController`, `EventBooking`, `PaymentEvent`, `EventTicketTier`, migrations, routes, and ticket Blade views.

---

## 1. Confirmed Vulnerabilities & Integrity Gaps

| ID | Area | Severity | Evidence in Code | Proposed Fix |
| :--- | :--- | :--- | :--- | :--- |
| **P2-01** | Amount & Currency Validation (`MockPaymentGateway`) | **High** | `handleWebhook()` skips amount/currency checks when omitted (`$request->filled(...)`), compares via floating-point `<`, and permits overpayments. | Use decimal-safe minor-unit integer arithmetic (`toMinorUnits()`), require `amount` & `currency`, enforce exact equality (`===`), reject malformed/negative/non-decimal values, and strictly verify `currency` against booking/configured currency. |
| **P2-02** | Signature Coverage & Replay Window (`MockPaymentGateway`, `routes/web.php`) | **High** | HMAC only signs `provider_reference`, leaving `amount`, `currency`, `event_type`, `event_id`, and `timestamp` unsigned and tamperable; webhook route `/webhooks/payments/mock` lacks `throttle` middleware; `config/nightlife.php` defaults `payments_driver` to `'mock'`. | Sign canonical payload fields (`provider_reference\|amount\|currency\|event_type\|event_id\|timestamp`), enforce `timestamp` freshness window (±300s), require non-empty `event_id`, throttle webhook route, keep mock strictly isolated to `demo_enabled && payments_driver === 'mock'`, and default `payments_driver` to `'none'`. |
| **P2-03** | Missing Payment State Machine (`PaymentStateService`) | **High** | Payment/booking status transitions are scattered across `EventBookingController`, `MockPaymentGateway`, and `ExpirePaymentBookings` with ad-hoc checks and no `processing` or `failed` transition validation or `refunded` completion workflow. | Centralize valid transitions (`pending`, `processing`, `paid`, `failed`, `refund_pending`, `refunded`, `cancelled`, `expired`, `free`) in `App\Services\PaymentStateService` inside `DB::transaction(..., 3)` + `lockForUpdate()`, rejecting downgrades and recording rejected transitions. |
| **P2-04** | Webhook Idempotency & Concurrency (`MockPaymentGateway`, `payment_events`) | **High** | `payment_events` lacks `provider_event_id` unique constraint; `handleWebhook()` executes without `DB::transaction` or `lockForUpdate()`, permitting concurrent duplicate events and `UniqueConstraintViolationException` exposure. | Add `provider_event_id` with `unique(['provider', 'provider_event_id'])` on `payment_events`; run `handleWebhook()` inside `DB::transaction(..., 3)` locking `EventBooking` (`lockForUpdate()`); return idempotently on duplicate `event_id` without exposing DB errors. |
| **P2-05** | Booking Idempotency Race & Fingerprint Conflict (`EventBookingController`, `event_bookings`) | **Medium** | `EventBookingController::store()` queries `idempotency_key` before `DB::transaction()`, `event_bookings.idempotency_key` is globally unique rather than scoped to `user_id`, and reusing a key with different booking parameters silently returns the wrong booking or crashes on race. | Add `request_fingerprint` and scope uniqueness to `(user_id, idempotency_key)`; perform idempotency lookup + fingerprint check inside `DB::transaction(..., 3)` with `lockForUpdate()` and catch `UniqueConstraintViolationException` cleanly; lock tier before decrement on `ticketing_not_enabled`. |
| **P2-06** | Expiration vs Payment Confirmation Race (`ExpirePaymentBookings`, `MockPaymentGateway`) | **High** | `ExpirePaymentBookings` reads stale un-locked `$booking` records and updates them without `lockForUpdate()` on `EventBooking` or `EventTicketTier`, risking cancellation of a concurrently paid booking. `MockPaymentGateway` also ignores `payment_expires_at->isPast()` before cron expires the booking. | Lock `EventBooking` then `EventTicketTier` (consistent lock order) inside `DB::transaction(..., 3)` in `ExpirePaymentBookings`; reject expired `payment_expires_at` payments in `MockPaymentGateway` while recording a verified late-reconciliation `PaymentEvent` (`requires_reconciliation: true`). |
| **P2-07** | Refund Completion & Double-Cancel Feedback (`EventBookingController`, `MockPaymentGateway`) | **Medium** | No authoritative gateway refund webhook (`payment.refunded`) updates `refund_pending` -> `refunded` with `refund_reference` / `refunded_at`; concurrent double-cancel flashes success when early return triggers inside `DB::transaction`. | Add `payment.refunded` authoritative webhook transition in `PaymentStateService::confirmRefund()`, storing `refund_reference` and `refunded_at`; return explicit cancellation outcome from `DB::transaction` in `cancel()`. |
| **P2-08** | Inaccurate Booking Status Messages (`EventBookingController`, `pass.blade.php`, `my-bookings.blade.php`) | **Medium** | `EventBookingController::store()` flashes *"Ticket confirmed! Here is your NightLifeBD Event Pass."* even for `pending_payment` bookings; `pass.blade.php` and `my-bookings.blade.php` render **"Confirmed · Ready for Scan"** and **"Total Paid"** for `pending_payment`, `refund_pending`, and `refunded` tickets. | Display accurate payment/booking status text and badges (`pending_payment`, `processing`, `paid`/`confirmed`, `failed`, `cancelled`, `expired`, `refund_pending`, `refunded`) in `EventBookingController` flashes and Blade views; withhold active QR pass confirmation notice until paid/free. |

---

## 2. Existing Protections Verified (Do Not Break)

- **Seat Capacity Locking (`EventBookingController::store`)**: Uses `EventTicketTier::lockForUpdate()` inside `DB::transaction()`, enforcing `max_per_user` and `capacity`.
- **Gate Check-In Guard & Concurrency (`EventModerationController::verifyCheckIn`)**: Rejects `pending`, `expired`, `refunded`, `refund_pending`, `cancelled` tickets with HTTP 422, and uses atomic conditional `UPDATE ... WHERE status = 'confirmed'` returning 409 on double scans.
- **Stage 4 Webhook Replay & Late Rejection (`MockPaymentGateway`)**: Rejects unverified HMAC signatures (`hash_equals`), records `payment.failed` / `payment.rejected_late` / `payment.amount_mismatch`, refuses to revive cancelled/expired bookings, and prevents duplicate confirmation when `payment_status === 'paid'`.
- **Safe Clamped Decrement (`ExpirePaymentBookings`, `ProfileController::destroy`, `EventBookingController::cancel`)**: Clamps capacity restoration via `min($tier->booked_count, $booking->quantity)`.
- **None Driver Isolation (`AppServiceProvider`, `EventBookingController`)**: Paid tiers fail cleanly when `payments_driver === 'none'` or `demo_enabled === false`; `/webhooks/payments/mock` returns 404 when disabled.
- **Pass Authorization (`EventBookingController::show`, `cancel`)**: Restricts pass access to owner, event organizer, or staff; restricts cancellation to booking owner (`abort_unless(auth()->id() === $booking->user_id, 403)`).

---

## 3. False Positives / Out-of-Scope Real Provider Claims

- **Live MFS Protocol (bKash/Nagad/SSLCommerz)**: No real third-party payment SDK or merchant API credentials exist in the codebase (`payments_driver` supports only `none` and `mock`). **Mock HMAC signatures must never be treated as proof of a real financial settlement.** Production payment integration remains an external milestone requiring official merchant API integration.
- **Server Price Trust**: `EventBookingController::store()` already computes `unit_price` and `total_price` strictly from the locked `EventTicketTier` database row rather than client form input (verified safe, will preserve using decimal-safe precision).

---

## 4. Missing Test Coverage Identified

- Exact amount, overpayment, missing amount, malformed amount (`abc`, `-10`, `100.123`).
- Missing currency, lowercase/mismatch currency, invalid/empty `provider_reference`.
- Tampered signed fields (amount/currency/event_type/timestamp changed after signing) and expired/replayed webhook timestamps.
- Duplicate `provider_event_id` idempotency, payment -> failure -> retry transition, invalid state transitions (`paid` -> `pending`, `refunded` -> `paid`, `cancelled` -> `paid`).
- Booking `idempotency_key` reuse with mismatched payload (conflict detection) and per-user scoping (`user A` vs `user B` sharing same key), plus concurrent race error handling.
- Payment vs `payments:expire` race and late payment arriving after `payment_expires_at` before cron execution.
- Authoritative refund confirmation lifecycle (`refund_pending` -> `refunded` via signed `payment.refunded` webhook vs unauthorized/client attempt).
- Booking flash message accuracy (`pending_payment` vs free `confirmed`) and pass/my-bookings view badges.
