# NightLifeBD — Phase 5, Batch 1 Security Remediation Report

**Date:** December 2, 2026  
**Scope:** Remediation of High-severity findings `NLBD-SEC-001` through `NLBD-SEC-005`  
**Backup Checkpoint:** `database/backups/database.sqlite.phase5_batch1_backup` (preserved prior to edits)  
**Final Batch 1 Verdict:** **PASS WITH WARNINGS**

> All 5 targeted Batch 1 findings are remediated and verified across **367 passing tests (1,896 assertions)**. The **PASS WITH WARNINGS** verdict reflects: (1) remaining Phase 5 findings (`NLBD-SEC-006` and `NLBD-SEC-007`–`NLBD-SEC-018`) intentionally deferred to Batch 2, (2) pre-existing Pint formatting warnings on two untouched earlier test files (`EventBookingAndSafetyTest.php` and `Stage4ProductionSecurityTest.php`), and (3) JavaScript Leaflet popup behavior verified via Blade/JS output assertions rather than a headless Chromium runtime.

---

## 1. Remediated Vulnerabilities

### 1.1 `NLBD-SEC-001` — Stored XSS in Venue Map Popups
- **Original Risk (High):** Approved or imported venue names containing `<script>` or HTML event handlers (`<img src=x onerror=...>`) were passed directly into Leaflet's `bindPopup(html)` on the venue detail page, executing attacker JavaScript in visitors' and moderators' browsers.
- **Root Cause:** `public/js/nl-map.js` passed string arguments directly to Leaflet `bindPopup()`, and `resources/views/venues/show.blade.php:458` supplied `@json($venue->name)` without wrapping in a safe DOM text node. Related callers (`resources/views/venues/index.blade.php` and `resources/views/planner/index.blade.php`) relied on manual string concatenation.
- **Implemented Fix:**
  - Added `NL.popupText(text)` (creates `<span>` with `.textContent`) and `NL.popupVenue(venue)` (builds `<div>`, `<strong>`, `<br>`, `<span>`, `<a href="/venues/{id}">` purely via `document.createElement` + `textContent` + integer-parsed `venue.id`) in `public/js/nl-map.js`.
  - Updated `NL.dot()` so any plain string passed as popup content is automatically wrapped in `NL.popupText(content)` (`Node` passed directly to `bindPopup()`), preventing unescaped HTML parsing by default.
  - Updated `resources/views/venues/show.blade.php`, `resources/views/venues/index.blade.php`, and `resources/views/planner/index.blade.php` to pass safe DOM nodes via `NL.popupText()` and `NL.popupVenue()`.
- **Files Modified:**
  - `public/js/nl-map.js`
  - `resources/views/venues/show.blade.php`
  - `resources/views/venues/index.blade.php`
  - `resources/views/planner/index.blade.php`

### 1.2 `NLBD-SEC-002` — `safety_admin` Ban & Suspension Privilege Escalation
- **Original Risk (High):** Any `safety_admin` could ban a non-`admin_managed` `super_admin`, fellow `safety_admin`, or themselves via `POST /admin/flags/{flag}/resolve` (`action=ban_author`), or suspend protected staff via `POST /admin/owners/{user}/suspend`, without hierarchy validation or session revocation.
- **Root Cause:** `ReportFlagModerationController::resolve()` performed unvalidated `ban_author` updates without role-hierarchy or self-ban checks; `OwnerManagementController::suspend()` lacked staff hierarchy and self-suspension checks; neither revoked active sessions/tokens upon banning.
- **Implemented Fix:**
  - Created centralized `App\Services\StaffAuthorizationService` enforcing role hierarchy (`safety_admin` cannot ban/suspend `super_admin` or `safety_admin` -> `403`), self-targeting protection, `admin_managed` protection, and active session + `remember_token` revocation (`revokeSessions()`).
  - Updated `Admin\ReportFlagModerationController::resolve()` to validate `action` (`reject_report` | `ban_author`), enforce `StaffAuthorizationService::assertCanBanOrSuspend()`, wrap state updates in `DB::transaction(..., 3)`, and revoke banned user sessions.
  - Updated `Admin\OwnerManagementController::suspend()` to enforce `StaffAuthorizationService::assertCanBanOrSuspend()`, remove `venue_partner`, mark `verification_status => 'suspended'`, and revoke sessions inside a transaction.
