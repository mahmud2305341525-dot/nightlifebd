# NightLifeBD — Phase 4 Performance, Scalability & Architecture Audit Baseline

**Date**: December 1, 2026  
**Baseline Codebase**: NightLifeBD (Phase 1, Phase 2, Phase 3 verified cleanly; **346 tests / 1,648 assertions passing**).  
**Pre-Phase-4 Backup**: `database/backups/database.sqlite.remediation_p4_backup`  
**Audit Scope**: Controllers, Models/Eager Loading, Services, Database Indexes & `EXPLAIN QUERY PLAN`, Queue Jobs & Console Commands, API Responses, Blade Layouts/Frontend Assets, Health Probes, and Resource/Memory Usage.

---

## 1. Baseline Benchmark Metrics (Synthetic Workload, SQLite `:memory:`, 40 Venues, 60 Reports, 15 Events, 80 Pings)

| Endpoint | Status | SQL Queries | SQL Time (ms) | Total Time (ms) | Payload (bytes) | Notes |
|---|---:|---:|---:|---:|---:|---|
| `GET /` (welcome) | 200 | 3 | 0.15 | 104.75 | 25,876 | Executes 3 uncached `COUNT(*)` queries directly in Blade |
| `GET /venues` | 200 | 6 | 0.65 | 42.72 | 57,060 | Runs uncached `DISTINCT area` query per view |
| `GET /venues?badge=safe` | 200 | 4 | 0.83 | 32.69 | 83,595 | **Unpaginated** `->get()` loads all venues into PHP |
| `GET /venues/{id}` | 200 | 11 | 0.79 | 35.39 | 59,238 | Loads global `emergency_contacts` in layout + duplicate `avg`/`count` subqueries |
| `GET /events` | 200 | 7 | 0.63 | 22.81 | 95,879 | Uncached `DISTINCT area` + 100% Eloquent eager load ok |
| `GET /events/{slug}` | 200 | 7 | 0.39 | 28.30 | 64,134 | `Model` route binding + partial layout contact query |
| `GET /dashboard` | **500** | 9 | 0.95 | **2,681.96** | 1,189,324 | **CRASH (`LazyLoadingViolationException`)**: `Venue::$scores` lazy loaded by `Event::getVenueSafetyScore()`; loads ALL approved venues |
| `GET /my-bookings` | 200 | 6 | 1.33 | 31.65 | 59,934 | Paginated (10), loads `event.venue` + `ticketTier` |
| `GET /my-reports` | 200 | 5 | 0.42 | 17.47 | 46,879 | Paginated (15), loads `venue:id,name` + `photos` |
| `GET /trips` | 200 | 3 | 0.18 | 18.28 | 30,613 | Lightweight, includes SOS layout partial query |
| `GET /track/{token}/data` | 200 | 3 | 0.19 | 17.88 | 1,035 | Polled frequently; hits unindexed `trip_pings(trip_id, id)` |
| `GET /sos` | 200 | 2 | 0.14 | 19.81 | 45,598 | Queries `emergency_contacts` twice (controller + `partials/sos.blade.php`) |
| `GET /notifications/events` | 200 | 5 | 0.33 | 16.90 | 42,426 | Paginated (15), updates unread flags |
| `GET /partner/dashboard` | 200 | **15** | 1.73 | 40.07 | 101,218 | Duplicate `whereHas('event')` aggregate scans + separate count queries |
| `GET /admin` | 200 | **28** | 1.51 | 57.37 | 108,046 | **28 queries**: repeated `Report`/`Venue`/`User` full counts + unchunked AI evaluation load |
| `GET /admin/reports` | 200 | 3 | 0.20 | 24.45 | 39,913 | Well-paginated (15) with eager loading |
| `GET /admin/events` | 200 | 6 | 0.48 | 27.28 | 79,525 | Paginated (15), loads `venue`, `organizer`, `ticketTiers` |

---

## 2. Verified Performance & Architecture Findings

