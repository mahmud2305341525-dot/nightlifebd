# NightLifeBD — Phase 9, Batch 5: Render Deployment Blocker Remediation Report

**Date:** 2026-12-07  
**Project:** `C:\capstone demo 2\nightlifebd-main` (`Laravel 12.75.0`, `PHP 8.2.12`, branch `Marufs-bd`)  
**Guardrails Preserved:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`, zero production deployment or credential exposure.

---

## 1. Remediations Implemented

1. **`APP_KEY` Provisioning (`render.yaml`):**
   - *Original Issue:* `generateValue: true` produced a raw string without Laravel's `base64:` prefix.
   - *Implementation:* Changed `APP_KEY` to `sync: false` so operators explicitly supply a key generated via `php artisan key:generate --show`.

2. **Secondary Upload Storage & Bangla QR Streaming (`config/filesystems.php`, `app/Support/StorageStream.php`, `ReportPhotoController.php`, `VendorQrController.php`, `VenueClaimController.php`, `Vendor/ProfileController.php`, `AccountDeletionService.php`, `PruneRetentionData.php`, `DataPrivacyController.php`, `routes/web.php`, 3 Blade views):**
   - *Original Issue:* `venue_claims/` (`local`), `private_exports/` (`local`), and `vendor-qr/` (`public`) used ephemeral container disks on Render.
   - *Implementation:* Added configurable `private_uploads` (`PRIVATE_STORAGE_DRIVER=local|s3`) and `vendor_qr` (`VENDOR_QR_DRIVER=local|s3`) disks; extracted shared `StorageStream::serve()` for non-local stream delivery without `$disk->path()`; added authorized `GET /vendors/{vendor}/bangla-qr` (`VendorQrController@show`); preserved `local`/`public` compatibility locally and in deletion/retention cleanup.

3. **Render Production Logging (`render.yaml`):**
   - *Original Issue:* `LOG_STACK=daily` wrote logs to ephemeral container files.
   - *Implementation:* Switched `render.yaml` to `LOG_CHANNEL: stderr` (`LOG_LEVEL: warning`).

4. **Render Proxy Configuration (`render.yaml`, `config/trustedproxy.php`):**
   - *Implementation:* Retained `TRUSTED_PROXIES` (`sync: false`, `[]` by default so spoofed `X-Forwarded-*` headers are rejected unless explicitly trusted).

5. **Docker Entrypoint Cron Optimization (`docker/entrypoint.sh`):**
   - *Original Issue:* Cron ticks re-ran `route:cache` and `view:cache` every minute.
   - *Implementation:* Worker/Cron mode (`$# -gt 0`) only caches config if `bootstrap/cache/config.php` is absent; Web mode (`$# -eq 0`) warms `config:cache`, `route:cache`, and `view:cache`, binds `$PORT`, and handles `TERM`/`INT` gracefully.

---

## 2. Independent Self-Review & Remaining Limitations

- Verified all modified files pass Pint (`composer lint`), `git diff --check`, and **477 tests (3,615 assertions)** on both `SQLite 3.39.2` and strict `MariaDB 10.4.32`.
- **Remaining Limitations:** Local `docker build`, live **PostgreSQL 15+**, and live external S3/R2 bucket calls were not executed locally (infrastructure unavailable on this host).

**Verdict:** `PASS WITH DOCUMENTED LIMITATIONS`
