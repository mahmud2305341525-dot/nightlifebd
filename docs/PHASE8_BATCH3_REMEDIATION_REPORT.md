# NightLifeBD — Phase 8, Batch 3: Database Portability and Integrity Remediation Report

**Date:** December 7, 2026  
**Scope:** Phase 8, Batch 3 only — migration portability & rollbacks (`2026_12_06_000002`, `2026_11_22_000006`, `2026_11_18_000001`, and indexed column drops in historical migrations), portable case-insensitive `LIKE`/`ILIKE` search across all 9 affected files, cross-database SQL portability, and transactional locking integrity  
**Source of Truth:** `docs/PHASE7_INDEPENDENT_PRODUCTION_AUDIT.md`, `docs/PHASE8_BATCH1_REMEDIATION_REPORT.md`, `docs/PHASE8_BATCH2_REMEDIATION_REPORT.md`, `docs/PHASE6_BATCH1_REMEDIATION_REPORT.md`  
**Payment Boundary Preserved:** `NIGHTLIFE_PAYMENTS_DRIVER=none` (zero paid transactions enabled or introduced)

---

## 1. Recoverable Checkpoint & Environment Inventory

* Inspected `git status --short` preserving all Batch 1, Batch 2, and Phase 6 edits, and saved a recoverable pre-Batch-3 diff snapshot (`pre_phase8_batch3.patch`, `780,818` bytes) outside the repository working tree before applying Batch 3 changes.
* Made zero edits to `.env`, active primary SQLite data files, user uploads, or package lockfiles.
* **Local Database Driver & Engine Check (`php -m` / system CLI & service probe):**
  * Available PHP PDO drivers: `pdo_sqlite`, `pdo_mysql`, `mysqli` (`pdo_pgsql` is **not** installed locally).
  * Available local database servers/CLIs: neither `mysql`/`mysqld` nor `psql`/PostgreSQL is installed or accessible locally.
  * Therefore, **SQLite** (isolated temporary file databases + in-memory `:memory:`) is the sole database engine executed live; `MySqlGrammar`, `PostgresGrammar`, and `SQLiteGrammar` query compilation were also verified programmatically.

---

## 2. Migration Portability & Rollback Findings Addressed

### 2.1 `2026_12_06_000002_add_venue_metadata_and_price_tier_columns.php` (Critical)
* **Root Cause:**
  1. `up()` and `down()` issued MySQL-specific `ALTER TABLE venues DROP CHECK chk_venues_price_tier` inside blind `try { ... } catch (Throwable) {}` blocks whenever `$driver !== 'sqlite'`. On PostgreSQL 15+, `DROP CHECK` is a syntax error swallowed silently, leaving any existing `chk_venues_price_tier` constraint in place so the subsequent `ADD CONSTRAINT chk_venues_price_tier` failed with a duplicate-constraint error.
  2. `up()` indexed `google_place_id` (`venues_google_place_id_index`), but `down()` dropped `google_place_id` without first dropping `venues_google_place_id_index` (failing on SQLite with `error in index venues_google_place_id_index after drop column`).
  3. `down()` re-added `CHECK (price_tier >= 1 AND price_tier <= 3)` without normalizing `NULL` or `4` values back to `[1, 3]` or restoring `price_tier` non-nullable default `2`.
* **Implemented Fix:**
  * Added driver-specific `dropCheckConstraint($driver, 'venues', 'chk_venues_price_tier')`:
    * `pgsql` / `mariadb`: executes `ALTER TABLE venues DROP CONSTRAINT IF EXISTS chk_venues_price_tier`.
    * `mysql`: queries `information_schema.TABLE_CONSTRAINTS` (`CONSTRAINT_SCHEMA = DATABASE()`, `CONSTRAINT_TYPE = 'CHECK'`) and runs `ALTER TABLE venues DROP CHECK chk_venues_price_tier` only if present — eliminating blind `catch (Throwable) {}`.
    * `sqlite`: skips `ALTER TABLE ... DROP/ADD CONSTRAINT` as SQLite does not alter named check constraints post-create.
  * Enabled `ADD CONSTRAINT chk_venues_price_tier` across `['mysql', 'mariadb', 'pgsql']`.
  * In `down()`: drops `chk_venues_price_tier` first cleanly; preserves existing rows by clamping `price_tier` (`NULL -> 2`, `<1 -> 1`, `>3 -> 3`) and restoring `price_tier` to non-nullable default `2`; drops `venues_google_place_id_index` (when present) before dropping added columns; then re-creates `chk_venues_price_tier` (`1..3`) cleanly without duplicate-constraint errors.

