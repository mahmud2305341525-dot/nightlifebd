# NightLifeBD — Phase 9, Batch 8: Render Staging GO / NO-GO Decision

**Date:** 2026-12-07  
**Verdict:** **GO FOR RENDER STAGING PROVISIONING ONLY** *(Not a production-readiness declaration)*

---

## 1. Decision Summary

It is **safe to begin Render staging provisioning** using `render.yaml`, `Dockerfile`, and `docs/PHASE9_BATCH7_RENDER_STAGING_EXECUTION_GUIDE.md`:
- Application code, security hardening, payment-disabled guardrails (`NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false`), and S3 streaming are verified locally (**477 passed, 3,615 assertions** on `SQLite 3.39.2` and strict `MariaDB 10.4.32`).
- Zero Critical code or Blueprint defects remain.

---

## 2. Verified vs. Unverified Infrastructure

- **Verified Locally:** Laravel app logic, RBAC, XSS/EXIF/privacy protections, SQLite `3.39.2` & strict `MariaDB 10.4.32` (477 tests), Pint, `composer audit` (0), `npm audit` (0), Vite build, `config:cache`, `route:cache`, and mocked S3 streaming (`StorageStream`).
- **Unverified (Must Be Proven in Render Staging):**
  1. `Dockerfile` build, Nginx + PHP-FPM boot, `$PORT` binding, and `/health/live`.
  2. **PostgreSQL 15+** (`nightlifebd-db`) full 43-migration cycle, constraints, locking, and test suite.
  3. Live **S3/R2** private bucket `put`/`readStream`/`delete` and `403` isolation.
  4. Live `nightlifebd-worker` (`queue:work`), `nightlifebd-scheduler` (`schedule:run`), `nightlifebd-redis`, SMTP, Turnstile, ORS, Gemini, and `TRUSTED_PROXIES`.

---

## 3. Blockers Before Staging Deploy vs. Post-Deploy Staging Checks

### Must Be Completed Before Triggering First Blueprint Deploy
1. Commit and push Phase 9 changes to the target staging branch.
2. Provision a private S3/R2 bucket (`Block Public Access` enabled) and generate `APP_KEY` (`php artisan key:generate --show` -> `base64:...`).
3. Populate all required `sync: false` secrets/env vars in `nightlifebd-shared` (`APP_KEY`, `APP_URL`, `CORS_ALLOWED_ORIGINS`, `TRUSTED_PROXIES`, `PRIVATE_S3_*`, `MAIL_*`, `TURNSTILE_*`, `ORS_API_KEY`, `GEMINI_API_KEY`, bootstrap `ADMIN_EMAIL`/`ADMIN_PASSWORD`).

### Checks Completed Only After Staging Deploy
1. Run `php artisan admin:sync` in `nightlifebd-web` Shell, then immediately remove `ADMIN_PASSWORD` and redeploy.
2. Verify `/health/live`, `/up`, `/health`, `php artisan migrate:status`, and `php artisan nightlife:preflight` (exit `0`).
3. Execute every item in `docs/PHASE9_BATCH7_STAGING_ACCEPTANCE_CHECKLIST.md` (including PostgreSQL 15+ verification, live private S3 upload/stream/`403`/delete, queue/scheduler heartbeat, and backup/restore drill) before considering any production cutover.

---

## 4. Final Step-by-Step Recommendation
1. Provision Render paid Starter+ staging Blueprint (`render.yaml`) + private S3/R2 bucket with `NIGHTLIFE_PAYMENTS_DRIVER=none` and `NIGHTLIFE_DEMO_ENABLED=false`.
2. Complete post-deploy `admin:sync` + `ADMIN_PASSWORD` removal + redeploy.
3. Run the full `PHASE9_BATCH7_STAGING_ACCEPTANCE_CHECKLIST.md` validation in staging before requesting production launch sign-off.
