# NightLifeBD — Phase 4 Performance, Scalability & Architecture Remediation Report

**Date**: December 1, 2026  
**Scope**: Complete Phase 4 performance, scalability, and architecture remediation across database indexes, N+1 elimination, caching strategy, queue/scheduler reliability, API efficiency, frontend assets, memory management, and health checks.  
**Status**: Completed & Verified (all Phase 1 security, Phase 2 payment, and Phase 3 privacy protections preserved intact).

---

## 1. Original Performance Audit

A full baseline audit of controllers, models, services, middleware, Blade layouts, migrations, database indexes (`PRAGMA index_list`), `EXPLAIN QUERY PLAN` outputs, queue jobs, and synthetic end-to-end request metrics was recorded prior to optimization in `docs/PHASE4_PERFORMANCE_AUDIT.md` (Findings `P4-01` through `P4-13`).

## 2. Confirmed Bottlenecks

1. **`GET /dashboard` HTTP 500 & Full Venue Table Load (`P4-01`)**: `DashboardController::__invoke()` loaded `featuredEvents` without `venue.scores`, causing `Model::preventLazyLoading()` to throw `500 LazyLoadingViolationException` whenever upcoming events referenced a venue. Separately, it loaded every approved venue + all scores into PHP just to display 4 caution venues.
2. **Missing Relational & Scheduler Indexes (`P4-02`)**: `EXPLAIN QUERY PLAN` showed full `SCAN` operations on `trip_pings(trip_id, id)`, `event_ticket_tiers(event_id)`, `safety_timers(confirmed_at, alerted_at, due_at)`, `audit_logs(created_at)` (+ `USE TEMP B-TREE`), and sub-optimal index selection on `report_photos(report_id, is_public)`.
3. **Synchronous Blocking External Calls in Public `/health` (`P4-03`)**: `HealthController::__invoke()` made up to three synchronous 8-second HTTP requests (`Gemini`, `OpenRouteService`, `Telegram /getMe`) per load-balancer probe and exposed `queue_pending`/provider state publicly.
4. **Unpaginated Lists (`P4-04`)**: `VenueController::index()` bypassed DB pagination when filtering by `?badge=`; `Admin\VenueModerationController::index()` and `Partner\VenueController::index()` called unpaginated `->get()`.
5. **Admin & Partner Query Explosion (`P4-05`, `P4-06`)**: `Admin\DashboardController` executed 28 queries and `IncidentEvaluationService::evaluateProductionDecisions()` hydrated full `Report` rows including large JSON `embedding` columns unchunked; `AiTaskService::usageSummary()` fetched all recent rows instead of aggregating in SQL; `Partner\DashboardController` ran redundant `whereHas('event')` subqueries.
6. **Missing Public Read Caching (`P4-07`)**: Homepage `welcome.blade.php` executed 3 uncached `COUNT(*)` queries inline; `VenueController`, `EventController`, `PlannerController`, `RouteController`, `ReportController`, `SafetyController`, and `HeatmapController` repeatedly queried static/catalog tables and area lists.
7. **Layout Contact Query Duplication (`P4-08`)**: `partials/sos.blade.php` queried `emergency_contacts` even when controllers like `SafetyController::sosPage()` had already queried them.
8. **Queue & Cron Concurrency Gaps (`P4-09`)**: `AnalyzeReportJob` lacked `ShouldBeUnique`, `$timeout`, `$tries > 1`, and `backoff()`; `CheckSafetyTimers` and `CheckStaleTrips` processed unchunked without atomic row claims or `->withoutOverlapping()` schedule locks.
9. **Export Double Memory Allocation (`P4-12`)**: `DataPrivacyController::export()` held `$data`, `$json`, and a duplicate disk-read `$payload` string in memory concurrently.

## 3. Root Causes

- Eager-loading mismatch against `AppServiceProvider`'s `Model::preventLazyLoading()`.
- Initial migrations omitting composite/lookup indexes on high-churn child tables (`trip_pings`, `event_ticket_tiers`, `safety_timers`).
- In-PHP filtering of computed bucket badges (`VenueController`) instead of relational `venue_scores` constraints.
- Lack of separation between liveness, public readiness, and staff upstream diagnostics in `HealthController`.
- Absence of a driver-agnostic read-through public cache with model mutation invalidation.

## 4. Files Modified / Added

### Added
- `database/migrations/2026_12_01_000006_add_performance_indexes.php`
- `app/Support/PublicCatalogCache.php`
- `tests/Feature/Phase4PerformanceAndArchitectureTest.php`
- `docs/PHASE4_PERFORMANCE_AUDIT.md`
- `docs/PHASE4_PERFORMANCE_REMEDIATION_REPORT.md`

