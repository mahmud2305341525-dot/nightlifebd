# NightLifeBD — Phase 7: Independent Final Production-Readiness Audit

**Audit Date:** December 7, 2026  
**Auditor Role:** Independent Senior Laravel Security Engineer, Application Architect, Database Engineer, and Deployment Reviewer  
**Mode:** Strict Read-Only Audit (zero edits to application code, migrations, dependencies, `.env`, configuration, or database records)  
**Target:** NightLifeBD (`Laravel 12.75.0`, `PHP 8.2.12`, Hosting Undecided, Initial Payment Plan: No Paid Transactions / `NIGHTLIFE_PAYMENTS_DRIVER=none`)

---

## 1. Executive Verdict

**VERDICT: NOT PRODUCTION READY — REMEDIATION REQUIRED**

While core Phase 6 security controls—including strict two-way user/vendor portal isolation, paid vendor booth self-settlement blocking (`NonePaymentGateway` / signed webhook HMAC verification), async `AnalyzeReportJob` outside report-submission DB locks, dependency CVE upgrades (`composer audit` 0 / `npm audit` 0), and basic HTTP security headers—are genuinely implemented and pass all **443 PHPUnit tests (3,009 assertions)** on SQLite, independent code-level and database-portability inspection uncovered **multiple confirmed 500 crashes, security/privacy bypasses, missing cleanup flows, unguarded demo-credential seeding risks, and PostgreSQL/MySQL portability failures**.

These issues must be remediated before first production deployment or multi-engine staging sign-off.

---

## 2. Verification of All Phase 6 Findings

### 2.1 Phase 6 Batch 1 (`DEP-01`, `DEP-02`, `SEC-NEW-01`, `DBI-03`, `SEC-NEW-03`, `PERF-01`, `config/nightlife.php`)
* **Cache Invalidation (`DEP-01`):** `PublicCatalogCache::forgetAll()` (`app/Support/PublicCatalogCache.php:174-187`) exists and invalidates catalog keys, all `TimeBucket::ALL` caution keys, `:100` route dropdown key, and increments `HEATMAP_VERSION_KEY` via `forgetHeatmap()`. **Partial gaps remain** (non-atomic read-then-put version bump with 24h TTL vs `rememberForever`, `:100` hardcoded limit in `forgetVenues`/`forgetAll`, `SafeHaven`/`NewsIncident` mutations not calling `forgetHeatmap()`).
* **Live Data Sync (`DEP-01` / `PERF-02`):** `Admin\LiveDataSyncController::sync()` routes through `RunLiveDataSyncJob` when `config('nightlife.use_queue')` is `true` and executes `RunLiveDataSyncJob::runArtisanTarget()` synchronously when `false`.
* **`users.phone` Expansion (`DEP-02`):** `2026_12_07_000001_expand_users_phone_column.php` expands `users.phone` to `VARCHAR(30) NULL`, matching `vendor_profiles.phone` and `venue_owner_profiles.phone`. **Partial bug confirmed** in `ProfileUpdateRequest` / `ProfileController::update` / `RegisteredUserController::store` for venue-owner phone updates and user-table sync.
* **Booth & Ticket Settlement (`SEC-NEW-01`):** Verified directly that a client **cannot** mark a paid booth (`fee_bdt > 0`) or paid ticket settled without a verified provider callback, nor trigger `MockPaymentGateway` when `APP_ENV=production`, `NIGHTLIFE_DEMO_ENABLED=false`, or `NIGHTLIFE_PAYMENTS_DRIVER=none` (`AppServiceProvider:34-40`, `EventBoothController::pay:162-191`, `EventBookingController::store:138-147,204-232`, `MockPaymentGateway::verifySignedWebhookRequest:247-344`, `EventVendorBooth::hasRealSettlement:52-75`).
* **Row Locking & Hydration (`DBI-03`, `SEC-NEW-03`, `PERF-01`):** `EventBookingController::store()` locks `User -> Event -> EventBooking -> EventTicketTier` cleanly without `FOR UPDATE` on `SUM(quantity)` (`L55-96`); `Vendor\EventBoothController::apply()` locks parent `Event` before slot count (`L61`); `EnsureApprovedVendor` (`L22-33`) and `ResolvesVendorProfile` (`L10-24`) hydrate `vendorProfile`; `config/nightlife.php` has exactly one `use_queue` key (`L48`). **Remaining gaps:** race in `Admin\VendorModerationController::approveBooth`/`rejectBooth`, unpaid paid-booth QR display in `EventBoothController::pass`, missing `ends_at` check in `EventBoothController::apply`, and 4 remaining lazy-loading exceptions outside vendor portal.

