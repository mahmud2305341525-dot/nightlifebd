# NightLifeBD — Phase 8, Batch 5: Final Launch Preparation Report

**Date:** 2026-12-07  
**Project:** `C:\capstone demo 2\nightlifebd-main` (`Laravel 12.75.0`, `PHP 8.2.12`)  
**Hosting & Payment Scope:** Hosting provider undecided (provider-neutral); initial launch strictly free (`NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`)

---

## 1. Release Artifacts Created

1. [`docs/PRODUCTION_ENVIRONMENT_REFERENCE.md`](PRODUCTION_ENVIRONMENT_REFERENCE.md) — Complete production `.env` specification covering core app/security, database, session/cache/queue, mail, logging, proxies/HTTPS, retention, payment/demo guardrails, and external integrations.
2. [`docs/PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md`](PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md) — Step-by-step hosting-neutral deployment, migration, worker/scheduler startup, health verification, and separated code-vs-database rollback runbook.

---

## 2. Verified Facts vs. Unverified Assumptions

### Verified Local Automated Checks
- **Application & Security Suite:** **470 passed (3,569 assertions)** on `SQLite 3.39.2` (Batch 5) and **470 passed (3,569 assertions)** on strict `MariaDB 10.4.32` (Batch 4C).
- **Tooling & Dependencies:** `composer lint` (`pint`), `composer audit` (`0` advisories), `npm audit` (`0` vulnerabilities), `npm run build` (`vite 7.3.7`, `59` modules), `route:list --except-vendor` (`205` routes), `config:cache`, `route:cache`, and `nightlife:preflight` all exited `0`.
- **Payment & Demo Guardrails:** `NIGHTLIFE_PAYMENTS_DRIVER=none` and `NIGHTLIFE_DEMO_ENABLED=false` are enforced across `AppServiceProvider`, `NonePaymentGateway`, `EventBookingController`, `Vendor\EventBoothController`, `EventVendorBooth`, and `EnsureDemoMode`.

### Required Live Staging Integration Checks (Not Locally Executed)
- **Database Engines:** **MariaDB 10.4.32** is verified locally; **Oracle MySQL 8.0** and **PostgreSQL 15+** were **not** verified locally and require full staging `migrate`, `migrate:rollback`, `php artisan test`, and concurrency checks if either engine is chosen.
- **Live Infrastructure & External Services:** Provision target host/DB, Redis (`phpredis`), real SMTP mailer, Cloudflare Turnstile keys, `ORS_API_KEY`, `GEMINI_API_KEY`, Supervisor `queue:work` + `queue:restart`, and cron `schedule:run`, then verify end-to-end flows and `php artisan nightlife:preflight` in staging.
- **Gemini Preflight Operational Policy:** `ReportAnalyzer` treats Gemini as an **optional** runtime dependency (falling back deterministically to `LocalAnalyzer` + `needs_review = true`), but `NightlifePreflight.php:100-116` currently executes a live Gemini API call and exits `1` in `APP_ENV=production` on transient Gemini failures (e.g., HTTP 503). Until a future approved code update separates hard launch-config checks from transient external-AI reachability checks, automated deploy scripts must not blindly roll back a healthy release solely on a transient Gemini 503 during preflight.

---

## 3. Database Selection & Compatibility Comparison

| Engine | Verification Status | Launch Trade-Offs & Recommendation |
|---|---|---|
| **MariaDB 10.4.32+** (`mariadb` driver) | **Verified** (43-migration UP/DOWN/UP, strict SQL mode, multi-process InnoDB locking, 470 tests) | **Recommended conservative initial production choice.** Supports InnoDB row locking, `CHECK` constraints (`>= 10.2.1`), and full Batch 3 verification. |
| **SQLite 3.39.2** | **Verified** (470 tests) | **Not recommended for multi-worker web production** due to single-writer file locking (`DEFERRED` transactions). Suitable for local dev/CI only. |
| **Oracle MySQL 8.0** | **Not locally verified** | Requires full staging pass (`migrate`, `rollback`, `DROP CHECK`, `php artisan test`, concurrency) before production use. |
| **PostgreSQL 15+** | **Not locally verified** | Requires full staging pass (`pdo_pgsql`, `ILIKE`, `CHECK` constraints, `Admin\DashboardController` queries, `php artisan test`) before production use. |

---

## 4. Infrastructure Checklist (Provider-Neutral)

- **Mandatory:** `PHP >= 8.2` (`bcmath`, `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql` or `pdo_pgsql`, `tokenizer`, `xml`, `zip`, `zlib`), Composer `--no-dev`, Node.js build (`npm ci && npm run build`), HTTPS/TLS termination with web root pointed strictly to `public/`, persistent writable `storage/` and `bootstrap/cache/`, `php artisan storage:link`, `queue:work` supervisor, `* * * * * php artisan schedule:run` cron, transactional mailer (`smtp`/`ses`/`resend`), `TURNSTILE_SITE_KEY`/`TURNSTILE_SECRET`, `ORS_API_KEY`, `GEMINI_API_KEY`, and off-host encrypted backups.
- **Recommended:** Redis (`phpredis`) for `SESSION_DRIVER`, `CACHE_STORE`, and `QUEUE_CONNECTION` under concurrent traffic (`LOG_STACK=daily`, `LOG_LEVEL=warning`, `max_execution_time >= 60s` for synchronous `AlertService` fallback).
- **Optional Integrations:** Telegram Bot (`TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET`), HTTP SMS (`SMS_HTTP_*`), Google Places (`GOOGLE_PLACES_API_KEY`), TomTom Traffic (`TOMTOM_API_KEY`).

