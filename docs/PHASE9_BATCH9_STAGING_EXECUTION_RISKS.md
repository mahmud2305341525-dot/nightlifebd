# NightLifeBD — Phase 9, Batch 9: Staging Execution Risks

**Date:** 2026-12-07

1. **Acceptance Checklist Executability Gap (LOW — Process Clarification):**
   - `PHASE9_BATCH7_STAGING_ACCEPTANCE_CHECKLIST.md:8` lists running `php artisan test` against PostgreSQL 15+. Because `.dockerignore` excludes `tests/` and `Dockerfile` runs `composer install --no-dev`, `phpunit` is **not** present inside the Render container.
   - *Mitigation:* Run `php artisan migrate --force`, `migrate:status`, `nightlife:preflight`, and live HTTP checks inside `nightlifebd-web` Shell, and run the `php artisan test` PHPUnit suite against PostgreSQL 15+ from a CI runner or local/staging dev container with dev dependencies installed.
2. **Untested Infrastructure Boundaries (HIGH until executed in staging):**
   - `Dockerfile` build/boot, live **PostgreSQL 15+** runtime execution, and live external **S3/R2** bucket operations remain unverified locally.
3. **External Integration Gates for `nightlife:preflight` & Forms (MEDIUM):**
   - `NightlifePreflight` fails in `APP_ENV=production` if `ORS_API_KEY` or `GEMINI_API_KEY` is missing/unreachable, or before `nightlife:scheduler-heartbeat` runs; `EnsureTurnstile` fails closed without `TURNSTILE_SECRET`.
4. **Provider-Specific S3 / SMTP Keys (LOW):**
   - `PRIVATE_S3_USE_PATH_STYLE_ENDPOINT` and `MAIL_SCHEME` must be added manually in Render Dashboard if required by the chosen S3/SMTP provider.
