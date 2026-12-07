# NightLifeBD — Phase 9, Batch 2: Render Architecture & Blocker Resolution Plan

**Date:** 2026-12-07  
**Mode:** Strict Read-Only Architecture Plan (zero code, Docker, config, or `.env` edits)  
**Target:** NightLifeBD (`Laravel 12.75.0`, `PHP 8.2.12`, branch `Marufs-bd`)  
**Payment & Demo Guardrails:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`

---

## 1. Official Render Documentation Verified (Checked 2026-12-07)

Verified against official Render documentation (`https://render.com/docs`):
- **Docker Web Services & Dynamic `$PORT`:** Render routes public HTTPS traffic to the container's `$PORT` environment variable (default `10000`) (`https://render.com/docs/docker`, `https://render.com/docs/web-services`).
- **Pre-Deploy Command:** Supported on Web Services via Dashboard or `render.yaml` (`preDeployCommand`) to run `php artisan migrate --force` before routing traffic to the new release (`https://render.com/docs/deploys`).
- **Ephemeral Filesystems & Persistent Disks:** Containers default to ephemeral filesystems; Persistent Disks require paid plans, attach to a single service only (cannot be shared across Web + Worker + Cron), and prevent horizontal scaling (`https://render.com/docs/disks`).
- **Background Workers & Cron Jobs:** Dedicated non-HTTP worker (`queue:work`) and scheduled cron (`schedule:run`) services require paid plans; free web services spin down after 15 minutes of inactivity (~50s cold start) and share 750 workspace hours/month (`https://render.com/docs/free`, `https://render.com/docs/background-workers`, `https://render.com/docs/cronjobs`).
- **Render Postgres & Key Value:** Free Render PostgreSQL expires after 30 days (+ 14-day grace period, 1 GB cap, no automated backups); Free Key Value does not persist across restarts (`https://render.com/docs/postgresql`, `https://render.com/docs/redis`).

---

## 2. Batch 1 Findings: Confirmed & Refined

1. **Confirmed — Missing Container/Blueprint Files:** No `Dockerfile`, `.dockerignore`, or `render.yaml` exists.
2. **Confirmed — Database Gap:** `MariaDB 10.4.32` and `SQLite 3.39.2` are verified (`470 passed, 3,569 assertions`), while **PostgreSQL 15+ is `NOT VERIFIED` locally**.
3. **Refined — Storage & `$disk->path()` Audit:** Codebase scan of all `app/*.php` files confirmed `IncidentPhotoService.php`, `ReportPhoto.php`, `HealthController.php`, `VenueClaimController.php`, `AccountDeletionService.php`, `PruneRetentionData.php`, and `DataPrivacyController.php` already use Flysystem `put`/`get`/`exists`/`delete`—**only `ReportPhotoController.php:60,73` calls `$disk->path($relPath)`**, and `composer.json` lacks `league/flysystem-aws-s3-v3` while `config/filesystems.php` hardcodes `report_photos` to `local`.
4. **Refined — Multi-Service Disk Sharing:** Because `AnalyzeReportJob` (Worker), `nightlife:prune-retention` (Cron), and `ReportPhotoController` / `AccountDeletionService` (Web) all touch private files, **S3-compatible private object storage** is required rather than a single-service Render Persistent Disk.

---

## 3. Recommended Render Production Architecture

1. **Web Service (Paid Starter+ Docker):**
   - Multi-stage `Dockerfile`: `node:20-alpine` (`npm ci && npm run build`) + `composer install --no-dev --optimize-autoloader` + `php:8.2-fpm` + Nginx (`listen ${PORT};`, `root /var/www/html/public`).
   - `preDeployCommand`: `php artisan migrate --force` (with `php artisan config:cache && php artisan route:cache && php artisan view:cache` at container boot after env injection).
   - `healthCheckPath`: `/health/live` (dependency-free) alongside `/up` and `/health`.
2. **Background Worker (Paid Starter+ Docker, same image):**
   - Start command: `php artisan queue:work --tries=3 --sleep=3 --timeout=90` (processes `AnalyzeReportJob` and `RunLiveDataSyncJob`).
3. **Scheduler Cron Job (Paid Cron Job, `* * * * *`, same image):**
   - Command: `php artisan schedule:run` (runs all 11 `withoutOverlapping` schedules in `routes/console.php:11-30`).
4. **Cache & Queue Store (Paid Render Key Value):**
   - `REDIS_CLIENT=phpredis`, `REDIS_URL=${REDIS_URL}`, `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `NIGHTLIFE_USE_QUEUE=true`.
5. **Database (Decision Gate — see Matrix):**
   - *Option A:* Paid **Render Managed PostgreSQL 15+** (`DB_URL=${DATABASE_URL}`) — requires Phase 9 PostgreSQL verification batch first.
   - *Option B:* External Managed **MariaDB 10.4+** (or MySQL 8.0 after staging verification) with `MYSQL_ATTR_SSL_CA`.
6. **Private Object Storage (External S3-Compatible, e.g., Cloudflare R2 / AWS S3):**
   - Private bucket for `report_photos`, `venue_claims`, and `private_exports` (and `vendor-qr/`). Never expose private buckets publicly.

---

## 4. Environment, Security & Operations

- **Required Env Overrides:** `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `TRUSTED_PROXIES=<Render proxy CIDRs>`, `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`, `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET` (mandatory in prod), `ORS_API_KEY`, `GEMINI_API_KEY`, real `MAIL_MAILER`, `LOG_STACK=daily`, `LOG_LEVEL=warning`, `max_execution_time=60`.
- **Admin Bootstrap:** Run `php artisan admin:sync` once, remove `ADMIN_PASSWORD` from Render env vars, and trigger redeploy/cache rebuild.
- **Backups & Rollback:** Enable Render automated DB snapshots + encrypted off-site `pg_dump`/`mysqldump` + S3 bucket versioning. Roll back code via Render's previous-deploy rollback; never blindly `migrate:rollback` `2026_12_07_000004` once `>11`-char E.164 phones exist.

---

## 5. Mandatory Paid Services vs. Optional Integrations (No Invented Pricing)

- **Mandatory Paid Infrastructure:** Render Web Service (always-on, no 15-min spin-down), Render Background Worker, Render Cron Job, Paid Managed Database (PostgreSQL or external MariaDB/MySQL; free PG expires in 30 days), Paid Render Key Value (for persistent Redis), and S3-compatible private object storage.
- **Optional Paid/Free External APIs:** Gemini API, OpenRouteService, Cloudflare Turnstile, Transactional SMTP, Telegram Bot (optional), HTTP SMS (optional), Google Places (optional), TomTom Traffic (optional).

---

## 6. Next Implementation Batch (Awaiting Approval)

- **Phase 9 Batch 3:** Add `Dockerfile`, `.dockerignore`, `render.yaml`, install `league/flysystem-aws-s3-v3`, update `config/filesystems.php` + `ReportPhotoController.php` for S3 streaming, and execute full **PostgreSQL 15+** Docker verification (`43` migrations UP/DOWN/UP + `470` tests) before Render staging cutover.
