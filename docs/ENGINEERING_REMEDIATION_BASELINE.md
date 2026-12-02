# NightLifeBD — Engineering Remediation Baseline

**Date**: December 1, 2026  
**Codebase Baseline**: `main` branch (`46d841b`, Laravel 12, PHP 8.2+, SQLite/MySQL)  
**Test Baseline**: 307 passing tests, 1,239 assertions (`php artisan test`)  
**Previous Audits Verified**: `docs/STAGE_4_SECURITY_AUDIT.md`, `docs/DEPLOYMENT_STAGING_GUIDE.md`, `docs/QA_DIAGNOSTICS.md`

---

## 1. Executive Inspection Summary

A full source-code, migration, route, middleware, database schema, and test inspection of NightLifeBD shows that Stages 1–4 and recent PRs (#7–#9) have already resolved many baseline issues (N+1 queries on events/dashboards, event organizer RBAC boundaries, Telegram webhook HMAC validation, private photo disk isolation, ticket check-in race locking, and basic payment replay guards).

However, **confirmed security, concurrency, financial integrity, privacy, architectural, and release-engineering gaps remain** across all five remediation phases. This baseline separates confirmed issues from already-fixed or partially fixed items so no existing safeguards are duplicated or weakened.

---

## 2. Phase 1 Findings — Security & Reliability

| ID | Area | Classification | Risk | Affected Files | Summary & Proposed Solution | Regression Risks |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **P1-A** | Tracking PIN Security | **Confirmed** | **High** | `app/Models/Trip.php`, `app/Http/Controllers/TripController.php`, `database/migrations/2026_11_22_000004_add_phase3_trip_privacy.php`, new migration | `trips.share_pin` is `varchar(8)` storing plaintext 4–8 digit PINs, compared directly with plaintext session values, with no `$hidden` attribute on `Trip` and no failed-attempt lockout per trip+IP. **Solution**: Add backward-compatible migration expanding `share_pin` to `varchar(255)` and hashing existing plaintext PINs in-place with `Hash::make()`; add `share_pin` to `Trip::$hidden` and auto-hash non-hashed assignments; verify with `Hash::check()`, store HMAC-signed verification token in session instead of plaintext PIN, and add per-trip+IP failed-attempt throttling (`RateLimiter`). | Existing tests creating `Trip` with `'share_pin' => '1234'` and existing active DB links must continue validating seamlessly; rollback on SQLite/MySQL must preserve column without breaking schema. |
| **P1-B** | Active Trip Concurrency | **Confirmed (Partial Fix)** | **Medium** | `app/Http/Controllers/TripController.php` | `TripController::store()` uses `DB::transaction()` and `trips()->lockForUpdate()->count()`, which locks zero rows when no active trip exists. Also runs `AlertService::notifyContacts()` inside the DB transaction. **Solution**: Lock the parent `User` row (`User::where('id', $user->id)->lockForUpdate()->firstOrFail()`) inside `DB::transaction(..., 3)` before counting/creating, and dispatch `AlertService::notifyContacts()` after commit. | Ensure `AuditLog` and redirect/validation error contract (`destination` error) remain identical. |
| **P1-C** | Active Safety Timer Concurrency | **Confirmed (Partial Fix)** | **Medium** | `app/Http/Controllers/TimerController.php` | `TimerController::store()` locks child `safety_timers` rows (zero rows when none active) instead of locking the parent `User` record. **Solution**: Lock parent `User` with `lockForUpdate()` inside `DB::transaction(..., 3)` before checking running (`confirmed_at === null && due_at > now()`) timers and inserting. | Preserve validation error key (`due_at`) and allow creating a new timer once prior timer is confirmed or past `due_at`. |
| **P1-D** | SOS Idempotency | **Confirmed** | **High** | `app/Http/Controllers/SafetyController.php`, new migration (`sos_requests` or `sos_idempotency_keys`) | Uses non-atomic `Cache::has()` followed by `Cache::put()` for `request_id` deduplication; vulnerable to concurrent race conditions and cache-store resets (`array` driver across processes). Also caches idempotency before attempting delivery without recording outcome accurately if all configured channels fail. **Solution**: Combine atomic `Cache::add()` with a persistent DB idempotency record (`unique(['user_id', 'request_id'])` with expiry cleanup), lock/deduplicate atomically, preserve delivery/failure logs, and accurately report partial/total delivery failures without falsely claiming delivery success. | Must not suppress legitimate new SOS requests without `request_id` or with new `request_id`s; preserve `throttle:6,1` and existing JSON structure (`ok`, `is_duplicate`, `delivery`, `summary`, `contacts`, `email`, `telegram`). |
| **P1-E** | Trusted Proxy Configuration | **Confirmed** | **High** | `bootstrap/app.php`, new `config/trustedproxy.php`, `.env.example` | `$middleware->trustProxies(at: '*')` unconditionally trusts `X-Forwarded-*` headers from any source, enabling IP spoofing to bypass `throttle:*` limiters and corrupt audit/security logs. **Solution**: Remove `at: '*'`; configure `config/trustedproxy.php` driven by `TRUSTED_PROXIES` env var defaulting to `[]` (no untrusted proxies) while supporting comma-separated proxy IPs/CIDRs in reverse-proxy deployments. | Load-balanced deployments must set `TRUSTED_PROXIES` so HTTPS detection and client IPs work behind reverse proxies. |
| **P1-F** | Turnstile CAPTCHA Fail-Open Behavior | **Confirmed** | **High** | `app/Http/Middleware/EnsureTurnstile.php`, `config/services.php`, `.env.example` | Missing `TURNSTILE_SECRET` causes `EnsureTurnstile` to silently `return $next($request)` in **all** environments including `production`. **Solution**: Fail closed in `production` (or when `services.turnstile.enforce` is enabled) if secret is missing; allow bypass only in non-production environments when `TURNSTILE_ENFORCE=false` (explicit local/testing behavior); ensure HTTP timeout (5s) and safe logging without leaking secrets or tokens. | Existing non-Turnstile feature tests run in `APP_ENV=testing` with empty secret; must remain green while explicit Turnstile production/enforcement tests verify fail-closed behavior. |
| **P1-G** | Location Ping Protection | **Confirmed** | **Medium** | `routes/web.php`, `app/Http/Controllers/TripController.php`, `app/Providers/AppServiceProvider.php` | `POST /trips/{trip:token}/ping` has no rate limiter, no timestamp/frequency validation, and blindly inserts duplicate coordinates on rapid calls. **Solution**: Add per-user+per-trip `RateLimiter` (`trip-ping`), validate optional `recorded_at`/`timestamp`, reject abusive sub-second/flood update frequencies cleanly (`429` or debounced response), and avoid inserting duplicate `trip_pings` rows when coordinates have not changed meaningfully within a short window while refreshing `last_ping_at`. | Frontend polls GPS every 10s (`resources/views/trips/show.blade.php`) and tests send single pings immediately after creating trips; legitimate 10s pings and single pings must never be blocked. |
| **P1-H** | Emergency Contact Concurrency | **Confirmed (Partial Fix)** | **Medium** | `app/Http/Controllers/EmergencyContactController.php` | `store()` has DB unique index `(user_id, phone)` and `DB::transaction`, but counts child rows (`emergencyContacts()->lockForUpdate()->count()`) rather than locking the parent `User` record, allowing >5 contacts under concurrent requests with distinct phone numbers. **Solution**: Lock parent `User` inside `DB::transaction(..., 3)` before counting and creating; catch duplicate constraint race cleanly as validation error. | Preserve BD mobile normalization, 5-contact max error on `phone`, and cross-user sharing of the same emergency contact phone. |
| **P1-I** | Report Cooldown Concurrency | **Confirmed** | **Medium** | `app/Http/Controllers/ReportController.php` | 24-hour per-user/per-venue cooldown check and 10-minute burst check execute **outside** `DB::transaction()` with no lock, allowing concurrent requests to bypass cooldown. **Solution**: Lock parent `User` inside `DB::transaction(..., 3)` and enforce cooldown + burst checks atomically before inserting the report. | File validation stays pre-transaction; cleanup on failure must still remove any stored photo files. |

---

## 3. Already-Fixed vs Confirmed Findings Across Phases 2–5

### Already Fixed (Do Not Duplicate)
- **Webhook signature & replay checks (Stage 4)**: `MockPaymentGateway` verifies HMAC signature, rejects late callbacks for cancelled/expired bookings, and returns idempotently on already `paid` bookings.
- **Unthrottled auth/booking routes (Stage 4)**: `throttle:6,1` on `password.email`, `throttle:15,1` on `events.book` and `events.bookings.cancel`.
- **Check-in race lock (Stage 3.1)**: `EventModerationController::verifyCheckIn` uses `lockForUpdate()`.
- **Account deletion & capacity restoration (Stage 4)**: `ProfileController::destroy` releases held upcoming tier capacity.
- **Private disk storage for report photos (Stage 1 / Stage 4)**: `IncidentPhotoService` stores photos & thumbnails on private `report_photos` disk with binary magic-byte validation (`validateFile`).
- **Secret token tracking URL & expiry enforcement (Stage 3 / 3.1)**: 40-char token, `410 Gone` for ended/expired trips, `max_views` atomic SQL increment.
- **Log disclosure & CSRF logging (Stage 4)**: Removed internal paths from reset errors; CSRF mismatch warning logged.

### Confirmed Remaining Findings for Phases 2–5

#### Phase 2 — Payment & Booking Integrity
- **P2-A (High)**: `MockPaymentGateway::handleWebhook` allows missing `amount` / `currency`, uses `<` instead of exact decimal comparison, and uses float casting instead of decimal-safe math (`bccomp` or integer minor units).
- **P2-B (High)**: Signature only HMAC-hashes `provider_reference`, lacks signed payload fields / timestamp / replay protection; mock logic should remain cleanly isolated behind `PaymentGateway` contract.
- **P2-C (High)**: `MockPaymentGateway::handleWebhook` lacks `DB::transaction` + `lockForUpdate()` and a centralized validated payment state-transition machine (`pending`, `processing`, `paid`, `failed`, `refund_pending`, `refunded`, `cancelled`).
- **P2-D (Medium)**: `EventBookingController::store()` checks `idempotency_key` before `DB::transaction()` and does not gracefully catch concurrent `UniqueConstraintViolationException` or scope key per `(user_id, event_id, idempotency_key)`.
- **P2-E (Medium)**: `EventBookingController::store()` flashes `'Ticket confirmed! Here is your NightLifeBD Event Pass.'` even when `$booking->status === 'pending_payment'`.

#### Phase 3 — Privacy & Data Protection
- **P3-A (Medium)**: `DataPrivacyController::export()` omits `safetyTimers`, `eventBookings`, `favoriteVenues`, `eventNotifications`, and related user records; lacks `Cache-Control: no-store` headers and password re-confirmation or private temp-file hygiene.
- **P3-B (High)**: `ReportPhotoController::show()` automatically authorizes public access & public caching (`setPublic()`) whenever `$report->status === 'verified'`, without explicit moderator publication control (`is_public` / `published_at` or `publication_status`).
- **P3-C (Medium)**: Data retention is only implemented for `trips:purge` (>72h pings); lacks configurable retention/cleanup policies for stale temporary exports, old alerts/notifications, or rejected/unverified artifacts.

#### Phase 4 — Performance & Architecture
- **P4-A (High)**: `HealthController::__invoke()` mixes liveness, readiness, and synchronous external HTTP calls (Gemini + ORS up to 8s each) on `/health` without caching or separation.
- **P4-B (Medium)**: Emergency contact notifications (`AlertService::notifyContacts`) have no queued retry/backoff option (`NotifyEmergencyContactsJob` / retry semantics) when background delivery is enabled.
- **P4-C (Low/Medium)**: Duplicate `'use_queue'` key in `config/nightlife.php` (lines 18 & 36); business state transitions & validation scattered in controllers; lacks dedicated `PaymentStateService` / policies / form requests where justified.
- **P4-D (Low/Medium)**: Review indexes on `trip_pings(trip_id, created_at)`, `safety_timers(user_id, confirmed_at, due_at)`, `reports(user_id, venue_id, created_at)` and eliminate unbounded `SafeHaven::get()` / query patterns where needed.
- **P4-E (Medium)**: Standardize structured audit/operational logging context (`request_id`, `user_id`, `operation`, `outcome`, `error_category`) and scrub sensitive fields.

#### Phase 5 — Deployment & Release Engineering
- **P5-A (Low)**: Tracked `.phpunit.result.cache` exists on `main` despite `.gitignore`; `.env.example` lacks `TRUSTED_PROXIES`, retention defaults, and Turnstile enforcement config.
- **P5-B (Medium)**: `RUN_APP.bat` suppresses errors (`>nul 2>&1`), skips Composer/Node/vendor checks, ignores failed migrations, and mixes MySQL/SQLite fallback silently.
- **P5-C / P5-D**: Verify clean checkout/setup flow and deliver comprehensive production readiness checklist & final `docs/ENGINEERING_REMEDIATION_REPORT.md`.

---

## 4. Duplicate / Conflicting Implementations Identified
1. `config/nightlife.php` declares `'use_queue'` twice (line 18 and line 36).
2. `APP_KEY` / `.phpunit.result.cache`: `.phpunit.result.cache` is listed in `.gitignore` line 7, yet tracked in Git index on `main`.
3. `User::isVenueOwner()` / partner roles vs `AdminBootstrap` & `AdminSeeder` coexist with legacy `DemoDataSeeder`; care must be taken not to break owner registration or admin bootstrap tests (`AdminBootstrapTest`, `VenueOwnerAccountTest`).