### 2.2 `2026_11_22_000006_add_phase6_trust_moderation.php` (Critical)
* **Root Cause:** `up()` created `reports.assigned_to` (`constrained('users')->nullOnDelete()`) and `reports.moderator_due_at` (`->index()`), while `down()` called `dropColumn(['assigned_to', 'moderator_due_at'])` without dropping the FK constraint or `reports_moderator_due_at_index` first — failing rollback on MySQL 8 (FK violation) and SQLite (index error).
* **Implemented Fix:** Updated `down()` after dropping `takedown_requests` and `report_appeals` to drop `reports_assigned_to_foreign` + `assigned_to` via `$table->dropConstrainedForeignId('assigned_to')`, then drop `reports_moderator_due_at_index`, then drop `moderator_due_at`.

### 2.3 Additional Migration Rollback & Constraint Portability Fixes
* **`2026_11_18_000001_add_integrity_constraints_and_foreign_keys.php`:** Aligned `chk_reports_severity`, `chk_reports_rating`, `chk_venues_lighting`, and `chk_venues_price_tier` to `['mysql', 'mariadb', 'pgsql']` using `information_schema.TABLE_CONSTRAINTS` (`mysql`) / `DROP CONSTRAINT IF EXISTS` (`pgsql`/`mariadb`) without blind `catch (Throwable) {}`.
* **Indexed / Unique Columns Dropped Without Dropping Indexes First (`down()`):**
  * `2026_11_22_000001_add_real_source_metadata_phase1.php`: added index drops (`events_submission_status_index`, `safe_havens_source_index`, `venues_source_index`, `venues_source_id_index`, `venues_verification_level_index`) prior to `dropColumn`.
  * `2026_11_22_000002_add_phase2_ai_operability.php`: added `dark_spots_status_index` drop prior to `dropColumn`.
  * `2026_11_22_000003_add_phase3_alert_delivery.php`: added `trips_low_confidence_index`, `emergency_contacts_verification_status_index`, and `emergency_contacts_telegram_verification_token_unique` drops prior to `dropColumn`.
  * `2026_11_22_000005_add_phase4_payment_lifecycle.php`: added `event_bookings_idempotency_key_unique`, `event_bookings_provider_reference_index`, and `event_bookings_payment_expires_at_index` drops prior to `dropColumn`.
* **Historical Rollback Behavior Notes (Data Safety):**
  * `2026_11_19_000001`, `2026_12_07_000001`, and `2026_12_07_000003` intentionally narrow or disallow `NULL` on anonymized/user phone columns on rollback; rolling back those historical migrations when production contains anonymized (`NULL` `user_id`/`organizer_id`) or `>11`-char phones requires staging cleanup/forward-fix rather than data loss (`2026_12_01_000001` also intentionally preserves one-way hashed PINs on rollback).
  * `2026_12_06_000001` (`news_incidents.source_url` 512 chars unique = `2048` bytes on MySQL 8 `utf8mb4` <= InnoDB `3072`-byte limit) and `2026_12_06_000003` (`vendor_deals` `timestamp` columns, valid through 2038) remain intact and documented.

---

## 3. Case-Insensitive Search Strategy (`LIKE` / `ILIKE`)

### Root Cause
All 9 search/filter sites used hardcoded `'like'` with unescaped `'%'.$term.'%'`. On PostgreSQL 15+, `'like'` is case-sensitive (breaking lowercase/mixed-case search matches), while unescaped `%` and `_` in user input act as SQL wildcards that can broaden matches across unrelated records.

