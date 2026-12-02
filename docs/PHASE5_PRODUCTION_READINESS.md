# Phase 5: Production Readiness Assessment — NightLifeBD

**Assessment Date:** December 1, 2026  
**Codebase:** NightLifeBD (`c:\capstone demo 2\nightlifebd-main`, Laravel `12.69.3`, PHP `8.2.12`)  
**Readiness Verdict:** **FAIL (Not Production Ready)**

> Passing automated tests (`357 passed, 1,752 assertions`) verifies code behavior under SQLite/testing fixtures—it does **not** certify production readiness, infrastructure hardening, or merchant payment capability.

---

## 1. Domain-by-Domain Readiness Evaluation

### 1.1 `APP_ENV` and `APP_DEBUG`
- **Current State:** Live local runtime reports `Environment: local`, `Debug Mode: ENABLED` (`php artisan about`). `.env.example:2,5` ships `APP_ENV=local`, `APP_DEBUG=false`.
- **Assessment:** **BLOCKER if misconfigured.** `APP_DEBUG=true` exposes stack traces, file paths, and request inputs on unhandled 500s. `NightlifePreflight` (`app/Console/Commands/NightlifePreflight.php:24-26`) fails if `APP_DEBUG=true` in `production`, and `EnsureDemoMode` must also explicitly guard against `app()->isProduction()`.
- **Required Action:** Enforce `APP_ENV=production` and `APP_DEBUG=false` in deployment secrets, and run `php artisan nightlife:preflight` as a release gate.

### 1.2 `APP_KEY` Configuration
- **Current State:** Application bootstrap shows `app_key_set` via `.env` (not printed); `config/app.php` cipher uses Laravel AES-256-CBC; `EventBooking::boot()` (`app/Models/EventBooking.php:40`) and `MockPaymentGateway::signPayload()` (`app/Services/MockPaymentGateway.php:227`) reuse raw `config('app.key')` directly for HMAC signing.
- **Required Action:** Generate a unique 256-bit key (`php artisan key:generate`) per environment, never commit `.env` (`.gitignore:3`), and separate HMAC domain keys via `hash_hkdf('sha256', config('app.key'), ...)` or dedicated env secrets so key rotation does not silently break QR token lookup.

### 1.3 Session and Cookie Security
- **Current State (`config/session.php` & `php artisan config:show session`):**
  - `driver`: `database` (`.env.example:38`)
  - `lifetime`: `120` minutes
  - `http_only`: `true` (good)
  - `same_site`: `'lax'` (good)
  - `secure`: `null` (`env('SESSION_SECURE_COOKIE')` unset and absent from `.env.example`)
  - `encrypt`: `false` (`env('SESSION_ENCRYPT', false)`)
