# NightLifeBD — Phase 9, Batch 5: Render Configuration Reference

**Date:** 2026-12-07

## 1. Blueprint Changes (`render.yaml`)
- `APP_KEY`: `sync: false` (generate with `php artisan key:generate --show` -> `base64:...`; never commit).
- `LOG_CHANNEL`: `stderr` (`LOG_LEVEL: warning`).
- `REPORT_PHOTOS_DRIVER`: `s3` (`REPORT_PHOTOS_S3_PREFIX: incident_photos`), `PRIVATE_STORAGE_DRIVER`: `s3`, `VENDOR_QR_DRIVER`: `s3` (using `PRIVATE_S3_*` credentials with private bucket ACLs).
- `TRUSTED_PROXIES`: `sync: false` (configure Render's proxy CIDRs; never `*` in production so `Request::ip()` and `Request::isSecure()` remain accurate).
- `NIGHTLIFE_PAYMENTS_DRIVER`: `none`, `NIGHTLIFE_DEMO_ENABLED`: `"false"`.

## 2. Entrypoint Separation (`docker/entrypoint.sh`)
- **Web mode (`$# -eq 0`):** Warms `config:cache`, `route:cache`, `view:cache`, runs `storage:link`, binds Nginx to `$PORT`, and traps `TERM`/`INT` for graceful `nginx` + `php-fpm` shutdown.
- **Worker / Cron mode (`$# -gt 0`):** Caches config only if `bootstrap/cache/config.php` is missing, avoiding redundant `route:cache`/`view:cache` work on every 1-minute `schedule:run` cron tick.