### Modified
- `app/Http/Controllers/DashboardController.php`
- `app/Http/Controllers/VenueController.php`
- `app/Http/Controllers/EventController.php`
- `app/Http/Controllers/PlannerController.php`
- `app/Http/Controllers/RouteController.php`
- `app/Http/Controllers/ReportController.php`
- `app/Http/Controllers/SafetyController.php`
- `app/Http/Controllers/HeatmapController.php`
- `app/Http/Controllers/HealthController.php`
- `app/Http/Controllers/DataPrivacyController.php`
- `app/Http/Controllers/Admin/DashboardController.php`
- `app/Http/Controllers/Admin/VenueModerationController.php`
- `app/Http/Controllers/Partner/DashboardController.php`
- `app/Http/Controllers/Partner/VenueController.php`
- `app/Services/AiTaskService.php`
- `app/Services/IncidentEvaluationService.php`
- `app/Services/SafetyScoreService.php`
- `app/Jobs/AnalyzeReportJob.php`
- `app/Console/Commands/CheckSafetyTimers.php`
- `app/Console/Commands/CheckStaleTrips.php`
- `app/Providers/AppServiceProvider.php`
- `routes/web.php` & `routes/console.php`
- `config/nightlife.php` & `.env.example`
- `resources/views/welcome.blade.php`, `resources/views/partials/sos.blade.php`, `resources/views/admin/venues.blade.php`, `resources/views/partner/venues/index.blade.php`, `resources/views/venues/show.blade.php`, `resources/views/reports/mine.blade.php`, `resources/views/admin/reports.blade.php`

## 5. Database Index Changes

Migration `2026_12_01_000006_add_performance_indexes.php` added non-destructive indexes verified via SQLite `EXPLAIN QUERY PLAN`:
- `trip_pings(trip_id, id)` -> `SEARCH trip_pings USING INDEX trip_pings_trip_id_id_index (trip_id=?)`
- `event_ticket_tiers(event_id)` -> `SEARCH event_ticket_tiers USING INDEX event_ticket_tiers_event_id_index (event_id=?)`
- `safety_timers(user_id, confirmed_at, alerted_at, due_at)` & `safety_timers(confirmed_at, alerted_at, due_at)` -> `SEARCH safety_timers USING INDEX safety_timers_due_pending_idx`
- `report_photos(report_id, is_public)` -> `SEARCH report_photos USING INDEX report_photos_report_public_idx`
- `audit_logs(created_at)` & `audit_logs(user_id, created_at)` -> `SCAN audit_logs USING INDEX audit_logs_created_at_index` (eliminated `TEMP B-TREE`)
- `alert_deliveries(created_at)` & `alert_deliveries(user_id, created_at)`
- `events(status, ends_at, starts_at)` & `reports(user_id, status, created_at)`

## 6. Query Optimizations

- Converted `VenueController::index()` `?badge=` filter from full-table PHP filtering to SQL `whereHas('scores', ...)` / `whereDoesntHave('scores', ...)` + `paginate(12)`.
- Consolidated `Admin\DashboardController` `Venue`, `User`, and `VenueOwnerProfile` counts into single conditional aggregate queries (`SUM(CASE WHEN ...)`).
- Converted `Partner\DashboardController` duplicate `whereHas('event')` `ticketsSold` + `ticketRevenue` sums into one `whereIn('event_id', ...)` conditional aggregate query and reused eager-loaded `events` for `upcoming_events`.
- Updated `AiTaskService::usageSummary()` to compute counts and average latency directly in SQL.
- Updated `IncidentEvaluationService::evaluateProductionDecisions()` to project only needed columns (`['id', 'category', 'ai_category', 'severity', 'ai_severity', 'analysis_source']`) and stream via `chunkById(500)`.
- Updated `SafetyScoreService::recalcAll()` to process approved venues in `chunkById(50)` chunks.

## 7. N+1 Query Improvements

- Fixed `DashboardController` `LazyLoadingViolationException` by eager-loading `'venue.scores'` on `featuredEvents` and scoping caution-venue scores strictly to `$bucket`.
- Scoped `VenueController::index()` `scores` eager load to `$bucket` only and combined `VenueController::show()` aggregate loading cleanly (`with('scores')->withAvg(...)->withCount(...)`).
- Eliminated duplicate `emergency_contacts` query on `/sos` by reusing `$user->loadMissing('emergencyContacts')` inside `resources/views/partials/sos.blade.php`.
- Added DB pagination (`paginate(20)->withQueryString()`) on `Admin\VenueModerationController::index()` and `Partner\VenueController::index()`.

## 8. Caching Strategy & Invalidation Rules

