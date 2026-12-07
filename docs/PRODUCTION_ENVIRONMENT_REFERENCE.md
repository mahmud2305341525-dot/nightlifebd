# NightLifeBD — Production Environment Variable Reference

**Scope:** Provider-neutral production environment specification for NightLifeBD (`Laravel 12.75.0`, `PHP >= 8.2`), aligned with `.env.example`, `config/*.php`, `NightlifePreflight`, and `EnsureTurnstile`.  
**Initial Launch Constraint:** Paid transactions remain disabled (`NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`). Never commit `.env` or print secret values in logs or documentation.

---

## 1. Core Application, Security & Proxy Settings

| Variable | Purpose | Required | Safe Production Guidance | Secret? | Configure Before Launch? |
|---|---|---|---|---|---|
| `APP_NAME` | Application display name | Optional | `NightLifeBD` | No | Recommended |
| `APP_ENV` | Laravel runtime environment | **Required** | `production` | No | **Yes** |
| `APP_KEY` | Encryption/cookie/CSRF key | **Required** | Generate with `php artisan key:generate --show` (32-byte base64) | **Yes** | **Yes** |
| `APP_DEBUG` | Detailed error pages | **Required** | `false` (`nightlife:preflight` fails if `true`) | No | **Yes** |
| `APP_URL` | Canonical public HTTPS URL | **Required** | `https://<your-domain>` (no trailing slash) | No | **Yes** |
| `APP_TIMEZONE` | Default timezone | Optional | `Asia/Dhaka` | No | Recommended |
| `APP_MAINTENANCE_DRIVER` | Maintenance mode store | Optional | `file` (single node) or `database` (multi-node) | No | Recommended |
| `BCRYPT_ROUNDS` | Password hashing cost | Optional | `12` | No | No (default `12`) |
| `TRUSTED_PROXIES` | Reverse-proxy/LB IPs or CIDRs | **Required behind proxy** | Explicit proxy IPs/CIDRs (never `*`; `nightlife:preflight` fails on `*`) | No | **Yes** (if proxied) |
| `CORS_ALLOWED_ORIGINS` | Allowed CORS origins | Optional | `${APP_URL}` (`config/cors.php` strips `*` wildcards) | No | Recommended |
| `NIGHTLIFE_CSP_ENABLED` | Enable CSP security header | Optional | `true` | No | No (default `true`) |
| `NIGHTLIFE_CSP_MODE` | `enforce` or `report-only` | Optional | `enforce` | No | No (default `enforce`) |

---

## 2. Database, Session, Cache & Queue

| Variable | Purpose | Required | Safe Production Guidance | Secret? | Configure Before Launch? |
|---|---|---|---|---|---|
| `DB_CONNECTION` | Relational DB driver | **Required** | `mariadb` (verified on `10.4.32`), or `mysql`/`pgsql` **only after staging verification**; avoid `sqlite` for multi-worker web traffic | No | **Yes** |
| `DB_HOST` | Database host | **Required** (non-SQLite) | Managed/private DB hostname or IP | No | **Yes** |
| `DB_PORT` | Database port | **Required** (non-SQLite) | `3306` (MariaDB/MySQL) or `5432` (PostgreSQL) | No | **Yes** |
| `DB_DATABASE` | Database name | **Required** | Dedicated production database name | No | **Yes** |
| `DB_USERNAME` | Database user | **Required** (non-SQLite) | Least-privilege application DB user | No | **Yes** |
| `DB_PASSWORD` | Database password | **Required** (non-SQLite) | High-entropy password | **Yes** | **Yes** |
| `SESSION_DRIVER` | Session storage driver | **Required** | `redis` (recommended) or `database` | No | **Yes** |
| `SESSION_LIFETIME` | Session TTL (minutes) | Optional | `120` | No | No |
| `SESSION_ENCRYPT` | Encrypt session payloads | Recommended | `true` (`nightlife:preflight` warns if `false`) | No | **Yes** |
| `SESSION_SECURE_COOKIE` | HTTPS-only session cookies | **Required** | **`true`** (overrides `.env.example` `false`; `nightlife:preflight` fails if `false`) | No | **Yes** |
| `SESSION_SAME_SITE` | CSRF cookie protection | Optional | `lax` | No | No (default `lax`) |
| `CACHE_STORE` | Cache backend | **Required** | `redis` (recommended) or `database` | No | **Yes** |
| `QUEUE_CONNECTION` | Queue backend | **Required** | `redis` (recommended) or `database` (`nightlife:preflight` fails on `sync`) | No | **Yes** |
| `NIGHTLIFE_USE_QUEUE` | Offload AI & sync jobs | **Required** | **`true`** with `php artisan queue:work` (`nightlife:preflight` fails if `false`) | No | **Yes** |
| `REDIS_CLIENT` / `REDIS_HOST` / `REDIS_PASSWORD` / `REDIS_PORT` / `REDIS_CACHE_DB` | Redis connection | Optional (if Redis used) | `phpredis`, private Redis host, strong `REDIS_PASSWORD`, port `6379`, cache DB `1` | `REDIS_PASSWORD` is **Yes** | **Yes** (if Redis used) |

