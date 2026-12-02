# Phase 5: Security Audit Findings Summary

**Date:** December 1, 2026  
**Codebase:** NightLifeBD (`c:\capstone demo 2\nightlifebd-main`)  
**Automated Baseline:** 357 tests passed (1,752 assertions), 0 failures; `composer audit` = 6 advisories; `npm audit` = 4 advisories  
**Overall Verdict:** **FAIL** *(Production deployment blocked until High findings, production config hardening, and real payment integration are resolved)*

---

## 1. Findings Count by Severity

| Severity | Count | Notes |
|---|---:|---|
| **Critical** | **0** *(+1 functional/prod blocker: Mock-only payment gateway)* | Mock gateway is isolated from production by code, but real settlement is absent (`NonePaymentGateway` blocks paid bookings). |
| **High** | **6** | Stored XSS in venue map popup; `safety_admin` ban escalation; broken last-`super_admin` demotion guard; unapproved `venue_partner` onboarding; `demo` missing `isProduction()` / escalation guard; cumulative `max_per_user` bypass. |
| **Medium** | **11** | Secondary DOM/script-tag XSS sinks; offline SOS SW/`localStorage` persistence on logout; `GET /profile/export` re-auth/query-password risk; rate-limit gaps; `$guarded = []` & `User::$fillable`; missing global security headers/CSP/SRI; session revocation & `MustVerifyEmail` gaps; unused `displayCoords()` fuzzing; Composer/NPM CVEs; AI prompt/log/GD gaps; organizer cascade deleting bookings. |
| **Low / Informational** | **12** (`NLBD-SEC-018a`–`l`) | Password-reset enumeration; scanner `booking_reference` fallback; raw `APP_KEY` HMAC reuse; non-pending claim approval; orphan private files; GET state mutation; unvalidated note; draft event info leak; unvalidated `X-Request-ID`; unguarded `demo:reset`; `AuditLog` context & `LOG_LEVEL=debug`; unmoderated `DarkSpot` heatmap queries. |

---

## 2. Prioritized Findings Matrix

| ID | Severity | Audit Area | Exact Location | Covered by Existing Test? | Remediation Priority |
|---|---|---|---|---|---|
| **NLBD-SEC-001** | **High** | XSS / Blade & JS | `resources/views/venues/show.blade.php:458`, `public/js/nl-map.js:15-19` | No | **P0 — Immediate** |
| **NLBD-SEC-002** | **High** | Authorization / RBAC | `Admin/ReportFlagModerationController.php:40-55`, `OwnerManagementController.php:49-58` | No | **P0 — Immediate** |
| **NLBD-SEC-003** | **High** | Authorization / Admin | `app/Http/Controllers/Admin/UserController.php:48-51` | No | **P0 — Immediate** |
| **NLBD-SEC-004** | **High** | Onboarding / RBAC | `Auth/RegisteredUserController.php:53-63`, `routes/web.php:130-146`, `Partner/EventSubmissionController.php:32-37` | Partial | **P0 — Immediate** |
| **NLBD-SEC-005** | **High** | Demo Isolation / Privesc | `EnsureDemoMode.php:16-23`, `DemoSimulatorController.php:28-192`, `routes/web.php:211-218` | Partial | **P0 — Immediate** |
| **NLBD-SEC-006** | **High** | Payments / Inventory | `app/Http/Controllers/EventBookingController.php:80-84` | No | **P0 — Immediate** |
| **NLBD-SEC-007** | **Medium** | XSS / DOM Sinks | `planner/index.blade.php:91`, `sos/index.blade.php:201-208`, `trips/track.blade.php:33`, `near-me.blade.php:100` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-008** | **Medium** | Privacy / Browser Cache | `public/sw.js:39-40`, `public/js/sos.js:8-18`, `AuthenticatedSessionController.php:42-51` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-009** | **Medium** | Privacy / Data Export | `DataPrivacyController.php:21-29, 179-185`, `routes/web.php:82-83` | Partial | **P1 — Pre-Launch** |
| **NLBD-SEC-010** | **Medium** | Rate Limiting | `routes/auth.php:18, 35-36, 54, 56`, `routes/web.php:40-41, 46, 81, 202` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-011** | **Medium** | Mass Assignment | `app/Models/User.php:19-27`, `EventBooking.php:15` (+25 `$guarded=[]` models) | Partial | **P1 — Pre-Launch** |
| **NLBD-SEC-012** | **Medium** | Headers / CORS / SRI | `bootstrap/app.php:22-35`, `config/session.php:172`, `partials/leaflet.blade.php:2,5`, `admin/dashboard.blade.php:400` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-013** | **Medium** | Session & Verification | `Auth/PasswordController.php:16-28`, `NewPasswordController.php:43-53`, `UserController.php:60-64`, `User.php:14` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-014** | **Medium** | Location Privacy | `app/Models/Report.php:141-153`, `app/Http/Controllers/HeatmapController.php:80-88` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-015** | **Medium** | Dependencies | `composer.lock` (6 advisories), `package-lock.json` (4 advisories) | No | **P1 — Pre-Launch** |
| **NLBD-SEC-016** | **Medium** | AI / Logging / Photos | `NightPlannerService.php:88-92,223-226`, `VenueCoachService.php:25-33`, `EvidenceAssistantController.php:29`, `ReportAnalyzer.php:64`, `GeminiService.php`, `IncidentPhotoService.php:17,197-200,258-265`, `HttpSmsChannel.php` | Partial | **P1 — Pre-Launch** |
| **NLBD-SEC-017** | **Medium** | Financial Integrity | `database/migrations/2026_11_19_000002_create_events_and_bookings_tables.php:15,55`, `ProfileController.php:76-119` | No | **P1 — Pre-Launch** |
| **NLBD-SEC-018a–l** | **Low/Info** | Misc. Hardening | `PasswordResetLinkController`, `EventModerationController`, `VenueClaimModerationController`, `RequestId`, `DemoReset`, `AuditLog`, etc. | Partial | **P2 — Hardening** |