- Introduced `App\Support\PublicCatalogCache` using Laravel's driver-agnostic `Cache::remember()` (`TTL` configurable via `NIGHTLIFE_CATALOG_CACHE_TTL`, default `300s`):
  - **Cached Public Items**: `welcomeStats()` (homepage counts), `venueAreas()`, `eventAreas()`, `approvedPublicVenues()`, `approvedVenuesForReporting()`, `cautionVenues($bucket)` (`min(180, ttl)`), `safeHavens()`, and versioned `HeatmapController` `/api/heat` + `/api/feed` responses (`30s` + HTTP `Cache-Control: public, max-age=30`).
  - **Automatic Invalidation**: Model listeners registered in `AppServiceProvider::boot()` immediately clear/bump relevant cache keys on `saved`/`deleted` for `Venue`, `VenueScore`, `Event`, `Report`, `DarkSpot`, `SafeHaven`, and `User` creation/deletion.
  - **Never Cached**: User-specific emergency contacts, live trips/locations, personal exports, authorization/RBAC decisions, payment states, or live ticket tier `booked_count` availability.

## 9. Queue & Scheduler Improvements

- Hardened `AnalyzeReportJob`: implements `ShouldBeUnique` (`analyze-report-{id}`, `$uniqueFor = 120`), `$tries = 3`, `$timeout = 60`, `$maxExceptions = 2`, `backoff() => [10, 30]`, and safe non-PII logging in `failed()`.
- Hardened `CheckSafetyTimers` & `CheckStaleTrips` with `chunkById(100)` + atomic conditional `UPDATE ... WHERE alerted_at IS NULL` / `stale_alerted_at IS NULL` claims before external notification dispatch, preventing duplicate alerts across concurrent workers.
- Added `->withoutOverlapping()` to scheduled tasks in `routes/console.php`.

## 10. Architecture Refactoring

- Extracted centralized cache/invalidation rules into `app/Support/PublicCatalogCache.php` without inventing unnecessary repository layers or altering route/controller signatures.
- Unified `HeatmapController::feed()` category label lookup with `Report::categoryLabel()`.

## 11. Frontend Optimizations

- Added `loading="lazy" decoding="async"` to photo thumbnail `<img>` tags across `venues/show.blade.php`, `reports/mine.blade.php`, and `admin/reports.blade.php`.
- Verified production Vite bundle compilation cleanly (`npm run build`: `app-aUAaD8s1.css` `98.00 kB`, `app-WC-ZjLzv.js` `106.90 kB` in `2.73s`).

## 12. Health Check & Monitoring Changes

- `GET /health/live` (`HealthController::live`): Zero-dependency liveness probe (0 DB queries, `0.86ms`).
- `GET /health` (`HealthController::__invoke`): Fast readiness probe verifying `database`, `cache`, and private `storage` only — zero synchronous external HTTP requests and zero disclosure of internal queue counts or third-party integration status.
- `GET /admin/system-health` (`HealthController::details`): Protected by `['auth', 'not_banned', 'role:safety_admin|super_admin']`, providing scheduler heartbeat, queue pending count, mail/SMS readiness, and 60s-cached upstream provider checks (`Gemini`, `ORS`, `Telegram`).

## 13. Performance Measurements (Before vs After, Synthetic SQLite Workload)

| Workflow | Baseline (Before) | Post-Fix Cold Cache | Post-Fix Warm Cache | Impact |
|---|---:|---:|---:|---|
| `GET /dashboard` | **HTTP 500** (`2,681.96ms`, `1.19MB`, 9 SQL) | **HTTP 200** (`27.01ms`, `49.8KB`, 11 SQL) | **HTTP 200** (`16.33ms`, `49.8KB`, 8 SQL) | Fixed crash + 99% faster vs 500 trace |
| `GET /` (welcome) | `104.75ms`, 3 SQL | `119.23ms`, 3 SQL | **`7.86ms`, 0 SQL** | 0 DB queries on warm hits |
| `GET /venues?badge=safe` | `32.69ms`, **`83,595` B** (4 SQL, unpaginated) | `23.07ms`, **`56,599` B** (4 SQL, paginated) | **`20.13ms`, `56,599` B** (3 SQL) | DB-paginated; payload bounded |
| `GET /venues/{id}` | `35.39ms`, 11 SQL | `46.13ms`, 10 SQL | **`18.26ms`, 9 SQL** | Reduced aggregate queries |
| `GET /events` | `22.81ms`, 7 SQL | `22.78ms`, 7 SQL | **`16.82ms`, 5 SQL** | Cached area filter |
| `GET /sos` | `19.81ms`, 2 SQL | `20.15ms`, **1 SQL** | **`12.45ms`, 0 SQL** | Eliminated duplicate contact query |
| `GET /partner/dashboard` | `40.07ms`, 15 SQL | `43.25ms`, 13 SQL | **`35.50ms`, 11 SQL** | Combined booking aggregates |
| `GET /admin` | `57.37ms`, 28 SQL | `54.33ms`, 23 SQL | **`31.09ms`, 22 SQL** | Consolidated user/venue/AI queries |
| `GET /api/heat` | — | `18.04ms`, 4 SQL | **`1.86ms`, 0 SQL** | 30s versioned cache + headers |
| `GET /api/feed` | — | `3.80ms`, 2 SQL | **`1.39ms`, 0 SQL** | 30s versioned cache + headers |
| `GET /health/live` | — | `0.94ms`, **0 SQL** | **`0.86ms`, 0 SQL** | Instant container liveness |
| `GET /health` | Blocked on external HTTP if keys set | `22.17ms`, **0 DB queries** | **`6.57ms`, 0 DB queries** | Zero blocking external HTTP calls |
| Peak PHP Memory | `50.00 MB` (skewed by 500 error page) | `48.00 MB` | `48.00 MB` | Reduced memory footprint |
| Full `php artisan test` | `51.59s` (332 tests) / `48.56s` (346 tests) | `32.23s`–`49.61s` (**353 tests**) | — | Full security/privacy/perf suite faster overall |

