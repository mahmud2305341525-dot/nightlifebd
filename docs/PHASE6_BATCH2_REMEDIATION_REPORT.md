# NightLifeBD — Phase 6, Batch 2 Security and Privacy Remediation Report

**Date:** December 7, 2026  
**Scope:** Remediation of Phase 6 Batch 2 security, privacy, media-handling, financial history retention, and Service Worker caching issues (`SEC-NEW-02`, `SEC-007`, `SEC-014`, `SEC-016`, `DEP-06`, `PERF-03`, `SEC-017`, `DBI-01`, `SEC-008`)  
**Batch 1 Verification:** Confirmed all Batch 1 fixes and migrations (`2026_12_07_000001`, `2026_12_07_000002`, `PHASE6_BATCH1_REMEDIATION_REPORT.md`, `Phase6Batch1RemediationTest`) present and intact prior to Batch 2 edits.  
**Batch Boundary:** Strictly Batch 2 only (Batch 3 items and live merchant PSP integration remain untouched).  
**Completion Status:** **Complete**

---

## 1. Findings Addressed & Security Reasoning

### 1.1 `SEC-NEW-02` / `SEC-007` — DOM XSS and Unsafe URL Handling
* **Security Reasoning:** Inline event attributes (`onclick="sendWhatsAppSOS('{{ $c->phone }}', '{{ $c->name }}')"`, `onclick="NL.focusStep(...)"`, `onclick="highlightRoute(...)"`) evaluate decoded HTML attribute entities inside JavaScript execution context, permitting JS breakout even when Blade escapes HTML. Similarly, building popups or lists via `innerHTML` with unvalidated data and rendering unverified `source_url` / `href` attributes risks `javascript:` / `data:` execution and DOM XSS.
* **Implemented Fix:**
  * Created `App\Support\SafeUrl` (`httpUrl()` allowing strictly `http`/`https`; `phoneDigits()` sanitizing `tel:`/`sms:` URIs).
  * Added `NL.safeUrl(url, allowRelative)` in `public/js/nl-map.js` validating protocol (`http:` / `https:`) and converted `NL.renderCorridorHavens()`, `NL.focusStep()`, and `NL.renderRoutes()` popup labels to DOM nodes (`document.createElement` + `textContent` / `NL.popupText()`).
  * Replaced inline JS `onclick` / `onchange` handlers and `innerHTML` sinks with `data-*` attributes, `addEventListener`, `NL.safeUrl()`, and pure DOM `textContent` builders across `resources/views/sos/index.blade.php`, `resources/views/route/index.blade.php`, `resources/views/events/show.blade.php`, `resources/views/trips/track.blade.php`, `resources/views/near-me.blade.php`, `resources/views/heatmap/index.blade.php`, and `resources/views/vendor/partials/live-console.blade.php`.
  * Enforced `SafeUrl::httpUrl()` on external source links in `resources/views/venues/show.blade.php` and `resources/views/dashboard.blade.php`.
* **Files Changed:** `app/Support/SafeUrl.php` *(new)*, `public/js/nl-map.js`, `resources/views/sos/index.blade.php`, `resources/views/route/index.blade.php`, `resources/views/events/show.blade.php`, `resources/views/trips/track.blade.php`, `resources/views/near-me.blade.php`, `resources/views/heatmap/index.blade.php`, `resources/views/vendor/partials/live-console.blade.php`, `resources/views/venues/show.blade.php`, `resources/views/dashboard.blade.php`.

### 1.2 `SEC-014` — Public Heatmap Coordinate Privacy
* **Security Reasoning:** Public endpoints `GET /api/heat` and `GET /api/heat/inspect` called `$report->coords()` directly and returned 5-decimal (~1.1 m) report and dark-spot coordinates, enabling street-level pinpointing of recent (< 48h) victim/reporter locations while `Report::displayCoords()` sat unused.
* **Implemented Fix:**
  * Updated `Report::displayCoords()` in `app/Models/Report.php` to always coarsen standalone non-venue reports to 3 decimal places (~110 m privacy grid) regardless of report age, while rounding venue-linked reports to 4 decimals (~11 m) and keeping exact coordinates available via `Report::coords()` strictly for internal scoring, routing, and authorized moderation.
  * Updated `HeatmapController::data()` and `HeatmapController::inspect()` to compute internal distances/scoring from `coords()` and emit only `$report->displayCoords()` and 3-decimal coarsened `DarkSpot` coordinates publicly.
  * Namespaced public cache keys cleanly with `:public:` and enforced `Cache-Control: public, max-age=30` across `data()`, `inspect()`, and `feed()`, strictly separate from `private, no-store` user endpoints.
* **Files Changed:** `app/Models/Report.php`, `app/Http/Controllers/HeatmapController.php`.

