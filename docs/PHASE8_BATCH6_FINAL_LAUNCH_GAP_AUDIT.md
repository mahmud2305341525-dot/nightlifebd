# NightLifeBD — Phase 8, Batch 6: Independent Final Launch-Gap Audit

**Audit Date:** 2026-12-07  
**Mode:** Strict Read-Only Final Launch-Gap Review (zero edits to application code, migrations, configuration, tests, dependencies, `.env`, or database records)  
**Target:** `C:\capstone demo 2\nightlifebd-main` (`Laravel 12.75.0`, `PHP 8.2.12`)  
**Fixed Guardrails:** Hosting provider undecided; `NIGHTLIFE_PAYMENTS_DRIVER=none`; `NIGHTLIFE_DEMO_ENABLED=false` in production

---

## 1. Executive Summary

An independent, read-only cross-examination of the current NightLifeBD codebase, Artisan command surface, and Batch 5 release documentation (`PRODUCTION_ENVIRONMENT_REFERENCE.md`, `PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md`, `PHASE8_BATCH5_FINAL_LAUNCH_PREPARATION.md`) confirms that the application's core security controls, payment-disabled boundaries, privacy protections, and SQLite/MariaDB migration safety are solid (**470 passed, 3,569 assertions** on both `SQLite 3.39.2` and `MariaDB 10.4.32`).

However, this review identified **specific operational, runbook, and staging gaps** that must be addressed before flipping public production traffic live:
- **HIGH:** Hosting provider and production database engine are not yet selected; live staging verification (including `queue:work`, `schedule:run`, SMTP, Turnstile, ORS, Gemini, and Oracle MySQL 8.0 / PostgreSQL 15+ if selected) has not been executed.
- **HIGH:** `NightlifePreflight` (`app/Console/Commands/NightlifePreflight.php:100-116`) performs a live outbound Gemini API call and fails with exit `1` in `APP_ENV=production` on transient Gemini errors (e.g., HTTP 503), and `EnsureTurnstile` fails closed in production if `TURNSTILE_SECRET` is unset.
- **MEDIUM:** `PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md` omits `php artisan queue:restart` after code deployment, omits `php artisan queue:failed` / `queue:retry` failed-job recovery, and omits explicit backup encryption & restore commands; `PRODUCTION_ENVIRONMENT_REFERENCE.md` advises removing `ADMIN_PASSWORD` after `admin:sync` without warning to re-run `php artisan config:cache` afterward.

**Deployment Recommendation:** **NO-GO FOR IMMEDIATE PUBLIC CUTOVER — GO FOR STAGING PROVISIONING & PRE-LAUNCH EXECUTION** (complete the staging and runbook actions in Section 8 first).

---

## 2. Verified Facts & Supporting File References

- **Test & Build Baseline (Verified in Batch 4C & Batch 5):**
  - `SQLite 3.39.2`: **470 passed (3,569 assertions)**; `MariaDB 10.4.32` (strict SQL mode): **470 passed (3,569 assertions)** (`Phase8Batch4CIndependentVerification`).
  - `composer lint` (`pint`), `composer audit` (`0` advisories), `npm audit` (`0` vulnerabilities), `npm run build` (`vite 7.3.7`, `59` modules), `route:list --except-vendor` (`205` routes), `config:cache`, and `route:cache` all exited `0`.
- **Artisan Commands Verified via `php artisan list --raw`:**
  - Confirmed present: `down`, `up`, `migrate`, `admin:create`, `admin:sync`, `nightlife:preflight`, `nightlife:prune-retention`, `nightlife:scheduler-heartbeat`, `safety:health-check`, `safety:check-timers`, `safety:recalculate`, `queue:work`, `queue:restart`, `queue:failed`, `queue:retry`, `schedule:run`, `storage:link`, `config:cache`, `route:cache`, `view:cache`, `optimize:clear`.
- **Payment & Demo Safeguards:**
  - `config/nightlife.php:17,24` defaults `demo_enabled => false` and `payments_driver => 'none'`.
  - `AppServiceProvider.php:34-40`, `NonePaymentGateway.php`, `EventBookingController.php`, `Vendor\EventBoothController.php`, `EventVendorBooth.php`, and `EnsureDemoMode.php` enforce `NIGHTLIFE_PAYMENTS_DRIVER=none` and block mock payments/demo routes in production.
