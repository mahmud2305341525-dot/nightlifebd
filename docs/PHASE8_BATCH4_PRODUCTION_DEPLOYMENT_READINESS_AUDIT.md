# NightLifeBD — Phase 8, Batch 4: Independent Production Deployment Readiness Audit

**Audit Date:** 2026-12-07  
**Mode:** Strict Read-Only Independent Audit (zero edits to application code, migrations, tests, configuration, dependencies, or database records)  
**Target:** NightLifeBD (`Laravel 12.75.0`, `PHP 8.2.12`, branch `Marufs-bd`)  
**Hosting & Payment Scope:** Provider-neutral; initial launch strictly free (`NIGHTLIFE_PAYMENTS_DRIVER=none`)

---

## 1. Executive Summary

NightLifeBD has resolved the critical application crashes, XSS/SafeUrl bypasses, EXIF/MIME upload bypasses, heatmap coordinate-trilateration leak, account-deletion gaps, and MariaDB/SQLite migration rollback-safety defects identified in Phase 7 and Batch 3A–3D. Automated verification passes **465 tests (3,331 assertions)** on both **SQLite 3.39.2** and strict **MariaDB 10.4.32**, with clean Pint linting, zero Composer/npm advisories, clean Vite production build, `205` cacheable routes, and clean `config:cache` / `route:cache` execution.

However, the application is **not unconditionally ready to flip live** without completing specific pre-launch operational, configuration, and staging gates:
- **Oracle MySQL 8.0** and **PostgreSQL 15+** have not been executed locally (only grammar/source-verified).
- **Production environment provisioning** requires overriding several `.env.example` traps (`SESSION_SECURE_COOKIE=false`, `NIGHTLIFE_USE_QUEUE=false`, `MAIL_MAILER=log`, `LOG_STACK=single`, `LOG_LEVEL=debug`, placeholder `ADMIN_EMAIL`/`ADMIN_PASSWORD`), provisioning `TURNSTILE_SECRET` (since `EnsureTurnstile` fails closed in `APP_ENV=production`), and running live `queue:work` + `schedule:run` processes so `nightlife:preflight` passes.
- Minor **MEDIUM/LOW** hardening items (such as adding `throttle:` to `POST /webhooks/telegram`, scrubbing exception messages in external API services, and escaping `obj.grade` in two JS templates) remain open.

**Verdict:** `CONDITIONALLY READY — SPECIFIC BLOCKERS REMAIN`

---

## 2. Verified Project State

- **Runtime & Packages:** `PHP ^8.2` (`8.2.12` CLI verified), `laravel/framework ^12.0` (`12.75.0`), `spatie/laravel-permission ^6.25`, Vite `7.3.7`, Tailwind CSS, Alpine.js.
- **Completed Remediation History:**
  - **Batch 1:** Fixed `SafeHavenController`, `AppealModerationController`, `Admin\DashboardController` PG predicates, `VendorDemoSeeder` production guard + `NightlifePreflight` demo email checks, Leaflet DOM XSS, `SafeUrl` / `NL.safeUrl` backslash bypass, 4 `preventLazyLoading` crashes, and `ReportFlagModerationController` soft-delete handling.
  - **Batch 2:** Fixed `IncidentPhotoService` (`finfo` MIME + strict PNG/WebP/JPEG metadata stripping), `VenueClaimController` magic-byte/MIME sanitization, `HeatmapController::inspect()` coarsened `distance_m`, and `AccountDeletionService` (atomic anonymization, file cleanup, DB session purge, `nl_clear_client_pii`, vendor privacy portal).
  - **Batch 3 (3A–3E):** Fixed MariaDB `DROP CONSTRAINT` detection, `vendor_deals` `DATETIME NOT NULL`, 7 FK-index rollbacks with `Schema::hasIndex(...)`, `Vendor\DashboardController` `ONLY_FULL_GROUP_BY` (`->reorder()`), `2026_12_07_000004` strict timestamps & `emergency_contacts.phone` (`VARCHAR(30)`) with pre-DDL rollback guards, and full regression coverage including `ends_at = NULL` and populated legacy-schema upgrades.

---

## 3. Production Configuration Requirements

Based on direct inspection of `.env.example`, `bootstrap/app.php`, and `config/*.php`:

