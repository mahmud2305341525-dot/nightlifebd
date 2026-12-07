# NightLifeBD — Phase 6, Batch 1 Production Blocker Remediation Report

**Date:** December 7, 2026  
**Scope:** Remediation of Phase 6 Batch 1 critical & high-priority production blockers (`DEP-01`, `DEP-02`, `SEC-NEW-01`, `DBI-03`, `SEC-NEW-03`, `PERF-01`, `config/nightlife.php` cleanup)  
**Test Result:** **`Tests: 427 passed (2,772 assertions)`**, `composer lint` (**passed**), migration + rollback cycle (**passed**)  
**Batch Boundary:** Strictly Batch 1 only (Batch 2 and Batch 3 items were intentionally left untouched; no external live PSP was invented).

---

## 1. Remediated Findings

### 1.1 `DEP-01` — Admin Live Data Sync Crash (`PublicCatalogCache::forgetAll()`)
* **Root Cause:** `app/Http/Controllers/Admin/LiveDataSyncController.php:32` called `PublicCatalogCache::forgetAll()`, which was missing from `app/Support/PublicCatalogCache.php`, causing an uncaught fatal `Error` (`HTTP 500`) whenever an admin triggered live data sync.
* **Implemented Fix:**
  * Added `PublicCatalogCache::forgetAll(): void` clearing all catalog keys (`WELCOME_STATS_KEY`, `VENUE_AREAS_KEY`, `EVENT_AREAS_KEY`, `PUBLIC_VENUES_KEY`, `ROUTE_DROPDOWN_VENUES_KEY.':100'`, `REPORTING_VENUES_KEY`, `SAFE_HAVENS_KEY`, and `cautionVenues` per `TimeBucket::ALL`) and rotating `HEATMAP_VERSION_KEY` via `self::forgetHeatmap()` so versioned `nightlife:api:heat:v*` and `nightlife:api:feed:v*` keys invalidate across all cache drivers.
* **Files Modified:**
  * `app/Support/PublicCatalogCache.php`

### 1.2 `DEP-02` — Strict-Mode SQL Overflow on `users.phone`
* **Root Cause:** Historical migration `2026_10_08_000001_add_profile_fields_to_users_table.php` defined `users.phone` as `VARCHAR(11)`, whereas vendor registration (`VendorAuthController.php`) and profile updates (`Vendor\ProfileController.php`) validate `max:30` matching `vendor_profiles.phone` (`VARCHAR(30)`), risking `SQLSTATE[22001]` crashes in strict MySQL/PostgreSQL deployments for `+880...` phone numbers.
* **Implemented Fix:**
  * Created reversible migration `database/migrations/2026_12_07_000001_expand_users_phone_column.php` altering `users.phone` to `string('phone', 30)->nullable()->change()` (`down()` restores `11`) without modifying any historical migration.
* **Files Created:**
  * `database/migrations/2026_12_07_000001_expand_users_phone_column.php`