---

## 3. Logging, Mail, Storage & Retention

| Variable | Purpose | Required | Safe Production Guidance | Secret? | Configure Before Launch? |
|---|---|---|---|---|---|
| `LOG_CHANNEL` / `LOG_STACK` | Log routing | **Required** | `stack` / `daily` (prevents unbounded `laravel.log` growth) | No | **Yes** |
| `LOG_LEVEL` | Minimum log severity | **Required** | `warning` or `info` (never `debug` in production) | No | **Yes** |
| `MAIL_MAILER` | Transactional mail driver | **Required** | `smtp`, `ses`, `resend`, or `postmark` (`nightlife:preflight` fails on `log`/`array`) | No | **Yes** |
| `MAIL_HOST` / `MAIL_PORT` / `MAIL_SCHEME` | SMTP server settings | Conditional | Provider SMTP host/port/TLS scheme | No | **Yes** (if SMTP) |
| `MAIL_USERNAME` / `MAIL_PASSWORD` | Mail credentials | Conditional | Provider SMTP/API credentials | **Yes** | **Yes** (if SMTP) |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | Sender identity | **Required** | Verified domain sender (e.g. `noreply@<your-domain>`) | No | **Yes** |
| `NIGHTLIFE_REQUIRE_REAL_MAIL` | Enforce real mailer | Optional | `true` recommended in production | No | Recommended |
| `FILESYSTEM_DISK` | Default disk (`storage/app/private`) | Optional | `local` (keep private disk off `public/storage`) | No | No |
| `NIGHTLIFE_RETENTION_*` | Auto-prune TTLs (`TRIP_PINGS_HOURS=72`, `SOS_HOURS=24`, `ALERT_DELIVERIES_DAYS=90`, `EVENT_NOTIFICATIONS_DAYS=60`, `REJECTED_PHOTOS_DAYS=30`, `TEMP_EXPORTS_MINUTES=60`) | Optional | Keep defaults unless legal retention policy differs; executed daily by `nightlife:prune-retention` | No | No |
| `NIGHTLIFE_EXPORT_REQUIRE_REAUTH` | Require password re-auth for GDPR export (`GET`) outside production | Optional | Default `false` (`config/nightlife.php:27`). In `APP_ENV=production` or on `POST` exports, `DataPrivacyController::export()` always requires `current_password` | No | No |
| `NIGHTLIFE_MAX_ACTIVE_TIMERS` | Max concurrent active safety timers per user | Optional | Default `1` (`config/nightlife.php:75`, enforced in `TimerController::store()`) | No | No |
| `NIGHTLIFE_MAX_ACTIVE_TRIPS` | Max concurrent active live trips per user | Optional | Default `1` (`config/nightlife.php:76`, enforced in `TripController::store()`) | No | No |
| `NIGHTLIFE_AVG_SPEED_KMH` | Assumed Dhaka traffic speed (km/h) for nearest-haven ETA | Optional | Default `20` (`config/nightlife.php:117`, used by `SafetyController::nearest()`) | No | No |

---

## 4. Payments, Demo Mode & Admin Bootstrap

