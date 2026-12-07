# NightLifeBD — Phase 8, Batch 2: Privacy, Media Sanitization, and Account Deletion Report

**Date:** December 7, 2026  
**Scope:** Phase 8, Batch 2 only (`HIGH-04` image sanitization & metadata removal, `HIGH-05` public heatmap precision & privacy, `HIGH-06` account deletion, GDPR export, anonymization, phone validation/sync, client PII purge, and vendor privacy portal)  
**Source of Truth:** `docs/PHASE7_INDEPENDENT_PRODUCTION_AUDIT.md`, `docs/PHASE8_BATCH1_REMEDIATION_REPORT.md`, `docs/PHASE6_BATCH2_REMEDIATION_REPORT.md`  
**Payment Boundary Preserved:** `NIGHTLIFE_PAYMENTS_DRIVER=none` (zero paid transactions introduced)

---

## 1. Recoverable Checkpoint & Repository Hygiene

* Inspected pre-edit git state preserving all Batch 1 and Phase 6 working-tree changes and saved a recoverable pre-Batch-2 diff snapshot (`pre_phase8_batch2.patch`) in the external scratch directory before editing Batch 2 files.
* Made zero edits to `.env`, active SQLite database files, user uploads, or Composer/npm package lockfiles.
* Preserved `EnsureNotVendor` (`not_vendor`) isolation on consumer routes and added vendor self-service privacy/export/deletion endpoints strictly inside the `/vendor/*` route group.

---

## 2. Findings Addressed, Root Causes, & Exact Implementations

### 2.1 `HIGH-04` — Image Sanitization, Content Inspection, & Metadata Removal
* **Root Cause:**
  * `VenueClaimController::store()` relied on attacker-controlled client file extensions (`$ext !== 'pdf'`), allowing EXIF-laden JPEG/PNG files renamed with `.pdf` to skip image sanitization and land unstripped in private storage, while also lacking duplicate active claim checks before writing files.
  * `IncidentPhotoService::sanitizeSingleImage()` could silently fall back if `imagecreatefromstring()` returned `false` or misalign non-WebP extension output; `stripBinaryMetadata()` returned unstripped bytes on malformed/truncated PNG/WebP chunks and retained post-EOI trailing JPEG payloads.
* **Exact Implementation:**
  * Updated `app/Services/IncidentPhotoService.php`:
    * Added `IncidentPhotoService::detectMime(UploadedFile)` (`finfo` content inspection) and enforced `ValidationException` whenever GD `imagecreatefromstring()` returns `false`, aligning non-WebP fallback extensions to `jpg`/`image/jpeg`.
    * Hardened `stripPngMetadata()` (validates signature, chunk bounds, and `IHDR`/`IEND`; strips `eXIf`, `tEXt`, `iTXt`, `zTXt`, `tIME`, `iCCP`; throws `ValidationException` on malformed/truncated PNG streams).
    * Hardened `stripWebpMetadata()` (rejects truncated/corrupt streams with `ValidationException`; strips `EXIF`, `XMP `, `ICCP` chunks and clears `VP8X` `0x2C` metadata flags).
    * Hardened `stripJpegExif()` (rejects invalid SOI/non-`0xFF` markers and truncated SOS entropy streams; scans SOS stream to genuine `\xFF\xD9` EOI and discards all post-EOI trailing bytes; strips `APP1`–`APP15` and `COM` markers while cleanly breaking before truncated pre-SOS segment headers).
  * Updated `app/Http/Controllers/VenueClaimController.php`:
    * Rejects duplicate `'pending'` / `'approved'` venue claims prior to storing evidence files.
    * Uses `IncidentPhotoService::detectMime($file)` (`finfo`) rather than client filename extension: rejects `application/pdf` files carrying image filename extensions (`.jpg`, `.jpeg`, `.png`, `.webp`, `.gif`, `.svg`), requires `%PDF-` magic header for legitimate PDFs, routes all detected JPEG/PNG/WebP uploads (even if named `.pdf`) through `$photoService->sanitizeSingleImage($file, 1920)` to strip EXIF/metadata and store under a sanitized extension, and cleans up temporary stored evidence on failure.
  * Audited all image upload handlers across `app/` confirming `IncidentPhotoService` is the sole image processor (`ReportController::store`, `Vendor\ProfileController::updateProfile`, `VenueClaimController::store`).
  * Updated the stale empty fake PDF fixture (`UploadedFile::fake()->create('evidence.pdf', ...)`) in `tests/Feature/Phase1RealDataPipelineTest.php` to valid `%PDF-1.4` bytes matching strict server content inspection.

