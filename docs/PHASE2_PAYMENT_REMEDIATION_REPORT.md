# NightLifeBD — Phase 2 Payment & Event Booking Integrity Remediation Report

**Date**: December 1, 2026  
**Scope**: Complete payment and event booking lifecycle (`PaymentGateway`, `MockPaymentGateway`, `NonePaymentGateway`, `PaymentStateService`, `EventBookingController`, `ExpirePaymentBookings`, `EventBooking`, `PaymentEvent`, migrations, routes, and ticket views).  
**Status**: Completed & Verified (Phase 1 protections preserved intact).

---

## 1. Original Findings

- Missing required amount/currency checks and floating-point `<` comparison in webhook confirmation.
- Partial HMAC signature covering only `provider_reference`, omitting signed fields (`amount`, `currency`, `event_type`, `event_id`, `timestamp`) and lacking replay timestamp validation or route throttling.
- Scattered, unguarded payment/booking state transitions without an explicit state machine or authoritative refund-completion transition.
- Missing persistent provider webhook event deduplication (`provider_event_id`) and missing `lockForUpdate()` transaction in webhook processing.
- Pre-transaction booking `idempotency_key` check with global uniqueness rather than `(user_id, idempotency_key)` scoping, missing payload conflict detection, and unhandled `UniqueConstraintViolationException` race risk.
- Expiration command (`payments:expire`) vs webhook confirmation race condition (`ExpirePaymentBookings` lacking `EventBooking` and `EventTicketTier` row locks; `MockPaymentGateway` ignoring elapsed `payment_expires_at`).
- User-facing booking flash message (*"Ticket confirmed! Here is your NightLifeBD Event Pass."*) and pass/bookings views claiming confirmed/paid status for `pending_payment` and `refund_pending` tickets.

## 2. Confirmed Findings

All items **P2-01** through **P2-08** documented in `docs/PHASE2_PAYMENT_AUDIT.md` were confirmed in source code and database schema inspection.

## 3. Existing Protections Preserved

- `EventTicketTier::lockForUpdate()` capacity and `max_per_user` enforcement in `EventBookingController::store()`.
- Gate QR scanner payment-status checks and atomic check-in conditional update (`EventModerationController::verifyCheckIn`).
- Account deletion held-seat release (`ProfileController::destroy`).
- Safe clamped capacity decrement (`min($tier->booked_count, $booking->quantity)`).
- Pass view and cancellation authorization (`$user->id === $booking->user_id`, organizer, or staff).
- Fail-closed `NonePaymentGateway` fallback when `payments_driver=none` or `demo_enabled=false`.

## 4. Root Causes

1. **Optional webhook fields & float math**: `$request->filled(...)` skipped missing amount/currency and `(float)` `<` permitted overpayments and float rounding inaccuracies.
2. **Incomplete HMAC envelope**: Signing only `provider_reference` allowed payload tampering (`amount`, `currency`, `event_type`, `timestamp`) after signature capture.
3. **Unlocked non-transactional handlers**: `MockPaymentGateway::handleWebhook()` and `ExpirePaymentBookings::handle()` mutated `EventBooking` / `EventTicketTier` without a consistent lock order (`EventBooking` -> `EventTicketTier`), creating expiration/payment/double-event races.
4. **Global idempotency index & pre-TX lookup**: `event_bookings.idempotency_key` had a table-wide unique index checked before `DB::transaction()`, with no fingerprint verification.
5. **Unconditional UI messages**: `EventBookingController::store()`, `pass.blade.php`, and `my-bookings.blade.php` treated non-cancelled/non-checked-in bookings as confirmed passes.

## 5. Files Modified / Added

### Added
- `app/Services/PaymentStateService.php` — Decimal-safe monetary parsing (`parseMinorUnits` / `formatMinorUnits`), finite payment state machine (`ALLOWED_TRANSITIONS`), and transactional locked transitions (`markProcessing`, `confirmPayment`, `failPayment`, `confirmRefund`, `expirePendingBooking`, `cancelBooking`).
- `database/migrations/2026_12_01_000003_harden_payment_events_and_booking_idempotency.php` — Schema & uniqueness hardening.
- `docs/PHASE2_PAYMENT_AUDIT.md` — Baseline Phase 2 audit report.
- `docs/PHASE2_PAYMENT_REMEDIATION_REPORT.md` — This final Phase 2 report.
- `tests/Feature/Phase2PaymentAndBookingIntegrityTest.php` — 12 comprehensive Phase 2 regression tests.