### Strategy Implemented (`App\Support\PortableQuery`)
Created [`app/Support/PortableQuery.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Support/PortableQuery.php):
* `escapeLike(string $value)`: escapes `'!'`, `'%'`, `'_'` as `'!!'`, `'!%'`, `'!_'`.
* `likeOperator(?ConnectionInterface)`: selects `'ilike'` on `pgsql` and `'like'` on `sqlite`/`mysql`/`mariadb`.
* `whereContains()` / `orWhereContains()`:
  * Trims search text and skips filtering when empty/whitespace-only so blank queries never degrade pagination or filter unintentionally.
  * Wraps column identifiers via the active query's `Grammar::wrap($column)` and binds values cleanly (`"{$wrapped} {$operator} ? ESCAPE '!'"`, `[$pattern]`) with zero string interpolation.
  * Preserves exact-match filters (`area`, `category`, `service_area`, `status`) untouched as exact `= ?` predicates.
  * Preserves PostgreSQL trigram (`pg_trgm`) index eligibility (`ILIKE` without wrapping the column in `LOWER()`) and MySQL `utf8mb4_unicode_ci` collation behavior (Unicode & Bangla preserved).

### Updated Files (All 9 Search Sites)
1. [`app/Models/Venue.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Models/Venue.php) (`scopeFilter` `q`)
2. [`app/Http/Controllers/EventController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/EventController.php) (`index` `q` across `title`, `description`, `address`)
3. [`app/Http/Controllers/VendorDirectoryController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/VendorDirectoryController.php) (`index` `area` partial `live_area_label` alongside exact `service_area`, plus `q`)
4. [`app/Http/Controllers/Admin/AuditLogController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/AuditLogController.php) (`index` `action`)
5. [`app/Http/Controllers/Admin/OwnerManagementController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/OwnerManagementController.php) (`index` `q` across `user.name` and `user.email`)
6. [`app/Http/Controllers/Admin/UserController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/UserController.php) (`index` `q` across `name` and `email`)
7. [`app/Http/Controllers/Admin/VendorModerationController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/VendorModerationController.php) (`index` `q` across `stall_name`, `service_area`, `user.name`, `user.email`)
8. [`app/Services/NightPlannerService.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Services/NightPlannerService.php) (`retrieve` `area`)
9. [`app/Http/Controllers/DemoSimulatorController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/DemoSimulatorController.php) (`simulateIncident` Dhanmondi lookup)

*Collation Note:* Because MySQL defaults (`utf8mb4_unicode_ci`) are already case-insensitive and `ILIKE` handles Unicode case-folding natively on PostgreSQL without requiring `LOWER()` functional indexes or table collation rewrites, changing existing column collations via migration is unnecessary at this stage.

---

## 4. Cross-Database Query & Concurrency Integrity Changes