### 2.2 Phase 6 Batch 2 (`SEC-NEW-02`, `SEC-007`, `SEC-014`, `SEC-016`, `DEP-06`, `PERF-03`, `SEC-017`, `DBI-01`, `SEC-008`)
* **XSS & URL Handling:** `App\Support\SafeUrl` blocks `javascript:`, `data:`, `vbscript:`, `//evil.com`, and control chars (`trim` caveat noted). `NL.safeUrl` and DOM `createElement`/`textContent` eliminated most `innerHTML` and inline `onclick` sinks in `sos/index`, `route/index`, `trips/track`, `heatmap/index`, and `public/js/nl-map.js`. **However, Batch 2 is only partially fixed:** stored self-XSS remains on `marker.bindTooltip(@json($profile->stall_name))` in `vendor/partials/live-console.blade.php:335`; `NL.safeUrl("/\\evil.com", true)` allows backslash normalization to `//evil.com` (`public/js/nl-map.js:663-668`); `venues/show.blade.php:96` skips `SafeUrl::httpUrl()`; `public/js/sos.js:120,123` uses raw `c.phone` on `sms:`/`tel:`; and 24 inline `onclick=`/`onsubmit=` attributes remain across views.
* **Heatmap Coordinate Privacy (`SEC-014`):** `Report::displayCoords()` rounds standalone reports to 3 decimals (~110m) and venue-linked reports to 4 decimals (~11m), and `/api/heat` and `/api/feed` use separated `:public:` cache keys with `public, max-age=30`. **Confirmed bypass:** `/api/heat/inspect` computes `distance_m` using exact uncoarsened coordinates (`HeatmapController.php:375-410`), allowing exact location trilateration; additionally, `/api/nearest-vendors` returns unrounded `live_lat`/`live_lng`.
* **EXIF Stripping & Atomic Storage (`SEC-016`, `DEP-06`, `PERF-03`):** `IncidentPhotoService` validates MIME via `finfo`, caps dimensions (`4096x4096`) and pixel budget (`12.5 MP`), checks memory limits before GD decode, and strips EXIF before AI inspection or private storage; `Vendor\ProfileController` replaces Bangla QR files atomically. **Confirmed bypasses:** `VenueClaimController::store:36` checks attacker-controlled extension `$ext !== 'pdf'`, allowing EXIF-laden images named `.pdf` to skip sanitization; `IncidentPhotoService::stripBinaryMetadata` fallback returns raw unstripped bytes on malformed PNG/WebP chunks and keeps trailing post-EOI JPEG bytes.
* **Financial History & Cleanup (`SEC-017`, `DBI-01`, `SEC-008`):** `2026_12_07_000003` converts transactional FKs to `restrictOnDelete()` and adds `SoftDeletes` to `VendorProfile`; `public/sw.js` (`nl-v9`) excludes `/api/*` and `/sos` from caching; logout clears `localStorage` and SW caches. **Confirmed gaps:** `ProfileController::destroy:85` omits `->withTrashed()` on `Report` anonymization (breaking deletion if a soft-deleted report is linked via `duplicate_of`), omits `->with('nl_clear_client_pii', true)` (`:159`) leaving emergency PII in `localStorage` after account deletion, and vendors cannot access GDPR export/delete routes due to `EnsureNotVendor`.

### 2.3 Phase 6 Batch 3 (`PERF-02`, `DEP-04`, `DEP-05`, `DEP-07`, `LOC-01`, `LOC-02`, `FUNC-01`, `SEC-015`)
* **AI & Queue Architecture (`PERF-02`):** Verified zero Gemini calls run inside `ReportController::store` DB transaction (`L116` passes `false`, `AnalyzeReportJob::send` runs post-commit); `AnalyzeReportJob` and `RunLiveDataSyncJob` define `$tries = 3`, timeouts, uniqueness (`ShouldBeUniqueUntilProcessing`), backoff, and `failed()` handlers; all cloud AI callers route through `AiTaskService`; `GeminiService::sanitizeLogError()` scrubs secrets and truncates to 180 chars. Minor caveats remain around concurrent sync execution after dequeuing (`ShouldBeUniqueUntilProcessing` releases on start), synchronous fallback timeouts when `NIGHTLIFE_USE_QUEUE=false`, and shared daily AI budget across partners in `VenueCoachService`.
* **Scheduler (`DEP-04`):** All 11 `withoutOverlapping()` schedules in `routes/console.php:11-30` set short explicit lock TTLs (`2`–`180` min); no 24-hour default lockouts remain, preventing extended blockages after worker crashes.
* **Health Checks (`DEP-05`):** `HealthController::details()` uses `config('services.ors.directions_url')`, `/health/live` is dependency-free, and upstream keys/tokens are not returned.
* **Security Config (`DEP-07`):** `SecurityHeaders`, `TrustProxies`, `config/cors.php` (no wildcard `*`), validated `trustedproxy.php`, production `session.secure` default, and `NightlifePreflight` proxy/session checks are present. **Caveat:** `SecurityHeaders` emits `Strict-Transport-Security` unconditionally when `APP_ENV=production` (`L18`) even on non-HTTPS staging probes, and CSP requires `'unsafe-inline' 'unsafe-eval'` (`L47-48`) due to inline handlers/Alpine.
* **Localization (`LOC-01`, `LOC-02`):** `lang/bn/{auth,pagination,passwords,validation}.php` exist and pass `php -l`; `lang/bn.json` covers all `1,646` `__()` keys in `app/` & `resources/views/`; dashboard/chart/report/SOS/trip JS scripts use `@json(__())`. **Minor gaps:** remaining hardcoded English HTML strings (`events/pass.blade.php:37,171`, `trips/pin.blade.php:7,11`, `offline.blade.php:23-24`, `how-it-works.blade.php:20`) and a few remaining single-quoted `'{{ __(...) }}'` JS strings (`scanner.blade.php`, `fakecall.blade.php`, `route/index.blade.php`, `events/show.blade.php`, `planner/index.blade.php`).
* **QR (`SimpleQrSvg.php`) & Functional Fixes (`FUNC-01`):** Algorithmic audit verified ISO/IEC 18004 compliance (byte mode `0100`, V1–V8 ECC-L capacities, GF(256) polynomial `0x11D`, BCH `FORMAT_L`, finder/alignment/timing/dark-module coordinates, mask 0–7 penalty selection). Two minor gaps: quiet zone is `3` modules (`L80`) vs ISO minimum `4` modules, and payloads `> 192` bytes silently truncate (`L108-110`; safe for 64-char `qr_token` on pass pages). `dashboard.blade.php:334` aligns `catIcon` with `Report::CATEGORIES`, and `HeatmapController` (`L84,346,589,635`) now includes `NULL` category hazard reports.
* **Dependencies (`SEC-015`):** `composer audit` reports **0 advisories** (`laravel/framework v12.75.0`, Symfony `7.4.24/7.4.25`); `npm audit` reports **0 vulnerabilities**.

