# NightLifeBD — Phase 9, Batch 7: Render Environment Variable Checklist

**Date:** 2026-12-07  
**Reference:** `render.yaml` (`nightlifebd-shared` env group + per-service `DB_URL` / `REDIS_URL`)  
**Note:** Never commit or expose real secret values.

| Variable | Source in `render.yaml` | Required? | Production Value / Guidance |
|---|---|---|---|
| `APP_NAME` | Blueprint default | Optional | `NightLifeBD` |
| `APP_ENV` | Blueprint default | **Required** | `production` |
| `APP_DEBUG` | Blueprint default | **Required** | `"false"` (`nightlife:preflight` fails if `true`) |
| `APP_KEY` | `sync: false` | **Required (Secret)** | `base64:...` from `php artisan key:generate --show` |
| `APP_URL` | `sync: false` | **Required** | `https://<service>.onrender.com` or custom HTTPS domain |
| `APP_TIMEZONE` | Blueprint default | Optional | `Asia/Dhaka` |
| `LOG_CHANNEL` / `LOG_LEVEL` | Blueprint default | **Required** | `stderr` / `warning` |
| `DB_CONNECTION` / `DB_SSLMODE` | Blueprint default | **Required** | `pgsql` / `require` (or external `mariadb`/`mysql` if chosen) |
| `DB_URL` | `fromDatabase` (`nightlifebd-db`) | **Required (Managed)** | Auto-injected internal Render PostgreSQL connection string |
| `REDIS_CLIENT` / `REDIS_URL` | Blueprint + `fromService` | **Required (Managed)** | `phpredis` + auto-injected `nightlifebd-redis` connection string |
| `SESSION_DRIVER` / `SESSION_ENCRYPT` / `SESSION_SECURE_COOKIE` / `SESSION_SAME_SITE` | Blueprint default | **Required** | `redis` / `"true"` / `"true"` / `lax` |
| `CACHE_STORE` / `QUEUE_CONNECTION` / `NIGHTLIFE_USE_QUEUE` | Blueprint default | **Required** | `redis` / `redis` / `"true"` |
| `NIGHTLIFE_PAYMENTS_DRIVER` | Blueprint default | **Required** | **`none`** (fixed guardrail) |
| `NIGHTLIFE_DEMO_ENABLED` | Blueprint default | **Required** | **`"false"`** (fixed guardrail) |
| `NIGHTLIFE_CSP_ENABLED` / `NIGHTLIFE_CSP_MODE` | Blueprint default | Optional | `"true"` / `enforce` |
| `TRUSTED_PROXIES` | `sync: false` | **Required** | Render edge proxy CIDRs (never `*` in production) |
| `CORS_ALLOWED_ORIGINS` | `sync: false` | **Required** | Same canonical `https://` origin as `APP_URL` |
| `REPORT_PHOTOS_DRIVER` / `REPORT_PHOTOS_S3_PREFIX` | Blueprint default | **Required** | `s3` / `incident_photos` |
| `PRIVATE_STORAGE_DRIVER` / `VENDOR_QR_DRIVER` | Blueprint default | **Required** | `s3` / `s3` |
| `PRIVATE_S3_KEY` / `PRIVATE_S3_SECRET` / `PRIVATE_S3_BUCKET` / `PRIVATE_S3_ENDPOINT` / `PRIVATE_S3_REGION` | `sync: false` / `auto` | **Required (Secret)** | Private bucket credentials (`Block Public Access` enabled). Add `PRIVATE_S3_USE_PATH_STYLE_ENDPOINT=true` if required by provider. |
| `MAIL_MAILER` / `MAIL_HOST` / `MAIL_PORT` / `MAIL_USERNAME` / `MAIL_PASSWORD` / `MAIL_FROM_ADDRESS` | Blueprint + `sync: false` | **Required (Secret)** | `smtp`, provider host, `587`, SMTP credentials, verified sender. Optional: `MAIL_SCHEME`, `MAIL_FROM_NAME`, `NIGHTLIFE_REQUIRE_REAL_MAIL=true`. |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET` | `sync: false` | **Required (Secret)** | Mandatory when `APP_ENV=production` (`EnsureTurnstile` fails closed) |
| `ORS_API_KEY` | `sync: false` | **Required (Secret)** | Required by `nightlife:preflight` when `NIGHTLIFE_ROUTING_DRIVER=ors` |
| `GEMINI_API_KEY` | `sync: false` | **Required (Secret)** | Required by `nightlife:preflight` live AI check |
| `TELEGRAM_BOT_TOKEN` / `TELEGRAM_BOT_USERNAME` / `TELEGRAM_WEBHOOK_SECRET` | `sync: false` | Optional (Secret) | Set all three if Telegram SOS alerts are enabled |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | `sync: false` | **Bootstrap Only** | Run `php artisan admin:sync`, then remove `ADMIN_PASSWORD` and re-cache config |