---

## 3. Confirmed vs. Potential Classification

- **Confirmed Vulnerabilities / Code Bugs:** `NLBD-SEC-001`, `NLBD-SEC-002`, `NLBD-SEC-003`, `NLBD-SEC-004`, `NLBD-SEC-005`, `NLBD-SEC-006`, `NLBD-SEC-008`, `NLBD-SEC-009`, `NLBD-SEC-010`, `NLBD-SEC-012`, `NLBD-SEC-013`, `NLBD-SEC-014`, `NLBD-SEC-015`, `NLBD-SEC-017`, and `NLBD-SEC-018a/b/d/e/f/g/h/i/j/l`.
- **Potential / Defense-in-Depth Weaknesses (Require Operational or Future-Refactor Context):**
  - `NLBD-SEC-007`: `planner/index.blade.php:91` and `sos/index.blade.php:205` depend on malicious venue/haven strings or tampered `localStorage`; `trips/track.blade.php:33` currently formats trusted Carbon strings.
  - `NLBD-SEC-011`: `$guarded = []` and broad `User::$fillable` are currently mitigated by caller validation rules, but become exploitable on any future `fill($request->all())` / `validated()` drift.
  - `NLBD-SEC-016`: Prompt injection is bounded by downstream Blade escaping and ID allowlisting; non-GD image metadata bypass only activates if the GD extension is disabled on the host.
  - `NLBD-SEC-018c/k`: Raw `APP_KEY` HMAC key sharing and debug log defaults depend on operational incident scope and environment config.

---

## 4. Verified Existing Protections (Do Not Regress)

- **CSRF & Webhook Auth:** Global CSRF enabled (`webhooks/*` only exemption); Telegram webhook validates `X-Telegram-Bot-Api-Secret-Token` with `hash_equals`; Mock payment webhook blocked in production and guarded by HMAC-SHA256 + 300s timestamp window + `provider_event_id` deduplication + minor-unit integer validation.
- **Core Ownership & Privacy:** Trip share PINs hashed (`Hash::make`), hidden, rate-limited (`5/15m` IP + `20/15m` global), and verified via HMAC session proof; private photos stored outside webroot (`report_photos`), MIME/dimension-checked, GD EXIF-stripped, and authorized on every request (`(verified && is_public) || staff || author`); SOS audit logs strip GPS coordinates; retention commands purge stale `TripPing`s, `SosRequest`s, `AlertDelivery`s, and rejected photos while preserving bookings/audits.
- **Injection & Proxy Safety:** Zero SQL injection sinks (`selectRaw` queries use static expressions or bindings); SSRF mitigated via hardcoded HTTPS endpoints + Bangladesh coordinate bounds; `TrustProxies` honors `config('trustedproxy.proxies')` (`[]` default deny).