---

## 3. Summary Matrix: Fixed / Partially Fixed / Not Fixed

| Category | Items Confirmed Fixed | Items Partially Fixed | Items Not Fixed / Newly Found |
| :--- | :--- | :--- | :--- |
| **Payments & Locking** | Paid booth & ticket self-settlement blocked; `NonePaymentGateway` enforced in prod; HMAC webhook replay protection; parent row locking without `SUM() ... FOR UPDATE`; single `use_queue` key | Moderation vs webhook race on booths; unpaid paid-booth pass rendering; `ProfileController::destroy()` un-locked tier count decrement | `EventBoothController::apply()` missing `ends_at` check |
| **Cache & Async AI** | `PublicCatalogCache::forgetAll()` implemented; photo AI deferred outside `DB::transaction`; `AiTaskService` unification; log secret scrubbing; `RunLiveDataSyncJob` + short scheduler TTLs | Non-atomic `forgetHeatmap()` increment & selective cache invalidation (`SafeHaven`/`NewsIncident`); `ShouldBeUniqueUntilProcessing` allows concurrent execution once started | Single partner clicking Coach refresh can exhaust shared `AiTaskService` daily budget |
| **Security Config & Headers** | Global security headers, restricted CORS (`config/cors.php`), validated `TRUSTED_PROXIES`, `session.secure` prod default, `NightlifePreflight` proxy/session checks | CSP uses `'unsafe-inline' 'unsafe-eval'` (24 inline handlers, 34+ inline `<script>`s); `HSTS` sent unconditionally on `APP_ENV=production`; `RouteController` leaks draft event details | `VendorDemoSeeder` lacks `production`/`demo_enabled` guard & `NightlifePreflight` omits `@nightlifebd.test` accounts |
| **XSS, EXIF & Privacy** | `SafeUrl` scheme check; `nl-map.js` DOM nodes; `sw.js` (`nl-v9`) `/sos` exclusion; logout cleanup; EXIF stripped on report photos & Bangla QR | `NL.safeUrl("/\\evil.com", true)` backslash bypass; `HeatmapController::inspect` `distance_m` exact-coord leak; non-GD `stripBinaryMetadata` truncation bugs | `live-console.blade.php:335` tooltip stored self-XSS; `VenueClaimController` `.pdf` filename EXIF bypass; `venues/show` skips `SafeUrl`; `ProfileController::destroy()` skips client PII cleanup |
| **Localization & Functional** | `lang/bn/*.php` created; 0 missing `bn.json` `__()` keys; `dashboard.blade.php` `catIcon` fixed; `HeatmapController` NULL category fixed; `SimpleQrSvg` on `events/pass` | Remaining JS single-quote `'{{ __(...) }}'` in 5 views; remaining hardcoded English UI text in `pass`, `trips/pin`, `offline`; `SimpleQrSvg` quiet zone=3 & >192B truncation | — |
| **CRUD Crashes & DB Portability** | `users.phone` expanded to 30; `2026_12_07_000003` financial FKs `restrictOnDelete()`; `AuditLog` preserved | PostgreSQL `LIKE` case-sensitivity across 9 files; legacy `down()` rollback drops without `dropForeign`/`dropIndex` | Guaranteed 500s in `SafeHavenController`, `AppealModerationController`, `ReportFlagModerationController`; PG 500s on `/admin` & `2026_12_06_000002`; 4 non-prod lazy-load crashes; venue-owner phone update conflict |

---

## 4. Detailed Findings (By Severity)

### CRITICAL Severity

#### CRIT-01: PostgreSQL 15+ Runtime Crash on `/admin` Dashboard (`TIMESTAMPDIFF` & Boolean Comparison)
* **What is wrong:** `app/Http/Controllers/Admin/DashboardController.php:117` runs `COALESCE(SUM(CASE WHEN is_banned = 1 THEN 1 ELSE 0 END), 0)` where `is_banned` is boolean (`SQLSTATE[42883]: operator does not exist: boolean = integer` in PostgreSQL). Lines `150-154` branch only on `$driver === 'sqlite'` and run MySQL-only `AVG(TIMESTAMPDIFF(HOUR, created_at, verified_at))` for all other drivers.
* **Why it matters:** Visiting `GET /admin` as staff crashes with HTTP 500 on PostgreSQL 15+ deployments.
* **Reproduction / Verification:** Inspect `DashboardController.php:117,150-154`; run `GET /admin` against PostgreSQL 15+.
* **Recommended correction:** Use portable SQL: `CASE WHEN is_banned IS TRUE THEN 1 ELSE 0 END` (or parameter-free `is_banned` truthiness / `CAST`), and handle `$driver === 'pgsql'` explicitly with `AVG(EXTRACT(EPOCH FROM (verified_at - created_at)) / 3600.0)`.

