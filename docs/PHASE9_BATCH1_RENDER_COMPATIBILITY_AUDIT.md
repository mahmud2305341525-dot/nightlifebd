# NightLifeBD — Phase 9, Batch 1: Render Deployment Compatibility Audit

**Audit Date:** 2026-12-07  
**Mode:** Strict Read-Only Audit (zero edits to application code, migrations, configuration, tests, `.env`, or database records)  
**Target:** NightLifeBD (`Laravel 12.75.0`, `PHP 8.2.12`, branch `Marufs-bd`)  
**Target Hosting:** Render (Docker-based); alternative evaluated: Vercel  
**Launch Guardrails:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`

---

## 1. Executive Summary

NightLifeBD is architecturally well-suited for a **Docker-based deployment on Render** (Nginx + PHP-FPM 8.2+ container binding to Render's dynamic `PORT`, backed by Render Managed PostgreSQL or an external managed MariaDB/MySQL, Render Key Value, a dedicated Background Worker, a Cron Job, and S3-compatible private object storage).

However, the repository is **not yet plug-and-play for Render**:
- **Missing container & Blueprint files:** No `Dockerfile`, `.dockerignore`, or `render.yaml` exists in the repository (`FAIL`).
- **Database gap:** Render provides Managed PostgreSQL, but **PostgreSQL 15+ has not been executed locally** (`NOT VERIFIED`); only `SQLite 3.39.2` and strict `MariaDB 10.4.32` are verified (`470 passed, 3,569 assertions`).
- **Storage gap:** Render containers use ephemeral filesystems, and Render Persistent Disks are paid-only, single-instance, and cannot be shared across Web + Worker + Cron services. Currently, `composer.json` lacks `league/flysystem-aws-s3-v3`, `config/filesystems.php:41-47` hardcodes `report_photos` to `local`, and `ReportPhotoController.php:60,73` calls `$disk->path($relPath)` (`FAIL` for multi-service S3 without a targeted adapter update).
- **Free-tier incompatibility:** Render Free Web Services spin down after 15 minutes (~50s cold start), lack persistent disks, and Render Free PostgreSQL expires after 30 days; standalone Background Workers and Cron Jobs require paid plans.

**Verdict:** `READY WITH BLOCKERS`

---

## 2. Render Compatibility Status (Subsystem Matrix)

| Subsystem | Status | Evidence & Notes |
|---|---|---|
| **Git & Codebase Baseline** | **PASS** | Inspected `git status -sb` (`Marufs-bd`); `470 passed (3,569 assertions)` on SQLite & MariaDB `10.4.32`, Pint passed, `composer audit` 0, `npm audit` 0, Vite build passed, `205` routes, `config:cache` & `route:cache` passed. |
| **Docker & HTTP Server** | **FAIL** | No `Dockerfile`, `.dockerignore`, or `render.yaml` exists yet. Requires multi-stage Docker build (Node/Vite + PHP 8.2+ FPM + Nginx binding `$PORT`). |
| **Database (MariaDB 10.4.32)** | **PASS** | Verified end-to-end (`43` migrations UP/DOWN/UP, strict mode, `470` tests). Not natively hosted by Render (requires external managed MariaDB/MySQL if chosen). |
| **Database (PostgreSQL 15+)** | **NOT VERIFIED** | Render's native DB. `pdo_pgsql` and PostgreSQL server unavailable locally; `Admin\DashboardController`, `PortableQuery::ilike()`, `2026_12_06_000002`, and `2026_11_18_000001` require live PG staging verification. |
| **Persistent & Private Storage** | **FAIL** | Ephemeral Render containers + unshareable Persistent Disks conflict with `local`-hardcoded `report_photos` (`config/filesystems.php:41-47`), `ReportPhotoController::show()` (`$disk->path()`), and missing `league/flysystem-aws-s3-v3`. |
| **Queue & Scheduler** | **PASS** *(architecture)* / **NOT VERIFIED** *(on Render)* | App supports `QUEUE_CONNECTION=redis`/`database`, `NIGHTLIFE_USE_QUEUE=true`, `queue:work`, `queue:restart`, and `schedule:run`, but requires separate paid Render Background Worker & Cron Job services. |
| **Trusted Proxies, HTTPS & Health** | **PASS** | `TrustProxies`, `SecurityHeaders`, `SESSION_SECURE_COOKIE`, `/up`, `/health/live`, and `/health` are compatible with Render's TLS reverse proxy once `TRUSTED_PROXIES` is configured. |
| **Payments & Demo Guardrails** | **PASS** | `NIGHTLIFE_PAYMENTS_DRIVER=none` and `NIGHTLIFE_DEMO_ENABLED=false` remain strictly enforced. |

---

## 3. Database Recommendation

1. **Can PostgreSQL safely support the complete application?** Likely yes at the SQL/grammar level (Batch 3 added `PortableQuery::ilike()`, `is_banned IS TRUE`, `EXTRACT(EPOCH ...)`, and `DROP CONSTRAINT IF EXISTS`), **but it is `NOT VERIFIED` at runtime**.
2. **Queries & migrations requiring PostgreSQL verification:** Full 43-migration `UP -> DOWN -> UP`, `2026_12_06_000002`, `2026_11_18_000001`, `2026_12_07_000004`, `Admin\DashboardController`, `PortableQuery::ilike()`, `Vendor\DashboardController`, and multi-process row locking (`EventBookingController`, `AccountDeletionService`).
3. **External managed MySQL/MariaDB option:** Preserves the exact tested `MariaDB 10.4.32` architecture via an external managed provider (e.g., DigitalOcean Managed MySQL, Aiven, AWS RDS), using `MYSQL_ATTR_SSL_CA` (`config/database.php:63,83`) at the cost of cross-network latency.
4. **Recommendation:** For **Render-native simplicity**, target **Render Managed PostgreSQL (paid Starter+)** *only after* executing a dedicated PostgreSQL 15+ Docker/staging verification batch. If zero database-engine risk is prioritized over single-vendor billing, use an **external managed MariaDB 10.4+ / MySQL 8.0** (still requiring staging verification for Oracle MySQL 8.0). Note: Render `DATABASE_URL` must be mapped to `DB_URL` (`config/database.php:89`).

---

## 4. Docker Requirements

- **New files required:** `Dockerfile`, `.dockerignore`, and Nginx/Supervisor entrypoint config.
- **Base & Extensions:** `php:8.2-fpm` (or `8.3-fpm`) with `pdo_pgsql`, `pdo_mysql`, `gd` (with JPEG/PNG/WebP/FreeType), `exif`, `fileinfo`, `bcmath`, `mbstring`, `openssl`, `curl`, `tokenizer`, `xml`, `zip`, `opcache`, plus `phpredis`.
- **Build stages:**
  1. Node stage (`node:20-alpine`): `npm ci && npm run build` producing `public/build/manifest.json`.
  2. Composer stage: `composer install --no-dev --optimize-autoloader --no-interaction`.
  3. Runtime stage: Nginx + PHP-FPM (`upload_max_filesize=10M`, `post_max_size=25M`, `memory_limit=256M`, `max_execution_time=60`), document root `/var/www/html/public`, writable `storage/` and `bootstrap/cache/`, and startup template substituting Render's `$PORT` (default `10000`) into Nginx `listen ${PORT};`.

---

## 5. Storage Architecture

- **Current code reality:**
  - `IncidentPhotoService` writes sanitized images/thumbnails to `report_photos` (`storage/app/private/incident_photos`).
  - `ReportPhotoController::show()` (`L60-79`) serves authorized/public photos using `$disk->path($relPath)` + `response()->file(...)` (with `$disk->get()` fallback).
  - `VenueClaimController` and `AccountDeletionService` write/delete private evidence on `local` (`storage/app/private`); `Vendor\ProfileController` writes Bangla QR images to `public` (`storage/app/public/vendor-qr`).
- **Required Render target:**
  - **Recommended:** **S3-compatible private object storage** (e.g., Cloudflare R2 or AWS S3) for `report_photos`, `venue_claims`, and `vendor-qr` (or `public` disk), with `league/flysystem-aws-s3-v3` installed and `ReportPhotoController::show()` updated to stream via `Storage::disk(...)->get()`/`readStream()` when using non-local drivers. Private buckets must **never** expose public URLs; all `report_photos` remain gated by `ReportPhotoController`.
  - *(Alternative)* Single paid Web Service with a Render Persistent Disk mounted at `/var/www/html/storage/app` — **blocks** horizontal scaling and prevents separate Worker/Cron services from accessing uploaded files.

---

## 6. Queue and Scheduler Architecture

- **Web Service:** Runs Nginx + PHP-FPM listening on `$PORT`; pre-deploy command runs `php artisan migrate --force`.
- **Background Worker (Render Background Worker service):** Runs `php artisan queue:work --tries=3 --sleep=3 --timeout=90` (processes `AnalyzeReportJob`, `RunLiveDataSyncJob`).
- **Scheduler (Render Cron Job service, schedule `* * * * *`):** Runs `php artisan schedule:run` (executes `safety:check-timers`, `trips:check-stale`, `nightlife:scheduler-heartbeat`, `payments:expire`, `vendors:expire-live`, `trips:purge`, `safety:recalculate`, `events:notify-upcoming`, `nightlife:prune-retention`).
- **Cache/Queue Backend:** Render Key Value (paid for persistence across restarts) for `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, and `NIGHTLIFE_USE_QUEUE=true`.