---

## 5. Backup & Recovery Plan

- **Database Backups:** Automated daily + pre-migration snapshots (`mysqldump --single-transaction` or `pg_dump --format=custom`), compressed and encrypted at rest in private off-host storage (never inside `public/` or web-accessible paths).
- **Upload & Private Photo Backups:** Back up `storage/app/private/incident_photos`, `storage/app/private/venue_claims`, and `storage/app/public/vendor-qr` alongside DB backups.
- **Restore Testing:** Periodically restore backups into an isolated scratch database/storage volume to verify integrity and migration state.
- **Post-Migration Failure & Irreversible Data:** Never blindly run `migrate:rollback` on populated production tables. `2026_12_07_000004` is **forward-only** once `>11`-char E.164 phones exist in `emergency_contacts` (its `down()` aborts cleanly with `RuntimeException`). On failed/unwanted schema releases, restore the pre-deployment backup.

---

## 6. Initial Launch Safety Checklist & Required Human Decisions

| Workflow | Verified Status | Human / Operational Decision Required |
|---|---|---|
| Registration, Login & Roles | Verified (`User`, `vendor`, `venue_partner`, `safety_admin`, `super_admin`) | Rotate `ADMIN_EMAIL` / `ADMIN_PASSWORD` and run `admin:sync`; never seed demo accounts. |
| Venue & Event Discovery / Maps | Verified (`/venues`, `/heatmap`, `/route`, `/events`) | Provision `ORS_API_KEY` (and optional `TOMTOM_API_KEY` / `GOOGLE_PLACES_API_KEY`). |
| Free Bookings vs Paid Attempts | Verified (`totalMinor === 0` works; `> 0` fails safely under `none`) | Confirm `NIGHTLIFE_PAYMENTS_DRIVER=none` and `NIGHTLIFE_DEMO_ENABLED=false`. |
| Vendor Portal & Moderation | Verified (`EnsureApprovedVendor`, `SafeHavenController`, `AppealModerationController`) | Ensure admin moderation SOP covers pending venues/vendors/appeals/flags. |
| Safety Reports, Private Photos, SOS & Timers | Verified (`ReportPhotoController`, `HeatmapController::inspect`, `LogRedactor`, throttling) | Set `TRUSTED_PROXIES` for accurate IP throttling; set `max_execution_time >= 60s`. |
| Notifications & Account Deletion | Verified (`AlertService`, `AccountDeletionService`) | Choose transactional mail provider (and optional Telegram/SMS providers). |
| AI Fallback | Verified (`GeminiService` -> `LocalAnalyzer` + `needs_review = true`) | Provision `GEMINI_API_KEY` so `nightlife:preflight` passes. |

---

## 7. Final Regression Verification Results

| Check | Result |
|---|---|
| `php artisan test` (SQLite `3.39.2`) | **470 passed (3,569 assertions)**, 0 failed, 0 skipped |
| `composer lint` (`pint`) | **Passed** (`exit 0`) |
| `composer audit` | **0 advisories** (`exit 0`) |
| `npm audit` | **0 vulnerabilities** (`exit 0`) |
| `npm run build` (`vite 7.3.7`) | **Built cleanly** (`59` modules, `2.33s`, `exit 0`) |
| `php artisan route:list --except-vendor` | **`205` routes** (`exit 0`) |
| `php artisan config:cache` & `route:cache` *(then `optimize:clear`)* | **Passed** (`ConfigCache=0`, `RouteCache=0`) |
| `php artisan nightlife:preflight` | **Exited `0`** with expected local-dev warnings (`APP_DEBUG=true`, `NIGHTLIFE_DEMO_ENABLED=true`, demo accounts, `NIGHTLIFE_USE_QUEUE=false`, scheduler heartbeat, Gemini live check) |

---

## 8. Outstanding Blockers Before Public Cutover

1. Select hosting provider and production database engine (**MariaDB 10.4+** recommended; **MySQL 8.0** / **PostgreSQL 15+** require staging verification first).
2. Provision production `.env` secrets (`APP_KEY`, DB credentials, `MAIL_*`, `TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, rotated `ADMIN_*`), `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE=true`, and `NIGHTLIFE_USE_QUEUE=true`.
3. Start `queue:work` and `schedule:run` in staging/production and confirm `php artisan nightlife:preflight` exits `0` with zero warnings.

**READY WITH DOCUMENTED PRE-LAUNCH ACTIONS**