### 2.2 `HIGH-05` — Public Heatmap Precision & Inspect Privacy
* **Root Cause:** `HeatmapController::inspect()` calculated `distance_m` and search-radius inclusion in `recent_items` using exact uncoarsened report and `DarkSpot` coordinates, enabling geometric trilateration of precise reporter/incident coordinates within the coarsened public grid.
* **Exact Implementation:**
  * Updated `app/Http/Controllers/HeatmapController.php` inside `inspect()` so distance (`distance_m`) and radius inclusion for both reports and dark spots are calculated strictly from the coarsened display coordinates (`$report->displayCoords()` and `round($d->lat, 3)` / `round($d->lng, 3)`), keeping public cache keys (`:public:`) isolated from exact coordinate leakage.

### 2.3 `HIGH-06` (Phase 7 `MED-02` / `MED-03`) — Account Deletion, GDPR Export, Anonymization, Phone Sync, & Vendor Privacy
* **Root Cause:**
  * `ProfileController::destroy()` omitted `->withTrashed()` when anonymizing user reports (causing FK conflicts on soft-deleted reports referenced via `duplicate_of`), lacked `lockForUpdate()` when decrementing `EventTicketTier::booked_count`, did not remove database session rows or private `VenueClaim` evidence files, and omitted `->with('nl_clear_client_pii', true)` on redirect.
  * `layouts/vendor.blade.php` lacked `clearClientEmergencyPii()` cleanup on cross-portal login/session handoff, and approved/pending vendors were blocked by `EnsureNotVendor` from exercising GDPR export and account deletion.
  * `ProfileUpdateRequest::rules()` forced `^01[3-9]\d{8}$` even on venue partners (`+880...`), `ProfileController::update()` did not sync `users.phone` <-> `venue_owner_profiles.phone`, and `RegisteredUserController::store()` omitted `users.phone` for venue-owner registration.
* **Exact Implementation:**
  * Created `app/Services/AccountDeletionService.php`:
    * Runs atomically inside `DB::transaction(..., 3)` with `User::lockForUpdate()`, making repeat calls idempotent (`user.account_deleted` `AuditLog` written once).
    * Anonymizes `Report::withTrashed()` (`user_id => null`, `is_anonymous => true`).
    * Collects claimant `VenueClaim` `evidence_path` files for post-commit removal on `local` disk, deletes transient safety/alert records and `DB::table('sessions')->where('user_id', $userId)->delete()`.
    * Locks `EventBooking` and `EventTicketTier` rows (`lockForUpdate()`) before releasing upcoming `booked_count` (clamped safely at `0`) while preserving `EventBooking`, `PaymentEvent`, `Event` (`organizer_id => null`), and `VendorPickupOrder` financial/audit records.
    * Archives owned `VendorProfile` via soft-delete (`user_id => null`, `is_live => false`, `live_until => null`) while preserving schema-required non-null columns (`phone`).
    * Clears `remember_token`, deletes the `User` row, and invalidates the HTTP session cleanly.
  * Updated `app/Http/Controllers/ProfileController.php`, `app/Http/Requests/ProfileUpdateRequest.php`, and `app/Http/Controllers/Auth/RegisteredUserController.php` to delegate account deletion to `AccountDeletionService` (flashing `nl_clear_client_pii => true`), accept international `+880...` phone formats for venue partners, allow owner business-profile updates cleanly, and keep `users.phone` synchronized with `venue_owner_profiles.phone`.
  * Updated `app/Http/Controllers/DataPrivacyController.php` to include user-scoped `vendor_profile` (`menu_items`, `deals`, `event_booths`, `pickup_orders_received`) and `vendor_pickup_orders_placed` sections in the GDPR JSON export while excluding secrets and other users' data.
  * Updated `app/Http/Controllers/Vendor/ProfileController.php` (added `destroyAccount`), `routes/web.php` (added `vendor.privacy.export`, `vendor.privacy.export.confirmed`, `vendor.privacy.destroy` inside `['auth', 'not_banned', 'role:vendor']`), `resources/views/vendor/profile/edit.blade.php`, `resources/views/vendor/auth/status.blade.php`, `resources/views/layouts/vendor.blade.php` (`clearClientEmergencyPii()`), and `lang/bn.json` (15 new Bangla translations).

