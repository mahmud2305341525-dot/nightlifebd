# NightLifeBD — Phase 8, Batch 3E: Final Migration Regression Coverage

**Date:** 2026-12-07  
**Branch:** `Marufs-bd` (base commit `db81598`)  
**Scope:** Close the remaining Batch 3D regression-test coverage gaps without altering application behavior or starting Phase 8 Batch 4.  
**Payment Boundary Preserved:** `NIGHTLIFE_PAYMENTS_DRIVER=none`

---

## 1. Original Gaps Addressed

From `docs/PHASE8_BATCH3D_INDEPENDENT_VERIFICATION_AND_CLOSURE.md` (Section 6):
1. **Missing `vendor_deals.ends_at = NULL` rollback-abort test:** `Phase8Batch3CRollbackSafetyTest` previously tested `starts_at = NULL` only, leaving `ends_at = NULL` unexercised in automated PHPUnit coverage.
2. **Missing populated legacy-schema upgrade-path test:** No automated test reproduced an existing installation whose schema predated `2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns.php`, populated representative records, and upgraded forward through `2026_12_07_000004`.

---

## 2. Tests Added

Added two tests to `tests/Feature/Phase8Batch3CRollbackSafetyTest.php`:

1. **`test_rollback_aborts_when_vendor_deals_contain_null_ends_at`**
   - Migrates an isolated temporary SQLite database, seeds baseline records, sets `vendor_deals.ends_at = NULL`, and invokes `migrate:rollback --step=1`.
   - Asserts `RuntimeException` mentioning `2026_12_07_000004` and `NULL starts_at or ends_at`.
   - Verifies `2026_12_07_000004` remains recorded in `migrations`, `emergency_contacts.phone` (`01712345678`) and `vendor_deals.starts_at`/`ends_at` remain unchanged, and `vendor_deals.starts_at` remains `nullable === false`.

2. **`test_populated_legacy_schema_upgrades_cleanly_through_2026_12_07_000004_and_supports_guarded_rollback`**
   - Reproduces the exact pre-`2026_12_07_000004` schema by running all 42 preceding migrations via `app('migrator')`.
   - Inserts representative rows into `emergency_contacts` (`01712345678`), `vendor_deals`, `trips`, `safety_timers`, and `sos_requests`.
   - Runs `php artisan migrate --force` to apply `2026_12_07_000004` forward onto the populated database.
   - Verifies all existing phone and timestamp values are preserved verbatim, `vendor_deals.{starts_at,ends_at}` remain `NOT NULL`, and `emergency_contacts.phone` now accepts 14-char E.164 (`+8801712345678`).
   - Verifies guarded rollback aborts while `+8801712345678` exists, then succeeds and reapplies cleanly once that row is removed.

---

## 3. Legacy Schema Reproduced

Inspected directly from historical migrations (no invented schema details):
- `2026_10_08_000002_create_emergency_contacts_table.php`: `emergency_contacts.phone` as `string('phone', 11)`.
- `2026_10_08_000006_create_safety_tools_tables.php`: `trips.expires_at` and `safety_timers.due_at` as `timestamp(...)`.
- `2026_12_01_000002_create_sos_requests_table.php`: `sos_requests.expires_at` as `timestamp(...)`.
- `2026_12_06_000003_create_vendor_portal_tables.php`: `vendor_deals.starts_at` and `vendor_deals.ends_at` as `dateTime(...)` (`NOT NULL`).

---

## 4. Database Engines Tested & Exact Verification Results

All tests ran on `PHP 8.2.12` / `Laravel 12.75.0` using isolated temporary databases; the primary database and `.env` were untouched, and the temporary MariaDB instance (`127.0.0.1:3317`) and scratch datadir were shut down and deleted after verification.

| Check | Engine / Environment | Result |
|---|---|---|
| `php artisan test tests/Feature/Phase8Batch3CRollbackSafetyTest.php tests/Feature/Phase8Batch3RemediationTest.php` | `SQLite 3.39.2` (isolated temp `.sqlite`) | **10 passed (161 assertions)**, 0 failed, 0 skipped |
| `php artisan test` *(full suite)* | `SQLite 3.39.2` | **465 passed (3,331 assertions)**, 0 failed, 0 skipped |
| `php artisan test` *(full suite)* | `MariaDB 10.4.32` (strict SQL mode) | **465 passed (3,331 assertions)**, 0 failed, 0 skipped |
| Legacy upgrade + `ends_at = NULL` rollback abort | `MariaDB 10.4.32` (`nl_b3e_verify`) | **`UpgradeExit=0` (`varchar(30)`, `datetime NO NULL`, values preserved); `NullEndsAtRollbackExit=1` (`RuntimeException`, data & `migrations` preserved)** |
| `composer lint` (`vendor/bin/pint --test`) | `PHP 8.2.12` | **Passed** (`{"tool":"pint","result":"passed"}`) |
| `composer audit` | Composer lockfile | **Passed** (`0` security vulnerability advisories) |
| `npm audit` | npm lockfile | **Passed** (`0` vulnerabilities) |
| `npm run build` (`vite build`) | Vite `7.3.7` | **Passed** (59 modules transformed, built in `2.91s`) |

---

## 5. Remaining Limitations & Batch 3 Closure Readiness

- **Unverified engines locally:** Oracle MySQL 8.0 and PostgreSQL 15+ remain unexecuted locally (no local server, `pdo_pgsql`, Docker, or WSL). Compatibility on those engines is not claimed from SQLite/MariaDB runs.
- **Closure readiness:** All identified Batch 3D regression-test gaps are closed, and Batch 3 is ready for closure on **SQLite 3.39.2** and **MariaDB 10.4.32** (with Oracle MySQL 8.0 and PostgreSQL 15+ verification tracked for CI/staging).

**BATCH 3E PASSED — FINAL REGRESSION GAPS CLOSED**
