# NightLifeBD — Phase 9, Batch 7: Remaining Deployment Blockers & Paid Services

**Date:** 2026-12-07

## 1. Verified Locally vs. Remaining Staging Blockers

| Item | Current Status | Action Required |
|---|---|---|
| Local application, security, storage-streaming, & regression tests | **Verified** (`477 passed, 3,615 assertions` on SQLite `3.39.2` & strict `MariaDB 10.4.32`; Pint, Composer audit, npm audit, Vite build, config/route cache passed) | None locally. |
| Docker container build & runtime (`Dockerfile`, `entrypoint.sh`, `$PORT`) | **Unverified locally** (`docker` unavailable on local host) | Build and boot via Render staging deploy. |
| **PostgreSQL 15+** migrations, queries, & concurrency | **Unverified locally** (`psql` & `pdo_pgsql` unavailable locally) | Execute full migration/test verification against `nightlifebd-db` (or isolated PG 15+ staging DB). |
| Live external S3/R2 private bucket operations | **Unverified locally** (tested with mocked `FilesystemAdapter`) | Provision private S3/R2 bucket and test upload/stream/`403`/delete in staging. |
| Live Render services (`queue:work`, `schedule:run`, Redis, SMTP, Turnstile, ORS, Gemini, `TRUSTED_PROXIES`) | **Unverified locally** | Configure `sync: false` secrets in Render Dashboard and pass `php artisan nightlife:preflight`. |

## 2. Services Requiring Paid Plans (No Invented Pricing)
- **Render Paid Services Required for Production/Realistic Staging:**
  1. `nightlifebd-web` (Starter+ to avoid 15-minute free-tier spin-down & ~50s cold starts)
  2. `nightlifebd-worker` (Background Workers require paid plan)
  3. `nightlifebd-scheduler` (Cron Jobs require paid plan)
  4. `nightlifebd-db` (Managed PostgreSQL; free tier expires after 30 days with no automated backups)
  5. `nightlifebd-redis` (Key Value Starter+ for persistence across restarts)
  6. External private S3-compatible object storage (e.g., Cloudflare R2 / AWS S3)
- **Status:** **READY FOR RENDER STAGING DEPLOYMENT** (all code/config/documentation blockers are resolved; remaining verification items require live Render + PostgreSQL + S3 staging infrastructure).