### `P4-01` — Dashboard `LazyLoadingViolationException` Crash & Full Approved Venue Load
- **Severity**: **Critical**
- **Affected Files**: `app/Http/Controllers/DashboardController.php`, `resources/views/dashboard.blade.php`
- **Root Cause**: `DashboardController::__invoke()` loads `featuredEvents` with `->with(['venue', 'ticketTiers'])` omitting `'venue.scores'`. When `dashboard.blade.php` invokes `$evt->getVenueSafetyScore()`, `Venue::scoreFor($bucket)` triggers lazy-load of `$this->scores`, crashing with `500 LazyLoadingViolationException` in non-production (and causing N+1 queries in production). Separately, line 23 calls `Venue::approved()->with('scores')->get()` loading **every approved venue** and **all scores** into PHP just to display 4 caution venues.
- **Expected Impact**: Eliminates HTTP 500 bug and O(N) venue memory/SQL scan on every user dashboard load.
- **Evidence**: Observed HTTP `500` in `baseline_perf.php` and `inspect_queries.php` (`Attempted to lazy load [scores] on model [App\Models\Venue]`).
- **Proposed Solution**: Eager load `'venue.scores'` on `featuredEvents`, query the top 4 caution venues at the SQL level via `venue_scores` / `badge` index for the current bucket, and cache public caution venues & featured events briefly with invalidation hooks.
- **Regression Risk**: Low — exact same 4 caution venues and 2 featured events rendered.

### `P4-02` — Missing Core Relational & Scheduler Indexes (Full Table Scans)
- **Severity**: **High**
- **Affected Tables**: `trip_pings`, `event_ticket_tiers`, `safety_timers`, `audit_logs`, `report_photos`, `events`, `event_bookings`, `alert_deliveries`
- **Root Cause**: Several high-frequency query paths have zero supporting indexes on foreign keys, sort keys, or scheduler predicates.
- **Evidence (`EXPLAIN QUERY PLAN`)**:
  - `SELECT * FROM trip_pings WHERE trip_id = 1 ORDER BY id DESC LIMIT 60` -> `SCAN trip_pings` (0 indexes on `trip_pings`!)
  - `SELECT * FROM event_ticket_tiers WHERE event_id IN (1,2,3)` -> `SCAN event_ticket_tiers` (0 indexes on `event_ticket_tiers`!)
  - `SELECT * FROM safety_timers WHERE confirmed_at IS NULL AND alerted_at IS NULL AND due_at <= ...` -> `SCAN safety_timers` (0 indexes on `safety_timers`!)
  - `SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 10` -> `SCAN audit_logs` + `USE TEMP B-TREE FOR ORDER BY`
  - `SELECT * FROM report_photos WHERE report_id = 1 AND is_public = 1` -> scans index `report_photos_is_public_index` across all public photos rather than narrowing by `(report_id, is_public)`.
- **Proposed Solution**: Backward-compatible index migration adding:
  - `trip_pings(trip_id, id)`
  - `event_ticket_tiers(event_id)`
  - `safety_timers(user_id, confirmed_at, alerted_at, due_at)` & `safety_timers(confirmed_at, alerted_at, due_at)`
  - `report_photos(report_id, is_public)`
  - `audit_logs(created_at)` & `audit_logs(user_id, created_at)`
  - `alert_deliveries(user_id, created_at)` & `alert_deliveries(created_at)`
  - `events(status, ends_at, starts_at)`
  - `reports(user_id, status, created_at)`
- **Regression Risk**: Very low — non-destructive additive indexes only.

### `P4-03` — Synchronous External API Probes in Public `/health` Endpoint
- **Severity**: **Critical**
- **Affected File**: `app/Http/Controllers/HealthController.php`
- **Root Cause**: `HealthController::__invoke()` executes up to 3 blocking 8-second external HTTP calls (`Gemini`, `OpenRouteService`, `Telegram /getMe`) plus synchronous disk writes (`Storage::put`/`delete`) and DB `Cache::put`/`forget` on every request to public `/health`. Worse, detailed provider statuses (`queue_pending`, `mail`, `gemini`, `telegram`, `sms`, `routing`) are exposed publicly without authentication.
- **Expected Impact**: Prevents up to 24-second `/health` latency, API rate-limit exhaustion from load-balancer polling, and accidental disclosure of internal service readiness details to anonymous callers.
- **Evidence**: Inspected `HealthController.php` lines 117–173.
- **Proposed Solution**: Split public liveness/readiness probe (`/health` — inexpensive DB `SELECT 1` + fast storage/cache check without calling external paid APIs or mutating persistent storage unnecessarily, exposing minimal public status `{status, timestamp, checks: {database, cache, storage}}` cleanly) from an authenticated admin diagnostics endpoint (`/admin/system-health` behind `role:safety_admin|super_admin` or `?detailed=1` gated by `auth`+`isStaff()` returning queue/scheduler/external provider probe details cached briefly). Keep backward compatibility with existing `/health` tests checking `200`/`503` and `checks.database` / `checks.cache` / `checks.storage`!
- **Regression Risk**: Low–Medium — inspect existing `Health*` / `Stage4ProductionSecurityTest` assertions on `/health` carefully before changing payload shape!