---

## 3. Files Changed in Batch 2

* `app/Services/AccountDeletionService.php` *(new)*
* `app/Services/IncidentPhotoService.php`
* `app/Http/Controllers/VenueClaimController.php`
* `app/Http/Controllers/HeatmapController.php`
* `app/Http/Controllers/ProfileController.php`
* `app/Http/Controllers/DataPrivacyController.php`
* `app/Http/Controllers/Vendor/ProfileController.php`
* `app/Http/Controllers/Auth/RegisteredUserController.php`
* `app/Http/Requests/ProfileUpdateRequest.php`
* `routes/web.php`
* `resources/views/vendor/profile/edit.blade.php`
* `resources/views/vendor/auth/status.blade.php`
* `resources/views/layouts/vendor.blade.php`
* `lang/bn.json`
* `tests/Feature/Phase8Batch2RemediationTest.php` *(new — 5 tests, 90 assertions)*
* `tests/Feature/Phase1RealDataPipelineTest.php` *(updated stale empty fake PDF fixture to `%PDF-1.4` bytes)*

---

## 4. Verification Results

`composer lint` and the full `php artisan test` suite ran after every edit; `npm run build`, security audits, route listing, and preflight ran after the final application-code and translation edits (prior to the `Phase1RealDataPipelineTest` fixture line change):