- **Health Endpoints (`app/Http/Controllers/HealthController.php`):**
  - `GET /up` (Laravel built-in), `GET /health/live` (`L18-24`, dependency-free), and `GET /health` (`L30+`, checks DB, cache, and private `report_photos` disk without exposing secrets or external paid APIs).

---

## 3. Findings by Severity

### CRITICAL
- **None.**

### HIGH
1. **Unselected Hosting/DB & Unexecuted Live Staging Stack (Unverified Assumption):**
   - Oracle MySQL 8.0 and PostgreSQL 15+ remain unexecuted locally; live Redis, SMTP, Turnstile, ORS, Gemini, Supervisor `queue:work`, and cron `schedule:run` have not yet been verified together on a staging host.
2. **`NightlifePreflight` Live Gemini Gate & `EnsureTurnstile` Fail-Closed Behavior:**
   - `NightlifePreflight.php:100-116` fails (`exit 1`) in `APP_ENV=production` if `GEMINI_API_KEY` is missing or the live Gemini API call fails (even though `ReportAnalyzer` falls back cleanly to `LocalAnalyzer`). Automated deploy pipelines should not blindly abort/roll back releases on transient Gemini 503s.
   - `EnsureTurnstile.php:15-32` fails closed in `APP_ENV=production` whenever `TURNSTILE_SECRET` is empty.

### MEDIUM
1. **Missing `php artisan queue:restart` & Failed-Job Recovery in Runbook:**
   - `PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md` does not instruct operators to run `php artisan queue:restart` after deploying new code (leaving existing `queue:work` daemons executing stale code in memory) and omits `queue:failed` / `queue:retry` triage steps.
2. **Backup Encryption & Concrete Restore Commands Missing from Runbook:**
   - `PROVIDER_NEUTRAL_DEPLOYMENT_RUNBOOK.md` shows `mysqldump`/`pg_dump` creation, but omits concrete off-host encryption (`gpg`/KMS) and exact restore commands (`gunzip`/`mysql` or `pg_restore`).
3. **`ADMIN_PASSWORD` Removal vs. `config:cache` Ordering Trap:**
   - `PRODUCTION_ENVIRONMENT_REFERENCE.md` advises removing `ADMIN_PASSWORD` from `.env` after `admin:sync`; if done *after* `php artisan config:cache` without re-caching, `bootstrap/cache/config.php` retains the old value in cached config. (`AdminSync.php:17` safely skips sync if either is blank.)
4. **CSP `'unsafe-inline'` / `'unsafe-eval'` (`SecurityHeaders.php:47-48`):**
   - Documented post-launch Vite/Alpine refactor; weakens defense-in-depth if an injection sink were ever introduced.

### LOW
1. **Undocumented `config/nightlife.php` Variables in Environment Reference:**
   - `NIGHTLIFE_EXPORT_REQUIRE_REAUTH` (`L27`), `NIGHTLIFE_MAX_ACTIVE_TIMERS` (`L75`), `NIGHTLIFE_MAX_ACTIVE_TRIPS` (`L76`), and `NIGHTLIFE_AVG_SPEED_KMH` (`L117`) exist in `config/nightlife.php` with safe defaults (`false`, `1`, `1`, `20`) but are omitted from `PRODUCTION_ENVIRONMENT_REFERENCE.md`.
2. **Synchronous `AlertService::notifyContacts()` Latency:**
   - Bounded by contact limit (`ContactLimitTest`), requires PHP `max_execution_time >= 60s` for worst-case Telegram timeouts (5 × 8s).
3. **`TRUSTED_PROXIES` Dependency for Rate Limiters:**
   - `telegram-webhook` (`120/min`) and `vendor-register` (`10/min`) rely on accurate `TRUSTED_PROXIES` behind a reverse proxy so `$request->ip()` is not the proxy IP.

---

## 4. Actual vs. Documented Deployment Requirements