### `P4-04` — Unpaginated Venue Badge Filtering & Moderation Lists
- **Severity**: **High**
- **Affected Files**: `app/Http/Controllers/VenueController.php`, `app/Http/Controllers/Admin/VenueModerationController.php`, `app/Http/Controllers/Partner/VenueController.php`
- **Root Cause**:
  - `VenueController::index()` falls back to `->get()->filter(...)` unpaginated whenever `?badge=` is passed (`83,595` bytes on just 40 venues!).
  - `Admin\VenueModerationController::index()` calls `->get()` with no pagination.
  - `Partner\VenueController::index()` calls `$q->get()` unpaginated (loading all venues for `super_admin`).
- **Proposed Solution**: Filter `badge` directly via SQL `whereHas('scores', fn ($q) => $q->where('bucket', $bucket)->where('badge', $badge))` (or indexed join/constraint) and `->paginate(12)->withQueryString()`! Add pagination (`paginate(20)->withQueryString()`) on Admin/Partner venue lists.
- **Regression Risk**: Low — verify pagination views check `->links()`.

### `P4-05` — Admin Dashboard Query Explosion (28 Queries) & Unchunked AI Evaluation
- **Severity**: **High**
- **Affected Files**: `app/Http/Controllers/Admin/DashboardController.php`, `app/Services/IncidentEvaluationService.php`, `app/Services/AiTaskService.php`
- **Root Cause**:
  - `Admin\DashboardController` executes 28 queries: 2 separate `Venue` count queries (`approved`, `pending`), 4 separate `User` count queries (`total`, `active`, `new`, `banned`), 2 separate `VenueOwnerProfile` count queries, 3 separate `Report` queries (`status`, `category`, `avgResolutionHours`), plus `IncidentEvaluationService::evaluateProductionDecisions()` loading **every** categorized `Report` (`select *` including large `embedding` JSON vectors!).
  - `AiTaskService::usageSummary()` calls `AiTaskUsage::recent()->get()` and aggregates in PHP rather than SQL (`COUNT`, `SUM(CASE ...)`, `AVG`).
- **Expected Impact**: Cuts admin dashboard queries by ~50–60% and prevents loading unused report `body`/`embedding` columns into memory.
- **Proposed Solution**: Consolidate single-table conditional aggregates (`SELECT COUNT(*), SUM(CASE WHEN ... END)`), pass explicit minimal columns in `evaluateProductionDecisions()` (`['category', 'ai_category', 'severity', 'ai_severity', 'analysis_source']` + `chunk(500)`), convert `AiTaskService::usageSummary()` to SQL aggregate, and short-cache unfiltered dashboard KPIs (`60s`).
- **Regression Risk**: Low — preserve exact view variable structures and test behavior.

### `P4-06` — Partner Dashboard Duplicate Subqueries & Redundant Queries (15 Queries)
- **Severity**: **Medium**
- **Affected File**: `app/Http/Controllers/Partner/DashboardController.php`
- **Root Cause**: Runs two separate `whereHas('event', ...)` correlated `EXISTS` queries for `ticketsSold` and `ticketRevenue`, plus separate queries for `events` count and `verified_incidents` count, and loads `$venues` with full `events.ticketTiers` even when only a subset of attributes are used.
- **Proposed Solution**: Combine `tickets_sold` and `ticket_revenue` into a single `EventBooking::whereIn('event_id', ...)` conditional aggregate query (fetching `eventIds` from the venues once) and combine event/report counts cleanly.
- **Regression Risk**: Low.