- **Files Modified / Created:**
  - `app/Services/StaffAuthorizationService.php` *(new)*
  - `app/Http/Controllers/Admin/ReportFlagModerationController.php`
  - `app/Http/Controllers/Admin/OwnerManagementController.php`

### 1.3 `NLBD-SEC-003` — Last Active `super_admin` Demotion & Removal Failure
- **Original Risk (High):** A boolean logic bug (`in_array($d['role'], ['super_admin', 'safety_admin'], true) && $d['role'] !== 'super_admin'`) meant `Admin\UserController::update` only blocked demoting the last `super_admin` to `safety_admin`, permitting demotion to `user`, `venue_partner`, or `event_organizer`. Banned `super_admin` records were also counted as active, checks lacked `lockForUpdate()` inside the transaction, and self-deletion via `ProfileController::destroy()` lacked a last-active-admin guard.
- **Root Cause:** Faulty role allowlist negation and non-transactional, lock-free super-admin counting.
- **Implemented Fix:**
  - Added `StaffAuthorizationService::assertAnotherActiveSuperAdminRemains()` and `hasAnotherActiveSuperAdmin()` counting `User::role('super_admin')->where('is_banned', false)->whereKeyNot($target->id)->lockForUpdate()->exists()`.
  - Updated `Admin\UserController::update()` to acquire a pessimistic row lock (`lockForUpdate()`) on the target user inside `DB::transaction(..., 3)`, validate both banning (`assertCanBanOrSuspend`) and any non-`super_admin` role transition (`assertAnotherActiveSuperAdminRemains`), and revoke sessions upon ban.
  - Added self-deletion guards in `ProfileController::destroy()` blocking `admin_managed` or the sole remaining active `super_admin` (`422`) prior to logout/deletion.
- **Files Modified:**
  - `app/Services/StaffAuthorizationService.php`
  - `app/Http/Controllers/Admin/UserController.php`
  - `app/Http/Controllers/ProfileController.php`

### 1.4 `NLBD-SEC-004` — Unapproved `venue_partner` Role Grant & Missing Approval / Verification Gates
- **Original Risk (High):** Self-registering with `account_type=venue_owner` immediately assigned the `venue_partner` role (`Partner\*` access and event submission) before email confirmation or admin verification, and `Partner\EventSubmissionController::store()` permitted event submissions against unapproved (`pending`/`rejected`) venues.
- **Root Cause:** `RegisteredUserController::store()` assigned `venue_partner` eagerly; `/partner/*` lacked verified-email and approved-profile middleware; `User` did not implement `MustVerifyEmail`; `Admin\OwnerManagementController` required `hasRole('venue_partner')` to review pending applicants; `Admin\VenueClaimModerationController::approve()` lacked a `pending`-status lock check.
- **Implemented Fix:**
  - Updated `RegisteredUserController::store()` to assign only `'user'` at registration, create `VenueOwnerProfile` with `verification_status => 'pending'`, and redirect to `dashboard` with an approval-pending status message.
  - Implemented `Illuminate\Contracts\Auth\MustVerifyEmail` on `App\Models\User` and created `App\Http\Middleware\EnsureApprovedPartner` (aliased as `partner_approved` in `bootstrap/app.php`), applied alongside `['auth', 'not_banned', 'verified', 'partner_approved']` on `partner.*` and `partner.events.*` in `routes/web.php`.
  - Updated `Admin\OwnerManagementController` so moderators can approve/reject pending `ownerProfile` applicants (granting `venue_partner` only upon approval and revoking it on rejection/suspension).
  - Updated `AuthenticatedSessionController::store()` so login only redirects partners to `partner.dashboard` when `verification_status === 'approved'`.
  - Hardened `Partner\EventSubmissionController::store()` to require `status = 'approved'` and ownership on `venue_id`; hardened `Partner\ReportResponseController::store()` to require an approved venue and verified report; locked & verified `$claim->status === 'pending'` in `Admin\VenueClaimModerationController::approve()`.
