# NightLifeBD — Phase 9, Batch 2: Database Compatibility & Verification Matrix

**Date:** 2026-12-07  
**Mode:** Strict Read-Only Audit (no database engine selected automatically)

---

## 1. Option Comparison: Render PostgreSQL 15+ vs. External Managed MariaDB/MySQL

| Criterion | Render Managed PostgreSQL 15+ | External Managed MariaDB 10.4+ / MySQL 8.0 |
|---|---|---|
| **Local Verification Status** | **NOT VERIFIED** (`pdo_pgsql` & PG server unavailable locally) | **MariaDB 10.4.32 VERIFIED** (`470 passed, 3,569 assertions`, 43 migrations UP/DOWN/UP); **Oracle MySQL 8.0 NOT VERIFIED** |
| **Render Integration** | Native private network, `DATABASE_URL` -> `DB_URL`, Render Blueprint (`render.yaml`), automated snapshots on paid plans | External network hop; requires `MYSQL_ATTR_SSL_CA` (`config/database.php:63,83`) and separate billing/backup setup |
| **Known Code/Migration Areas to Verify** | `2026_11_18_000001` & `2026_12_06_000002` (`DROP CONSTRAINT IF EXISTS`, `CHECK` constraints), `2026_12_07_000004` (`CHAR_LENGTH`, `dateTime` -> `timestamp`), `Admin\DashboardController` (`is_banned IS TRUE`, `EXTRACT(EPOCH ...)`), `PortableQuery::ilike()`, `Vendor\DashboardController` (`ONLY_FULL_GROUP_BY`), `EventBookingController` / `AccountDeletionService` (`lockForUpdate()`) | Same-provider MariaDB `10.4+` preserves tested behavior; Oracle MySQL 8.0 requires verifying `DROP CHECK` via `information_schema.TABLE_CONSTRAINTS` (`2026_12_06_000002:102-109`, `2026_11_18_000001:79-86`) |
| **Free-Tier Viability** | Not viable for production (30-day expiration, 1 GB cap, no backups) | Depends on external provider |

---

## 2. Pre-Selection Verification Matrix

| Check | Command | SQLite 3.39.2 | MariaDB 10.4.32 | PostgreSQL 15+ |
|---|---|---|---|---|
| **Full Migration Cycle** | `php artisan migrate --force && php artisan migrate:rollback --force && php artisan migrate --force` | **PASS** (isolated) | **PASS** (`up=0, down=0, reup=0`) | **NOT VERIFIED** (must pass `0, 0, 0`) |
| **2026_12_07_000004 Rollback Safety** | `php artisan test tests/Feature/Phase8Batch3CRollbackSafetyTest.php` + live long-phone / `NULL` deal-date abort | **PASS** (`6 passed`) | **PASS** (`LongPhoneRollbackExit=1`, `NullEndsAtRollbackExit=1`) | **NOT VERIFIED** (verify `CHAR_LENGTH(phone) > 11` & `NOT NULL` restore) |
| **Full Test Suite** | `php artisan test` | **PASS** (`470 passed, 3,569 assertions`) | **PASS** (`470 passed, 3,569 assertions`) | **NOT VERIFIED** (must pass `470` tests, `0` skipped/failed) |
| **Case-Insensitive Search** | `PortableQuery::ilike()` (`Phase8Batch3RemediationTest`) | **PASS** | **PASS** | **NOT VERIFIED** (grammar-verified only; must pass live `ILIKE` + Bangla + `!` escape) |
| **Multi-Process Row Locking** | Concurrent booking/pickup/booth/deletion workers | N/A (`DEFERRED` single-writer) | **PASS** (InnoDB `lockForUpdate()`) | **NOT VERIFIED** (must verify `FOR UPDATE` serialization) |
| **Preflight & Cache** | `php artisan nightlife:preflight`, `config:cache`, `route:cache` | **PASS** | **PASS** | **NOT VERIFIED** |
