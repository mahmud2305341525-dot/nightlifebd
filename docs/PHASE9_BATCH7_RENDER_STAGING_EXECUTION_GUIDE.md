# NightLifeBD — Phase 9, Batch 7: Render Staging Execution Guide

**Date:** 2026-12-07  
**Target:** NightLifeBD (`Laravel 12.75.0`, `PHP 8.2+`, Render Docker Blueprint `render.yaml`)  
**Guardrails:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false` (never enable paid transactions or demo accounts)

---

## 1. Pre-Provisioning Checklist
1. Ensure all Phase 9 changes (`Dockerfile`, `.dockerignore`, `docker/*`, `render.yaml`, S3 storage/streaming changes, and updated `composer.json`/`composer.lock`) are committed and pushed to your target Git branch.
2. Provision a **private S3-compatible object storage bucket** (e.g., Cloudflare R2 or AWS S3) with **Block Public Access enabled** and least-privilege API credentials (`GetObject`, `PutObject`, `DeleteObject`, `ListBucket`).
3. Generate a valid Laravel key locally (never commit it):
   ```bash
   php artisan key:generate --show
   ```
   Confirm it starts with `base64:`.

---

## 2. Exact Render Dashboard Steps (Blueprint Deployment)
1. **Create Blueprint:** In Render Dashboard, select **New -> Blueprint**, connect the Git repository/branch containing `render.yaml`, and review the 5 resources:
   - `nightlifebd-db` (PostgreSQL, `basic-256mb`, automated backups enabled)
   - `nightlifebd-redis` (Key Value, `starter`, persistent Redis-compatible store)
   - `nightlifebd-web` (Docker Web Service, `starter`, `preDeployCommand: php artisan migrate --force`, `healthCheckPath: /health/live`)
   - `nightlifebd-worker` (Docker Background Worker, `starter`, `php artisan queue:work --tries=3 --sleep=3 --timeout=90`)
   - `nightlifebd-scheduler` (Docker Cron Job, `starter`, `* * * * *`, `php artisan schedule:run`)
2. **Populate `nightlifebd-shared` Secret / `sync: false` Variables** (see `docs/PHASE9_BATCH7_ENVIRONMENT_VARIABLE_CHECKLIST.md`):
   - `APP_KEY` (`base64:...`)
   - `APP_URL` (`https://<your-render-service>.onrender.com` or custom HTTPS domain) and `CORS_ALLOWED_ORIGINS` (same `https://` origin)
   - `TRUSTED_PROXIES` (Render edge proxy CIDRs; never `*` in production)
   - `PRIVATE_S3_KEY`, `PRIVATE_S3_SECRET`, `PRIVATE_S3_BUCKET`, `PRIVATE_S3_ENDPOINT`, `PRIVATE_S3_REGION` (and `PRIVATE_S3_USE_PATH_STYLE_ENDPOINT=true` if required by provider)
   - `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` (and `MAIL_SCHEME=tls` if required)
   - `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET` (mandatory when `APP_ENV=production`)
   - `ORS_API_KEY`, `GEMINI_API_KEY`
   - Optional: `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET`
   - Bootstrap only: `ADMIN_EMAIL`, `ADMIN_PASSWORD`
3. **Deploy Staging Blueprint:** Trigger initial Blueprint deploy. Render builds `Dockerfile`, runs `preDeployCommand: php artisan migrate --force` on `nightlifebd-web`, and boots Web, Worker, and Cron services.
4. **Bootstrap Super-Admin & Remove `ADMIN_PASSWORD`:**
   - Open `nightlifebd-web` **Shell** in Render Dashboard:
     ```bash
     php artisan admin:sync
     ```
   - Immediately remove `ADMIN_PASSWORD` from `nightlifebd-shared` in Render Dashboard and redeploy (or run `php artisan config:cache` if restarting) so `bootstrap/cache/config.php` does not retain `ADMIN_PASSWORD`.
5. **Run PostgreSQL 15+ & Preflight Verification in Staging:**
   - In `nightlifebd-web` Shell (against staging DB only, **never** against populated user data):
     ```bash
     php artisan migrate:status
     php artisan nightlife:preflight
     ```
   - Confirm `nightlife:preflight` exits `0` with **zero warnings and zero failures** (wait ~60s after Cron starts for `nightlife:scheduler-heartbeat`).

---

## 3. Staging Rollback Checklist
- **Code Defect:** In Render Dashboard -> `nightlifebd-web` (and `nightlifebd-worker` / `nightlifebd-scheduler`), select **Rollback** to the previous known-good deploy; verify `/health/live`, `/up`, and `/health`.
- **Database Schema Issue:** **Do not** blindly run `php artisan migrate:rollback` once populated E.164 (`>11`-char) `emergency_contacts.phone` rows exist (`2026_12_07_000004::down()` aborts safely with `RuntimeException`). Restore the Render PostgreSQL snapshot (`pg_restore`) taken prior to migration, then roll back the Render service deploy.