| Setting | `.env.example` Default | Required Production Value & Rationale |
|---|---|---|
| `APP_ENV` / `APP_DEBUG` | `local` / `false` | `production` / `false` (`NightlifePreflight` fails if `APP_DEBUG=true`). |
| `APP_KEY` | empty | Fresh high-entropy `php artisan key:generate` secret. |
| `APP_URL` / `CORS_ALLOWED_ORIGINS` | `http://127.0.0.1:8000` | Canonical `https://` origin(s); `config/cors.php` strips `*` wildcards. |
| `SESSION_SECURE_COOKIE` | `false` (`.env.example:41`) | **`true`** (overrides `config/session.php:172` if left `false`; `nightlife:preflight` fails if `false`). Recommend `SESSION_ENCRYPT=true` and `SESSION_SAME_SITE=lax`. |
| `TRUSTED_PROXIES` | empty | Explicit reverse-proxy/load-balancer IPs or CIDRs (never `*`; `nightlife:preflight` fails on `*`). |
| `DB_CONNECTION` | `sqlite` | Production relational DB (`mariadb` / `mysql` / `pgsql` once staged); avoid `sqlite` for multi-worker web traffic. |
| `CACHE_STORE` / `QUEUE_CONNECTION` | `database` / `database` | Dedicated Redis (with `phpredis`) or managed DB; set `NIGHTLIFE_USE_QUEUE=true` (`nightlife:preflight` fails if `false` or `sync`). |
| `MAIL_MAILER` | `log` | Real transactional mailer (`smtp`, `ses`, `resend`, `postmark`) with verified `MAIL_FROM_ADDRESS` (`nightlife:preflight` fails on `log`/`array`). |
| `LOG_STACK` / `LOG_LEVEL` | `single` / `debug` | `daily` / `warning` (or `info`) to prevent unbounded single-file disk growth. Note: `SENTRY_DSN` in `.env.example:24` has no Sentry SDK installed. |
| `NIGHTLIFE_PAYMENTS_DRIVER` | `none` | **Must remain `none`** for initial free launch. |
| `NIGHTLIFE_DEMO_ENABLED` | `false` | **Must remain `false`** (`EnsureDemoMode` returns `404` in production; `nightlife:preflight` fails if `true` or default demo emails exist). |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET` | empty | **Mandatory in production:** `EnsureTurnstile.php:15-32` fails closed (`503`/error) whenever `app()->isProduction()` is true, even if `TURNSTILE_ENFORCE=false`. |
| `ORS_API_KEY` / `GEMINI_API_KEY` | empty | Required for `nightlife:preflight` (`ors` routing driver and live Gemini check). |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | `admin@nightlifebd.local` / `ChangeMe-Strong#2026` | Override with unique operator credentials before running `admin:sync`. |

- **Cache Compatibility:** Zero `env(...)` calls exist outside `config/`, and zero Closure route handlers exist in `routes/web.php` or `routes/auth.php`. Both `php artisan config:cache` and `php artisan route:cache` succeed cleanly.

---

## 4. Security Findings

### Verified Strong Controls
- **Portal & Role Isolation:** `EnsureNotVendor`, `EnsureApprovedVendor`, `EnsureApprovedPartner`, `NotBanned`, and `RoleMiddleware` cleanly separate citizen, vendor, partner, and admin surfaces (`routes/web.php`).
- **Concurrency & Anti-Tampering:** `EventBookingController::store()` uses deterministic row locks, SHA-256 request fingerprints, server-side minor-unit pricing, and `max_per_user` enforcement. `Admin\UserController` locks `super_admin` rows to prevent last-admin lockout.
- **XSS & Headers:** Zero `insertAdjacentHTML`/`document.write` sinks; dynamic `innerHTML` uses `NL.esc(...)`/`esc(...)` or DOM `textContent`; `SecurityHeaders` enforces `nosniff`, `SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`, HSTS, and CSP.
- **Upload & Storage Security:** `IncidentPhotoService` validates MIME via `finfo`, pixel/dimension/memory caps, and strips EXIF/XMP/trailing JPEG bytes; `VenueClaimController` validates `%PDF-` headers and sanitizes images regardless of extension; `report_photos` resides in private storage served through `ReportPhotoController` with authorization checks and `no-store`.
- **Privacy & Deletion:** `Report::displayCoords()` coarsens unlinked reports (~111m), `HeatmapController::inspect()` uses coarsened coordinates, SOS `AuditLog` redacts coordinates, `AlertService`/`GeminiService` scrub secrets/PII, and `AccountDeletionService` atomically anonymizes/deletes user PII while preserving financial/audit records.