#### CRIT-02: Guaranteed HTTP 500 Crash in `SafeHavenController::store` & `update` (Non-Existent Column & Over-Length Fields)
* **What is wrong:** `SafeHaven` uses `protected $guarded = []` (`app/Models/SafeHaven.php:9`). `app/Http/Controllers/Admin/SafeHavenController.php:22-46` validates `'address' => ['required', ...]`, `'type' => ['required', 'string', 'max:30']`, `'source' => ['nullable', 'string', 'max:255']` and passes `$data` straight to `SafeHaven::create($data)` / `$haven->update($data)`. However, `safe_havens` (`2026_10_08_000005:11-20`, `2026_11_22_000001:22-25`) has **no `address` column**, `type` is `varchar(20)`, and `source` is `varchar(30) NOT NULL`.
* **Why it matters:** Administrators cannot create or edit Safe Havens in production; every form submission fails with SQL errors (`no such column: address`).
* **Reproduction / Verification:** Submit `POST /admin/safe-havens` or `PATCH /admin/safe-havens/{haven}` as `safety_admin`/`super_admin`.
* **Recommended correction:** Remove `address` validation or add a nullable `address` column if needed; enforce `max:20` on `type`, `max:30` + default `'manual'` on `source`, and validate `lat`/`lng` bounds explicitly. Add a feature test covering create and update.

#### CRIT-03: Guaranteed HTTP 500 Crash in `AppealModerationController::approve`
* **What is wrong:** `app/Http/Controllers/Admin/AppealModerationController.php:25` calls `$appeal->report->update(['status' => 'verified', 'verified_at' => now(), 'moderated_by' => $request->user()->id])`. `Report` has `$guarded = []`, and `reports` (`2026_10_08_000004:35`) has `verified_by`, **not `moderated_by`**.
* **Why it matters:** Approving any user report appeal crashes with HTTP 500 (`no such column: moderated_by`).
* **Reproduction / Verification:** Inspect `AppealModerationController.php:25`; submit `POST /admin/appeals/{appeal}/approve`.
* **Recommended correction:** Replace `'moderated_by'` with `'verified_by'`, guard `$appeal->report` against null/soft-deleted reports, and add a regression test.

---

### HIGH Severity

#### HIGH-01: Unguarded `VendorDemoSeeder` & Unchecked `@nightlifebd.test` Accounts
* **What is wrong:** Unlike `DemoDataSeeder.php:14-22`, `database/seeders/VendorDemoSeeder.php:15-118` lacks any `app()->environment('production')` or `config('nightlife.demo_enabled')` guard and creates 5 verified accounts (`vendor@nightlifebd.test`, `tandooritea@nightlifebd.test`, `bananivan@nightlifebd.test`, `olddhakachaap@nightlifebd.test`, `customer@nightlifebd.test`) with hardcoded password `'Vendor@2026!'`. `NightlifePreflight.php:42-47` does not check for `@nightlifebd.test` emails.
* **Why it matters:** Running `php artisan db:seed --class=VendorDemoSeeder` in staging/production creates live verified vendor accounts with publicly known credentials without failing preflight.
* **Reproduction / Verification:** Inspect `VendorDemoSeeder.php:15-35` vs `DemoDataSeeder.php:14-22` and `NightlifePreflight.php:42-47`.
* **Recommended correction:** Gate `VendorDemoSeeder::run()` behind `! app()->isProduction() && config('nightlife.demo_enabled')` (or `runningUnitTests()`), and add the 5 demo emails to `NightlifePreflight::$defaultDemoEmails`.

#### HIGH-02: Stored Self-XSS in Vendor Live Map Tooltip (`live-console.blade.php`)
* **What is wrong:** `resources/views/vendor/partials/live-console.blade.php:335` executes `marker.bindTooltip(@json($profile->stall_name), ...)`. Leaflet's `bindTooltip(string)` assigns raw `innerHTML` inside the tooltip container.
* **Why it matters:** A vendor with HTML/JS payloads in `stall_name` executes script inside their `/vendor/live` / `/vendor/profile` console whenever hovering the marker (mitigated only partly by CSP `'unsafe-inline'`, which does not prevent HTML injection).
* **Reproduction / Verification:** Set a vendor `stall_name` containing `<img src=x onerror=alert(1)>` and open `/vendor/live`.
* **Recommended correction:** Construct a `document.createElement('span')` with `.textContent = @json($profile->stall_name)` and pass the DOM element to `marker.bindTooltip(el, ...)`.

#### HIGH-03: `NL.safeUrl` Backslash Protocol-Relative Bypass & Direct URL Rendering Gaps
* **What is wrong:**
  1. `public/js/nl-map.js:663-668`: `NL.safeUrl("/\\evil.com", true)` passes `startsWith('/') && !startsWith('//')`, and `new URL("/\\evil.com", origin)` normalizes `\` to `/` so `parsed.pathname` becomes `"//evil.com"`, returning a protocol-relative external URL.
  2. `resources/views/venues/show.blade.php:96`: checks `str_starts_with($venue->website, 'http')` instead of `SafeUrl::httpUrl($venue->website)`.
  3. `public/js/sos.js:120,123`: builds `sms:`/`tel:` `href` using unsanitized `c.phone` from `localStorage`.
* **Why it matters:** Protocol-relative paths bypass relative-only URL validation and allow external redirects/links where only internal paths were intended.
* **Reproduction / Verification:** Inspect `public/js/nl-map.js:663-668`; evaluate `NL.safeUrl('/\\evil.com', true)` in Node/browser -> `'//evil.com'`.
* **Recommended correction:** Reject backslashes / leading `//` on `parsed.pathname` (`!parsed.pathname.startsWith('//') && !trimmed.includes('\\')`), apply `SafeUrl::httpUrl()` in `venues/show.blade.php:96`, strip non-digits in `sos.js` `sms:`/`tel:`, and add `noopener,noreferrer` to `window.open` / `_blank` links in `sos.js` & `sos/index.blade.php`.