### 1.3 `SEC-016` / `DEP-06` / `PERF-03` — Secure Image Processing & EXIF Removal
* **Security Reasoning:** `IncidentPhotoService::processAndStore()` previously called `advisoryCheck($file)` *before* GD re-encoding or EXIF stripping, leaking raw GPS/device EXIF metadata to Gemini; `MAX_DIMENSION = 6000` allowed ~144 MB raw GD allocations per frame; PNG/WebP fell back unstripped if GD failed; `Vendor\ProfileController::updateProfile()` deleted existing Bangla QR files *before* verifying `store()` succeeded; and `VenueClaimController::store()` stored raw image evidence unstripped.
* **Implemented Fix:**
  * Hardened `IncidentPhotoService`: reduced `MAX_DIMENSION` to `4096`, added `MAX_PIXELS = 12_500_000` (12.5 MP ceiling) and `memoryLimitBytes()` pre-decode headroom checks against decompression bombs, added pure-PHP `stripPngMetadata()` (`eXIf`, `tEXt`, `iTXt`, `zTXt`, `tIME`) and `stripWebpMetadata()` (`EXIF`, `XMP `, `ICCP`) alongside `stripJpegExif()`, and refactored `processAndStore()` + `advisoryCheck()` to sanitize & re-encode via `prepareSanitizedImages()` **prior** to calling `advisoryCheckBytes()` (Gemini) or storing files atomically (cleaning up partial writes on any failure).
  * Exposed reusable `sanitizeSingleImage()` and updated `Vendor\ProfileController::updateProfile()` (`bangla_qr_image`) and `VenueClaimController::store()` (image evidence) to validate, strip EXIF, write new opaque files first, run DB updates inside `DB::transaction`, delete new files if DB fails, and delete old files *only after* successful replacement and commit.
* **Files Changed:** `app/Services/IncidentPhotoService.php`, `app/Http/Controllers/Vendor/ProfileController.php`, `app/Http/Controllers/VenueClaimController.php`.

### 1.4 `SEC-017` / `DBI-01` — Preserve Financial & Audit History
* **Security Reasoning:** `events.organizer_id`, `vendor_profiles.user_id`, `vendor_pickup_orders.user_id`, `event_bookings.{event_id,ticket_tier_id}`, `event_ticket_tiers.event_id`, `payment_events.event_booking_id`, `event_vendor_booths.{event_id,vendor_profile_id}`, and `vendor_pickup_orders.vendor_profile_id` used `cascadeOnDelete()`. Deleting an organizer, vendor, or event silently destroyed financial bookings, payment event ledgers, booth settlements, and pickup audit history.
* **Implemented Fix:**
  * Created reversible migration `database/migrations/2026_12_07_000003_preserve_financial_and_audit_history.php` converting user-ownership FKs (`events.organizer_id`, `vendor_profiles.user_id`, `vendor_pickup_orders.user_id`) to `nullable()->nullOnDelete()`, converting transactional child FKs (`event_ticket_tiers.event_id`, `event_bookings.{event_id,ticket_tier_id}`, `payment_events.event_booking_id`, `event_vendor_booths.{event_id,vendor_profile_id}`, `vendor_pickup_orders.vendor_profile_id`) to `restrictOnDelete()`, and adding `SoftDeletes` (`deleted_at`) to `vendor_profiles`.
  * Updated `VendorProfile` (`SoftDeletes`), `EventBooking::event()`, `EventVendorBooth::{event,vendorProfile}()`, and `VendorPickupOrder::vendorProfile()` (`->withTrashed()`) plus null-safe organizer rendering in `resources/views/events/show.blade.php`.
  * Updated `ProfileController::destroy()` to disassociate organized events (`organizer_id = null`), disassociate customer pickup orders (`user_id = null`), and archive any linked `VendorProfile` via soft-delete before removing `$user`, recording counts in `AuditLog`.
* **Files Changed:** `database/migrations/2026_12_07_000003_preserve_financial_and_audit_history.php` *(new)*, `app/Models/VendorProfile.php`, `app/Models/EventBooking.php`, `app/Models/EventVendorBooth.php`, `app/Models/VendorPickupOrder.php`, `app/Http/Controllers/ProfileController.php`, `resources/views/events/show.blade.php`.