### Remaining Security / Hardening Items
- **MEDIUM:** `POST /webhooks/telegram` (`routes/web.php:50`) validates `X-Telegram-Bot-Api-Secret-Token` via `hash_equals` but lacks `throttle:` middleware.
- **MEDIUM:** `SecurityHeaders::buildCspPolicy()` (`app/Http/Middleware/SecurityHeaders.php:47-48`) permits `'unsafe-inline'` and `'unsafe-eval'` in `script-src` for inline Blade scripts/Alpine.
- **LOW:** `GooglePlacesEnricherService.php:146`, `LiveEnvironmentService.php:152,182`, and `LiveTrafficService.php:82,137,198` log `$e->getMessage()` directly on `Log::info(...)` without URL-query secret scrubbing.
- **LOW:** `resources/views/events/show.blade.php:523` and `resources/views/route/index.blade.php:350` interpolate `obj.grade` into `innerHTML` without `NL.esc(obj.grade)` (and numeric metrics without `Number(...)`).
- **LOW:** `POST /vendor/register`, `GET /api/emergency-data`, and `POST/DELETE /timer/{timer}/*` lack explicit route-level `throttle:` middleware.

---

## 5. Database Deployment Requirements

- **Migration Ordering & Upgrade Safety:** All 43 migrations run cleanly forward (`UP -> DOWN -> UP`) on `SQLite 3.39.2` and strict `MariaDB 10.4.32`. Corrective migration `2026_12_07_000004` safely upgrades both fresh and populated legacy schemas (`DATETIME NOT NULL` on `trips.expires_at`, `safety_timers.due_at`, `sos_requests.expires_at`, `vendor_deals.{starts_at,ends_at}`; `VARCHAR(30)` on `emergency_contacts.phone`).
- **Strict SQL Mode & Locking:** Verified on strict `MariaDB 10.4.32` (`STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`), including `ONLY_FULL_GROUP_BY` and multi-process InnoDB row locking (`EventBookingController`, `VendorPickupController`, `VendorModerationController`, `AccountDeletionService`).
- **Backup, Maintenance & Rollback Policy:**
  - Always enable maintenance mode (`php artisan down`) and take a verified point-in-time backup before `php artisan migrate --force` (DDL auto-commits on MySQL/MariaDB).
  - Verify zero invalid `0000-00-00 00:00:00` dates exist before migrating existing databases.
  - Treat `2026_12_07_000004` as **forward-only** once `>11`-char E.164 phones exist in `emergency_contacts`; if `down()` throws `RuntimeException`, restore from backup rather than truncating user data.
- **Engine Compatibility Caveat:** **Oracle MySQL 8.0** and **PostgreSQL 15+** have **not** been executed locally; compatibility on those engines is not claimed until verified in staging/CI.

---

## 6. Infrastructure Requirements (Hosting-Neutral)

- **PHP Runtime:** `PHP >= 8.2` (`8.2.12` verified) with `bcmath`, `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql` (or `pdo_pgsql`), `tokenizer`, `xml`, `zip`, `zlib`, plus `phpredis` if using Redis.
- **Build Artifacts:** Node.js + `npm ci && npm run build` producing `public/build/manifest.json` and hashed Vite assets.
- **Web Server & HTTPS:** TLS termination with `HTTPS` enforced, `TRUSTED_PROXIES` configured, and web root pointed strictly to `public/` (never exposing `.env` or `storage/`).
- **Persistent Storage & Symlinks:** Persistent writable volumes for `storage/` (including private `storage/app/private/incident_photos` and `venue_claims`) and `bootstrap/cache/`; run `php artisan storage:link` for `public/storage` (`vendor-qr/`). Ensure `upload_max_filesize >= 10M`, `post_max_size >= 25M`, `memory_limit >= 256M`.
- **Background Processes:**
  - Persistent queue worker supervisor running `php artisan queue:work --tries=3` (for `AnalyzeReportJob`, `RunLiveDataSyncJob`).
  - Cron/scheduler running `* * * * * php artisan schedule:run` (executes 11 `withoutOverlapping` jobs including `nightlife:scheduler-heartbeat`, `safety:check-timers`, `trips:check-stale`, `nightlife:prune-retention`, and `vendors:expire-live`).