#### HIGH-04: Venue Claim Evidence EXIF Bypass via `.pdf` Filename & Fallback Stripping Gaps
* **What is wrong:** `app/Http/Controllers/VenueClaimController.php:36` gates EXIF sanitization on `$ext !== 'pdf' && str_starts_with(...)` using `$file->getClientOriginalExtension()`. A valid JPEG/PNG named `proof.pdf` passes `'mimes:jpg,jpeg,png,pdf'` (which inspects actual MIME) and skips `$photoService->sanitizeSingleImage()`, storing raw EXIF/GPS metadata on disk. Additionally, `IncidentPhotoService::stripBinaryMetadata()` (`:413-501`) returns unstripped data on truncated PNG/WebP chunks and retains post-EOI trailing JPEG bytes when GD is unavailable/fails.
* **Why it matters:** Claimants' device GPS/metadata can leak in stored claim files; malformed binary uploads bypass pure-PHP chunk stripping if GD fails.
* **Reproduction / Verification:** Inspect `VenueClaimController.php:35-53` and `IncidentPhotoService.php:387-505`; upload a JPEG with EXIF renamed `evidence.pdf` to `/venues/{id}/claim`.
* **Recommended correction:** Inspect server-detected MIME (`$file->getMimeType()` / `finfo`) rather than client filename extension in `VenueClaimController::store()`, and throw `ValidationException` when PNG/WebP chunks are truncated in `stripBinaryMetadata()`.

#### HIGH-05: `/api/heat/inspect` Leaks Uncoarsened Incident/Dark-Spot Distances (`SEC-014` Partial)
* **What is wrong:** `app/Http/Controllers/HeatmapController.php:375-410` calculates `distance_m` in `recent_items` using raw exact `$report->coords()` (`L375`) and exact `DarkSpot` coordinates (`L401`) rather than the coarsened `displayCoords()`.
* **Why it matters:** Querying `/api/heat/inspect` from 3 nearby coordinates yields exact distances (`distance_m`), enabling geometric trilateration of precise victim/reporter locations within the 110m grid.
* **Reproduction / Verification:** Call `GET /api/heat/inspect?lat=...&lng=...` from 3 offset points around a standalone report; inspect `recent_items[*].distance_m`.
* **Recommended correction:** Compute `distance_m` from the coarsened display coordinates (`$display`) rather than exact raw coordinates.

#### HIGH-06: Migration Portability & Rollback Failures on MySQL 8 / PostgreSQL 15+
* **What is wrong:**
  1. `database/migrations/2026_12_06_000002_add_venue_metadata_and_price_tier_columns.php:12-17,51-53,58-63,83-85` uses MySQL-only `DROP CHECK` syntax (`PG` requires `DROP CONSTRAINT`) and fails in `down()` on PostgreSQL with duplicate constraint `chk_venues_price_tier`; `price_tier` is also not restored to non-null/<=3 safely if rows have `NULL`/`4`.
  2. `database/migrations/2026_11_22_000006_add_phase6_trust_moderation.php:44` drops FK column `assigned_to` and indexed `moderator_due_at` without `dropForeign()` / `dropIndex()` (fails on MySQL 8 and SQLite rollbacks).
  3. Multiple Phase 1–4 migrations (`2026_11_22_000001`, `000002`, `000003`, `000005`, `2026_12_06_000002`) drop indexed columns without `dropIndex`/`dropUnique` first (fails SQLite rollbacks), and nullability/shrink rollbacks (`2026_11_19_000001`, `2026_12_01_000005`, `2026_12_07_000001`, `2026_12_07_000003`) fail if NULLs or `>11`-char phones exist.
* **Why it matters:** Rollbacks or schema resets on PostgreSQL/MySQL 8 fail mid-flight.
* **Reproduction / Verification:** Inspect listed migrations; run `migrate` + `migrate:rollback` on PostgreSQL 15+ or MySQL 8.
* **Recommended correction:** Guard `DROP CHECK` vs `DROP CONSTRAINT` by driver in `2026_12_06_000002`, drop FKs/indexes explicitly in `down()`, and document forward-only safety once production holds data.

#### HIGH-07: Non-Production Lazy-Loading Crashes (`Model::preventLazyLoading`) & Soft-Deleted Report Null Crash
* **What is wrong:**
  1. `AuthenticatedSessionController::store:43` (`$user->ownerProfile?->verification_status` without `loadMissing('ownerProfile')`) crashes venue-partner login in staging/local when `preventLazyLoading` is enabled (`AppServiceProvider.php:48`).
  2. `VerifyEmailController::__invoke:19` (`$user->vendorProfile?->verification_status`) crashes vendor email verification in non-production.
  3. `Admin\EventModerationController::verifyCheckIn:186` (`$booking->checkedInByUser?->name` omitted from `->with(['event', 'ticketTier', 'user'])`) crashes scanning an already-checked-in ticket in non-production.
  4. `Admin\VendorModerationController::approve:45` (`$vendor->user`) crashes in non-production.
  5. `Admin\ReportFlagModerationController::resolve:51,59` crashes with null-object error if the flagged report was soft-deleted (`ReportFlag::report()` lacks `->withTrashed()`).