### 1.3 `SEC-NEW-01` — Vendor Booth Payment Self-Settlement Bypass
* **Root Cause:** `Vendor\EventBoothController::pay()` immediately marked approved booths with `fee_bdt > 0` as `status => 'paid'` using a randomly generated `VPAY-*` string without consulting `PaymentGateway`, verifying gateway settlement, blocking mock/none drivers in production, or enforcing idempotent signed callbacks.
* **Implemented Fix:**
  * Extended `App\Contracts\PaymentGateway` with `createPendingBooth(EventVendorBooth $booth): array`.
  * Implemented `NonePaymentGateway::createPendingBooth()` returning `status => 'payment_disabled'` (keeping paid booth settlement hard-disabled when no live payment provider is configured).
  * Added `payment_status`, `currency`, `payment_provider`, and `webhook_verified_at` columns to `event_vendor_booths` and created `vendor_booth_payment_events` (`VendorBoothPaymentEvent` model) with unique `(provider, provider_event_id)` deduplication.
  * Updated `Vendor\EventBoothController::pay()` inside `DB::transaction(..., 3)` with `EventVendorBooth::lockForUpdate()`:
    * Preserved legitimate free booths (`fee_bdt <= 0`) to confirm directly with `payment_status => 'free'`, `payment_provider => 'free'`, `payment_reference => 'FREE-...'` and `AuditLog('vendor_booth.free_confirmed')`.
    * Explicitly blocked paid settlement (`fee_bdt > 0`) when `NIGHTLIFE_PAYMENTS_DRIVER` is `none` or when running in `production` with `none`/`mock` drivers.
    * Routed non-production `mock` demo checkouts through `MockPaymentGateway::createPendingBooth()` (`payment_status => 'pending'`, `payment_reference => 'MOCK-VBOOTH-...'`, keeping `status => 'approved'` until verified callback).
  * Updated `MockPaymentGateway::handleWebhook()` (extracting shared `verifySignedWebhookRequest()`) + `PaymentStateService::confirmBoothPayment()` / `failBoothPayment()` to verify HMAC signatures, `event_id`, 300s timestamp window, exact minor-unit amount (`fee_bdt * 100`), currency, booth ownership (`vendor_profile_id` / `booth_id`), and idempotent callback deduplication.
  * Added `EventVendorBooth::hasRealSettlement()` (also invoked by `EventVendorBooth::canCheckIn()` and `Admin\EventModerationController::verifyVendorBoothCheckIn()`) ensuring `MOCK-*` / `VPAY-*` / unverified paid references are never accepted as real settlement in production or outside demo/mock testing.
  * Updated `resources/views/vendor/events/index.blade.php` UI to clearly distinguish `Confirm Free Booth`, `Awaiting Gateway Confirmation`, and `Paid Checkout Disabled`.
* **Files Created / Modified:**
  * `database/migrations/2026_12_07_000002_harden_vendor_booth_payments.php` *(new)*
  * `app/Models/VendorBoothPaymentEvent.php` *(new)*
  * `app/Models/EventVendorBooth.php`
  * `app/Contracts/PaymentGateway.php`
  * `app/Services/NonePaymentGateway.php`
  * `app/Services/MockPaymentGateway.php`
  * `app/Services/PaymentStateService.php`
  * `app/Http/Controllers/Vendor/EventBoothController.php`
  * `app/Http/Controllers/Admin/EventModerationController.php`
  * `resources/views/vendor/events/index.blade.php`

### 1.4 `DBI-03` & `SEC-NEW-03` — Aggregate `FOR UPDATE` Lock Error & Booth Capacity / Moderation Races
* **Root Cause:**
  * `EventBookingController::store()` chained `->lockForUpdate()->sum('quantity')`, which PostgreSQL rejects (`SQLSTATE[0A000]: FOR UPDATE is not allowed with aggregate functions`), and did not lock the parent `Event` row.
  * `Vendor\EventBoothController::apply()` counted existing booth applications without locking the parent `Event` row, risking concurrent slot overselling.
  * `Admin\VendorModerationController::approveBooth()` / `rejectBooth()` could overwrite an already `'paid'` booth.
* **Implemented Fix:**
  * Updated `EventBookingController::store()` to lock `User::lockForUpdate()` -> `Event::lockForUpdate()` (re-checking `$lockedEvent->status` and `ends_at`) -> `EventBooking::lockForUpdate()` -> `EventTicketTier::lockForUpdate()`, and removed `->lockForUpdate()` from the `->sum('quantity')` aggregate query (while preserving cumulative per-user limit enforcement).
  * Updated `Vendor\EventBoothController::apply()` to lock `Event::whereKey($event->id)->lockForUpdate()->firstOrFail()` inside `DB::transaction(..., 3)` before counting slots or inserting `EventVendorBooth`, catching `UniqueConstraintViolationException` cleanly.
  * Guarded `Admin\VendorModerationController::approveBooth()` and `rejectBooth()` against altering booths with `status === 'paid'`.
* **Files Modified:**
  * `app/Http/Controllers/EventBookingController.php`
  * `app/Http/Controllers/Vendor/EventBoothController.php`
  * `app/Http/Controllers/Admin/VendorModerationController.php`