### Modified
- `app/Services/MockPaymentGateway.php` — Strict canonical HMAC verification (`provider_reference|amount|currency|event_type|event_id|timestamp`), ±300s timestamp window, exact minor-unit equality, currency verification, `PaymentStateService` delegation, and strict non-production/demo isolation.
- `app/Http/Controllers/EventBookingController.php` — Transactional `(user_id, idempotency_key)` + `request_fingerprint` conflict validation, `UniqueConstraintViolationException` race handling, decimal-safe pricing, locked rollback on `ticketing_not_enabled`, `PaymentStateService::cancelBooking()`, accurate status flash messages, and production block on `mockWebhook`.
- `app/Console/Commands/ExpirePaymentBookings.php` — Delegates expiration to `PaymentStateService::expirePendingBooking()` with `EventBooking` -> `EventTicketTier` locking.
- `app/Models/EventBooking.php` & `app/Models/PaymentEvent.php` — `decimal:2` & datetime casts, `paymentEvents()` relation, and explicit state helper methods (`isPendingPayment()`, `isPaymentFailed()`, `isPaid()`, `isRefundPending()`, `isRefunded()`, `isExpired()`, `isActivePass()`).
- `app/Providers/AppServiceProvider.php` & `routes/web.php` — Added `payment-webhook` rate limiter (`60/min` per IP) on `/webhooks/payments/mock` and blocked `MockPaymentGateway` resolution in `production`.
- `config/nightlife.php` & `.env.example` — Changed default `payments_driver` from `'mock'` to `'none'`; added `currency` (`BDT`) and `mock_webhook_secret`.
- `resources/views/events/pass.blade.php` & `resources/views/events/my-bookings.blade.php` — Accurate labels and badges for all payment/booking lifecycle states (`pending_payment`, `processing`, `failed`, `refund_pending`, `refunded`, `expired`, `cancelled`, `confirmed`, `checked_in`).
- `tests/Feature/EventBookingAndSafetyTest.php` & `tests/Feature/Stage4ProductionSecurityTest.php` — Updated mock webhook test payloads to supply complete required fields (`amount`, `currency`, `event_id`, `timestamp`) and canonical `MockPaymentGateway::signPayload()` signatures without altering any security assertions.

## 6. Migrations Added

- `2026_12_01_000003_harden_payment_events_and_booking_idempotency.php`:
  - `event_bookings`: replaces global `event_bookings_idempotency_key_unique` with `event_bookings_user_idempotency_unique` on `(user_id, idempotency_key)`, and adds `request_fingerprint` (`varchar(64)`), `refund_reference` (`varchar(120)`), and `refunded_at` (`timestamp`).
  - `payment_events`: adds `provider_event_id` (`varchar(120)`), `status_reason` (`varchar(255)`), unique index `payment_events_provider_event_unique` on `(provider, provider_event_id)`, and index `payment_events_booking_type_idx` on `(event_booking_id, event_type)`.
  - Verified clean execution of `migrate`, `migrate:rollback --step=1`, and re-`migrate`. *(Note: rollback restores global `idempotency_key` uniqueness only assuming no cross-user identical keys exist.)*

## 7. Payment Lifecycle Changes

- Centralized transitions: `pending` -> `processing` / `paid` / `failed` / `cancelled` / `expired`; `processing` -> `paid` / `failed` / `cancelled` / `expired`; `failed` -> `processing` / `paid` / `cancelled` / `expired`; `paid` -> `refund_pending`; `refund_pending` -> `refunded`. Terminal states: `refunded`, `cancelled`, `expired`. Free bookings remain `free` -> `cancelled`.
- Minor-unit integer arithmetic (`100` paisa per BDT) prevents float precision mismatch and rejects underpayments, overpayments, negative values, >2 decimal places, and wrong currencies.
- Rejected transitions and late payments record audit/reconciliation events (`payment.invalid_transition`, `payment.rejected_late` with `requires_reconciliation: true`, `payment.rejected_replay`, `payment.amount_mismatch`, `payment.currency_mismatch`).

## 8. Booking Lifecycle Changes

- Paid bookings start in `pending_payment` / `pending` with a 10-minute `payment_expires_at` hold and display pending payment status rather than confirmed pass messages.
- Refunds transition `paid` -> `refund_pending` on user cancellation and only move to `refunded` (with `refund_reference` and `refunded_at`) upon signed authoritative `payment.refunded` gateway confirmation.

## 9. Idempotency Improvements

