# NightLifeBD — Phase 5 Batch 2: SEC-006 Remediation Report

**Finding**: `SEC-006` — Cumulative `max_per_user` booking-limit bypass  
**Scope**: Phase 5 Batch 2 (`SEC-006` only; no other deferred findings modified)  
**Target Repository**: `nightlifebd-main`

---

## 1. Root Cause & Exploit Analysis

### Booking Entry Points Inspected
- **Single customer booking creation path**: `POST /events/{event}/book` (`events.book` -> `EventBookingController::store()`, `app/Http/Controllers/EventBookingController.php`).
- **Secondary paths verified**:
  - `Admin\EventModerationController::store()` only creates `Event` and `EventTicketTier` records (`tiers.*.max_per_user`), not bookings.
  - `MockPaymentGateway` and `PaymentStateService` only transition existing `EventBooking` records (`pending` -> `processing`/`paid`/`failed`/`cancelled`/`expired`/`refund_pending`/`refunded`).
  - No factory/seeder/other controller creates customer bookings outside `EventBookingController::store()`.

### Root Cause (Before Fix)
Inside `EventBookingController::store()`'s `DB::transaction(..., 3)` block:
1. **Per-order check only**: Line 80 checked only `if ($requestedQty > $tier->max_per_user)` without summing the user's prior active/held tickets for that tier/event.
2. **Insufficient concurrency serialization scope**: Only `EventTicketTier` (`lockForUpdate()`) and an idempotency row (`(user_id, idempotency_key)`) were locked. Without serializing on the `User` row and locking existing `EventBooking` rows for `(user_id, event_id, ticket_tier_id)`, concurrent requests with distinct `idempotency_key` values could pass quota checks simultaneously before either insert committed.