- **Matches verified:** PHP `>= 8.2`, required extensions (`bcmath`, `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `gd`, `mbstring`, `openssl`, `pdo_mysql`/`pdo_pgsql`, `tokenizer`, `xml`, `zip`, `zlib`), Vite `npm run build`, `storage:link`, `migrate --force`, `admin:sync`, `config:cache`, `route:cache`, `view:cache`, `schedule:run`, `queue:work`, and `nightlife:preflight` all match actual project files and Artisan commands.
- **Discrepancies to note:** Add `queue:restart` during deploy, re-run `config:cache` if `ADMIN_PASSWORD` is removed from `.env`, and document `NIGHTLIFE_EXPORT_REQUIRE_REAUTH` / `MAX_ACTIVE_TIMERS` / `MAX_ACTIVE_TRIPS` / `AVG_SPEED_KMH` defaults.

---

## 5. External API Dependency & Outage Matrix

| External Service | When Unavailable / Unconfigured | Preflight Impact in Prod |
|---|---|---|
| **Gemini AI** (`GEMINI_API_KEY`) | Deterministic fallback to `LocalAnalyzer` + `needs_review = true` (circuit breaker `3` failures / `10` min). | **Fails `nightlife:preflight`** if key missing or live ping fails. |
| **OpenRouteService** (`ORS_API_KEY`) | Falls back to OSRM/Haversine distance scoring. | **Fails `nightlife:preflight`** if `routing_driver=ors` lacks key. |
| **Cloudflare Turnstile** (`TURNSTILE_*`) | **Fails closed** (`503`/validation error) on protected forms in `APP_ENV=production`. | Not checked by `nightlife:preflight` (runtime enforcement). |
| **Telegram Bot / HTTP SMS / SMTP** | `AlertService` logs `AlertDelivery` `failed`, surfaces failure in SOS UI, prompts manual SMS/WhatsApp/999. | `MAIL_MAILER=log`/`array` fails `nightlife:preflight`. |
| **Open-Meteo / TomTom / Google Places / RSS** | Degrade gracefully (`null`/`[]`) with `LogRedactor::sanitize()` scrubbing. | Optional; no preflight failure. |

---

## 6. Backup, Recovery, Security & Operational Readiness

- **Backup & Recovery:** `mysqldump --single-transaction` / `pg_dump --format=custom` + private `storage/app/private/{incident_photos,venue_claims}` + `storage/app/public/vendor-qr` backups must be encrypted off-host and tested via periodic isolated restores. `2026_12_07_000004` must be treated as **forward-only** once `>11`-char E.164 phones exist.
- **Security & Privacy:** Auth, RBAC, two-way vendor/citizen firewall, EXIF/MIME sanitization, private `report_photos` serving, coarsened heatmap coordinates, `AccountDeletionService`, `LogRedactor`, and `NL.esc` are all verified.
- **Small Initial Bangladesh Public Launch:** Ready for initial free launch on **MariaDB 10.4.32+** once hosting, `.env` secrets, `TRUSTED_PROXIES`, `queue:work` + `queue:restart`, `schedule:run`, and off-host encrypted backups are provisioned and validated in staging.

---

## 7. Prioritized Remediation Roadmap (Pre-Cutover)

1. **P0 (Staging Gate):** Select host & DB (`MariaDB 10.4+` recommended; run full Batch 3 checks if selecting `MySQL 8.0` or `PostgreSQL 15+`), provision production `.env` secrets (`TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, `MAIL_*`, `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE=true`, `NIGHTLIFE_USE_QUEUE=true`), start `queue:work` + `schedule:run`, and verify `nightlife:preflight` exits `0`.
2. **P1 (Runbook Polish — Non-Code):** Add `php artisan queue:restart`, `queue:failed`/`queue:retry`, concrete restore + encryption commands, and `config:cache`-after-`ADMIN_PASSWORD`-removal ordering to the deployment docs.
3. **P2 (Post-Launch):** Migrate inline Blade scripts to Vite to drop `'unsafe-inline' 'unsafe-eval'` from CSP, and consider async SOS fan-out with delivery-status polling.

---

## 8. Explicit Deployment Recommendation

**NO-GO FOR IMMEDIATE PUBLIC CUTOVER — GO FOR STAGING PROVISIONING & PRE-LAUNCH EXECUTION.**  
NightLifeBD has **zero critical code or security blockers** for an initial free launch (`NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`), but public cutover must wait until hosting/DB selection, staging verification, `queue:restart` / backup-restore runbook updates, and live `nightlife:preflight` pass are completed.
