# NightLifeBD — Complete Project Change Inventory

**Date:** 2026-12-07  
**Branch:** `Marufs-bd` (upstream: `origin/Marufs-bd`)

---

## 1. Work Already Committed & Pushed Before This Synchronization
- Commit `db81598` (`origin/Marufs-bd`, synced `0/0` before this sync) and all preceding Phase 1–8 commits (`61f37de`, `12d6c8a`, `2e41891`, `3430495`, `b7f5794`, `e5af884`, `74d0f55`, `3b1511b`, `21ed678`, etc.), covering core portals, safety tools, Playwright E2E coverage, Phase 8 Batch 1–3A security/privacy/cross-DB portability fixes, and earlier migrations/tests.
- **Work committed locally but previously unpushed:** None (`git rev-list --left-right --count HEAD...origin/Marufs-bd` was `0 0`).

---

## 2. Work Newly Staged, Committed & Pushed in This Synchronization

### A. Phase 8 (Batches 3B–7): Migration Safety, Regression Coverage & Security Hardening
- `database/migrations/2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns.php` (pre-DDL length/NULL rollback guards + `NOT NULL` deal-date symmetry)
- `database/migrations/2026_10_25_202345_add_performance_indexes.php`, `2026_10_30_000001_add_unique_constraint_to_emergency_contacts.php`, `2026_11_22_000007_add_phase7_operational_indexes.php`, `2026_11_24_000001_add_stage2_performance_and_integrity_indexes.php` (`Schema::hasIndex(...)` rollback guards)
- `app/Providers/AppServiceProvider.php`, `routes/web.php` (`telegram-webhook`, `vendor-register`, `emergency-data`, `timer-action` rate limiters + `vendors.qr` route)
- `app/Support/LogRedactor.php`, `app/Services/GeminiService.php`, `app/Services/GooglePlacesEnricherService.php`, `app/Services/LiveEnvironmentService.php`, `app/Services/LiveTrafficService.php` (secret scrubbing in error logs)
- `resources/views/events/show.blade.php`, `resources/views/route/index.blade.php` (`NL.esc(obj.grade)` & `Number(...)` safety)
- `.env.example` (removed unused `SENTRY_DSN=`)
- `tests/Feature/Phase8Batch3CRollbackSafetyTest.php`, `tests/Feature/Phase8Batch4BHardeningTest.php`

### B. Phase 9 (Batches 1–9): Render Docker, Blueprint & Private S3 Storage
- `Dockerfile`, `.dockerignore`, `render.yaml`, `docker/nginx.conf.template`, `docker/php-prod.ini`, `docker/entrypoint.sh`
- `composer.json`, `composer.lock` (`league/flysystem-aws-s3-v3` `3.35.3`)
- `config/filesystems.php`, `app/Support/StorageStream.php`, `app/Http/Controllers/ReportPhotoController.php`, `app/Http/Controllers/VendorQrController.php`, `app/Http/Controllers/VenueClaimController.php`, `app/Http/Controllers/Vendor/ProfileController.php`, `app/Http/Controllers/DataPrivacyController.php`, `app/Services/AccountDeletionService.php`, `app/Console/Commands/PruneRetentionData.php`
- `resources/views/vendor/profile/edit.blade.php`, `resources/views/vendor/counter-kit.blade.php`, `resources/views/vendors/show.blade.php`
- `tests/Feature/Phase9Batch3StorageTest.php`, `tests/Feature/Phase9Batch5RenderBlockersTest.php`

### C. Documentation & Operational Runbooks (`docs/`)
- Phase 8 Batch 3B–7 reports, `PRODUCTION_ENVIRONMENT_REFERENCE.md`, `PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md`, Phase 9 Batch 1–9 reports, and the three Phase 9 synchronization reports (`COMPLETE_PROJECT_GITHUB_SYNC_REPORT.md`, `COMPLETE_PROJECT_CHANGE_INVENTORY.md`, `COMPLETE_PROJECT_GITHUB_REMAINING_ITEMS.md`).

---

## 3. Work Intentionally Excluded (Security & Repository Hygiene via `.gitignore`)
- `.env` (real local environment secrets)
- `database/database.sqlite`, `database/database.sqlite.stage2_snapshot`, `database/database.sqlite.stage4_backup`, `database/backups/`
- `vendor/`, `node_modules/`, `public/build/`, `public/storage/`, `bootstrap/cache/*.php`
- `storage/app/private/incident_photos/`, `storage/app/private/venue_claims/`, `storage/app/public/vendor-qr/`, `storage/framework/`, `storage/logs/`
- `.vscode/`, `playwright-report/`, `test-results/`, `nightlifebd`