### Confirmed Exploit
- An authenticated user facing `max_per_user = 2` on a tier could place Order 1 for `2` tickets (different `idempotency_key` #1), then Order 2 for `2` tickets (`idempotency_key` #2), repeating indefinitely up to `tier.capacity`.
- A user could also leave one booking in `pending_payment` (or intentionally trigger `payment.failed` via retryable gateway state) while placing additional orders for the same tier.

---

## 2. Business Rules Verified from Existing Schema & Lifecycle

1. **Scope (`per user`, `per tier` within `event`, counting `quantity`)**:
   - The `max_per_user` column resides on `event_ticket_tiers` (migration `2026_11_19_000002_create_events_and_bookings_tables.php`, default `5`), not on `events`. Different tiers on the same event carry distinct caps (e.g., `VIP = 2`, `General = 5` in `EventSeeder` and admin event creation).
   - `EventBookingController::store()` validates `quantity` (`1..5`) against `$tier->max_per_user`. Therefore, cumulative enforcement sums **`EventBooking.quantity`** per `(user_id, event_id, ticket_tier_id)` against `$tier->max_per_user`.
   - *Design note*: Because there is no event-wide `events.max_per_user` schema column, cross-tier combined caps on a single event are not added in this batch (preserving existing multi-tier booking behavior).

2. **Booking Status & Payment Status Treatment**:
   Verified against `PaymentStateService::ALLOWED_TRANSITIONS`, `confirmPayment()`, `failPayment()`, `expirePendingBooking()`, and `cancelBooking()`:
   - **Counted (`active / seat-holding / recoverable`)**:
     - `status IN ('confirmed', 'checked_in')` (paid or free tickets) where `payment_status NOT IN ('cancelled', 'refund_pending', 'refunded', 'expired')`.
     - `status = 'pending_payment'` where `payment_status NOT IN ('cancelled', 'refund_pending', 'refunded', 'expired')` AND (`payment_expires_at IS NULL` OR `payment_expires_at > now()`).
     - Note on `payment_status = 'failed'`: `PaymentStateService::failPayment()` sets `payment_status = 'failed'` while keeping `status = 'pending_payment'` and keeping `tier.booked_count` reserved, and `ALLOWED_TRANSITIONS['failed']` allows transition back to `processing`/`paid`. Counting unexpired `pending_payment` holds with `failed` status prevents a fail -> rebook -> confirm-both bypass until the user cancels or the hold expires.
   - **Excluded (released / terminal)**:
     - `status = 'cancelled'` (covers unpaid cancellations, `refund_pending`, `refunded`, and cron-expired holds via `payments:expire`).
     - `payment_status IN ('cancelled', 'refund_pending', 'refunded', 'expired')`.
     - `status = 'pending_payment'` whose `payment_expires_at <= now()` (elapsed payment hold deadline, which `PaymentStateService::confirmPayment()` strictly rejects with `payment.rejected_late`).

---

## 3. Code Changes Implemented

### 1) `app/Http/Controllers/EventBookingController.php`
- Imported `App\Models\User`.
- Enforced strict global lock ordering inside `DB::transaction(..., 3)` matching `PaymentStateService` (`users` -> `event_bookings` -> `event_ticket_tiers`) to eliminate lock-order inversion deadlocks:
  1. `User::whereKey($userId)->lockForUpdate()->firstOrFail();` — serializes concurrent checkout transactions from the same user.
  2. Idempotency check on `(user_id, idempotency_key)` with `lockForUpdate()` — executes **before** cumulative limit checks so identical retries always return the existing booking idempotently without double-counting or rejecting when already at `max_per_user`.
  3. Cumulative active ticket query (`lockForUpdate()->sum('quantity')`) filtered by `user_id`, `event_id`, `ticket_tier_id`, and active/unexpired statuses.
  4. Tier lock (`EventTicketTier` with `lockForUpdate()`) followed by cumulative check `($existingUserTickets + $requestedQty) > $maxPerUser` throwing `ValidationException::withMessages(['quantity' => ...])` with remaining allowance messaging, and tier capacity check `($tier->booked_count + $requestedQty) > $tier->capacity`.

### 2) `tests/Feature/Phase5Batch2Sec006Test.php`
Added 9 dedicated regression test methods covering all required scenarios:
1. Single order within `max_per_user` succeeds.
2. Second order exceeding cumulative limit is rejected without mutating DB bookings or `booked_count`.
3. Multiple small orders (`1 + 1 + 1 + 1` with `max_per_user = 3`) are enforced cumulatively per tier, and other tiers retain independent per-tier quotas.
4. Different users have independent cumulative quotas on the same event tier.
5. Cancelled, refunded, and expired bookings (`payments:expire` and elapsed `payment_expires_at`) free quota cleanly while recoverable `failed` `pending_payment` holds still count until cancelled/expired.
6. Active `pending_payment` bookings count toward cumulative limits.
7. Idempotent retries (`idempotency_key`) and duplicate payment confirmation webhooks do not fail validation or double-count at the limit, while new keys at limit fail.
8. Exact remaining allowance succeeds (including `checked_in` base bookings), and remaining `+ 1` boundary fails without DB mutation.
9. Transaction lock query execution check (`users` lock + cumulative `sum("quantity")` inside checkout transaction) and consecutive over-limit preservation.

*Concurrency testing note*: PHPUnit executes against a single-process in-memory SQLite database where parallel OS worker transactions cannot run simultaneously on the same `:memory:` connection; `test_concurrent_booking_attempts_acquire_user_and_tier_locks_and_preserve_limit` verifies query-level acquisition of the `User` row lock and cumulative `event_bookings` sum inside the DB transaction, while multi-worker InnoDB row-lock serialization relies on MySQL/PostgreSQL `SELECT ... FOR UPDATE` semantics.

---

## 4. Verification Results

All checks below were executed after the final edit:

1. **Targeted Regression & Integrity Tests**:
   `php artisan test --filter="Phase5Batch2Sec006Test|Phase2PaymentAndBookingIntegrityTest|EventBookingAndSafetyTest|Stage31SecurityAndFinancialAuditTest|Stage4ProductionSecurityTest"`
   - Result: **53 passed (350 assertions)**, 0 failed, 0 skipped.
2. **Full Test Suite**:
   `php artisan test`
   - Result: **382 passed (2058 assertions)**, 0 failed, 0 skipped (up from 373 baseline with +9 tests in `Phase5Batch2Sec006Test`).
3. **Code Formatting (`vendor\bin\pint --test`)**:
   - Checked `app/Http/Controllers/EventBookingController.php` and `tests/Feature/Phase5Batch2Sec006Test.php`.
   - Result: **`{"tool":"pint","result":"passed"}`**.
4. **PHP Syntax Check (`php -l`)**:
   - Both `app/Http/Controllers/EventBookingController.php` and `tests/Feature/Phase5Batch2Sec006Test.php`: `No syntax errors detected`.
5. **Diff Scope**:
   - Application code modified only in `app/Http/Controllers/EventBookingController.php`; new test suite in `tests/Feature/Phase5Batch2Sec006Test.php`; report in `docs/PHASE5_BATCH2_SEC006_REMEDIATION_REPORT.md`.
   - Zero deferred findings (`SEC-007+`) modified.