- **Backups & Monitoring:** Automated database + private `storage/` backups; monitor `/up`, `/health/live`, `laravel.log` (`daily`), queue failed jobs (`failed_jobs`), and scheduler heartbeat.

---

## 7. User Workflow Verification

Code-level and automated test inspection confirms:
- **Registration, Login & Portals:** Citizen, Vendor, and Partner registration/login, email verification, role redirects, and cross-portal isolation work cleanly.
- **Discovery & Maps:** Venue directory, heatmap/feed/inspect (with coarsened privacy), route planner (ORS + fallback), and vendor live discovery work cleanly.
- **Events & Free vs Paid Bookings:** Free bookings (`totalMinor === 0`) confirm cleanly under lock; paid booking/booth attempts fail safely with validation/flash errors and zero settlement when `NIGHTLIFE_PAYMENTS_DRIVER=none` (`mockWebhook` returns `404`).
- **Safety Reports, SOS & Timers:** Reports queue `AnalyzeReportJob` post-commit; Gemini failure/unavailability falls back deterministically to `LocalAnalyzer` and sets `needs_review = true` (never auto-verifies). SOS (`throttle:6,1`, 60s idempotency), Trip sharing (PIN + expiry + pings), and Safety Timers work cleanly.
- **Notifications:** `AlertService::notifyContacts()` delivers synchronously across Email, Telegram, and SMS (recording `AlertDelivery` statuses without crashing on partial failures; synchronous multi-contact latency is a minor `LOW` trade-off).
- **Account Deletion:** Both citizens and vendors can export data and delete/archive accounts atomically via `AccountDeletionService`.

---

## 8. Automated Test Results

All non-destructive checks executed cleanly in this workspace:

| Check | Scope / Engine | Result |
|---|---|---|
| `php artisan test` *(Batch 3E full run)* | `SQLite 3.39.2` | **465 passed (3,331 assertions)**, 0 failed, 0 skipped |
| `php artisan test` *(Batch 3E full run)* | `MariaDB 10.4.32` (strict SQL mode) | **465 passed (3,331 assertions)**, 0 failed, 0 skipped |
| `composer lint` (`vendor/bin/pint --test`) | `PHP 8.2.12` | **Passed** (`exit 0`) |
| `composer audit` | Composer lockfile | **0 advisories** (`exit 0`) |
| `npm audit` | npm lockfile | **0 vulnerabilities** (`exit 0`) |
| `npm run build` | Vite `7.3.7` | **Built cleanly** (`59 modules`, `exit 0`) |
| `php artisan route:list --except-vendor` | Application routes | **`205` routes** (`exit 0`) |
| `php artisan config:cache` & `route:cache` *(followed by `optimize:clear`)* | Bootstrap cache | **Passed** (`ConfigCache=0`, `RouteCache=0`) |
| `php artisan nightlife:preflight` | Local dev `.env` | **Exited `0`** with expected local-dev warnings (`APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, default demo accounts exist, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat missing, Gemini live test failed) |

---

## 9. Unresolved Findings by Severity

- **CRITICAL:** None.
- **HIGH (Operational / Staging Gates — not code bugs):**
  1. **Target Engine Staging Gap:** Oracle MySQL 8.0 and PostgreSQL 15+ remain unexecuted locally.
  2. **Production Environment & Worker Gates:** `.env.example` defaults (`SESSION_SECURE_COOKIE=false`, `NIGHTLIFE_USE_QUEUE=false`, `MAIL_MAILER=log`, `LOG_STACK=single`, placeholder `ADMIN_PASSWORD`), mandatory `TURNSTILE_SECRET` in `APP_ENV=production`, and live `queue:work` + `schedule:run` processes must be provisioned before `nightlife:preflight` will pass in production.
- **MEDIUM:**
  1. `POST /webhooks/telegram` lacks `throttle:` middleware (`routes/web.php:50`).
  2. `SecurityHeaders` CSP includes `'unsafe-inline'` and `'unsafe-eval'` in `script-src` (`SecurityHeaders.php:47-48`).
- **LOW:**
  1. `GooglePlacesEnricherService`, `LiveEnvironmentService`, and `LiveTrafficService` log raw `$e->getMessage()` on `Log::info(...)` without secret scrubbing.
  2. `events/show.blade.php:523` and `route/index.blade.php:350` interpolate `obj.grade` into `innerHTML` without `NL.esc(...)`.
  3. `POST /vendor/register`, `GET /api/emergency-data`, and `/timer/{timer}/*` lack explicit route-level `throttle:`.
  4. `AlertService::notifyContacts()` executes synchronously per contact; `SENTRY_DSN` in `.env.example` has no Sentry SDK installed.
- **INFORMATIONAL:** `MockPaymentGateway` and `webhooks/payments/mock` are cleanly inert (`404` / disabled) when `APP_ENV=production` and `NIGHTLIFE_PAYMENTS_DRIVER=none`.

---

## 10. Prioritized Remediation Roadmap

1. **Pre-Launch Gate (Batch 4A / Staging):**
   - Provision staging environment matching production `.env` (PostgreSQL 15+ or MySQL 8.0 / MariaDB 10.4+, Redis, SMTP, `TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, `queue:work`, `schedule:run`), run `migrate` + `nightlife:preflight`, and verify zero warnings/failures.
2. **Optional Quick Security Polish (Batch 4B, before or shortly after launch):**
   - Add `throttle:` to `POST /webhooks/telegram`, `POST /vendor/register`, `GET /api/emergency-data`, and `/timer/{timer}/*`.
   - Scrub URL query secrets in `GooglePlacesEnricherService` / `LiveEnvironmentService` / `LiveTrafficService` error logs.
   - Wrap `obj.grade` in `NL.esc(obj.grade)` in `events/show.blade.php:523` and `route/index.blade.php:350`.
   - Remove dead `SENTRY_DSN` from `.env.example` or integrate Sentry SDK if error tracking is desired.
3. **Post-Launch Hardening:**
   - Migrate inline Blade scripts/handlers to Vite modules to remove `'unsafe-inline'` / `'unsafe-eval'` from CSP.

---

## 11. Hosting-Neutral Deployment Checklist

1. Provision PHP `>= 8.2` + required extensions, relational DB (MariaDB 10.4+ / MySQL 8.0+ / PostgreSQL 15+ after staging verification), and Redis (recommended).
2. Configure production `.env` (`APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `TRUSTED_PROXIES`, `NIGHTLIFE_DEMO_ENABLED=false`, `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_USE_QUEUE=true`, real `MAIL_MAILER`, `TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, rotated `ADMIN_EMAIL`/`ADMIN_PASSWORD`).
3. Run `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`, and `php artisan storage:link`.
4. Enable maintenance mode (`php artisan down`), take a DB backup, run `php artisan migrate --force`, and run `php artisan admin:sync` (never seed demo seeders in production).
5. Run `php artisan config:cache`, `php artisan route:cache`, and `php artisan view:cache`.
6. Start persistent `php artisan queue:work --tries=3` (Supervisor) and `* * * * * php artisan schedule:run` (cron).
7. Verify `php artisan nightlife:preflight` exits `0` with zero warnings, verify `/up` and `/health/live`, and exit maintenance mode (`php artisan up`).

---

## 12. Explicit Initial-Launch Payment Restrictions

- `NIGHTLIFE_PAYMENTS_DRIVER=none` **must remain set** in production `.env`.
- `NIGHTLIFE_DEMO_ENABLED=false` **must remain set** in production `.env`.
- Paid ticket bookings (`totalMinor > 0`) and paid vendor booths (`fee_bdt > 0`) are enforced to fail safely (`ValidationException` / error flash) with zero seat/booth settlement.
- `MockPaymentGateway` and `POST /webhooks/payments/mock` are strictly blocked (`404` / `NonePaymentGateway`) in production.
- **Do not** enable paid transactions until a real payment gateway driver is implemented, security-audited, and explicitly approved.

---

## 13. Final Production-Readiness Verdict

**CONDITIONALLY READY — SPECIFIC BLOCKERS REMAIN**