| Variable | Purpose | Required | Safe Production Guidance | Secret? | Configure Before Launch? |
|---|---|---|---|---|---|
| `NIGHTLIFE_PAYMENTS_DRIVER` | Active payment gateway | **Required** | **`none`** (fixed initial-launch constraint; `nightlife:preflight` fails if not `none`) | No | **Yes** |
| `NIGHTLIFE_CURRENCY` | Display currency | Optional | `BDT` | No | No |
| `NIGHTLIFE_DEMO_ENABLED` | Enable demo simulator/seeders | **Required** | **`false`** (`nightlife:preflight` fails if `true` or demo accounts exist) | No | **Yes** |
| `NIGHTLIFE_MOCK_WEBHOOK_SECRET` | Mock webhook HMAC secret | Optional | Leave **empty** in production | **Yes** (if set) | No |
| `ADMIN_NAME` / `ADMIN_EMAIL` / `ADMIN_PASSWORD` | Initial `admin:sync` credentials | **Required for bootstrap** | Override `.env.example` placeholder (`ChangeMe-Strong#2026`) with unique operator credentials. Sequence: run `php artisan admin:sync`, remove `ADMIN_PASSWORD` from `.env`, and **then** run (or re-run) `php artisan config:cache` so `bootstrap/cache/config.php` does not retain the cached password. | `ADMIN_PASSWORD` is **Yes** | **Yes** |

---

## 5. External Integrations & Feature Flags

| Variable | Purpose | Required | Safe Production Guidance | Secret? | Configure Before Launch? |
|---|---|---|---|---|---|
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET` | Cloudflare Turnstile bot protection | **Required in prod** | Valid Turnstile keys (`EnsureTurnstile` fails closed in `APP_ENV=production` even if `TURNSTILE_ENFORCE=false`) | `TURNSTILE_SECRET` is **Yes** | **Yes** |
| `TURNSTILE_ENFORCE` | Force Turnstile outside prod | Optional | `true` (or `false` — production always enforces) | No | No |
| `ORS_API_KEY` / `ORS_DIRECTIONS_URL` / `NIGHTLIFE_ROUTING_DRIVER` | Safe-route computation | **Required for preflight** | `ors` + valid `ORS_API_KEY` (`nightlife:preflight` fails if `ors` lacks key) | `ORS_API_KEY` is **Yes** | **Yes** |
| `GEMINI_API_KEY` / `GEMINI_MODEL` / `GEMINI_FALLBACK_MODEL` / `GEMINI_EMBED_MODEL` | AI incident analysis | **Required for preflight** | Valid `GEMINI_API_KEY` (offline `LocalAnalyzer` fallback activates automatically on outage); `NIGHTLIFE_AI_ENABLED=true` | `GEMINI_API_KEY` is **Yes** | **Yes** |
| `TELEGRAM_BOT_TOKEN` / `TELEGRAM_BOT_USERNAME` / `TELEGRAM_WEBHOOK_SECRET` | Emergency Telegram alerts & webhook | Optional | Set all three if Telegram alerts are enabled; `TELEGRAM_WEBHOOK_SECRET` protects `POST /webhooks/telegram` | `TOKEN` & `SECRET` are **Yes** | Recommended |
| `SMS_DRIVER` / `SMS_HTTP_ENDPOINT` / `SMS_HTTP_TOKEN` / `SMS_SENDER_ID` / `NIGHTLIFE_REQUIRE_SMS` | HTTP SMS emergency alerts | Optional | Keep `NIGHTLIFE_REQUIRE_SMS=false` unless an SMS provider is configured | `SMS_HTTP_TOKEN` is **Yes** | Optional |
| `GOOGLE_PLACES_API_KEY` / `NIGHTLIFE_GOOGLE_PLACES_DAILY_LIMIT` | Venue enrichment | Optional | Leave empty if unused; daily cap `100` | **Yes** | Optional |
| `TOMTOM_API_KEY` / `NIGHTLIFE_LIVE_TRAFFIC_ENABLED` | Live traffic routing | Optional | Leave key empty if unused (falls back cleanly to static speeds) | **Yes** | Optional |
| `NIGHTLIFE_LIVE_ENV_ENABLED` / `NIGHTLIFE_LIVE_NEWS_ENABLED` / `NIGHTLIFE_OSM_AUTO_SYNC_ENABLED` | Weather, RSS news, OSM sync | Optional | Keep `LIVE_NEWS_ENABLED=false` and `OSM_AUTO_SYNC_ENABLED=false` unless curated feeds/sync are desired | No | No |
