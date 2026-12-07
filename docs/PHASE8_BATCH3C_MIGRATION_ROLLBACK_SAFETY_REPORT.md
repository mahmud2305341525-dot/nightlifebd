# NightLifeBD — Phase 8, Batch 3C: Migration Rollback Safety Report

**Date:** 2026-12-07  
**Branch:** `Marufs-bd` (base commit `db81598`)  
**Scope:** Targeted remediation of confirmed Batch 3B rollback asymmetry, data-truncation risk, and selective index-rollback guards (`docs/PHASE8_BATCH3B_POST_REMEDIATION_REVIEW.md`).

---

## 1. Findings Addressed & Root Cause

1. **HIGH — Unsafe `emergency_contacts.phone` shrink in `2026_12_07_000004::down()`**
   - `up()` widens `emergency_contacts.phone` from `VARCHAR(11)` to `VARCHAR(30)` to support E.164 numbers (such as `+8801712345678`, 14 chars).
   - Although `EmergencyContactController::store()` normalizes HTTP-submitted Bangladeshi numbers to 11 digits (`01[3-9]\d{8}`), longer numbers can exist via models, seeders, or tests.
   - The previous `down()` unconditionally altered `phone` back to `VARCHAR(11)`, risking silent truncation under non-strict SQL modes or mid-migration failure (`SQLSTATE[22001]` / `1406`) after partial DDL execution under strict SQL modes.

2. **HIGH — `vendor_deals.starts_at` and `vendor_deals.ends_at` nullability asymmetry in `2026_12_07_000004::down()`**
   - `2026_12_06_000003_create_vendor_portal_tables.php` originally defined both columns as `dateTime` (`NOT NULL`), and `VendorDeal::isAvailableForClaim()` assumes non-null `Carbon` instances.
   - The previous `down()` altered both columns to `nullable()` to avoid MariaDB `1067 Invalid default value` on dual `TIMESTAMP` columns, introducing schema drift on rollback.

3. **LOW/MEDIUM — Missing `Schema::hasIndex(...)` guards in earlier FK-index rollback migrations**
   - Four of the seven Batch 3A FK-index rollback migrations (`2026_10_25_202345`, `2026_10_30_000001`, `2026_11_22_000007`, `2026_11_24_000001`) lacked `Schema::hasIndex(...)` guards before `dropIndex`/`dropUnique`.

---

## 2. Changes Implemented

| File | Change |
|---|---|
| `database/migrations/2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns.php` | Added pre-DDL precondition checks at the top of `down()` checking `LENGTH(phone) > 11` (SQLite) / `CHAR_LENGTH(phone) > 11` (other drivers) on `emergency_contacts` and `starts_at IS NULL OR ends_at IS NULL` on `vendor_deals`, throwing `RuntimeException` with row counts and remediation guidance before any `Schema::table(...)` runs. Restored `vendor_deals.starts_at` and `vendor_deals.ends_at` rollback to `dateTime` `NOT NULL` (`nullable(false)`), matching `2026_12_06_000003`. |
| `database/migrations/2026_10_25_202345_add_performance_indexes.php` | Guarded `dropIndex` calls in `down()` with `Schema::hasIndex(...)`. |
| `database/migrations/2026_10_30_000001_add_unique_constraint_to_emergency_contacts.php` | Guarded `dropUnique` call in `down()` with `Schema::hasIndex(...)`. |
| `database/migrations/2026_11_22_000007_add_phase7_operational_indexes.php` | Guarded `dropIndex` calls in `down()` with `Schema::hasIndex(...)`. |
| `database/migrations/2026_11_24_000001_add_stage2_performance_and_integrity_indexes.php` | Guarded `dropIndex` / `dropUnique` calls in `down()` with `Schema::hasIndex(...)`. |
| `tests/Feature/Phase8Batch3CRollbackSafetyTest.php` | Added 4 isolated integration tests covering safe rollback & `NOT NULL` preservation, abort on `>11`-char `emergency_contacts.phone`, abort on `NULL` `vendor_deals` dates, data/migration-state preservation after failed rollback, and idempotent selective index rollback/reapply. |