### Cross-Database SQL Expressions
* [`app/Http/Controllers/Admin/DashboardController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/DashboardController.php): Replaced `DATE(created_at)` with `PortableQuery::dateColumnExpr('created_at', DB::connection())` (`CAST("created_at" AS DATE)` on `pgsql` vs `DATE(created_at)` on `sqlite`/`mysql`/`mariadb`, avoiding both PostgreSQL `DATE(col)` issues and SQLite `CAST(... AS DATE)` numeric truncation). `is_banned IS TRUE` and `AVG(...)` remain driver-aware.
* [`app/Http/Controllers/Admin/ReportModerationController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/ReportModerationController.php): Replaced `->orderByRaw('severity IS NULL')` with ANSI SQL `->orderByRaw('CASE WHEN severity IS NULL THEN 1 ELSE 0 END')`.
* [`app/Http/Controllers/Vendor/DashboardController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Vendor/DashboardController.php): Replaced `is_available = ?` (`[true]`) string-literal PDO reliance with `PortableQuery::isTrue('is_available', $profile->getConnection())` (`"is_available" IS TRUE` on `pgsql`, `` `is_available` = 1 `` / `"is_available" = 1` on `mysql`/`sqlite`).

### Concurrency & Transaction Integrity (`NIGHTLIFE_PAYMENTS_DRIVER=none` Preserved)
* Verified `EventBookingController::store()` locks `User` -> `Event` -> `EventBooking` (`user_id`, `idempotency_key` unique) -> `EventTicketTier` cleanly without `FOR UPDATE` on `SUM(quantity)` and blocks paid tickets when `NIGHTLIFE_PAYMENTS_DRIVER=none`.
* Verified `Vendor\EventBoothController::apply()` locks parent `Event` (`lockForUpdate()`) before counting booth slots and catches `UniqueConstraintViolationException`.
* Verified `AccountDeletionService::deleteAccount()` follows a non-inverting lock order (`User` -> `EventBooking` -> `EventTicketTier` -> `VendorProfile`) and preserves booking/payment/order/audit history under `restrictOnDelete()`.
* Updated [`app/Http/Controllers/Admin/VendorModerationController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Admin/VendorModerationController.php) (`approveBooth()` / `rejectBooth()`) to lock `EventVendorBooth::lockForUpdate()` inside `DB::transaction(..., 3)` before guarding against `status === 'paid'`.
* Updated [`app/Http/Controllers/VendorPickupController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/VendorPickupController.php) (`store()`) to lock `VendorProfile::lockForUpdate()` and `VendorMenuItem::lockForUpdate()` inside `DB::transaction(..., 3)` so live status, Bangla QR flag, item availability, and BDT pricing cannot go stale between check and `VendorPickupOrder` creation.

---

## 5. Verification Results (SQLite & Static/Grammar Checks)

| Check / Command | DB Driver | Exit Code | Observed Result |
| :--- | :--- | :--- | :--- |
| Full `migrate` -> `migrate:rollback` -> `migrate` CLI test (isolated temp SQLite file) | `sqlite` | `0` | All 42 migrations migrated UP, all 42 rolled back to empty DB cleanly, and all 42 re-applied |
| `php artisan test tests/Feature/Phase8Batch3RemediationTest.php tests/Feature/AdminDashboardTest.php tests/Feature/EventBookingAndSafetyTest.php tests/Feature/Phase2PaymentAndBookingIntegrityTest.php tests/Feature/Phase6Batch1RemediationTest.php tests/Feature/Phase8Batch1RemediationTest.php tests/Feature/VendorPickupAndMrtTest.php tests/Feature/VendorPortalAndDiscoveryTest.php tests/Feature/RouteAndPlannerTest.php tests/Feature/VenueFlowTest.php` | `sqlite` | `0` | **`62 passed (728 assertions)`** in `16.30s` |
| `php artisan test` *(complete suite after final edits)* | `sqlite` | `0` | **`459 passed (3266 assertions)`** in `72.60s` (0 failed, 0 skipped) |
| `composer lint` (`vendor/bin/pint --test`) | `—` | `0` | `{"tool":"pint","result":"passed"}` |
| `composer audit` | `—` | `0` | `No security vulnerability advisories found.` |
| `npm audit` *(full audit including devDependencies)* | `—` | `0` | `found 0 vulnerabilities` |
| `npm run build` (`vite build`) | `—` | `0` | `vite v7.3.7 ... 59 modules transformed ... built in 3.07s` |
| `php artisan route:list --except-vendor` | `sqlite` | `0` | `Showing [205] routes` |
| `php artisan nightlife:preflight` | `sqlite` | `0` | `NightLifeBD preflight passed.` with expected local-dev warnings (`APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, default demo accounts exist, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat missing, Gemini live test failed) |

