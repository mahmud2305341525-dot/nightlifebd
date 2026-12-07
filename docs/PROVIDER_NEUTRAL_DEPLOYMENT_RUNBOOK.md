# NightLifeBD — Provider-Neutral Production Deployment & Rollback Runbook

**Target:** NightLifeBD (`Laravel 12.75.0`, `PHP >= 8.2`, Vite `7.3.7`)  
**Scope:** Hosting-neutral deployment, migration, verification, and rollback procedures.  
**Initial Launch Guardrail:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`.

---

## 1. Pre-Deployment Preparation & Backup
1. Confirm target server/container meets baseline requirements (`PHP >= 8.2` with `bcmath`, `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql`/`pdo_pgsql`, `tokenizer`, `xml`, `zip`, `zlib`, plus `phpredis` if Redis is used).
2. **Take a verified, encrypted off-host database backup** (never store backups inside `public/` or web-accessible directories, and never embed credentials or encryption keys in scripts or documentation):
   - MariaDB/MySQL: `mysqldump --single-transaction --routines --triggers <db> | gzip > backup_$(date +%F_%H%M).sql.gz`
   - PostgreSQL: `pg_dump --format=custom --file=backup_$(date +%F_%H%M).dump <db>`
   - Encrypt the resulting database dump and archive before transferring to private off-site/object storage (for example, using your provider's KMS-encrypted bucket/vault or an offline-keyed encryption tool such as `gpg --encrypt` / `age`), and enforce private-only access controls and retention policies.
3. **Back up private uploads** (`storage/app/private/incident_photos`, `storage/app/private/venue_claims`, and `storage/app/public/vendor-qr`) into the same encrypted off-site backup location.

---

## 2. Maintenance Mode & Code Deployment
1. Enter maintenance mode (skip on brand-new empty install):
   ```bash
   php artisan down --retry=60
   ```
2. Deploy the release artifact/commit to the release directory.
3. Install PHP dependencies (production only):
   ```bash
   composer install --no-dev --optimize-autoloader --no-interaction
   ```
4. Install frontend build dependencies and compile production assets:
   ```bash
   npm ci && npm run build
   ```
   Verify `public/build/manifest.json` exists.

---

## 3. Environment, Storage & Database Migration
1. Provision `.env` outside version control using `docs/PRODUCTION_ENVIRONMENT_REFERENCE.md` (`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `NIGHTLIFE_USE_QUEUE=true`, `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`). Ensure `.env` permissions are `0600` and web root points strictly to `public/`.
2. Ensure `storage/` and `bootstrap/cache/` are writable by the PHP-FPM/web user, and link public storage:
   ```bash
   php artisan storage:link
   ```
3. *(Existing DB upgrades only)* Verify no invalid zero dates (`0000-00-00 00:00:00`) exist in `vendor_deals.{starts_at,ends_at}`, `trips.expires_at`, `safety_timers.due_at`, or `sos_requests.expires_at`.
4. Run database migrations:
   ```bash
   php artisan migrate --force
   ```
5. Bootstrap or sync the super-admin account (only if needed; **never** run `DemoDataSeeder` or `VendorDemoSeeder` in production):
   ```bash
   php artisan admin:sync
   ```

---

## 4. Cache Optimization, Workers & Scheduler
1. Warm Laravel caches:
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
2. Start/restart the persistent queue worker under your process supervisor (Supervisor, systemd, or container worker):
   ```bash
   php artisan queue:work --tries=3 --sleep=3 --timeout=90
   ```
3. Ensure the system cron/scheduler runs every minute:
   ```cron
   * * * * * cd /path/to/nightlifebd && php artisan schedule:run >> /dev/null 2>&1
   ```
   Wait up to 60 seconds for `nightlife:scheduler-heartbeat` to populate the cache.
4. **Signal running queue workers to restart cleanly** after every code or config deployment so long-lived `queue:work` daemons finish their current job and reload the new release:
   ```bash
   php artisan queue:restart
   ```
5. **Inspect and safely triage failed queue jobs:**
   - List failed jobs before taking action:
     ```bash
     php artisan queue:failed
     ```
   - Retry a specific failed job ID, a numeric range, or a specific queue after confirming the underlying cause (e.g., transient API outage) is resolved:
     ```bash
     php artisan queue:retry <id>
     php artisan queue:retry --range=1-5
     php artisan queue:retry --queue=default
     ```
   - Use `php artisan queue:retry all` **only** after inspecting `queue:failed` and confirming all queued failures share a resolved transient cause (e.g., temporary database/API outage). **Do not** run `queue:retry all` blindly—doing so can replay poison-pill payloads, re-trigger failing external calls, or flood workers with obsolete jobs.

---

## 5. Health Checks & Post-Deployment Verification
1. Run the production preflight check and confirm exit code `0` with **zero warnings or failures**:
   ```bash
   php artisan nightlife:preflight
   ```
2. Probe health endpoints locally/over HTTPS:
   - `GET /up` -> `200 OK`
   - `GET /health/live` -> `200 OK`
   - `GET /health` -> `200 OK`
3. Exit maintenance mode:
   ```bash
   php artisan up
   ```
4. Smoke-check over HTTPS:
   - Citizen login, venue discovery (`/venues`), heatmap (`/heatmap`), route planner (`/route`), and free event booking.
   - Confirm paid event/booth attempts fail safely without settlement (`NIGHTLIFE_PAYMENTS_DRIVER=none`).
   - Confirm `/reports/photos/{photo}` denies unauthenticated access to non-public incident photos.
   - Verify `X-Request-Id` and security headers (`Content-Security-Policy`, `X-Frame-Options`, `Strict-Transport-Security`) are present.

---

## 6. Rollback Decision & Recovery Procedure

> **CRITICAL RULE:** **Code rollback and database rollback are separate.** Never blindly run `php artisan migrate:rollback` in production on populated tables.

### Case A — Application Code Defect (No Destructive Schema Conflict)
1. `php artisan down`
2. Switch symlink/release back to the previous known-good release directory.
3. Run `php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache`.
4. Restart PHP-FPM and `queue:work` workers.
5. Verify `/up` and `/health/live`, then `php artisan up`.

### Case B — Failed Migration or Need to Revert Schema
- **Do not** force-truncate `emergency_contacts.phone` or invent `vendor_deals` dates if `2026_12_07_000004::down()` aborts with `RuntimeException`. Treat `2026_12_07_000004` as **forward-only** once `>11`-char E.164 phones exist.
- Decrypt and restore the pre-deployment database backup into an isolated verification database first (or directly into the target database during maintenance mode), deploy the previous application release, clear/rebuild caches, and restart workers:
  - MariaDB/MySQL restore: `gunzip -c <backup>.sql.gz | mysql -h <host> -u <user> -p <db>`
  - PostgreSQL restore: `pg_restore --clean --if-exists -h <host> -U <user> -d <db> <backup>.dump`
- Restore matching `storage/app/private/{incident_photos,venue_claims}` and `storage/app/public/vendor-qr` archives if files were modified during the failed release.

### Restoration Verification & Practical Recovery Checklist
1. Confirm maintenance mode (`php artisan down`) is active before mutating production data.
2. Verify off-site backup checksum/decryption succeeds cleanly before overwriting target state.
3. After database + storage restore, verify row counts and migration state (`php artisan migrate:status`).
4. Run `php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache`.
5. Run `php artisan queue:restart` and verify `php artisan nightlife:preflight`, `/up`, `/health/live`, and `/health` return healthy responses before running `php artisan up`.