* **Why it matters:** Causes 500 errors in staging/test environments (`APP_ENV != production`) and crashes moderation queues when users delete flagged reports.
* **Reproduction / Verification:** Log in as `venue_partner`, verify email as `vendor`, rescan a checked-in ticket as admin (non-prod), or delete a flagged report then resolve its flag.
* **Recommended correction:** Add `loadMissing()` / eager-loading at all 4 call sites, and use `->withTrashed()` + null check in `ReportFlag::report()` / `ReportFlagModerationController::resolve()`.

---

### MEDIUM Severity

#### MED-01: Case-Sensitive `LIKE` Queries Break Search on PostgreSQL 15+
* **What is wrong:** 9 files (`EventController.php:31-33`, `VendorDirectoryController.php:44,51-53`, `AuditLogController.php:15`, `OwnerManagementController.php:21`, `UserController.php:23`, `VendorModerationController.php:24-26`, `DemoSimulatorController.php:100`, `Venue.php:138`, `NightPlannerService.php:202`) use `LIKE` without `ILIKE` or lowercase normalization.
* **Why it matters:** On PostgreSQL, searching `"dhanmondi"` will not match `"Dhanmondi"`, breaking discovery and admin search.
* **Recommended correction:** Introduce a tiny `Geo::likeOperator()` / `DB::getDriverName() === 'pgsql' ? 'ilike' : 'like'` helper or `LOWER(col) LIKE LOWER(?)`.

#### MED-02: Client Emergency PII Not Cleared on Account Deletion & Cross-Portal Login; Vendor Export/Deletion Blocked
* **What is wrong:**
  1. `ProfileController::destroy:159` redirects without `->with('nl_clear_client_pii', true)`, leaving `nl_emergency`, `nl_sos_*`, and `nl_havens_cache` in browser storage after account deletion. Also line `85` omits `->withTrashed()` when nulling `reports.user_id`, causing FK conflict if a soft-deleted report is referenced by `duplicate_of` (`restrictOnDelete()`).
  2. `layouts/vendor.blade.php` never loads `sos.js` or checks `nl_clear_client_pii`, so cross-portal vendor sign-in after session timeout leaves citizen emergency contacts in `localStorage`.
  3. `EnsureNotVendor` blocks vendors from `/profile`, `/profile/export`, and `DELETE /profile` despite vendor archival code in `ProfileController::destroy:122-133`.
* **Why it matters:** Privacy leakage on shared browsers and inability for street vendors to exercise GDPR export/account deletion.
* **Recommended correction:** Flash `nl_clear_client_pii` in `ProfileController::destroy()`, add `->withTrashed()` at line `85` (plus `lockForUpdate()` when decrementing `booked_count` at lines `99-111`), run `clearClientEmergencyPii()` on vendor layouts/login, and expose export/delete on `/vendor/*` or exempt self-service privacy routes appropriately.

#### MED-03: Venue Owner Phone Validation Conflict & Missing `users.phone` Sync
* **What is wrong:** `ProfileUpdateRequest::rules()` (`:29`) restricts `phone` to `/^01[3-9]\d{8}$/`, rejecting valid international `+880...` numbers allowed by `ProfileController::update:45`, while `:51` excludes `phone` from `$request->user()->fill(...)`. `RegisteredUserController::store:48-52` omits `phone` when creating `User` for `venue_owner`.
* **Why it matters:** Venue partners cannot save international/formatted phone numbers on `/profile` and `users.phone` goes out of sync.
* **Recommended correction:** Align `ProfileUpdateRequest::rules()` when `$this->user()->isVenueOwner()`, keep `users.phone` synced in both registration and profile update.

#### MED-04: Unpublished/Draft Event Disclosure in `RouteController::index` & Race/Precondition Gaps on Secondary Endpoints
* **What is wrong:**
  1. `RouteController::index:27-38` loads any `Event` by `?event_id=` or `?event_slug=` without `->where('status', 'published')`, disclosing draft/cancelled event titles and coordinates to guests.
  2. `Admin\VendorModerationController::approveBooth`/`rejectBooth:117-149` lack `DB::transaction`/`lockForUpdate()` when checking `$booth->status === 'paid'`.
  3. `Vendor\EventBoothController::apply:51,63` omits `$lockedEvent->ends_at` past-event check, `pass:197-209` renders a QR pass for unpaid approved paid booths, and `pay:123-191` permits repeat calls while `payment_status === 'pending'`.
  4. `VendorDirectoryController::claimDeal`/`storeReview` and `VenueController::toggleFavorite` lack `UniqueConstraintViolationException` catch on concurrent requests; `VendorPickupController::store` validates live/stock status outside transaction; `VenueClaimController` fails with 500 if user already has an `'approved'` claim; `ReportAppealController` lacks `status === 'rejected'` check/rate limit.
* **Recommended correction:** Enforce `status === 'published'` in `RouteController`, lock rows cleanly in moderation/pickup/booth paths, and handle duplicate unique constraints gracefully.