---

## 7. Render-Specific Environment Variable Checklist

Preserve all rules from `docs/PRODUCTION_ENVIRONMENT_REFERENCE.md`, plus Render mappings:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY=<generated>`, `APP_URL=https://<service>.onrender.com` (or custom domain).
- `DB_CONNECTION=pgsql` (or `mariadb`/`mysql`) and `DB_URL=${DATABASE_URL}` (from Render DB internal connection string).
- `REDIS_CLIENT=phpredis`, `REDIS_URL=${REDIS_URL}` (from Render Key Value), `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `NIGHTLIFE_USE_QUEUE=true`.
- `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `SESSION_SAME_SITE=lax`.
- `TRUSTED_PROXIES=<Render proxy CIDRs or validated edge>` (verify `$request->ip()` and `$request->isSecure()` in Render staging; never leave empty behind Render's TLS proxy).
- `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`.
- `MAIL_MAILER=smtp`/`resend`/`ses`, `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET`, `ORS_API_KEY`, `GEMINI_API_KEY`, optional `TELEGRAM_*`, and private S3 credentials (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET`, `AWS_ENDPOINT`, `AWS_DEFAULT_REGION`) once S3 support is added. Never print or commit secrets.

---

## 8. Security Considerations

- **Reverse Proxy & Rate Limiting:** Render terminates TLS at its edge proxy; `TRUSTED_PROXIES` must be configured so `Request::ip()` (used by `telegram-webhook`, `vendor-register`, `emergency-data`, `timer-action`, `sos`) and `$request->isSecure()` (used by HSTS & secure cookies) work accurately.
- **Private Data:** `report_photos` and `venue_claims` must remain in private storage (never public S3 ACLs). `ADMIN_PASSWORD` must be removed from Render env vars after `admin:sync` (and `config:cache` rebuilt).
- **Turnstile & CSP:** `TURNSTILE_SECRET` is mandatory in `APP_ENV=production` (`EnsureTurnstile` fails closed). CSP `'unsafe-inline' 'unsafe-eval'` remains a documented post-launch refactor.

---

## 9. Estimated Infrastructure & Cost Limitations (Official Render Behavior)

- **Free-Tier Limitations (Not Viable for Production):**
  - Free Web Services spin down after **15 minutes** of inactivity (~50s cold start) and share **750 free instance hours/month**.
  - Free Web Services **cannot** attach Persistent Disks (ephemeral filesystem wiped on restart/redeploy).
  - Free Render PostgreSQL is capped at 1 GB, lacks automated backups, and **expires after 30 days** (+ 14-day grace period).
  - Free Key Value instances do **not** persist data across restarts.
  - Background Workers and Cron Jobs require **paid plans**.
- **Minimum Practical Paid Production Topology on Render:**
  1. Paid Web Service (Docker, Starter+ for always-on + health checks)
  2. Paid Background Worker (`queue:work`)
  3. Paid Cron Job (`* * * * * php artisan schedule:run`)
  4. Paid Render Managed PostgreSQL (with automated backups) or external managed MariaDB/MySQL
  5. Paid Render Key Value (Redis-compatible persistence)
  6. Private S3-compatible object storage (e.g., Cloudflare R2 / AWS S3) for uploads & encrypted off-site backups

---

## 10. Vercel Comparison

Vercel offers **no genuine advantage** for NightLifeBD and introduces severe architectural friction without rewriting Laravel:
- Vercel targets stateless Node.js/Edge serverless functions; community PHP runtimes lack native persistent `queue:work` daemons, lack reliable 1-minute CLI `schedule:run` workers, enforce short serverless execution timeouts (incompatible with worst-case synchronous `AlertService` / GD image processing), provide no persistent filesystem, and add PHP-CGI cold starts.
- **Conclusion:** **Render (Docker)** is the right target without rewriting Laravel.

---

## 11. Confirmed Blockers

1. **Missing Container & Blueprint Artifacts:** No `Dockerfile`, `.dockerignore`, or `render.yaml` exists.
2. **PostgreSQL 15+ Unverified:** Render's native DB has not been tested locally or in staging against the 43 migrations and 470 tests.
3. **S3 Private Storage Support Incomplete:** `league/flysystem-aws-s3-v3` is not installed, `config/filesystems.php` hardcodes `report_photos` to `local`, and `ReportPhotoController::show()` uses `$disk->path()`.
4. **Render Paid Services Required:** Free tier cannot run persistent storage, workers, cron, or durable databases.

---

## 12. Recommended Implementation Batches

- **Phase 9 Batch 2 (Container & Storage Preparation):** Add production `Dockerfile` (Nginx + PHP-FPM 8.2+ with `pdo_pgsql`, `pdo_mysql`, `gd`, `exif`, `phpredis`, `$PORT` binding), `.dockerignore`, `render.yaml` Blueprint (Web + Worker + Cron + pre-deploy), install `league/flysystem-aws-s3-v3`, and make `report_photos` / `ReportPhotoController::show()` S3-stream-compatible while keeping private ACLs.
- **Phase 9 Batch 3 (PostgreSQL 15+ Live Verification):** Run full 43-migration `UP/DOWN/UP`, 470-test suite, `PortableQuery::ilike()`, and multi-process concurrency tests against live PostgreSQL 15+ in Docker/staging.
- **Phase 9 Batch 4 (Render Staging Deployment & Cutover Gate):** Deploy to Render staging with production-like `.env`, verify `nightlife:preflight`, backups/restore, private photo auth, and queue/scheduler heartbeats.

---

## 13. Exact Staging Acceptance Criteria

1. Docker image builds cleanly (`npm run build`, `composer install --no-dev`), binds to `$PORT`, and passes `/up`, `/health/live`, and `/health` (`200 OK`).
2. Chosen production DB (`PostgreSQL 15+` or external `MariaDB 10.4+`) passes full `migrate --force`, `470` tests (or staging smoke + concurrency checks), and verified backup/restore.
3. Private `report_photos` and `venue_claims` persist across container redeploys on private S3-compatible storage and return `403` to unauthorized requests and `200` with `no-store` to authorized users/staff.
4. `queue:work` processes `AnalyzeReportJob`, `schedule:run` updates `nightlife:scheduler-heartbeat`, `nightlife:preflight` exits `0`, and paid booking/booth attempts fail safely under `NIGHTLIFE_PAYMENTS_DRIVER=none` with `NIGHTLIFE_DEMO_ENABLED=false`.

**Verdict:** `READY WITH BLOCKERS`
