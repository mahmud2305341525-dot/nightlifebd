# NightLifeBD — Phase 9, Batch 6: PostgreSQL 15+ Verification Report

**Date:** 2026-12-07  
**Status Summary:** **BLOCKED** (`psql` and `pdo_pgsql` unavailable on local Windows host)

## 1. Status Matrix
| Check | Status | Details |
|---|---|---|
| Static raw-SQL portability scan (`app/*.php`, `database/migrations/*.php`) | **VERIFIED** | Scanned `whereRaw`, `selectRaw`, `orderByRaw`, `havingRaw`, `TIMESTAMPDIFF`, `julianday`, `strftime`, `IFNULL`, `GROUP_CONCAT`, `REGEXP`, `RAND(`. `Admin\DashboardController`, `Vendor\DashboardController`, `PortableQuery`, and `2026_12_07_000004` branch cleanly by driver; `Partner\DashboardController` and `AiTaskService` use standard ANSI `CASE WHEN`. |
| SQLite `3.39.2` full suite (`php artisan test`) | **VERIFIED** | **477 passed (3,615 assertions)**, 0 failed, 0 skipped. |
| MariaDB `10.4.32` strict-mode full suite (Batch 5) | **VERIFIED** | **477 passed (3,615 assertions)**, 0 failed, 0 skipped. |
| Live PostgreSQL 15+ migrations, constraints, locking, rollback, & full suite | **BLOCKED** | `Get-Command psql` returned empty and `php -r "extension_loaded('pdo_pgsql')"` printed `pdo_pgsql=NO`. |
| `FAILED` checks | None | — |

## 2. Required Staging / CI PostgreSQL Commands
```bash
php artisan migrate --force
php artisan migrate:rollback --force
php artisan migrate --force
php artisan test tests/Feature/Phase8Batch3CRollbackSafetyTest.php tests/Feature/Phase8Batch3RemediationTest.php
php artisan test
```
