# NightLifeBD — Phase 6, Batch 3: Production Operations & Deployment Hardening Report

**Date:** 2026-12-07  
**Scope:** Phase 6, Batch 3 (`PERF-02`, `DEP-04`, `DEP-05`, `DEP-07`, `LOC-01`, `LOC-02`, `FUNC-01`, `SEC-015`)  
**Status:** Complete

---

## 1. Executive Summary

Batch 3 hardened production operations, async AI/queue boundaries, scheduler lock safety, deployment configuration, Bangla localization completeness, frontend QR integrity, heatmap NULL category visibility, and upstream Composer/npm security vulnerabilities without introducing live merchant payment settlement (`NIGHTLIFE_PAYMENTS_DRIVER=none`) or modifying production infrastructure.

---

## 2. Workstreams Implemented & Verified

### 2.1 `PERF-02` — Background Jobs, Non-Blocking AI, & Secret-Safe Logging
- **Eliminated external AI HTTP calls inside database transactions / locks:**
  - `app/Http/Controllers/ReportController.php` (`store`) previously invoked `$photoService->processAndStore($file, $rep)` inside `DB::transaction()` while holding `User::lockForUpdate()`, causing synchronous Gemini Vision HTTP calls during transaction locks.
  - Updated `app/Services/IncidentPhotoService.php` (`processAndStore(UploadedFile $file, Report $report, bool $runAiAdvisory = true)`): when called from `ReportController::store` with `$runAiAdvisory = false`, EXIF stripping, dimension/memory validation, and atomic private storage run cleanly while setting `ai_relevance = 'pending'` without external network I/O.
  - Updated `app/Jobs/AnalyzeReportJob.php` (`handle`) to invoke `$photoService->analyzeStoredPhotosForReport($report)` after report triage so both text classification and stored photo AI advisory run outside any database transaction or user row lock.
- **Unified AI governance (`AiTaskService`):**
  - Added `AiTaskService::visionJson()` alongside `AiTaskService::json()` in `app/Services/AiTaskService.php`, ensuring `gemini->enabled()` is checked prior to updating circuit-breaker failure counts.
  - Routed `ReportAnalyzer`, `NightPlannerService`, `VenueCoachService`, `LiveNewsIncidentService`, `IncidentPhotoService`, and `Admin\EvidenceAssistantController` through `AiTaskService` with delimiter sanitization (`<USER_REPORT>`, `<USER_REQUEST>`, `<UNTRUSTED_REPORTS>`, `<NEWS_ITEM>`, `<UNTRUSTED_NOTICE>`) so every cloud AI workflow enforces circuit breakers, daily budgets, and `AiTaskUsage` telemetry logging.
- **Queued Admin Live Data Sync:**
  - Created `app/Jobs/RunLiveDataSyncJob.php` (`ShouldBeUniqueUntilProcessing`, `ShouldQueue`, `$tries = 3`, `$timeout = 180`, `$uniqueFor = 180`, explicit retry/failure audit logging and `PublicCatalogCache::forgetAll()`).
  - Updated `app/Http/Controllers/Admin/LiveDataSyncController.php` to dispatch `RunLiveDataSyncJob` when `config('nightlife.use_queue')` is enabled while preserving synchronous execution when `nightlife.use_queue` is `false`.
- **Log Scrubbing (`SEC-016` / `PERF-02`):**
  - Updated `app/Services/GeminiService.php` (`sanitizeLogError`) to redact query parameters (`key=`, `api_key=`, `token=`, `secret=`), `AIza*` API keys, bearer tokens, and Telegram bot tokens (`bot<id>:<secret>`), truncating logged upstream error payloads to 180 characters and logging `class_basename($e)` rather than raw unbounded bodies. Bounded RSS exception logging in `app/Services/LiveNewsIncidentService.php`.