### 1.5 `PERF-01` — Vendor Portal Lazy Loading & Repeated Queries
* **Root Cause:** `EnsureApprovedVendor` queried `$user->vendorProfile()->first()` without hydrating `$user->setRelation('vendorProfile', $profile)`, causing `layouts/vendor.blade.php:44` (`auth()->user()?->vendorProfile`) to trigger lazy loading on real DB-hydrated sessions (`Model::preventLazyLoading(! app()->isProduction())`), while `Vendor\*` controllers and `DashboardController::index()` ran duplicate `vendor_profiles` and `VendorPickupOrder` / `VendorMenuItem` / `VendorReview` queries. Login redirects in `VendorAuthController::login()` and `AuthenticatedSessionController::store()` also accessed `$user->vendorProfile` without `loadMissing('vendorProfile')`.
* **Implemented Fix:**
  * Hydrated `$user->setRelation('vendorProfile', $profile)` in `App\Http\Middleware\EnsureApprovedVendor`.
  * Added shared trait `App\Http\Controllers\Vendor\Concerns\ResolvesVendorProfile` and updated all 6 Vendor portal controllers (`DashboardController`, `DealController`, `EventBoothController`, `MenuController`, `PickupOrderController`, `ProfileController`) to reuse the hydrated relation cleanly.
  * Consolidated KPI queries in `Vendor\DashboardController::index()` (single aggregate query per table for menu stats, pickup order stats + layout badge count shared via `vendorQueueBadgeCount`, and review stats), eliminating duplicate badge queries between controller and layout.
  * Guarded `resources/views/layouts/vendor.blade.php` against unhydrated `vendorProfile` accesses and used `vendorQueueBadgeCount` when already computed.
  * Added `$user->loadMissing('vendorProfile')` in `VendorAuthController::login()` and `AuthenticatedSessionController::store()`.
* **Files Created / Modified:**
  * `app/Http/Controllers/Vendor/Concerns/ResolvesVendorProfile.php` *(new)*
  * `app/Http/Middleware/EnsureApprovedVendor.php`
  * `app/Http/Controllers/Vendor/DashboardController.php`
  * `app/Http/Controllers/Vendor/DealController.php`
  * `app/Http/Controllers/Vendor/EventBoothController.php`
  * `app/Http/Controllers/Vendor/MenuController.php`
  * `app/Http/Controllers/Vendor/PickupOrderController.php`
  * `app/Http/Controllers/Vendor/ProfileController.php`
  * `app/Http/Controllers/Vendor/VendorAuthController.php`
  * `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
  * `resources/views/layouts/vendor.blade.php`

### 1.6 Configuration — Duplicate `use_queue` Key Removal
* **Root Cause:** `config/nightlife.php` declared `'use_queue'` twice (line 18 and line 49).
* **Implemented Fix:** Removed the duplicate line-18 entry while preserving the documented `'use_queue' => (bool) env('NIGHTLIFE_USE_QUEUE', false)` block; verified all references in `AnalyzeReportJob`, `NightlifePreflight`, `.env.example`, and tests.
* **Files Modified:**
  * `config/nightlife.php`

---

## 2. Database Migration Details

| Migration | Forward (`up()`) | Rollback (`down()`) | Verified On SQLite |
| :--- | :--- | :--- | :--- |
| `2026_12_07_000001_expand_users_phone_column` | Expands `users.phone` to `VARCHAR(30) NULL` matching `vendor_profiles.phone` | Restores `users.phone` to `VARCHAR(11) NULL` | `migrate` -> `rollback --step=2` -> `migrate` **PASS** |
| `2026_12_07_000002_harden_vendor_booth_payments` | Adds `currency`, `payment_status`, `payment_provider`, `webhook_verified_at` to `event_vendor_booths`; creates `vendor_booth_payment_events` (`restrictOnDelete`, `vbpe_provider_event_unique`, `vbpe_booth_type_idx`) | Drops `vendor_booth_payment_events` and drops the 4 added columns cleanly | `migrate` -> `rollback --step=2` -> `migrate` **PASS** |

---

## 3. Regression Tests Added & Updated

* **New Test Suite:** `tests/Feature/Phase6Batch1RemediationTest.php` (8 tests):
  1. `test_dep01_public_catalog_cache_forget_all_clears_all_catalog_keys_and_bumps_heatmap_version`
  2. `test_dep01_admin_live_data_sync_succeeds_clears_cache_and_records_audit_log`
  3. `test_dep02_vendor_registration_and_profile_update_persist_long_bangladesh_phones`
  4. `test_sec_new_01_paid_booth_blocked_when_gateway_none_or_mock_in_production`
  5. `test_sec_new_01_mock_booth_payment_requires_verified_webhook_ownership_amount_currency_and_idempotency`
  6. `test_dbi03_and_sec_new_03_parent_event_row_locks_without_aggregate_for_update_and_prevents_overselling`
  7. `test_perf01_fresh_session_vendor_login_and_portal_pages_do_not_trigger_lazy_loading` *(uses `Model::preventLazyLoading(true)`, real HTTP login + `forgetGuards()`, asserts single `vendor_profiles` query and single `vendor_pickup_orders` query on `/vendor/dashboard`)*
  8. `test_config_nightlife_retains_single_authoritative_use_queue_setting`
* **Updated Legacy Test:** `tests/Feature/VendorPortalAndDiscoveryTest.php` (`test_admin_moderation_and_event_booth_lifecycle_with_scanner`): updated to verify paid booths (`1,200 BDT`) are blocked under `none` driver and rejected at check-in, while legitimate free booths (`0 BDT`) confirm cleanly and pass QR gate check-in.

---

## 4. Verification Commands Executed & Observed Outcomes

| Command | Outcome | Observed Result |
| :--- | :--- | :--- |
| `php artisan test tests/Feature/Phase6Batch1RemediationTest.php tests/Feature/VendorPortalAndDiscoveryTest.php tests/Feature/Phase2PaymentAndBookingIntegrityTest.php tests/Feature/Phase5Batch2Sec006Test.php tests/Feature/LiveDataIntegrationsTest.php` | **PASS** | `44 passed (552 assertions)` in `5.26s` |
| `php artisan migrate --force` -> `php artisan migrate:rollback --step=2 --force` -> `php artisan migrate --force` | **PASS** | Both Batch 1 migrations applied cleanly, rolled back cleanly, and re-applied (`[15] Ran`) |
| `composer lint` (`vendor/bin/pint --test`, unsandboxed due to sandbox Windows `AppData\Local\Temp` write restriction) | **PASS** | `{"tool":"pint","result":"passed"}` |
| `php artisan route:list --except-vendor` | **PASS** | `Showing [202] routes` cleanly |
| `php artisan nightlife:preflight` | **PASS (Dev Warnings)** | Exited `0` (`APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, default demo accounts exist, `NIGHTLIFE_USE_QUEUE=false`, missing scheduler heartbeat, Gemini offline in sandbox) |
| `php artisan test` | **PASS** | **`Tests: 427 passed (2,772 assertions)`** in `53.37s` |