- **Required Action:** Set `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, and migrate `SESSION_DRIVER=redis` for multi-worker production. Add session/token purging on password change, reset, and admin user ban (`NLBD-SEC-013`).

### 1.4 HTTPS and Trusted Proxy Configuration
- **Current State:** `config/trustedproxy.php:3-25` configures `TRUSTED_PROXIES` defaulting to `[]` (safe default-deny), and Laravel 12's `Illuminate\Http\Middleware\TrustProxies` reads `config('trustedproxy.proxies')` (`vendor/laravel/framework/src/Illuminate/Http/Middleware/TrustProxies.php:69`). However, there are **no HTTP security headers** (`Strict-Transport-Security`, `Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`) configured globally in `bootstrap/app.php` or `public/.htaccess`.
- **Required Action:** Terminate TLS at nginx/Cloudflare/ALB, set `TRUSTED_PROXIES` to the exact reverse-proxy IPs/CIDRs (avoid `*` if directly internet-accessible), force HTTPS redirects at the edge, and add global security headers middleware (`NLBD-SEC-012`).

### 1.5 Database and Migration Readiness
- **Current State:** `DB_CONNECTION=sqlite` (`database/database.sqlite`); all 34 migrations ran cleanly (`php artisan migrate:status`, Batch 10 latest with performance indexes in `2026_12_01_000006_add_performance_indexes.php`).
- **Gaps Found:**
  - Single-file SQLite cannot safely support concurrent production traffic, multiple queue workers, and parallel row-level locking (`lockForUpdate()`).
  - `events.organizer_id` uses `cascadeOnDelete()` (`2026_11_19_000002_create_events_and_bookings_tables.php:15`), so deleting an organizer user deletes published events and attendee financial bookings (`NLBD-SEC-017`).
- **Required Action:** Provision managed MySQL 8+ (InnoDB) or PostgreSQL 15+, fix `events.organizer_id` deletion behavior, and validate `php artisan migrate --force` against a staging dump of the target DB engine (e.g., MySQL index lengths & foreign key constraints).

### 1.6 Queue Worker and Scheduler Requirements
- **Current State:** `QUEUE_CONNECTION=database`, `NIGHTLIFE_USE_QUEUE=false` (`.env.example:46,109`). `routes/console.php` defines 9 scheduled commands (`safety:recalculate`, `safety:check-timers`, `trips:check-stale`, `trips:purge`, `events:notify-upcoming`, `nightlife:scheduler-heartbeat`, `havens:import`, `payments:expire`, `nightlife:prune-retention`).
- **Required Action:** Set `NIGHTLIFE_USE_QUEUE=true`, run supervised `php artisan queue:work --sleep=3 --tries=3 --max-time=3600`, configure system cron `* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1` (verified by `nightlife:scheduler-heartbeat`), and monitor `failed_jobs`. Note that `CheckSafetyTimers`, `CheckStaleTrips`, and `ExpirePaymentBookings` depend directly on the 1-minute scheduler cron!

### 1.7 Cache and Redis Requirements
- **Current State:** `CACHE_STORE=database`. `PublicCatalogCache` and `SosRequest` idempotency (`Cache::add()`) use Laravel's active cache driver cleanly, and model invalidation hooks fire via `DB::afterCommit()`.
- **Required Action:** Deploy Redis (`SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis` as documented in `.env.example:59-60`) to eliminate DB contention from 1-minute scheduler checks, rate limiters, and cache locks. Ensure `APP_URL` / `CACHE_PREFIX` are unique per environment.

### 1.8 Storage Permissions and Private File Delivery
- **Current State (`config/filesystems.php:33-56`):**
  - `report_photos` disk: `storage/app/private/incident_photos`, `visibility => private` (served via `ReportPhotoController::show()`).
  - `venue_claims` evidence (`VenueClaimController::store()`): `local` disk (`storage/app/private/venue_claims`).
  - Legacy fallback in `ReportPhotoController::show()` checks `local` and `public` disks.
- **Gaps Found:**
  - `IncidentPhotoService` (`NLBD-SEC-016`) does not strip PNG/WebP metadata if PHP `gd` is absent, and allows up to `6000x6000` uploads (~144 MB GD memory per image).
  - Offline PWA caching (`public/sw.js:39-40` + `public/js/sos.js`) retains `/sos` and `/api/emergency-data` in browser caches across logout (`NLBD-SEC-008`).
- **Required Action:** Verify `gd` (with WebP support) or Imagick is enabled in PHP-FPM + CLI workers; restrict web server access to `storage/` and `.env`; set `0750` directories / `0640` files owned by app user; add logout cache/storage clearing; tighten `MAX_DIMENSION` or PHP memory limits.

### 1.9 Backup and Restore Procedures
- **Current State:** A pre-Phase-4 SQLite copy exists locally at `database/backups/database.sqlite.remediation_p4_backup` (gitignored). No automated encrypted backup script, WAL/snapshot policy, or `storage/app/private` object-sync job exists in the repository.
- **Required Action:** Implement automated daily encrypted database backups + `storage/app/private` replication to off-host storage (S3/object store with lifecycle retention matching `config/nightlife.php` retention), and perform a documented restore drill to verify RPO/RTO before launch.

### 1.10 Logging and Monitoring
- **Current State:** `LOG_CHANNEL=stack`, `LOG_STACK=single`, `LOG_LEVEL` defaults to `'debug'` (`config/logging.php:64`). `RequestId` propagates `X-Request-ID` without validation (`NLBD-SEC-018i`). Health endpoints separate `/health/live`, `/health`, and staff-only `/admin/system-health` (`HealthController`). Error tracking config (`SENTRY_DSN=`) exists in `.env.example:24`, though Sentry SDK is not installed in `composer.json`.
- **Gaps Found:** `GeminiService` and `PasswordResetLinkController` log raw upstream errors (`NLBD-SEC-016`); `AuditLog` omits IP/user-agent and password/check-in events (`NLBD-SEC-018k`).
- **Required Action:** Switch `LOG_STACK=daily` (or JSON stderr collector), set `LOG_LEVEL=info` or `warning`, sanitize upstream error logs and `X-Request-ID`, configure external uptime checks on `/health/live` & `/health`, alert on `failed_jobs` / missing `scheduler-heartbeat`, and wire error reporting.

### 1.11 Payment Gateway Readiness
- **Current State:** Only `NonePaymentGateway` (rejects all paid bookings) and `MockPaymentGateway` (explicitly blocked in `production` by `AppServiceProvider:36`, `EventBookingController:224`, and `MockPaymentGateway:293`) are implemented.
- **Assessment:** **CRITICAL LAUNCH BLOCKER for paid ticketing.**
  - Free-RSVP events can operate safely with `NIGHTLIFE_PAYMENTS_DRIVER=none`, **but paid event ticketing (`total_price > 0`) cannot function in production**.
  - Before enabling real payments, a real merchant `PaymentGateway` adapter (e.g., SSLCommerz / bKash / Nagad / Stripe) must implement HMAC/RSA webhook verification, server-to-server transaction inquiry verification, idempotency, exact minor-unit/currency matching, cumulative `max_per_user` enforcement (`NLBD-SEC-006`), real refund settlement APIs, and PCI/local compliance controls.

---

## 2. Critical Production Blockers Checklist

| # | Blocker | Severity / Status |
|---|---|---|
| 1 | **No Real Merchant Payment Gateway** (mock only; paid ticketing disabled in production) | **Critical Blocker (Paid Flows)** |
| 2 | **High Vulnerabilities Open** (`NLBD-SEC-001` Stored XSS, `NLBD-SEC-002` `safety_admin` ban escalation, `NLBD-SEC-003` broken `super_admin` demotion guard, `NLBD-SEC-004` unapproved `venue_partner` onboarding, `NLBD-SEC-005` demo prod/escalation gaps, `NLBD-SEC-006` `max_per_user` bypass) | **Critical Blocker** |
| 3 | **Missing Global Security Headers & HTTPS Cookie Enforcement** (no CSP/HSTS/`X-Frame-Options`, `SESSION_SECURE_COOKIE` unset, default `cors.php`, missing SRI) | **High Blocker** |
| 4 | **Dependency CVEs** (`composer audit`: 6 advisories incl. `laravel/framework < 12.71.0` and `symfony/mailer` STARTTLS MitM CVEs; `npm audit`: 4 advisories) | **High Blocker** |
| 5 | **Production Infra Defaults Not Provisioned** (`APP_ENV=local`, `APP_DEBUG=true`, SQLite, sync/DB queue, `NIGHTLIFE_USE_QUEUE=false`, `LOG_LEVEL=debug`, no off-host backup automation) | **Critical Ops Blocker** |

---

## 3. Final Production Verdict

**OVERALL VERDICT: FAIL**

NightLifeBD demonstrates thoughtful defensive engineering in Phases 1–4 (private photo serving, webhook state machine, retention pruning, cache after-commit safety, atomic safety timer/trip claims), **but is NOT production-ready today**. Remediation of P0 High findings, dependency upgrades, security headers, production Redis/DB/worker topology, and either keeping paid ticketing disabled (`none`) or building & auditing a real merchant payment integration are mandatory before launch.