| Verification Command | Exit Code | Observed Result |
| :--- | :--- | :--- |
| `php artisan test tests/Feature/Phase8Batch2RemediationTest.php tests/Feature/Phase6Batch2RemediationTest.php tests/Feature/ReportPhotoSecurityTest.php tests/Feature/Phase3PrivacyAndRetentionTest.php tests/Feature/ProfileTest.php tests/Feature/HeatmapCommandMapTest.php tests/Feature/VendorPickupAndMrtTest.php tests/Feature/VendorPortalAndDiscoveryTest.php` *(before `Phase1RealDataPipelineTest` fixture edit; included all 5 Batch 2 tests)* | `0` | **`58 passed (795 assertions)`** in `13.48s` |
| `composer lint` (`vendor/bin/pint --test`) | `0` | `{"tool":"pint","result":"passed"}` |
| `php artisan test` *(complete suite after final edits)* | `0` | **`455 passed (3170 assertions)`** in `69.06s` (SQLite; 0 skipped, 0 failures) |
| `npm run build` (`vite build`) | `0` | `vite v7.3.7 ... 59 modules transformed ... built in 4.00s` |
| `composer audit` | `0` | `No security vulnerability advisories found.` |
| `npm audit --omit=dev` | `0` | `found 0 vulnerabilities` |
| `php artisan route:list --except-vendor` | `0` | `Showing [205] routes` |
| `php artisan nightlife:preflight` | `0` | Exited `0` (`NightLifeBD preflight passed.` with expected local-dev warnings: `APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, default demo accounts exist, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat missing, Gemini live test failed) |

### Key Batch 2 Behavioral Assertions Verified (`tests/Feature/Phase8Batch2RemediationTest.php`)
* **EXIF & Polyglot Stripping + Malformed Input Rejection:** Stripped `APP1` EXIF GPS payloads and post-EOI trailing bytes from JPEG (retaining `\xFF\xD9` EOI), stripped PNG `eXIf`/`tEXt` chunks, stripped WebP `EXIF`/`XMP `/`ICCP` chunks + cleared `VP8X` `0x2C` flags, and rejected truncated PNG/WebP streams and `>12.5 MP` images with `ValidationException`.
* **Venue Claim Spoof & Cleanup Protection:** Verified an EXIF-laden JPEG renamed `license.pdf` is detected via `finfo`, sanitized through GD/binary stripping, and stored as `.jpg` without GPS EXIF bytes; verified a PDF renamed `fake.jpg` and corrupt JPEG magic bytes are rejected on `'evidence'` leaving zero orphaned files in `venue_claims`.
* **Heatmap Inspect Distance Privacy:** Verified `/api/heat/inspect` computes `recent_items[*].distance_m` strictly from coarsened display coordinates rather than exact standalone report or dark-spot coordinates, blocking trilateration.
* **User & Vendor GDPR Export + Account Deletion:** Verified wrong-password/guest exports fail, normal & vendor exports include scoped sections (excluding secrets/other users), deletion anonymizes `Report::withTrashed()`, deletes `venue_claims` proof files and DB session rows, clamps `EventTicketTier::booked_count` safely under lock, preserves financial/audit history (`EventBooking`, `PaymentEvent`, `Event`, `VendorPickupOrder`, `AuditLog`), flashes `nl_clear_client_pii`, respects `EnsureNotVendor`, and remains idempotent across repeat `AccountDeletionService::deleteAccount()` calls.

---

## 5. Remaining Risks & Findings Deferred Beyond Batch 2

Per Batch 2 scoping rules, the following confirmed Phase 7 findings remain intentionally outside this batch:
1. **`HIGH-06` (Audit Migration Portability & Rollbacks):** PostgreSQL/MySQL `down()` rollback scripts across `2026_12_06_000002`, `2026_11_22_000006`, and legacy Phase 1–4 migrations (`DROP CHECK` vs `DROP CONSTRAINT`, missing `dropForeign()`/`dropIndex()` before column drops).
2. **`MED-01`, `MED-04`, `MED-05`, `MED-06`:** PostgreSQL case-sensitive `LIKE` queries across 9 files; `RouteController::index` draft event lookup; secondary race conditions & missing `ends_at` check in `Vendor\EventBoothController`; missing `verified` / `throttle` middleware on listed endpoints and per-partner daily AI budget scoping in `VenueCoachService`; unconditional `production` HSTS & `'unsafe-inline' 'unsafe-eval'` CSP posture.
3. **`LOW-01`, `LOW-02`:** `PublicCatalogCache::forgetHeatmap()` non-atomic increment & `SafeHaven`/`NewsIncident` invalidation omissions, remaining hardcoded English UI/JS strings in 5 views, `SimpleQrSvg` quiet zone `3` / `>192B` truncation, soft-deleted vendor links on customer pickup history, and minor `RunLiveDataSyncJob` logging/uniqueness caveats.

### Verification Not Performable Locally
* **PostgreSQL 15+ and MySQL 8 Runtime Validation:** No PostgreSQL or MySQL server is provisioned locally; all 455 automated tests ran against SQLite. Production staging verification against PostgreSQL/MySQL remains required before multi-engine launch.
* **GD Fallback Extension-Missing Runtime Simulation:** `IncidentPhotoService::stripBinaryMetadata()` was tested directly in unit/feature assertions (`PHP 8.2.12` with `ext-gd` loaded); live multi-hour soak/failover tests in a `gd`-disabled container were not separately booted.

---

**BATCH 2 COMPLETE — ALL VERIFIED**
