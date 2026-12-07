# NightLifeBD — Phase 8, Batch 3A: Independent Cross-Database Verification Report

**Date:** December 7, 2026  
**Framework / Runtime:** `Laravel Framework 12.75.0`, `PHP 8.2.12` (ZTS Visual C++ 2019 x64)  
**Payment Boundary Preserved:** `NIGHTLIFE_PAYMENTS_DRIVER=none` (zero paid transactions enabled or introduced)  
**Source Documents Reviewed:** `docs/PHASE7_INDEPENDENT_PRODUCTION_AUDIT.md`, `docs/PHASE8_BATCH3_REMEDIATION_REPORT.md`, `docs/PHASE8_BATCH2_REMEDIATION_REPORT.md`, modified migrations, `app/Support/PortableQuery.php`, and `tests/Feature/Phase8Batch3RemediationTest.php`

---

## 1. Infrastructure & Engines Actually Tested

### Available Local Database Infrastructure (`php -m` & System Probe)
* **Tested Engine 1 — SQLite `3.39.2`** (`pdo_sqlite` enabled; tested via `:memory:` and isolated temp `.sqlite` file databases).
* **Tested Engine 2 — MariaDB `10.4.32-MariaDB`** (`C:\xampp\mysql\bin\mysqld.exe`, `mariadb.org binary distribution`, `pdo_mysql` enabled). Booted in an **isolated temporary `--datadir` instance on `127.0.0.1:3317`** with strict SQL mode enforced (`STRICT_TRANS_TABLES,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`), `utf8mb4` / `utf8mb4_unicode_ci`, tested under **both** Laravel `'mariadb'` and `'mysql'` database drivers.
* **Not Installed / Blocked Locally:**
  * **Oracle MySQL 8.0:** Not installed locally; no Docker Desktop or WSL2 environment is installed (`wsl.exe` reports WSL is not installed).
  * **PostgreSQL 15+:** Neither a PostgreSQL server/CLI nor the `pdo_pgsql` PHP extension (`pdo_pgsql=NO`) is available locally. Live PostgreSQL 15+ execution was **blocked** locally (static SQL & `PostgresGrammar` query compilation only).
* **Isolation Cleanup:** All 3 temporary MariaDB databases (`nl_verify_mysql`, `nl_verify_mariadb`, `nl_verify_concurrency`), the temporary daemon (`port 3317`), temporary `scratch/mariadb_iso` directory, and temporary harness script were cleanly removed after verification. The user's primary SQLite database and XAMPP data directory were untouched.

---

## 2. Proven Cross-Database Defects Caught & Remediated Live on `10.4.32-MariaDB`

Running live migrations, full rollbacks, and the entire 459-test suite on strict `10.4.32-MariaDB` exposed **five concrete defects** hidden under SQLite:

1. **`mysql` Connection Driver Hitting a MariaDB Server (`2026_12_06_000002`, `2026_11_18_000001`):**
   * *Failure:* When Laravel used `DB_CONNECTION=mysql` against `10.4.32-MariaDB`, `$driver === 'mysql'` executed `ALTER TABLE venues DROP CHECK chk_venues_price_tier`, failing with `SQLSTATE[42000]: 1064` (MariaDB uses `DROP CONSTRAINT IF EXISTS`).
   * *Fix:* Inspected `PDO::ATTR_SERVER_VERSION` for `'mariadb'` alongside `$driver === 'mariadb'` in both migrations so `DROP CONSTRAINT IF EXISTS` runs on MariaDB even over the `'mysql'` driver.
2. **Strict Mode `1067 Invalid default value for 'ends_at'` (`2026_12_06_000003`):**
   * *Failure:* Creating `vendor_deals` with two non-null `timestamp` columns (`starts_at`, `ends_at`) failed in strict MariaDB/MySQL (`NO_ZERO_DATE`).
   * *Fix:* Changed `vendor_deals.{starts_at,ends_at}` in `2026_12_06_000003` to `dateTime` (also avoiding the 2038 `TIMESTAMP` ceiling).
