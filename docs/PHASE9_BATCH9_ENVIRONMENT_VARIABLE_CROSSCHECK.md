# NightLifeBD — Phase 9, Batch 9: Environment Variable Crosscheck

**Date:** 2026-12-07  
**Sources Crosschecked:** `render.yaml`, `docs/PHASE9_BATCH7_ENVIRONMENT_VARIABLE_CHECKLIST.md`, `docs/PRODUCTION_ENVIRONMENT_REFERENCE.md`, `config/*.php`

| Variable Group | `render.yaml` Alignment | Notes / Edge Cases |
|---|---|---|
| `APP_KEY`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `CORS_ALLOWED_ORIGINS` | **Aligned** | `APP_KEY` uses `sync: false` (requires `base64:...` from `php artisan key:generate --show`). |
| `DB_CONNECTION`, `DB_SSLMODE`, `DB_URL` | **Aligned** | `DB_URL` auto-mapped from `nightlifebd-db`; `DB_SSLMODE=require`. |
| `REDIS_CLIENT`, `REDIS_URL`, `SESSION_*`, `CACHE_STORE`, `QUEUE_CONNECTION`, `NIGHTLIFE_USE_QUEUE` | **Aligned** | `REDIS_URL` auto-mapped from `nightlifebd-redis` (`default` & `cache` in `config/database.php:157,170`). |
| `REPORT_PHOTOS_DRIVER`, `PRIVATE_STORAGE_DRIVER`, `VENDOR_QR_DRIVER`, `PRIVATE_S3_*` | **Aligned** | Add `PRIVATE_S3_USE_PATH_STYLE_ENDPOINT=true` manually in Render Dashboard if using R2/MinIO path-style endpoints. |
| `TRUSTED_PROXIES` | **Aligned** (`sync: false`) | Must be set to Render proxy CIDRs (never `*` in production). |
| `MAIL_*` | **Aligned** | Add `MAIL_SCHEME` / `MAIL_FROM_NAME` / `NIGHTLIFE_REQUIRE_REAL_MAIL=true` manually if needed by SMTP provider. |
| `TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, `TELEGRAM_*` | **Aligned** | `TURNSTILE_SITE_KEY`/`SECRET`, `ORS_API_KEY`, and `GEMINI_API_KEY` are required for `APP_ENV=production` forms & `nightlife:preflight`. |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | **Aligned** (`sync: false`) | Run `php artisan admin:sync`, then remove `ADMIN_PASSWORD` and redeploy. |
| `NIGHTLIFE_PAYMENTS_DRIVER`, `NIGHTLIFE_DEMO_ENABLED` | **Aligned** | Locked to `none` and `"false"`. |
