# NightLifeBD — Phase 9, Batch 9: Final Render Staging Safety Audit

**Audit Date:** 2026-12-07  
**Mode:** Strict Read-Only Audit (zero edits to code, config, Docker files, migrations, tests, `.env`, or Render services)  
**Target:** `C:\capstone demo 2\nightlifebd-main` (`Laravel 12.75.0`, `PHP 8.2.12`)  
**Guardrails Confirmed:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`

---

## 1. Blueprint Service & Safety Verification (`render.yaml`)

| Service | Type / Plan | Verified Safety Properties |
|---|---|---|
| `nightlifebd-web` | `web` / `starter` (Docker) | Sole runner of `preDeployCommand: php artisan migrate --force` (prevents concurrent migration races); `healthCheckPath: /health/live`; binds dynamic `$PORT`; runs `config:cache`, `route:cache`, `view:cache`. |
| `nightlifebd-worker` | `worker` / `starter` (Docker) | Runs `php artisan queue:work --tries=3 --sleep=3 --timeout=90`; shares `nightlifebd-shared` (`APP_KEY`), `DB_URL`, and `REDIS_URL`; does not run migrations. |
| `nightlifebd-scheduler` | `cron` / `starter` (`* * * * *`) | Runs `php artisan schedule:run`; `entrypoint.sh` skips `route:cache`/`view:cache` on cron ticks; updates `nightlife:scheduler-heartbeat` in Redis. |
| `nightlifebd-db` | PostgreSQL / `basic-256mb` | Paid plan avoids 30-day free-tier expiration and enables automated backups; mapped to `DB_URL` across all 3 compute services. |
| `nightlifebd-redis` | Key Value / `starter` | Paid plan persists across restarts; `ipAllowList: []` restricts access to internal Render services; mapped to `REDIS_URL`. |

---

## 2. Deployment, Operational & Cost Safety Summary

- **Shared `APP_KEY` & Secrets:** `APP_KEY` (`sync: false`, `base64:...`), `PRIVATE_S3_*`, `MAIL_*`, `TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, and `TRUSTED_PROXIES` live in `nightlifebd-shared` (`envVarGroups`), guaranteeing identical keys across Web, Worker, and Cron with zero secrets baked into `Dockerfile`.
- **Admin Bootstrap:** `php artisan admin:sync` runs manually once in `nightlifebd-web` Shell, followed by removing `ADMIN_PASSWORD` from `nightlifebd-shared` and redeploying so `bootstrap/cache/config.php` does not retain it.
- **Storage & Ephemeral Safety:** `REPORT_PHOTOS_DRIVER=s3`, `PRIVATE_STORAGE_DRIVER=s3`, and `VENDOR_QR_DRIVER=s3` route all persistent user uploads (`report_photos`, `venue_claims`, `private_exports`, `vendor-qr`) to private S3-compatible storage (`LogRedactor` + `LOG_CHANNEL=stderr`).
- **Health & Rollback:** `/health/live` (liveness), `/up`, and `/health` (DB + cache + storage) expose zero secrets; code rollback uses Render's previous deploy while `2026_12_07_000004` remains forward-only once `>11`-char phones exist (restore DB snapshot before rolling back schema).
- **Cost & Duplicate Services:** No duplicate services exist in `render.yaml`; all 5 Render resources + external private S3/R2 storage require paid plans for always-on/persistent staging & production parity.

---

## 3. Verified Local Results vs. Render Staging Checks

- **Verified Locally:** **477 passed (3,615 assertions)** on `SQLite 3.39.2` and strict `MariaDB 10.4.32`, Pint, `composer audit` (0), `npm audit` (0), Vite build, `config:cache`, `route:cache`, `git diff --check`, and mocked S3 streaming.
- **Must Be Performed on Render / PG Staging:** `Dockerfile` build + `$PORT` boot + `/health/live`, live **PostgreSQL 15+** migrations & tests (run from CI/dev host with `tests/` + `phpunit`, since `Dockerfile` excludes `tests/` and `--no-dev`), live S3/R2 bucket operations, `queue:work` + `schedule:run` heartbeat, `nightlife:preflight` (exit `0`), and backup/restore drill.

**Verdict:** `GO FOR STAGING PROVISIONING`