---

## 3. Rollback & Data-Preservation Strategy

- **Precondition-guarded rollback (`2026_12_07_000004`):** Because `up()` widens `emergency_contacts.phone` to `VARCHAR(30)`, shrinking back to `VARCHAR(11)` is only safe when no existing row exceeds 11 characters. Running precondition queries *before* any DDL ensures `down()` never partially mutates tables or truncates user data on MySQL/MariaDB (where DDL statements auto-commit).
- **Schema symmetry:** When preconditions pass, `vendor_deals.starts_at` and `vendor_deals.ends_at` roll back to `dateTime` (`NOT NULL`), matching `2026_12_06_000003` with zero `nullable()` drift and zero MariaDB `1067` errors.
- **Selective index rollbacks:** All 7 FK-index rollback migrations (`2026_10_25_202345`, `2026_10_30_000001`, `2026_11_22_000007`, `2026_11_24_000001`, `2026_11_30_000001`, `2026_12_01_000003`, `2026_12_01_000006`) now guard index drops with `Schema::hasIndex(...)`. On MySQL/MariaDB, if one of these is rolled back individually (creating a supporting `*_foreign` index) and later re-applied, the extra explicit index remains harmlessly redundant in InnoDB.

---

## 4. Verification Results

All tests and database checks ran against isolated temporary databases; the primary database and `.env` were untouched, and temporary MariaDB processes/directories were shut down and deleted after verification.

1. **Targeted Batch 3C + Batch 3 Tests (SQLite `3.39.2`):**
   - `php artisan test tests/Feature/Phase8Batch3CRollbackSafetyTest.php tests/Feature/Phase8Batch3RemediationTest.php` → **8 passed (137 assertions)**.
2. **Isolated `10.4.32-MariaDB` (strict SQL mode `STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`):**
   - Full 43-migration `UP -> DOWN -> UP` cycle (`nl_b3c_verify`) → **`up=0`, `down=0`, `reup=0`**.
   - Rollback with `+8801712345678` in `emergency_contacts.phone` → aborted with `RuntimeException` (`LongPhoneRollbackExit=1`), preserved `+8801712345678` verbatim, and kept `2026_12_07_000004` in `migrations`.
   - Rollback after normalizing phone to `01712345678` → succeeded (`SafeRollback=0`), preserved phone and `vendor_deals` dates, kept `vendor_deals.starts_at` and `ends_at` as `datetime` `Null=NO`, and re-applied cleanly (`Reapply=0`).
   - Full test suite on `10.4.32-MariaDB` (`nl_b3c_test`) → **463 passed (3307 assertions)**.
3. **Full Test Suite (SQLite `3.39.2`):**
   - `php artisan test` → **463 passed (3307 assertions)**.
4. **Linting, Audits, and Frontend Build:**
   - `composer lint` (`pint`) → **passed** (exit `0`).
   - `composer audit` → **0 security vulnerability advisories** (exit `0`).
   - `npm audit` → **0 vulnerabilities** (exit `0`).
   - `npm run build` → **built cleanly** (`public/build/manifest.json`, CSS/JS assets, exit `0`).

---

## 5. Remaining Scope & Engine Notes

- **Unverified engines locally:** Oracle MySQL 8.0 and PostgreSQL 15+ were not executed locally (Docker/WSL and `pdo_pgsql` are unavailable on this host). Compatibility on those engines is not claimed from SQLite/MariaDB runs.
- **Operator note for `2026_12_07_000004` rollback:** If `emergency_contacts` rows with `>11`-character phone numbers or `vendor_deals` rows with `NULL` dates exist in production, `migrate:rollback` will intentionally refuse with a `RuntimeException` until an operator explicitly archives or normalizes those rows.

**Verdict:** `BATCH 3C PASSED — ROLLBACK SAFETY VERIFIED`