### 1.5 `SEC-008` — Emergency PII & Service-Worker Caching
* **Security Reasoning:** `public/sw.js` (`nl-v8`) previously cached `/api/emergency-data` (ignoring `Cache-Control: private, no-store`) and authenticated `/sos` HTML inside shared Service Worker Cache Storage, while `localStorage` (`nl_emergency`, `nl_havens_cache`, etc.) and SW caches were not cleared on logout or user switch.
* **Implemented Fix:**
  * Bumped Service Worker cache version to `nl-v9` (purging `nl-v8` on activation), excluded `/api/emergency-data`, `/sos`, and `/api/*` from interception/caching, enforced `!no-store && !private` header checks before caching static assets, and added `CLEAR_USER_CACHE` message handling.
  * Updated `SafetyController::sosPage()` to emit `Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0` (`Pragma: no-cache`, `Expires: 0`) and included `user_id` in `emergencyData()` & `resources/views/partials/sos.blade.php`.
  * Updated `public/js/sos.js` (`clearClientEmergencyStorage()`, account-switch `user_id` mismatch auto-purge), `AuthenticatedSessionController::destroy()`, `VendorAuthController::logout()`, and layouts (`app.blade.php`, `guest.blade.php`, `vendor.blade.php`, `vendor-guest.blade.php`, `navigation.blade.php`) to purge emergency `localStorage` keys and trigger `CLEAR_USER_CACHE` on logout and post-logout redirect.
* **Files Changed:** `public/sw.js`, `public/js/sos.js`, `app/Http/Controllers/SafetyController.php`, `app/Http/Controllers/Auth/AuthenticatedSessionController.php`, `app/Http/Controllers/Vendor/VendorAuthController.php`, `resources/views/partials/sos.blade.php`, `resources/views/layouts/navigation.blade.php`, `resources/views/layouts/app.blade.php`, `resources/views/layouts/guest.blade.php`, `resources/views/layouts/vendor.blade.php`, `resources/views/layouts/vendor-guest.blade.php`.

---

## 2. Tests Added & Verification Results

### 2.1 Regression Tests Added (`tests/Feature/Phase6Batch2RemediationTest.php`)
All **7 tests** passed cleanly:
1. `test_sec_new_02_and_sec007_safe_url_helper_and_xss_elimination_across_views` — verifies `SafeUrl::httpUrl()` / `phoneDigits()`, HTML escaping & absence of inline `onclick` handlers on `/sos`, `/route`, and neutralization of `javascript:` links on `/venues/{id}` & `/dashboard`.
2. `test_sec014_public_heatmap_and_inspect_coarsen_report_coords_and_isolate_public_cache` — verifies `< 48h` standalone reports and `DarkSpot` entries return 3-decimal coarsened coordinates on `/api/heat` and `/api/heat/inspect` with public cache headers while preserving exact `Report::coords()` internally.
3. `test_sec016_dep06_perf03_exif_stripped_before_ai_bombs_blocked_and_vendor_qr_preserved_on_failure` — verifies JPEG `APP1` GPS EXIF payload is stripped **before** reaching `GeminiService::visionJson()`, verifies pure-PHP PNG chunk stripping fallback (`eXIf`/`tEXt`), and asserts `5000x5000` decompression bombs throw `ValidationException`.
4. `test_sec016_vendor_qr_replacement_strips_exif_and_preserves_old_qr_if_storage_fails` — mocks `Storage` write failure proving existing Bangla QR path is preserved intact, and verifies successful uploads strip EXIF and clean up prior files post-commit.
5. `test_sec016_venue_claim_evidence_image_strips_exif_before_private_storage` — verifies uploaded image evidence on venue claims strips JPEG EXIF before saving to private `local` disk.
6. `test_sec017_and_dbi01_organizer_vendor_and_customer_deletions_preserve_financial_and_audit_history` — verifies SQL `restrictOnDelete()` blocks hard-deleting events/vendor profiles with active financial rows (`QueryException`), and verifies organizer, customer, and archived vendor deletions preserve `Event`, `EventTicketTier`, `EventBooking`, `PaymentEvent`, `EventVendorBooth`, `VendorBoothPaymentEvent`, `VendorPickupOrder`, and `/events/{slug}` rendering.
7. `test_sec008_service_worker_excludes_emergency_pii_and_logout_triggers_client_cleanup` — verifies `public/sw.js` (`nl-v9`) excludes `/api/emergency-data`, `/sos`, and `/api/*`, verifies `private, no-store` headers on `/sos` & `/api/emergency-data`, and verifies logout triggers client PII cleanup.

### 2.2 Full Verification Commands & Observed Results

