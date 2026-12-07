# NightLifeBD — Phase 9, Batch 7: Render Staging Acceptance Checklist

**Date:** 2026-12-07

Every item below must pass in **Render Staging** before any public production cutover:

- [ ] **Docker & HTTP:** `Dockerfile` builds cleanly on Render; `nightlifebd-web` binds `$PORT` and passes `GET /health/live`, `GET /up`, and `GET /health` (`200 OK`).
- [ ] **PostgreSQL 15+ Compatibility:** All 43 migrations apply cleanly (`php artisan migrate --force`), `Phase8Batch3CRollbackSafetyTest` / `Phase8Batch3RemediationTest` / full `php artisan test` pass against an isolated staging PostgreSQL 15+ database, and `PortableQuery::ilike()` + `Admin\DashboardController` + `Vendor\DashboardController` render without SQL errors.
- [ ] **Private S3 Storage & Streaming:** Uploading an incident photo, venue claim PDF/image, and vendor Bangla QR writes to the private S3 bucket (`Block Public Access` enabled); direct unauthenticated S3 URLs are denied; `/reports/photos/{photo}` and `/vendors/{vendor}/bangla-qr` enforce `403` for unauthorized callers and stream `200` to authorized callers; `AccountDeletionService` and `nightlife:prune-retention` delete S3 objects cleanly.
- [ ] **Queue, Scheduler & Redis:** `nightlifebd-worker` processes `AnalyzeReportJob`; `nightlifebd-scheduler` executes `* * * * * php artisan schedule:run` and populates `nightlife:scheduler-heartbeat` in Redis.
- [ ] **Proxy, HTTPS & Security Headers:** `TRUSTED_PROXIES` resolves real client IPs (`$request->ip()`) and `$request->isSecure() === true`; `SESSION_SECURE_COOKIE=true`, `Strict-Transport-Security`, and `Content-Security-Policy` headers are present.
- [ ] **Preflight & Guardrails:** `php artisan nightlife:preflight` exits `0` with **zero warnings and zero failures**; `NIGHTLIFE_PAYMENTS_DRIVER=none` and `NIGHTLIFE_DEMO_ENABLED=false` are active; paid ticket/booth attempts fail safely without settlement; demo routes return `404`.
- [ ] **Backup & Restore Drill:** Trigger a Render PostgreSQL snapshot and verify restore into a scratch database.
