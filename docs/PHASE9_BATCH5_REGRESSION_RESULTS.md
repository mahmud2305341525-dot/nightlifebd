# NightLifeBD — Phase 9, Batch 5: Regression Results

**Date:** 2026-12-07

| Check | Engine / Scope | Result |
|---|---|---|
| `php artisan test tests/Feature/Phase9Batch5RenderBlockersTest.php` | `SQLite 3.39.2` | **4 passed (31 assertions)** |
| `php artisan test` *(full suite)* | `SQLite 3.39.2` | **477 passed (3,615 assertions)**, 0 failed, 0 skipped |
| `php artisan test` *(full suite)* | `MariaDB 10.4.32` (strict mode, `nl_p9b5_test`, cleaned up afterward) | **477 passed (3,615 assertions)**, 0 failed, 0 skipped |
| `composer lint` (`pint`) | `PHP 8.2.12` | **Passed** (`exit 0`) |
| `composer audit` | Composer lockfile | **0 advisories** (`exit 0`) |
| `npm audit` | npm lockfile | **0 vulnerabilities** (`exit 0`) |
| `npm run build` (`vite 7.3.7`) | Frontend assets | **Built cleanly** (`59` modules, `1.93s`, `exit 0`) |
| `php artisan config:cache` & `route:cache` *(then `optimize:clear`)* | Bootstrap cache | **Passed** (`ConfigCache=0`, `RouteCache=0`) |
| `git diff --check` | Working tree | **Passed** (`exit 0`) |
| `docker build` / **PostgreSQL 15+** / live S3 bucket | Local host | **Not Executed** (`docker`, `psql`, `pdo_pgsql`, live S3 unavailable locally) |

**Verdict:** `PASS WITH DOCUMENTED LIMITATIONS`