| Check | Outcome | Observed Output |
| :--- | :--- | :--- |
| Targeted Batch 1 + 2 & Security Suites (`Phase6Batch2RemediationTest`, `Phase6Batch1RemediationTest`, `HeatmapCommandMapTest`, `ReportPhotoSecurityTest`, `Phase3PrivacyAndRetentionTest`, `VendorPickupAndMrtTest`, `Stage2HardeningAndReliabilityTest`, `Stage2PerformanceTest`, `Stage4ProductionSecurityTest`) | **PASS** | `82 passed (789 assertions)` prior to final Pint/syntax cleanup |
| **Full Suite (`php artisan test`)** *(after all code/syntax fixes)* | **PASS** | **`Tests: 434 passed (2880 assertions)`** in `79.74s` |
| **Code Style (`composer lint` / `pint --test`)** | **PASS** | `{"tool":"pint","result":"passed"}` |
| **Frontend Build (`npm run build`)** | **PASS** | `vite v7.3.7 ... ✓ 59 modules transformed ... ✓ built in 2.96s` (`public/build/manifest.json`, `app-DcL_1EzL.css`, `app-BbPhR968.js`) |
| **Migration & Rollback Safety (`migrate` -> `rollback --step=1` -> `migrate`)** | **PASS (SQLite)** | `2026_12_07_000003_preserve_financial_and_audit_history` applied cleanly (`257.77ms`), rolled back cleanly (`246.83ms`), and re-applied cleanly (`247.28ms`; `[16] Ran`) |
| **Routes (`php artisan route:list --except-vendor`)** | **PASS** | `Showing [202] routes` |
| **Preflight (`php artisan nightlife:preflight`)** | **PASS (Dev Warnings)** | Exited `0` (expected local dev warnings: `APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, demo accounts, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat missing, Gemini offline in sandbox) |

---

## 3. Remaining Unresolved Risks (Deferred to Batch 3 / Deployment)

*(Intentionally excluded from Batch 2 per phase plan):*
1. **Unpatched Framework/NPM Advisories (`SEC-015`):** `composer audit` (24 advisories across `laravel/framework v12.69.3` & Symfony) and `npm audit` (4 advisories) remain pending upgrade in Batch 3.
2. **Synchronous AI Calls Inside DB Locks & Blocking Admin Sync (`PERF-02`):** Long DB transactions around report submission and inline HTTP fetches during admin sync remain deferred to Batch 3.
3. **Deployment & Cron Hardening (`DEP-04`, `DEP-05`, `DEP-07`):** Scheduled `withoutOverlapping()` short TTLs, `HealthController` ORS base URL fix, missing `config/cors.php`, global security/CSP headers, HTTPS cookie enforcement, and cleanup of `RUN_APP.bat` / root `nightlifebd` file remain deferred to Batch 3.
4. **Localization & Minor UI Gaps (`LOC-01`, `LOC-02`, `FUNC-01`):** Remaining `lang/bn.json` translations, `lang/bn/*.php` validation packs, dashboard `catIcon` keys, and scannable ISO QR canvas on `events/pass.blade.php`.
5. **No Live Merchant Payment Provider Integrated:** Paid ticket checkouts and paid vendor booth settlements remain hard-disabled (`NonePaymentGateway`) until a live PSP is integrated.

---

## 4. Manual & Staging Checks Still Required

> **Important:** Automated tests and migrations in this environment ran on **SQLite**. SQLite test results do **not** establish runtime compatibility with MySQL 8 or PostgreSQL 15+.

Before promoting Batch 1 + Batch 2 to production, perform the following manual staging checks against **MySQL 8+ (strict mode)** and **PostgreSQL 15+** infrastructure:
1. **Database DDL & Constraint Verification on MySQL / PostgreSQL:** Run `php artisan migrate` and `php artisan migrate:rollback --step=3` on live staging databases to confirm all `dropForeign()` / `change()` / `nullOnDelete()` / `restrictOnDelete()` statements on `events`, `event_bookings`, `event_ticket_tiers`, `payment_events`, `vendor_profiles`, `event_vendor_booths`, and `vendor_pickup_orders` execute cleanly with real constraints enforced.
2. **Service Worker (`nl-v9`) Browser E2E Verification:** In Chromium/Chrome DevTools on HTTPS staging, visit `/sos` while authenticated, inspect Cache Storage (confirming zero entries for `/sos` or `/api/emergency-data`), sign out via `/logout`, and confirm `localStorage` keys (`nl_emergency`, `nl_sos_last`, `nl_sos_queue`, `nl_havens_cache`) are cleared and `nl-v8` caches are purged.
3. **EXIF & GD / Memory Check on Staging PHP-FPM:** Verify `php -m` includes `gd`, `exif`, `fileinfo`, and `redis`, with `memory_limit >= 256M`, and upload real camera JPEGs/WebPs to `/reports/create` and `/vendor/profile` verifying EXIF removal without OOM.
4. **Redis Queue, Scheduler Cron, TLS & Security Headers:** Confirm Supervisor `queue:work`, active cron `* * * * * php artisan schedule:run`, `APP_ENV=production`, `APP_DEBUG=false`, `NIGHTLIFE_DEMO_ENABLED=false`, and `SESSION_SECURE_COOKIE=true`.