#### MED-05: Missing Route Throttling, `verified` Middleware, & `AiTaskService` Shared Budget Exhaustion
* **What is wrong:** Unthrottled routes include `POST /webhooks/telegram`, `POST /legal/takedown`, `POST /register`, `POST /vendor/register`, `POST /partner/venues/{venue}/coach` (`VenueCoachService::tips(force: true)` can drain the shared `150/day` Gemini budget), `POST /admin/reports/{report}/analyze`, `POST /admin/evidence-assistant`, `GET /api/emergency-data`, and `GET /reports/photos/{photo}`. Missing `verified` middleware on `claim`, `reviews`, `deals/claim`, `dark-spots`, and `events/{event}/book`.
* **Recommended correction:** Add route `throttle` middleware on registration, webhook, media/API, and AI endpoints, scope AI budgets per user/venue where appropriate, and require `verified` consistently on UGC/booking mutations.

#### MED-06: Security Headers HSTS in Staging & CSP Inline Permissiveness
* **What is wrong:** `SecurityHeaders.php:18` sends `Strict-Transport-Security` whenever `app()->environment('production')` regardless of `$request->isSecure()`; `:47-48` retains `'unsafe-inline' 'unsafe-eval'` because of 24 inline `onclick=`/`onsubmit=` attributes and 34+ inline `<script>` blocks across views.
* **Why it matters:** HSTS breaks temporary non-TLS testing if `APP_ENV=production`; `'unsafe-inline'` weakens XSS defense-in-depth.
* **Recommended correction:** Emit HSTS strictly on `$request->isSecure()` (once trusted proxies work), and plan Vite extraction + nonce-based CSP post-launch.

---

### LOW Severity

#### LOW-01: PublicCatalogCache Selective Invalidation, `forgetHeatmap()` Non-Atomic Bump, & Minor Defenses
* `PublicCatalogCache::forgetAll()`/`forgetVenues()` only clear `ROUTE_DROPDOWN_VENUES_KEY.':100'`, `forgetHeatmap()` uses non-atomic `get`+`put(..., addDay())`, and `SafeHaven`/`NewsIncident` syncs do not bump heatmap cache (`AppServiceProvider:98-100`, `LiveNewsIncidentService:160-188`).
* `PaymentStateService::confirmPayment()` (tickets) omits the explicit `app()->isProduction() && MOCK-` rejection present on booths; `verifyCheckIn()` omits `'processing'`/`'failed'` in `payment_status` array (blocked downstream by `status === 'confirmed'`).

#### LOW-02: Remaining Localization Strings, QR Quiet Zone, & Vendor Archive Link
* Hardcoded English strings remain in `events/pass.blade.php:37,171`, `trips/pin.blade.php:7,11`, `offline.blade.php:23-24`, `how-it-works.blade.php:20`, and 5 Blade views still use `'{{ __(...) }}'` inside JS (`scanner`, `fakecall`, `route/index`, `events/show`, `planner/index`).
* `SimpleQrSvg.php:80` uses `quiet = 3` (ISO/IEC 18004 specifies 4 modules; UI container padding compensates visually) and `:108-110` silently truncates payloads `> 192` bytes.
* Customer pickup history links (`vendors/pickups.blade.php:47`) 404 once a `VendorProfile` is soft-deleted.
* `LiveDataSyncController` / `RunLiveDataSyncJob` logs `admin.live_data_sync` on retries before throwing on `$exitCode !== 0`, and `ShouldBeUniqueUntilProcessing` allows overlapping execution if admin retries while a job is already running.

---

## 5. Verification Outputs & Audit Results (Non-Destructive)