### Key Batch 3 Assertions Verified (`tests/Feature/Phase8Batch3RemediationTest.php`)
* **Isolated SQLite Full Cycle + Data-Preserving Rollback:** Verified `price_tier = 4` -> `3`, `NULL` -> `2` clamping, clean removal of `venues_google_place_id_index`, full 42-migration rollback through `2026_11_22_000006` and all historical tables, and clean reapplication.
* **Driver Grammar & Wildcard Compilation:** Verified compiled SQL & bindings on `SQLiteGrammar`, `MySqlGrammar`, and `PostgresGrammar` (`"name" ilike ? ESCAPE '!'`, `` `name` like ? ESCAPE '!' ``, `"is_available" IS TRUE`, `CAST("created_at" AS DATE)`), plus empty/whitespace search no-ops.
* **Search Filters Across All 9 Call Sites:** Verified uppercase, lowercase, mixed-case, Bangla (`ধানমন্ডি কফি`, `ফুচকা`), empty input (`'   '`), pagination preservation, exact `area` filter non-widening, and `%`/`_`/`!` literal escaping (`50%` and `tea_house` never match `500` or `TeaXHouse`).
* **Locking & Payments Guardrails:** Verified free ticket capacity limits, idempotency replay without double `booked_count` increment, `NIGHTLIFE_PAYMENTS_DRIVER=none` blocking paid tickets, `approveBooth`/`rejectBooth` rejecting `paid` mutations, `VendorPickupController::store` transactional offline/sold-out rejection, and `AccountDeletionService` preservation of booking & `PaymentEvent` history.

---

## 6. Remaining Compatibility Risks & Concrete Staging Checklist

### Known Limitations (Local Environment)
* **MySQL 8 & PostgreSQL 15+ Runtime Validation Not Run Locally:** Neither MySQL 8 nor PostgreSQL 15+ (nor `pdo_pgsql`) is available in this environment. Grammar compilation and SQL structure were verified, **not live engine execution**; SQLite serialization/locking also does not prove concurrent multi-worker contention under MySQL/PostgreSQL row locks.
* **Deferred Beyond Batch 3:** Secondary Phase 7 items (`MED-04` `RouteController` draft event filter / `EventBoothController` `ends_at` check, `MED-05` extra route throttles / `verified` middleware / per-partner AI quota, `MED-06` HSTS/CSP posture, `LOW-01`/`LOW-02` cache atomicity & remaining English strings/QR quiet zone) remain out of scope for Batch 3.
* **MySQL Timestamp Range:** `vendor_deals.{starts_at,ends_at}` (`2026_12_06_000003`) use `TIMESTAMP` (valid until 2038; convert to `DATETIME` before scheduling post-2038 deals).

### Staging Verification Checklist (Run Before Cutover on Isolated MySQL 8 Strict & PostgreSQL 15+ Databases)
1. **Fresh Migrate, Rollback & Re-Migrate:**
   * `php artisan migrate --force`
   * Seed dummy venues (`price_tier = 4` and `NULL`) and verify `php artisan migrate:rollback --step=7 --force` succeeds without `DROP CHECK` / duplicate constraint / index errors, then `php artisan migrate --force`.
   * On an empty staging clone, run full `php artisan migrate:rollback --force` -> `php artisan migrate --force`.
2. **Constraint Inspection:**
   * MySQL 8: verify `chk_venues_price_tier`, `chk_venues_lighting`, `chk_reports_severity`, `chk_reports_rating` in `information_schema.TABLE_CONSTRAINTS` and `utf8mb4_unicode_ci` collation on searchable text columns.
   * PostgreSQL 15+: verify `\d+ venues`, `\d+ reports` CHECK constraints and consider optional GIN `pg_trgm` indexes on `venues.name`, `events.title`, and `vendor_profiles.stall_name` for high-volume `ILIKE` search.
3. **Engine-Specific Query & Search Verification:**
   * Verify `GET /admin`, `GET /admin/reports`, `GET /vendor/dashboard`, `GET /venues?q=dhaka`, `GET /events?q=50%`, `GET /vendors?q=tea_house`, `GET /admin/users?q=ALICE`, `GET /admin/owners?q=alice`, `GET /admin/vendors?q=ফুচকা`, and `GET /admin/audit-logs?action=CHECK` return HTTP 200 without SQL errors.
4. **Concurrency Test Under Real Row Locks:**
   * Run parallel HTTP booking/booth/pickup requests (`concurrency >= 10`) against MySQL 8 / PostgreSQL 15+ staging to confirm `booked_count` never exceeds `capacity`, settled booths stay locked, and `NIGHTLIFE_PAYMENTS_DRIVER=none` stays enforced.

---

**BATCH 3 PARTIALLY COMPLETE — VERIFICATION GAPS**