- **Bookings**: Scoped to `(user_id, idempotency_key)` inside `DB::transaction(..., 3)` with `lockForUpdate()`, `request_fingerprint` conflict detection, and safe `UniqueConstraintViolationException` catch-and-return.
- **Webhooks**: Persistent `(provider, provider_event_id)` database uniqueness guarantees permanent idempotency across retries and concurrent deliveries. Unverified-signature attempts explicitly store `provider_event_id => null` so attackers cannot pre-poison legitimate event IDs.

## 10. Concurrency Protections

- Consistent row lock acquisition order across webhook confirmation, cancellation, and expiration: **`EventBooking::lockForUpdate()` -> `EventTicketTier::lockForUpdate()`** inside `DB::transaction(..., 3)`.
- `ExpirePaymentBookings` re-verifies `pending_payment` and `payment_expires_at->isPast()` under row lock so a concurrently confirmed booking cannot be expired/cancelled.

## 11. Tests Added

12 new tests in `tests/Feature/Phase2PaymentAndBookingIntegrityTest.php`:
1. `test_decimal_safe_amount_parser_prevents_float_issues_and_rejects_malformed_inputs`
2. `test_webhook_requires_exact_amount_and_rejects_underpayment_overpayment_missing_and_malformed`
3. `test_webhook_rejects_wrong_currency_missing_currency_and_invalid_provider_reference`
4. `test_webhook_rejects_missing_signature_tampered_signed_fields_and_expired_timestamp`
5. `test_payment_state_machine_enforces_valid_transitions_and_blocks_downgrades`
6. `test_booking_idempotency_is_user_scoped_and_detects_mismatched_payload`
7. `test_expired_payment_window_cannot_be_confirmed_and_expire_job_respects_paid_bookings`
8. `test_refund_lifecycle_transitions_only_via_authoritative_gateway_confirmation`
9. `test_pending_paid_booking_does_not_show_confirmed_ticket_message_or_active_pass_badge`
10. `test_free_rsvp_booking_shows_confirmed_message_immediately`
11. `test_duplicate_refund_webhook_is_idempotent_and_mock_webhook_is_blocked_when_disabled`
12. `test_malformed_non_scalar_webhook_fields_tampered_refund_ref_and_unpublished_event_are_rejected`

## 12. Exact Tests Executed & Results

- `php -l` across all Phase 2 PHP files: **0 syntax errors**.
- `vendor\bin\pint --test`: **Passed** (`{"tool":"pint","result":"passed"}`).
- `php artisan view:cache; php artisan view:clear`: **Passed**.
- `npm run build`: **Passed** (`vite v7.3.7 built in 2.28s`).
- `php artisan migrate`, `migrate:rollback --step=1`, re-`migrate`: **Passed cleanly**.
- **Full Suite (`php artisan test`)**: **332 passed (1,479 assertions)**, 0 failures, 0 skipped, 56.82s (includes all Phase 1 tests in `Phase1RemediationSecurityTest` and all Phase 2 tests in `Phase2PaymentAndBookingIntegrityTest`).

## 13. Tests Not Executed & Reasons

- **Live Gateway Settlement / Multi-Process Load Tests**: Real MFS/card payment gateways (bKash, Nagad, SSLCommerz) are intentionally not connected, and no external endpoints were targeted per project rules. All gateway tests run deterministically against `MockPaymentGateway` and `NonePaymentGateway`.
- **MySQL InnoDB Parallel Process Row-Lock Contention**: Verified via SQLite in-memory testing and MySQL-compatible `lockForUpdate()` semantics; live multi-worker InnoDB stress testing should be run in staging before enabling paid ticketing.

## 14. Remaining Risks

- **Paid Ticketing Disabled in Production (`payments_driver=none`)**: Paid events cannot accept real money until a live gateway adapter is built implementing `App\Contracts\PaymentGateway` with provider-specific signature verification and refund disbursement APIs.
- **Manual Reconciliation for `payment.rejected_late`**: When a verified payment arrives after a booking has expired or been cancelled, NightLifeBD logs `payment.rejected_late` with `requires_reconciliation: true` and refuses seat confirmation; finance operations must monitor these events and trigger provider refunds when real gateways are added.

## 15. Production Payment Integration Limitations

- `MockPaymentGateway` is strictly restricted to non-production (`! app()->isProduction() && demo_enabled && payments_driver === 'mock'`) and **must never be enabled in production**.
- A dedicated production payment driver (implementing `PaymentGateway` with official merchant SDK/webhook verification, server-to-server transaction query verification, and automated refund initiation APIs) is required before enabling paid tickets in production.