### `P4-07` — Missing Public Read Caching & Invalidation
- **Severity**: **Medium–High**
- **Affected Files**: `resources/views/welcome.blade.php`, `app/Http/Controllers/VenueController.php`, `app/Http/Controllers/EventController.php`, `app/Http/Controllers/PlannerController.php`, `app/Http/Controllers/ReportController.php`
- **Root Cause**: Homepage executes 3 `COUNT(*)` queries inline in Blade (`welcome.blade.php:23-25`); `VenueController::index`, `EventController::index`, and `PlannerController` re-run `DISTINCT area` queries and venue lookups every request with zero caching. Never cache user-specific favorites, bookings, private photos, or locations.
- **Proposed Solution**: Add a focused cache helper/service or model-level invalidation (`PublicCatalogCache` / `Cache::remember` with explicit TTLs e.g. `300s`–`600s` and event/model observers/hooks on `Venue`, `Event`, `Report` save/delete). Cache ONLY public metadata/stats (homepage public counters, public area lists, public approved non-restricted venue dropdowns, featured events/caution venue summaries). Never cache auth, favorites, trips, or private data!
- **Regression Risk**: Medium if invalidation is missed — cover cache invalidation explicitly with regression tests!

### `P4-08` — Unnecessary Layout Query (`partials/sos.blade.php`) & Duplicate `/sos` Query
- **Severity**: **Medium**
- **Affected Files**: `resources/views/layouts/app.blade.php`, `resources/views/partials/sos.blade.php`, `app/Http/Controllers/SafetyController.php`
- **Root Cause**: Every authenticated page renders `partials/sos.blade.php` line 8 (`auth()->user()->emergencyContacts()->get(['name', 'phone'])`), executing a query on every single navigation (including `/sos`, `/admin`, `/venues/{id}`, `/partner/dashboard`), and `SafetyController::sosPage()` queries contacts again (`$user->emergencyContacts()->get()`). Even on `/dashboard`, `/venues/{id}`, etc., if `contacts` wasn't already loaded on `auth()->user()`, an extra query runs!
- **Proposed Solution**: Have `SafetyController::sosPage()` reuse loaded `emergencyContacts` (or eager-load / share per-request via `relationLoaded('emergencyContacts')` cleanly so `/sos` and pages that already loaded contacts don't double-query, while never caching user contacts across requests!). Wait: also keep XSS/privacy safe (`['name', 'phone']` only).

### `P4-09` — Synchronous / Fragile Queue & Command Execution Patterns
- **Severity**: **High**
- **Affected Files**: `app/Jobs/AnalyzeReportJob.php`, `app/Services/AlertService.php`, `app/Services/ReportAnalyzer.php`, `app/Console/Commands/CheckSafetyTimers.php`, `app/Console/Commands/CheckStaleTrips.php`, `app/Console/Commands/RecalculateSafety.php`
- **Root Cause**:
  - `AnalyzeReportJob`: `$tries = 1;` with NO `$timeout`, NO `ShouldBeUnique` deduplication (double-submission / edit + webhook can enqueue duplicate concurrent AI jobs), and no `->withoutOverlapping()` guard!
  - `CheckSafetyTimers` & `CheckStaleTrips`: Call `->get()` loading all overdue timers/trips unchunked, and use `->withoutOverlapping()` nowhere in `routes/console.php`! Under slow SMTP/Telegram API delays (every minute cron!), overlapping `safety:check-timers` or `trips:check-stale` runs can inspect the same row before `alerted_at`/`stale_alerted_at` updates! Also missing atomic conditional update or `withoutOverlapping()` lock!
  - `NotifyUpcomingEvents` (`events:notify-upcoming`): Uses `chunkById(250)` well, can benefit from `->withoutOverlapping()` in schedule.
  - `DataPrivacyController::export()` & `SafetyController::sos()`: Must stay deterministic/synchronous for HTTP download (`export()`) and immediate emergency confirmation (`sos()`), while AI analysis (`AnalyzeReportJob`) supports async database queue cleanly.
  - `SafetyScoreService::reportsFor()` / `recalcAll()`: Look at `SafetyScoreService::recalcVenue()` & `RecalculateSafety`: let's inspect `SafetyScoreService` lines 1-35 (`recalcAll`) & `ReportAnalyzer::findDuplicate` (`->get()` loads candidate reports with `embedding`).
- **Proposed Solution**:
  - Harden `AnalyzeReportJob` with `ShouldBeUnique` (`uniqueId()` = report ID), `$timeout = 60`, `$tries = 3`, `$backoff = [10, 30]`, safe idempotent status check before analyzing, and safe error sanitization in `failed()` (without exposing report body or PII).
  - Use atomic claim or transaction lock + `chunkById(100)` inside `CheckSafetyTimers` and `CheckStaleTrips` (prevents duplicate alerts under overlapping cron execution!) plus `->withoutOverlapping()` on scheduled commands in `routes/console.php`.

### `P4-10` — `VenueController::show()` Redundant Review Aggregates & Query Count
- **Severity**: **Medium**
- **Affected File**: `app/Http/Controllers/VenueController.php`
- **Root Cause**: Runs `loadAvg('reviews', 'rating')->loadCount('reviews')` (2 extra queries with subselects) AND loads `$reviews` (`limit(10)`) separately, plus `reports` (`limit(8)`). Also runs duplicate query checking `favorites`. Note `$reviews` doesn't select trimmed columns and `$reports` can overlap `reviews`. Wait: combining `loadCount`/`loadAvg` into a single `withCount`/`withAvg` query on `$venue` (or keeping `Venue::find` with single `loadCount`/`loadAvg`) eliminates an extra round trip (`queries 11 -> 8`).
- **Proposed Solution**: Consolidate `loadAvg` + `loadCount` cleanly, reuse `relationLoaded` where possible.

### `P4-11` — API Response Payloads & Cache Headers (`HeatmapController`, `SafetyController`, `EventNotificationController`)
- **Severity**: **Medium**
- **Affected Files**: `app/Http/Controllers/HeatmapController.php`, `app/Http/Controllers/SafetyController.php`
- **Root Cause**:
  - `HeatmapController::data()` (`GET /api/heat`) & `feed()` (`GET /api/feed`) run full spatial/report queries on every client poll (dashboard refreshes every 60s) with no response HTTP cache headers or short server-side cache key per `(bucket, bounds, since, limit)`.
  - `SafetyController::nearest()` & `emergencyData()` fetch **every** `SafeHaven` row (`SafeHaven::query()->get()`), compute Haversine in PHP for every row even when `lat`/`lng` are known (no bounding box prefilter when coordinates provided, and `SafeHaven` table is uncached!).
- **Proposed Solution**: Cache `SafeHaven` catalog briefly (with invalidation on `SafeHaven` admin create/update/delete), add short public `Cache-Control: public, max-age=30` + short server cache on public un-personalized `/api/heat` and `/api/feed` (cleared on report verify/reject/dark-spot creation), and keep user-specific `/api/emergency-data` `private, no-store`.

### `P4-12` — Data Export Memory & Streaming (`DataPrivacyController::export`)
- **Severity**: **Medium**
- **Affected File**: `app/Http/Controllers/DataPrivacyController.php`
- **Root Cause**: Currently loads all `eventBookings`, `reports`, `trips`, etc. with `->get()` unconstrained in memory and builds an encoded JSON string + stores in `local` disk + reads back into memory (`$payload = Storage::disk('local')->get($tempPath)`), doubling memory usage for large exports!
- **Proposed Solution**: Select only needed columns on `->get([...])` / eager-loads (`with('event:id,title')`, `with('venue:id,name')`), avoid holding `$json` and `$payload` simultaneously (`unset($json, $data)` or stream-friendly response preserving existing test compatibility with `$response->getContent()` and `$response->json()`).

### `P4-13` — Frontend Asset & Image Loading Optimization
- **Severity**: **Low–Medium**
- **Affected Files**: `resources/views/layouts/app.blade.php`, `resources/views/layouts/guest.blade.php`, `resources/views/events/index.blade.php`, `resources/views/venues/show.blade.php`, `resources/views/reports/mine.blade.php`, `resources/views/admin/reports.blade.php`, `public/js/*`
- **Root Cause**: External Google Fonts + Bunny Fonts loaded redundantly across layouts (`Figtree` from `fonts.bunny.net` AND `Hind Siliguri` from `fonts.googleapis.com` render-blocking in `<head>`), image tags missing `loading="lazy"` and `decoding="async"`, and check Vite build bundle freshness (`public/build`).
- **Proposed Solution**: Add `loading="lazy" decoding="async"` to photo thumbnails/event banners below the fold, optimize external font preconnect/loading cleanly, and run `npm run build` verification.

---

## 3. Baseline Checks Verified Before Optimization

- `php artisan test`: **346 passed (1,648 assertions), 0 failures**.
- Existing `Health*` / `SchedulerRegistrationTest` / `Stage4ProductionSecurityTest` tests verified so optimizations remain 100% backward-compatible with route contracts, status codes, and security invariants.