### 2.2 `DEP-04` — Scheduler `withoutOverlapping()` Lock TTLs
- Updated `routes/console.php` so all scheduled commands use explicit, short lock expirations (`withoutOverlapping($ttl)`) proportional to cadence instead of Laravel's 24-hour (`1440` minute) default:
  - `everyMinute()`: `5` min (`safety:check-timers`, `trips:check-stale`, `payments:expire`) and `2` min (`nightlife:scheduler-heartbeat`)
  - `everyFifteenMinutes()`: `10` min (`vendors:expire-live`)
  - `hourly()`: `30` min (`trips:purge`, `incidents:fetch-news`)
  - `daily()` / `dailyAt()`: `120` min (`safety:recalculate`, `events:notify-upcoming`, `nightlife:prune-retention`)
  - `weekly()`: `180` min (`havens:import`, `venues:import --transit`)

### 2.3 `DEP-05` — Health Readiness & Configurable Upstream URLs
- Updated `app/Http/Controllers/HealthController.php` (`details`) to read OpenRouteService URLs from `rtrim((string) config('services.ors.directions_url'), '/').'/driving-car/geojson'` rather than hardcoding `https://api.openrouteservice.org/...`.
- Documented `ORS_DIRECTIONS_URL` in `.env.example` and kept `/health/live` dependency-free (`db`/`cache`/`network` isolated) while ensuring diagnostic outputs never expose ORS keys or Telegram tokens.

### 2.4 `DEP-07` — Security Headers, CORS, Trusted Proxies, Sessions & Dev Artifact Hygiene
- **Security Headers Middleware (`app/Http/Middleware/SecurityHeaders.php`):**
  - Registered globally in `bootstrap/app.php`. Emits `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), payment=(), usb=(), geolocation=(self), microphone=(self)`, conditional `Strict-Transport-Security` on HTTPS or `production`, and configurable `Content-Security-Policy` (`NIGHTLIFE_CSP_ENABLED`, `NIGHTLIFE_CSP_MODE` supporting `enforce` / `report-only`) scoped to required local, font, Turnstile, Chart.js, Leaflet, MapLibre, OSM, ArcGIS, and OpenFreeMap origins with `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`, and `frame-ancestors 'self'`.
- **CORS (`config/cors.php`):**
  - Added explicit CORS configuration excluding wildcard `*` origins and deriving defaults from `CORS_ALLOWED_ORIGINS` / `APP_URL`.
- **Trusted Proxies (`app/Http/Middleware/TrustProxies.php`, `config/trustedproxy.php`):**
  - Wired `TrustProxies` into `bootstrap/app.php` reading validated IPs/CIDRs from `config('trustedproxy.proxies')`, rejecting malformed proxy strings.
- **Session & Preflight (`config/session.php`, `.env.example`, `app/Console/Commands/NightlifePreflight.php`):**
  - Defaulted `session.secure` to `env('SESSION_SECURE_COOKIE', env('APP_ENV', 'production') === 'production')`.
  - Updated `nightlife:preflight` to flag wildcard `TRUSTED_PROXIES=*`, missing `SESSION_SECURE_COOKIE` (failure in production), and unencrypted sessions in production.
- **Dev-Only File Audit (`.gitattributes`):**
  - Preserved local Windows dev artifacts (`RUN_APP.bat`, `RESET_DEMO_DATA.bat`, root `nightlifebd` SQLite file) without deleting user data, and added them (plus `e2e/` and `playwright.config.mjs`) to `.gitattributes` `export-ignore` alongside existing `.gitignore` entries so release archives exclude dev scripts and local databases.

### 2.5 `LOC-01` / `LOC-02` — Bangla Localization & Safe JS Strings
- Published English framework base files into `lang/en/` via `php artisan lang:publish` and created complete Bangla translations in `lang/bn/auth.php`, `lang/bn/pagination.php`, `lang/bn/passwords.php`, and `lang/bn/validation.php`.
- Added 84 previously missing/new UI translation entries into `lang/bn.json` (total `1,805` entries; audit across `app/` and `resources/views/` confirmed `0` missing `__()` keys out of `1,646` keys used).
- Replaced unsafe `'{{ __(...) }}'` string interpolation inside JavaScript blocks across `resources/views/dashboard.blade.php`, `resources/views/admin/dashboard.blade.php`, `resources/views/reports/create.blade.php`, `resources/views/sos/index.blade.php`, and `resources/views/trips/show.blade.php` with `@json(__('...'))`.