## 14. Tests Added

7 comprehensive regression tests in `tests/Feature/Phase4PerformanceAndArchitectureTest.php`:
1. `test_dashboard_loads_without_lazy_loading_violation_when_events_have_venues_and_scores`
2. `test_venue_badge_filtering_and_moderation_lists_are_paginated_in_database`
3. `test_public_catalog_and_heatmap_caches_populate_and_invalidate_on_mutations`
4. `test_emergency_data_cache_isolation_and_safe_haven_cache_invalidation`
5. `test_analyze_report_job_implements_uniqueness_retries_timeout_and_safe_failure_state`
6. `test_health_endpoints_separate_liveness_readiness_and_authorized_diagnostics`
7. `test_admin_and_partner_dashboards_remain_bounded_and_accurate`

## 15. Exact Post-Fix Test & Quality Results

- **PHP Syntax Check (`php -l`)**: 0 syntax errors across all modified/added PHP files.
- **Blade View Cache (`php artisan view:cache; php artisan view:clear`)**: Passed cleanly.
- **Frontend Production Build (`npm run build`)**: Passed cleanly (`2.73s`).
- **Laravel Pint (`vendor\bin\pint --test tests/Feature/Phase4PerformanceAndArchitectureTest.php app database routes`)**: Passed (`{"tool":"pint","result":"passed"}`).
- **Migration Verification (`2026_12_01_000006`)**: `migrate`, `migrate:rollback --step=1`, and re-`migrate` passed cleanly (`44.69ms` / `66.22ms` / `48.97ms`).
- **Complete Test Suite (`php artisan test`)**: **353 passed (1,715 assertions)**, **0 failures**, **0 skipped**, Duration: **49.61s**.

## 16. Remaining Bottlenecks & Limitations

- **SQLite vs MySQL Production Concurrency**: Synthetic benchmarks ran against SQLite `:memory:` with 40 venues / 60 reports; under high write concurrency in production, MySQL 8+ / MariaDB with InnoDB is required (note `AppServiceProvider` + `config/database.php` already support MySQL seamlessly).
- **Geocoding / Spatial Radius Prefiltering**: `ReportAnalyzer::findDuplicateReports()` and `SafetyController::nearest()` still refine Haversine distance in PHP over candidate sets; at >10,000 havens or dense citywide free-standing reports, bounding-box SQL prefiltering on `SafeHaven` (`whereBetween lat/lng`) and spatial/Redis vector search (`NIGHTLIFE_DUPLICATE_VECTOR_STORE`) should be adopted.
- **Cache Driver in Single-Server vs Multi-Node Production**: Default `.env.example` uses `CACHE_STORE=database` / `SESSION_DRIVER=database`; multi-worker production deployments should configure Redis (`CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`) to maximize cache hit latency and offload `AnalyzeReportJob` (`NIGHTLIFE_USE_QUEUE=true`).

## 17. Production Configuration Requirements

- `NIGHTLIFE_USE_QUEUE=true` with Supervisor managing `php artisan queue:work --tries=3 --timeout=60`
- System cron running `* * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1`
- `NIGHTLIFE_CATALOG_CACHE_TTL=300` (adjust higher if catalog updates are infrequent)
- `APP_DEBUG=false`, `NIGHTLIFE_DEMO_ENABLED=false`, `NIGHTLIFE_PAYMENTS_DRIVER=none` (until real gateway integration), Redis recommended for cache/session/queue in multi-instance setups.

## 18. Deployment & Rollback Instructions

### Deployment
```bash
git pull origin main
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
```

### Rollback
- **Database Index Migration Only**:
  ```bash
  php artisan migrate:rollback --step=1 --force
  php artisan cache:clear
  ```
- **Full Database Restoration** (if needed before schema rollback): Restore pre-Phase-4 SQLite backup from `database/backups/database.sqlite.remediation_p4_backup` (or production DB snapshot).