---

## 5. Remaining Limitations & Items Requiring Staging Verification

1. **No Live Merchant PSP Configured (Intentional Scope Boundary):** Paid event ticket bookings and paid vendor booth fees remain **hard-disabled** (`NonePaymentGateway`) until a real Bangladeshi PSP (`SSLCommerz`, `bKash`, `Nagad`, etc.) adapter + signed IPN verification is implemented and enabled in production.
2. **Phase 6 Batch 2 & Batch 3 Deferred Items:** All non-Batch-1 audit items remain open as planned, including Composer/NPM advisory upgrades (`SEC-015` — 24 PHP & 4 NPM advisories), inline XSS/URL scheme hardening (`SEC-NEW-02`/`SEC-007`), heatmap coordinate coarsening (`SEC-014`), image EXIF/GD memory hardening (`SEC-016`/`PERF-03`), destructive `cascadeOnDelete()` replacement (`DBI-01`/`SEC-017`), offline PWA cache purge (`SEC-008`), queued sync/AI execution (`PERF-02`), `routes/console.php` `withoutOverlapping()` expirations (`DEP-04`), `HealthController` ORS URL (`DEP-05`), CORS/security headers (`DEP-07`), and complete Bangla localization (`LOC-01`/`LOC-02`).
3. **MySQL 8 / PostgreSQL Staging Verification Pending:**
   * All PHPUnit tests and migrations ran against **SQLite** in this environment.
   * Staging validation against live **MySQL 8+ (strict mode)** and **PostgreSQL 15+** is still required to confirm runtime DDL execution of `2026_12_07_000001` / `2026_12_07_000002`, real multi-process row contention on `Event::lockForUpdate()`, `DashboardController::index()` `COALESCE(SUM(CASE WHEN is_available = ? ...))` SQL execution under PostgreSQL strict boolean typing, Redis session/cache locking, and Playwright E2E checks against a production-configured staging stack.