### 2.6 `FUNC-01` — Dashboard Category Icons, Genuine Event Pass QR, & Heatmap NULL Filtering
- Fixed `catIcon` in `resources/views/dashboard.blade.php` to align 1:1 with `Report::CATEGORIES` (`harassment`, `theft`, `violence`, `dark_road`, `overcharging`, `positive`, `other`).
- Replaced the non-scannable hash canvas in `resources/views/events/pass.blade.php` with a standards-compliant ISO/IEC 18004 vector QR SVG generated server-side via `App\Support\SimpleQrSvg::render($booking->qr_token, 112)` encoding **only** the signed/opaque `qr_token` (zero attendee PII) and displaying `Pass Inactive` when payment is pending, failed, expired, cancelled, or refunded; updated `e2e/07-events-tickets-reports-venues-and-privacy.spec.mjs` accordingly.
- Fixed SQL `category != 'positive'` queries in `app/Http/Controllers/HeatmapController.php` (`data`, `inspect`, `feed`, `incidentsJson`) using `->where(fn ($q) => $q->whereNull('category')->orWhere('category', '!=', 'positive'))` so verified reports whose category is `NULL` are included in hazard counts and overlays while `positive` reviews remain excluded.

### 2.7 `SEC-015` — Dependency Vulnerability Remediation
- Upgraded Composer packages via `composer update laravel/framework symfony/*` (`laravel/framework v12.69.3` -> `v12.75.0`, plus Symfony 7.4.24/7.4.25 security patches — 17 updates total), eliminating all 24 Composer security advisories.
- Upgraded npm dev dependencies via `npm audit fix` (`follow-redirects`, `postcss-selector-parser`, `shell-quote`, `concurrently` — 4 package updates, 1 removal), eliminating all 4 npm advisories without `--force`.

---

## 3. Payment & Environment Caveats

- Paid ticket checkout and paid vendor booth settlement remain explicitly gated behind `NIGHTLIFE_PAYMENTS_DRIVER=none` because no live merchant payment gateway (SSLCommerz / bKash / Nagad merchant credentials) is configured in this project.
- All automated PHPUnit database tests executed on SQLite (`:memory:` / local SQLite file); MySQL/PostgreSQL-specific lock or collation characteristics require validation in staging on the target RDBMS engine.
- Live upstream integrations (`Gemini API`, `OpenRouteService`, `Telegram`) were verified against mocked HTTP responses in automated tests (`GEMINI_API_KEY` is blank in local dev `.env`).

---

## 4. Files Added & Modified in Batch 3

- **Added:**
  - `app/Http/Middleware/SecurityHeaders.php`
  - `app/Http/Middleware/TrustProxies.php`
  - `app/Jobs/RunLiveDataSyncJob.php`
  - `config/cors.php`
  - `lang/en/{auth,pagination,passwords,validation}.php` (published baseline)
  - `lang/bn/{auth,pagination,passwords,validation}.php`
  - `tests/Feature/Phase6Batch3RemediationTest.php`
  - `docs/PHASE6_BATCH3_REMEDIATION_REPORT.md`
- **Modified:**
  - `app/Services/{GeminiService,AiTaskService,IncidentPhotoService,ReportAnalyzer,NightPlannerService,VenueCoachService,LiveNewsIncidentService}.php`
  - `app/Http/Controllers/{ReportController,HeatmapController,HealthController}.php`
  - `app/Http/Controllers/Admin/{LiveDataSyncController,EvidenceAssistantController}.php`
  - `app/Jobs/AnalyzeReportJob.php`, `app/Console/Commands/NightlifePreflight.php`
  - `bootstrap/app.php`, `routes/console.php`, `config/{nightlife,session,trustedproxy}.php`
  - `.env.example`, `.gitattributes`, `composer.lock`, `package-lock.json`, `lang/bn.json`
  - `resources/views/{dashboard,admin/dashboard,reports/create,sos/index,trips/show,events/pass}.blade.php`
  - `e2e/07-events-tickets-reports-venues-and-privacy.spec.mjs`