- **Files Modified / Created:**
  - `app/Http/Middleware/EnsureApprovedPartner.php` *(new)*
  - `bootstrap/app.php`
  - `routes/web.php`
  - `app/Models/User.php`
  - `app/Http/Controllers/Auth/RegisteredUserController.php`
  - `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
  - `app/Http/Controllers/Admin/OwnerManagementController.php`
  - `app/Http/Controllers/Admin/VenueClaimModerationController.php`
  - `app/Http/Controllers/Partner/EventSubmissionController.php`
  - `app/Http/Controllers/Partner/ReportResponseController.php`
  - `tests/TestCase.php` *(populates approved `VenueOwnerProfile` on `venue_partner` test fixtures)*

### 1.5 `NLBD-SEC-005` — Demo Mode Production Isolation & Privilege Escalation
- **Original Risk (High):** Demo simulator endpoints lacked an `app()->isProduction()` fail-closed guard, ran `auth`/`ValidateCsrfToken` before `EnsureDemoMode`, allowed `safety_admin` to switch into `super_admin` (`admin@test.com`) without regenerating sessions, lacked `not_banned`, and allowed regular citizens to inject verified incidents, timer alerts, and spam reports.
- **Root Cause:** Missing production environment check in `EnsureDemoMode` and `DemoSimulatorController`, middleware priority ordering after `AuthenticatesRequests`/`ValidateCsrfToken`, unguarded `simulate*` handlers, and unrestricted `switchUser()` target roles.
- **Implemented Fix:**
  - Updated `EnsureDemoMode::handle()` and `DemoSimulatorController::__construct()` to always abort `404` whenever `app()->isProduction() || ! config('nightlife.demo_enabled', false)`.
  - Configured explicit middleware priority in `bootstrap/app.php` placing `EnsureDemoMode` ahead of session/CSRF (`ValidateCsrfToken`) and `AuthenticatesRequests`, ensuring disabled or production `/demo/*` requests return `404` without exposing login or CSRF state.
  - Applied `['auth', 'not_banned', 'throttle:30,1']` to the `demo.*` route group and enforced `authorizeDemoStaff()` (`! isProduction()`, enabled, `! is_banned`, `isStaff()`) across `index`, `switchUser`, `simulateIncident`, `simulateTimerAlert`, `simulateSpam`, and `reset`.
  - Blocked `safety_admin` from switching into `admin` / `super_admin` (`403`), blocked switching into banned targets, regenerated sessions on identity switch (`$request->session()->regenerate()`), and logged `actor_id` in `demo.role_switched` audit logs.
  - Restricted demo UI banners/links in `resources/views/partials/demo-controls.blade.php` and `resources/views/layouts/navigation.blade.php` to non-production staff users.
- **Files Modified:**
  - `app/Http/Middleware/EnsureDemoMode.php`
  - `app/Http/Controllers/DemoSimulatorController.php`
  - `bootstrap/app.php`
  - `routes/web.php`
  - `resources/views/partials/demo-controls.blade.php`
  - `resources/views/layouts/navigation.blade.php`

---

## 2. Regression Tests Added & Updated

### 2.1 New Regression Suite: `tests/Feature/Phase5Batch1SecurityRemediationTest.php` (10 tests, 133 assertions)
1. `test_stored_xss_payloads_in_venue_names_are_neutralized_in_map_popups`
2. `test_normal_venue_names_render_cleanly_on_venue_detail_and_index`
3. `test_safety_admin_cannot_ban_super_admin_fellow_moderator_self_or_admin_managed`
4. `test_safety_admin_cannot_suspend_protected_staff_or_self_via_owner_management`
5. `test_last_active_super_admin_cannot_be_demoted_to_any_role_or_banned`
6. `test_demoting_sole_non_self_super_admin_to_user_partner_organizer_or_safety_is_blocked`
7. `test_pending_rejected_suspended_and_unverified_owners_cannot_access_partner_routes`
8. `test_rejected_venue_claim_cannot_be_reapproved`
9. `test_demo_routes_are_always_rejected_with_404_in_production_even_if_enabled`
10. `test_demo_simulator_enforces_staff_role_banned_state_no_escalation_and_session_regeneration`

### 2.2 Legacy Tests Updated to Enforce New Security Contracts
- `tests/Feature/VenueOwnerAccountTest.php`: Updated `test_owner_registration_creates_profile_and_roles` (verifies `venue_partner` is not granted before approval, email verification & pending `403` enforcement) and `test_owner_dashboard_is_role_protected` (sets `verification_status => 'approved'` on the approved owner fixture).
- `tests/Feature/DemoModeIsolationTest.php`: Updated `test_demo_mode_actions_are_recorded_in_audit_logs_when_enabled` so `safety_admin -> admin` asserts `403 Forbidden` while permitted `safety_admin -> partner` switching still logs `demo.role_switched`.
- `tests/Feature/ProductionSecurityHardeningTest.php`: Updated `test_authorized_staff_can_switch_roles_when_demo_mode_enabled` so `safety_admin -> admin` is `403 Forbidden` and permitted switching by `super_admin` is verified.

---

## 3. Verification Results (Observed After Final Edit)

| Verification Command | Result | Exact Details |
|---|---|---|
| `vendor\bin\phpunit tests/Feature/Phase5Batch1SecurityRemediationTest.php` | **Passed** | `OK (10 tests, 133 assertions)` (`00:14.133`) |
| `php artisan test` *(Complete Suite)* | **Passed** | **`Tests: 367 passed (1896 assertions)`**, `Duration: 48.81s`, 0 failures, 0 skipped |
| `vendor\bin\pint --test app bootstrap\app.php routes tests\TestCase.php tests\Feature\Phase5Batch1SecurityRemediationTest.php tests\Feature\VenueOwnerAccountTest.php tests\Feature\DemoModeIsolationTest.php tests\Feature\ProductionSecurityHardeningTest.php` | **Passed** | `{"tool":"pint","result":"passed"}` (exit code `0`) |
| `vendor\bin\pint --test app bootstrap\app.php routes tests` *(Entire Codebase)* | **Pre-existing warnings only** | Pre-existing formatting differences flagged only in untouched `EventBookingAndSafetyTest.php` and `Stage4ProductionSecurityTest.php` |
| `npm run build` | **Passed** | `vite v7.3.7` built `public/build/manifest.json`, `app-CFmcNTo2.css`, `app-WC-ZjLzv.js` in `2.86s` |
| `php artisan view:cache; php artisan view:clear` | **Passed** | `Blade templates cached successfully.` / `Compiled views cleared successfully.` |
| `php -l` across `app/`, `bootstrap/`, `routes/`, `tests/` | **Passed** | Zero syntax errors detected |
| `git status` / `git diff` secret & scope review | **Clean** | Zero hardcoded credentials, secrets, or unrelated payment/privacy/migration changes |

---

## 4. Preservation of Phase 1–4 Protections & Remaining Limitations

- **Phase 1–4 Preserved:** All Phase 1 (`Stage4ProductionSecurityTest`, `Phase1RemediationSecurityTest`, `TripTest`, `TimerAndSosTest`), Phase 2 (`Phase2PaymentAndBookingIntegrityTest`), Phase 3 (`Phase3PrivacyAndRetentionTest`, `ReportPhotoSecurityTest`), and Phase 4 (`Phase4PerformanceAndArchitectureTest`) suites ran inside the complete `367 passed (1,896 assertions)` test run with zero modified payment, privacy, or migration files.
- **Remaining Limitations (Tracked for Batch 2+):**
  - `NLBD-SEC-006` (cumulative `max_per_user` event booking limits) and `NLBD-SEC-007` through `NLBD-SEC-018` remain open for Batch 2 remediation as instructed.
  - Real merchant payment gateway integration, Composer/NPM dependency upgrades (`composer audit` / `npm audit`), global security headers (`CSP`/`HSTS`), and production infra hardening (`APP_ENV`, `APP_DEBUG`, Redis, MySQL/Postgres) remain production launch prerequisites.

---

**Batch 1 Status:** Complete and verified. Ready for independent review before beginning Batch 2.