| Command | Exit Code | Observed Result |
| :--- | :--- | :--- |
| `php artisan test` | `0` | **`Tests: 443 passed (3009 assertions)`** in `68.69s` (SQLite) |
| `composer lint` (`vendor/bin/pint --test`) | `0` | `{"tool":"pint","result":"passed"}` |
| `npm run build` (`vite build`) | `0` | `vite v7.3.7 ... 59 modules transformed ... built in 4.60s` |
| `composer audit` | `0` | `No security vulnerability advisories found.` (`laravel/framework v12.75.0`, Symfony `v7.4.24/v7.4.25`, `spatie/laravel-permission 6.25.0`, PHP `8.2.12`) |
| `npm audit` | `0` | `found 0 vulnerabilities` (`vite 7.3.7`, `tailwindcss 3.4.19`, `alpinejs 3.17.4`, `axios 1.20.0`, `concurrently 9.2.5`) |
| `php artisan route:list --except-vendor` | `0` | `Showing [202] routes` |
| `php artisan nightlife:preflight` | `0` | Exited `0` with expected local-dev warnings (`APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, default demo accounts exist, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat missing, Gemini live test failed) |

---

## 6. Database Portability Risks (SQLite vs MySQL 8 Strict vs PostgreSQL 15+)

> **Note:** All automated tests ran on **SQLite**. SQLite passes do **not** validate runtime DDL or query execution on MySQL 8 strict mode or PostgreSQL 15+.

1. **PostgreSQL 15+ Incompatibilities:**
   * `is_banned = 1` in `Admin\DashboardController.php:117` (`boolean = integer` fails).
   * `TIMESTAMPDIFF(HOUR, ...)` in `Admin\DashboardController.php:150-154` (MySQL-only function).
   * `ALTER TABLE venues DROP CHECK` in `2026_12_06_000002` (invalid PostgreSQL syntax; duplicate constraint failure in `down()`).
   * Case-sensitive `LIKE` in 9 files (vs case-insensitive SQLite/MySQL).
   * `Vendor\DashboardController.php:29` (`is_available = ?` bound as `'1'`) relies on implicit PDO literal cast.
2. **MySQL 8 Strict Mode & Migration Rollback Risks:**
   * `2026_11_22_000006` `down()` drops FK/indexed columns without dropping constraints first.
   * `2026_12_06_000003` uses `timestamp` (2038 limit) on `vendor_deals.{starts_at,ends_at}`.
   * `2026_12_06_000001` `string('source_url', 512)->unique()` requires InnoDB large index keys (`>= 2048` bytes on `utf8mb4`).
   * Strict-mode rollbacks shrinking `users.phone` (`2026_12_07_000001`) or making columns `NOT NULL` fail if anonymized/longer production data exists.
3. **SQLite Concurrency Risk:** `config/database.php:44` uses `transaction_mode => 'DEFERRED'`, risking `SQLITE_BUSY` under concurrent write locks (not suitable for multi-worker production).

---

## 7. Hosting-Neutral Production Configuration Requirements

Because hosting is undecided, any production environment (container, PaaS, VPS, or managed VM) must enforce:
1. **Environment & Secrets:** `APP_ENV=production`, `APP_DEBUG=false`, fresh high-entropy `APP_KEY`, `NIGHTLIFE_DEMO_ENABLED=false`, `NIGHTLIFE_PAYMENTS_DRIVER=none`, strong unique `ADMIN_EMAIL` / `ADMIN_PASSWORD`, and zero seeded `@test.com` / `@nightlifebd.test` demo accounts.
2. **HTTPS, Cookies & Proxies:** TLS termination at load balancer/web server, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `SESSION_SAME_SITE=lax`, explicit CIDR/IP list in `TRUSTED_PROXIES` (never `*`), and `CORS_ALLOWED_ORIGINS` set to canonical `https://` origin(s).
3. **Database & Extensions:** MySQL 8+ (strict mode) or PostgreSQL 15+ (once PG blockers above are fixed), automated daily backups + point-in-time recovery, and PHP `>= 8.2` with `pdo_mysql`/`pdo_pgsql`, `gd`, `exif`, `fileinfo`, `mbstring`, `openssl`, `curl`, `bcmath`, `zip`, `json`, and `redis` (if using Redis). Note: local Windows PHP CLI lacked `redis` extension.
4. **Workers, Scheduler & Cache:** Dedicated Redis (or managed DB) for `CACHE_STORE` and `QUEUE_CONNECTION` with `NIGHTLIFE_USE_QUEUE=true`, persistent process supervisor running `php artisan queue:work --tries=3`, cron running `* * * * * php artisan schedule:run` (updating `nightlife:scheduler-heartbeat`), and `MAIL_MAILER=smtp`/`ses`/`resend` (`NIGHTLIFE_REQUIRE_REAL_MAIL=true`).
5. **Storage & Upload Limits:** Writable `storage/` and `bootstrap/cache/`, `php artisan storage:link` for `public/`, private persistence for `storage/app/private/incident_photos` (`report_photos` disk), `upload_max_filesize >= 10M`, `post_max_size >= 25M`, `memory_limit >= 256M`.

---

## 8. Remaining Manual & Staging Validation Checklist

1. Execute full `php artisan migrate` and `migrate:rollback` test pass against live **MySQL 8 strict** and **PostgreSQL 15+** databases after fixing `2026_12_06_000002` and `Admin\DashboardController`.
2. Run **Chromium / Playwright E2E** verification against an HTTPS production-config staging stack (`queue:work` + `schedule:run` active, `APP_DEBUG=false`, `NIGHTLIFE_DEMO_ENABLED=false`, `SESSION_SECURE_COOKIE=true`), including Service Worker (`nl-v9`) cache inspection and real camera-phone scan of `events/pass` & `vendor/counter-kit` SVGs.
3. Verify external API keys (`GEMINI_API_KEY`, `ORS_API_KEY`, `TELEGRAM_BOT_TOKEN`, `TURNSTILE_*`, SMTP) in staging and confirm `php artisan nightlife:preflight` exits `0` with **zero warnings and zero failures**.
4. Verify multi-worker concurrency (`EventBookingController`, `EventBoothController`, `RunLiveDataSyncJob`) and log redaction under real load.

---

## 9. Recommended Remediation Order

1. **Immediate (App Crashes & Seeder Safety):** Fix `SafeHavenController`, `AppealModerationController`, `ReportFlagModerationController`, the 4 lazy-loading sites, and guard `VendorDemoSeeder` + update `NightlifePreflight`.
2. **High Security & Privacy:** Fix `LiveConsole` tooltip DOM XSS (`live-console.blade.php:335`), `NL.safeUrl` backslash check, `VenueClaimController` MIME-based EXIF check + `stripBinaryMetadata` strict chunk failure, `HeatmapController::inspect` coarsened `distance_m`, and `ProfileController::destroy` (`withTrashed()`, `nl_clear_client_pii`, `lockForUpdate()`), plus cross-portal cleanup.
3. **Database Portability (Mandatory if PostgreSQL/MySQL Rollback Needed):** Fix `Admin\DashboardController` `is_banned` / `TIMESTAMPDIFF`, `2026_12_06_000002` `DROP CONSTRAINT`/duplicate check, `LIKE`/`ILIKE` queries, and `down()` foreign/index drops.
4. **Defense-in-Depth & Hygiene:** Fix `RouteController` draft event filter, `ProfileUpdateRequest` venue-owner phone validation/sync, secondary race/throttle/`verified` gaps, HSTS `$request->isSecure()` gating, and remaining `lang/bn` HTML/JS strings.

---

**FINAL VERDICT: NOT PRODUCTION READY — REMEDIATION REQUIRED**