3. **InnoDB Error `1553` (`Cannot drop index ... needed in a foreign key constraint`) Across 7 Rollbacks:**
   * *Failure:* When a composite index (`trip_pings_trip_id_id_index`, `venues_owner_id_status_index`, `trips_active_user_idx`, `emergency_contacts_user_phone_unique`, etc.) was added starting with a foreign-key column, InnoDB replaced the implicit single-column FK index. Rolling back that composite index without recreating the single-column FK index failed with Error `1553`.
   * *Fix:* Updated `down()` in `2026_10_25_202345`, `2026_10_30_000001`, `2026_11_22_000007`, `2026_11_24_000001`, `2026_11_30_000001`, `2026_12_01_000003`, and `2026_12_01_000006` to ensure the single-column FK index exists on `['mysql', 'mariadb']` prior to dropping the added composite/unique index.
4. **Strict `ONLY_FULL_GROUP_BY` (`1140`) HTTP 500 in `Vendor\DashboardController::index()`:**
   * *Failure:* `$profile->menuItems()->toBase()->selectRaw('COUNT(*) ..., SUM(...)')->first()` inherited `orderBy('sort_order')->orderBy('id')` from `VendorProfile::menuItems()`, throwing `SQLSTATE[42000]: 1140` on MariaDB (and incompatible with MySQL 8 / PostgreSQL `ONLY_FULL_GROUP_BY`).
   * *Fix:* Added `->reorder()` before `->selectRaw(...)` in [`app/Http/Controllers/Vendor/DashboardController.php`](file:///c:/capstone%20demo%202/nightlifebd-main/app/Http/Controllers/Vendor/DashboardController.php).
5. **Implicit `ON UPDATE CURRENT_TIMESTAMP` Corruption & Strict `emergency_contacts.phone` Truncation (`2026_12_07_000004`):**
   * *Failure:* MariaDB/MySQL assigned `DEFAULT current_timestamp() ON UPDATE current_timestamp()` to the first non-null `TIMESTAMP` columns (`trips.expires_at`, `safety_timers.due_at`, `sos_requests.expires_at`). Any `increment('view_count')`, ping `update()`, or SOS completion `update()` silently overwrote `expires_at` to `now()`, immediately triggering `410 Gone` on active trips and breaking SOS duplicate detection. Separately, `emergency_contacts.phone` (`VARCHAR(11)`) threw `SQLSTATE[22001]: 1406` on validated 14-char E.164 `+8801...` numbers.
   * *Fix:* Created corrective forward migration [`2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns.php`](file:///c:/capstone%20demo%202/nightlifebd-main/database/migrations/2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns.php) converting `trips.expires_at`, `safety_timers.due_at`, `sos_requests.expires_at`, and `vendor_deals.{starts_at,ends_at}` to non-auto-updating `DATETIME` and widening `emergency_contacts.phone` to `VARCHAR(30)` (with clean `down()` rollback).
   * *Test-Only Adjustments:* Updated 2 stale over-length/SQLite-only test fixtures (`'badge' => 'verified_safe'` -> `'safe'` within `varchar(12)` in `Stage2HardeningAndReliabilityTest` / `Stage2PerformanceTest`, driver-aware trigger syntax in `Stage2HardeningAndReliabilityTest`, and 42-char -> 40-char `trips.token` fixture in `Phase3NewFunctionalityTest`).

---

## 3. Migration, Rollback & Schema Inspection Results

| Check | Engine / Connection | Cycle | Result |
| :--- | :--- | :--- | :--- |
| All 43 migrations forward, full rollback to 0 tables, and full reapplication | `MariaDB 10.4.32` (`mariadb` driver, `nl_verify_mariadb`) | `43 UP -> 43 DOWN -> 43 UP` | **Passed (`ExitCodes: 0, 0, 0`)** |
| All 43 migrations forward, full rollback to 0 tables, and full reapplication | `MariaDB 10.4.32` (`mysql` driver, `nl_verify_mysql`) | `43 UP -> 43 DOWN -> 43 UP` | **Passed (`ExitCodes: 0, 0, 0`)** |
| All 43 migrations forward, `--step=8` data-clamping rollback (`venues`), full rollback to 0, and reapplication | `SQLite 3.39.2` (isolated temp `.sqlite` via `Phase8Batch3RemediationTest`) | `43 UP -> 8 DOWN -> 43 DOWN -> 43 UP` | **Passed (`Exit Code 0`)** |

### Verified Live Schema Constraints on `nl_verify_mariadb` (`information_schema.TABLE_CONSTRAINTS` & `SHOW CREATE TABLE`)
* **CHECK Constraints:** `venues.chk_venues_lighting`, `venues.chk_venues_price_tier` (`price_tier IS NULL OR price_tier BETWEEN 1 AND 4`), `reports.chk_reports_severity`, `reports.chk_reports_rating`.
* **Timestamps & Phones Fixed:** `trips.expires_at`, `sos_requests.expires_at`, `safety_timers.due_at`, and `vendor_deals.{starts_at,ends_at}` verified as `datetime NOT NULL` (zero `ON UPDATE current_timestamp()`); `emergency_contacts.phone` verified as `varchar(30) NOT NULL`.
* **Foreign Keys & Indexes:** `venues_google_place_id_index`, `reports_assigned_to_foreign`, `reports_moderator_due_at_index`, `emergency_contacts_user_phone_unique`, and all `restrictOnDelete` financial FKs verified intact with zero unrelated drops.

---

## 4. Historical Migration Compatibility Analysis

1. **Migrations Whose `down()` Only Changed (`2026_10_25_202345`, `2026_10_30_000001`, `2026_11_22_000001`/`000002`/`000003`/`000005`/`000006`/`000007`, `2026_11_24_000001`, `2026_11_30_000001`, `2026_12_01_000003`, `2026_12_01_000006`):**
   * `up()` was unchanged; fresh and previously migrated databases have identical forward schemas, while rollbacks now preserve InnoDB/SQLite constraints cleanly.
2. **Existing Databases & Forward Corrective Migration (`2026_12_07_000004`):**
   * Because existing installations already ran `2026_10_08_000002`, `2026_10_08_000006`, `2026_12_01_000002`, and `2026_12_06_000003`, editing those historical files alone would **not** fix `trips.expires_at` (`ON UPDATE`), `safety_timers.due_at`, `sos_requests.expires_at`, `vendor_deals.{starts_at,ends_at}`, or `emergency_contacts.phone` on an already-migrated database. Adding `2026_12_07_000004` ensures **both** fresh installations and existing databases converge safely on `php artisan migrate`.
   * *PostgreSQL Pre-Launch Note:* If an existing staging PostgreSQL DB had previously executed Batch 1/2 `2026_11_18_000001` (which skipped PG CHECK creation), add those 4 CHECK constraints via idempotent DDL when provisioning PG staging (on fresh PG installs `2026_11_18_000001` + `2026_12_06_000002` already apply them cleanly).
3. **Rollback Data Safety:**
   * Rolling back `2026_12_06_000002` clamps `price_tier = 4 -> 3` and `NULL -> 2`; rolling back `2026_12_07_000001` / `2026_12_07_000004` narrows `users.phone` / `emergency_contacts.phone` to `varchar(11)`; rolling back `2026_12_07_000003` / `2026_11_19_000001` requires non-null `user_id`/`organizer_id`. Never run destructive historical rollbacks on populated production databases.

---

## 5. `PortableQuery` & Unicode Search Results

Executed directly against **`10.4.32-MariaDB`** (`nl_verify_concurrency`) and **`SQLite 3.39.2`** (`Phase8Batch3RemediationTest`):
* **English Case Folding (`TEA_HOUSE`, `tea_house`, `tEa_HoUsE`):** Matched `[1]` identically on MariaDB and SQLite; decoy `TeaXHouse` (`id = 2`) was excluded (`_` escaped to `!_` via `ESCAPE '!'`).
* **Bangla & Mixed Script (`ধানমন্ডি`, `ধানমন্ডি tea_house`, `৫০%`, `ফুচকা`):** Matched target Bangla/mixed rows cleanly on both `utf8mb4_unicode_ci` MariaDB and UTF-8 SQLite.
* **Wildcards & Escape Char (`৫০%`, `50%`, `!Special`):** Escaped `%` and `!` matched ONLY literal strings containing `%` or `!` and never broadened to `500` records.
* **Empty/Whitespace & Exact Filters:** `'   '` returned unfiltered paginated set (`2` venues); `area => 'Dhanmondi'` matched strictly `'Dhanmondi'` (`[1]`) without matching `'Dhanmondi 27'`.
* **Engine Note (`ILIKE` vs `LIKE`):** PostgreSQL `ILIKE ? ESCAPE '!'` (verified via `PostgresGrammar` SQL compilation) provides true Unicode case folding on `C`/`UTF-8` locales; SQLite's built-in `LIKE` folds ASCII `A-Z` case only (safe for Bangla, which is unicameral, and documented for SQLite).

---

## 6. Real Multi-Process Concurrency Results (`10.4.32-MariaDB` InnoDB)

Executed synchronized parallel PHP worker processes (`proc_open` + barrier file) directly against isolated **`10.4.32-MariaDB`** (`nl_verify_concurrency`):
* **Concurrent Last-Seat Booking (`capacity = 1`, 2 simultaneous `EventBookingController::store()` workers):** 1 worker succeeded (`HTTP 302`), 1 worker rejected cleanly (`ValidationException: Only 0 tickets remaining for this tier.`). Result: **`booked_count = 1`**, **`confirmed_rows = 1`** (zero overselling).
* **Concurrent Pickup vs Vendor Offline/Sold-Out Toggle (3 simultaneous workers):** Both pickup requests received flash error `"This stall is currently offline..."` inside locked transaction; **`orders_created = 0`**, `vendor_is_live_after = false`.
* **Concurrent Booth Approve vs Reject + Paid Protection:** Simultaneous `approveBooth`/`rejectBooth` workers serialized cleanly on `EventVendorBooth::lockForUpdate()` leaving deterministic status, while PHPUnit verified `'paid'` booths reject both `approveBooth` and `rejectBooth`.
* **Concurrent `AccountDeletionService::deleteAccount()` Race (2 simultaneous deletion workers):** Both returned cleanly under `User::lockForUpdate()`, deleted user once, clamped **`tier_booked_count = 0`** (no negative underflow), preserved `EventBooking` and **`PaymentEvent` (`1`)**, and wrote **`AuditLog` `user.account_deleted` once (`audit_count = 1`)**.

---

## 7. Full Application & Tooling Verification Results

All commands below ran strictly **after the final code, migration, and test edits**:

| Command | Engine / Environment | Exit Code | Result |
| :--- | :--- | :--- | :--- |
| `php artisan test` *(full suite)* | **`MariaDB 10.4.32`** (`mariadb` strict, `nl_verify_mariadb`) | `0` | **`459 passed (3266 assertions)`** in `72.21s` (0 failed, 0 skipped) |
| `php artisan test` *(full suite)* | **`SQLite 3.39.2`** (`:memory:`) | `0` | **`459 passed (3266 assertions)`** in `81.23s` (0 failed, 0 skipped) |
| `composer lint` (`vendor/bin/pint --test`) | `PHP 8.2.12` | `0` | `{"tool":"pint","result":"passed"}` |
| `composer audit` | Composer lockfile | `0` | `No security vulnerability advisories found.` |
| `npm audit` *(full audit)* | npm lockfile | `0` | `found 0 vulnerabilities` |
| `npm run build` (`vite build`) | Vite `7.3.7` | `0` | `59 modules transformed ... built in 2.49s` |
| `php artisan route:list --except-vendor` | `SQLite 3.39.2` | `0` | `Showing [205] routes` |
| `php artisan nightlife:preflight` | `SQLite 3.39.2` | `0` | `NightLifeBD preflight passed.` with expected local-dev warnings (`APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, default demo accounts exist, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat missing, Gemini live test failed) |

---

## 8. Blocked Checks & Remaining Engine Risks

* **Oracle MySQL 8.0 Not Executed Locally:** MariaDB `10.4.32` validates strict-mode InnoDB locking, DDL, indexes, and `utf8mb4_unicode_ci` behavior, but Oracle MySQL 8.0 differences (`DROP CHECK` vs `DROP CONSTRAINT`, invisible/functional indexes, `explicit_defaults_for_timestamp=ON`) must be verified once in MySQL 8.0 staging/CI.
* **PostgreSQL 15+ Not Executed Locally:** Blocked locally due to missing `pdo_pgsql`, PostgreSQL server, Docker, and WSL. Execute the Batch 3 staging checklist (migrations + rollbacks, `\d+` constraints, `ILIKE` search, `Admin\DashboardController` `CAST(... AS DATE)` / `IS TRUE` / `EXTRACT(EPOCH ...)`, and parallel booking race) against PostgreSQL 15+ before deploying on PostgreSQL.

---

**CROSS-DATABASE VERIFICATION PARTIALLY PASSED — ENGINE GAPS**
