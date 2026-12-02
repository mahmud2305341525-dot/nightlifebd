# Phase 5: Independent Security Audit — NightLifeBD

**Audit Date:** December 1, 2026  
**Scope:** Full read-only source, configuration, dependency, and test audit (`c:\capstone demo 2\nightlifebd-main`)  
**Policy:** Audit-first — zero source files or configurations modified. No `.env` contents or secret values printed.  
**Overall Verdict:** **FAIL** *(Blocked for production launch due to High-severity authorization/XSS/demo-isolation findings, lack of a real merchant payment gateway, unhardened production defaults, and unpatched framework advisories.)*

---

## 1. Local Automated Check Summary

| Check | Outcome | Observed Evidence |
|---|---|---|
| `php artisan test` | **Passed** | `357 passed (1752 assertions)`, `Duration: 45.69s`, 0 failures, 0 skipped |
| `php -l` (all `.php` in `app/`, `database/`, `config/`, `routes/`, `tests/`) | **Passed** | `All PHP syntax OK` (exit code `0`) |
| `php artisan route:list` | **Executed** | `153` routes enumerated; verified auth/role/throttle/webhook mappings |
| `composer audit` | **Advisories Found** | **6 security advisories** across 4 packages (`laravel/framework` `12.69.3`, `symfony/http-kernel`, `symfony/mailer`, `symfony/routing`) |
| `npm audit` | **Advisories Found** | **4 vulnerabilities** (1 moderate, 1 high, 2 critical in build/dev toolchain: `postcss-selector-parser`, `follow-redirects`, `shell-quote` / `concurrently`) |
| `git ls-files .env database/backups/` | **Clean** | `.env` and `database/backups/` excluded via `.gitignore:3-5,25` (no tracked secrets/backups) |
| Non-secret runtime inspection (`php artisan about`, `config:show`) | **Verified** | `Laravel 12.69.3`, `PHP 8.2.12`, `APP_ENV=local`, `APP_DEBUG=true`, `DB=sqlite`, `Session=database`, `Queue=database`, `Cache=database`, `TRUSTED_PROXIES=[]`, CORS defaults (`allowed_origins: *`, `supports_credentials: false`) |

---

## 2. Detailed Security Findings

### NLBD-SEC-001 — Stored XSS via Unescaped Venue Name in Leaflet Map Popup
- **Severity:** High
- **Exact File & Line:** `resources/views/venues/show.blade.php:458`, `public/js/nl-map.js:15-19`
- **Vulnerability / Weakness:** `NL.dot(...)` forwards its final argument verbatim into Leaflet's `c.bindPopup(html)`, which renders HTML strings. `resources/views/venues/show.blade.php:458` passes `@json($venue->name)` directly without escaping HTML entities via `NL.esc(...)` (unlike `venues/index.blade.php:113` and `events/show.blade.php:442`).
- **Realistic Exploitation Scenario:** A venue owner (including any newly self-registered `venue_owner` whose venue is approved, or an imported OpenStreetMap record) sets a venue name such as `Cafe <img src=x onerror=fetch('/profile/export')>`. When a citizen or staff moderator opens `/venues/{venue}` and clicks/opens the popup, attacker JavaScript executes in the authenticated session origin.
- **Evidence from Implementation:**
  ```javascript
  // resources/views/venues/show.blade.php:458
  NL.dot(map, {{ $venue->lat }}, {{ $venue->lng }}, NL.colors[@json($venue->badgeFor($bucket))], @json($venue->name));
  // public/js/nl-map.js:15-17
  NL.dot = function (map, lat, lng, color, html) {
      const c = L.circleMarker(...).addTo(map);
      if (html) c.bindPopup(html);
  ```
- **Recommended Remediation:** Escape with `NL.esc(...)` (`NL.esc(@json($venue->name))`) and consider hardening `NL.dot` or adding a plain-text popup helper (`textContent` / `DOMParser` / default escaping).
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-002 — `safety_admin` Can Ban Arbitrary Users (Including `super_admin`) & Unvalidated `ban_author` Action
- **Severity:** High
- **Exact File & Line:** `app/Http/Controllers/Admin/ReportFlagModerationController.php:40-55`, `app/Http/Controllers/Admin/OwnerManagementController.php:49-58`, `routes/web.php:149, 164, 188, 204-208`
- **Vulnerability / Weakness:** User administration (`/admin/users/*`) is restricted to `role:super_admin` (`routes/web.php:204-208`), while flag resolution (`POST /admin/flags/{flag}/resolve`) and owner suspension (`POST /admin/owners/{user}/suspend`) allow `role:safety_admin|super_admin` (`routes/web.php:149`). `ReportFlagModerationController::resolve()` executes `$report->user->update(['is_banned' => true])` whenever `$action === 'ban_author'` without validating `action`, checking `admin_managed`, checking if `$report->user` is `super_admin` or `safety_admin`, or preventing self-ban. `OwnerManagementController::suspend()` checks `admin_managed` and `isVenueOwner()` (`lines 52-53`) but does not block suspending a user who also holds `super_admin`/`safety_admin` or self-suspension.
- **Realistic Exploitation Scenario:** A compromised or malicious `safety_admin` submits or locates a flag against a report authored by a non-`admin_managed` `super_admin` (e.g., created via `admin:create`) and resolves the flag with `action=ban_author`, immediately locking the `super_admin` out of all `not_banned` routes.
- **Evidence from Implementation:**
  ```php
  // app/Http/Controllers/Admin/ReportFlagModerationController.php:42-46
  $action = $request->input('action', 'reject_report');
  if ($action === 'ban_author' && $report->user) {
      $report->user->update(['is_banned' => true]);
  ```
- **Recommended Remediation:** Validate `$request->validate(['action' => ['required', Rule::in(['reject_report', 'ban_author'])]])`; forbid `safety_admin` from banning staff/admin accounts (or restrict `ban_author` / `suspend` to `super_admin` or accounts holding only `user`/`venue_partner`/`event_organizer` roles), enforce `admin_managed` and self-ban guards, and revoke active sessions/tokens on ban.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-003 — Broken Last-`super_admin` Demotion Guard in `Admin\UserController::update`
- **Severity:** High
- **Exact File & Line:** `app/Http/Controllers/Admin/UserController.php:48-51`
- **Vulnerability / Weakness:** The guard attempting to protect the final `super_admin` from demotion includes `in_array($d['role'], ['super_admin', 'safety_admin'], true)` together with `$d['role'] !== 'super_admin'`. Logically, that expression evaluates `true` **only** when `$d['role'] === 'safety_admin'`. Demoting the last remaining non-self `super_admin` to `'user'`, `'venue_partner'`, or `'event_organizer'` bypasses the `abort(422)` check completely.
- **Realistic Exploitation Scenario:** When an administrator updates another non-`admin_managed` `super_admin` to role `'user'`, the check silently passes, removing `super_admin` privileges even if zero other `super_admin` accounts exist.
- **Evidence from Implementation:**
  ```php
  // app/Http/Controllers/Admin/UserController.php:48-51
  if (in_array($d['role'], ['super_admin', 'safety_admin'], true) && $user->hasRole('super_admin') && $d['role'] !== 'super_admin'
      && User::role('super_admin')->whereKeyNot($user->id)->count() === 0) {
      abort(422, 'The last super administrator cannot be demoted.');
  }
  ```
- **Recommended Remediation:** Simplify condition to `$user->hasRole('super_admin') && $d['role'] !== 'super_admin' && User::role('super_admin')->whereKeyNot($user->id)->count() === 0`, and acquire a row lock (`lockForUpdate()`) during role updates.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-004 — Immediate `venue_partner` Role Grant Without Admin Approval or Email Verification
- **Severity:** High
- **Exact File & Line:** `app/Http/Controllers/Auth/RegisteredUserController.php:39, 53-63`, `routes/web.php:130-146`, `app/Http/Controllers/Partner/VenueController.php:31-72`, `app/Http/Controllers/Partner/EventSubmissionController.php:32-37`, `app/Http/Controllers/Partner/ReportResponseController.php:35-67`
- **Vulnerability / Weakness:** Self-registration with `account_type=venue_owner` immediately assigns the `venue_partner` role (`line 53-54`) while setting `VenueOwnerProfile.verification_status = 'pending'`. Neither the `partner.*` / `partner.events.*` route groups (`routes/web.php:130-146`) nor any `Partner\*` controller checks `verification_status === 'approved'` or `verified` email. Furthermore, `Partner\EventSubmissionController::store()` (`lines 32-37`) permits submitting events against a partner's *unapproved/rejected* venue (unlike `create()` at `line 19` which filters `Venue::approved()`).
- **Realistic Exploitation Scenario:** Any unverified attacker submits `/register` with `account_type=venue_owner`, immediately accesses `/partner/dashboard`, submits unlimited venues, triggers Gemini API calls via `/partner/venues/{venue}/coach`, submits draft events on unapproved venues, and (on venues they own) submits report responses.
- **Evidence from Implementation:** `RegisteredUserController.php:53-61` sets `venue_partner` role immediately with `verification_status => 'pending'`, and `routes/web.php:130` only checks `['auth', 'not_banned', 'role:venue_partner|super_admin']`.
- **Recommended Remediation:** Enforce `verified` email and an `EnsureApprovedVenueOwner` middleware (checking `ownerProfile?->verification_status === 'approved'`) on partner management mutations (or assign `venue_partner` only upon admin approval in `OwnerManagementController::approve`), and add `->where('status', 'approved')` to `Partner\EventSubmissionController::store()`.
- **Existing Test Coverage:** **Partial** (`VenueOwnerAccountTest` verifies registration creates `venue_partner` + profile, not approval gating).

---

### NLBD-SEC-005 — Demo Simulator Missing `isProduction()` Guard, Allows `safety_admin` -> `super_admin` Escalation & Unauthenticated Exposure
- **Severity:** High
- **Exact File & Line:** `app/Http/Middleware/EnsureDemoMode.php:16-23`, `app/Http/Controllers/DemoSimulatorController.php:28-31, 50-82, 85-192`, `routes/web.php:211-218`, `resources/views/demo/index.blade.php:79-133`
- **Vulnerability / Weakness:**
  1. `EnsureDemoMode` and `DemoSimulatorController::__construct()` check `config('nightlife.demo_enabled', false)` without `! app()->isProduction()` (contrast with `MockPaymentGateway::assertMockAllowed()` at `MockPaymentGateway.php:293`).
  2. `DemoSimulatorController::switchUser()` (`line 56`) lets any `isStaff()` user—including `safety_admin`—log in as `admin@test.com` (`super_admin`) without `$request->session()->regenerate()`.
  3. `/demo/*` routes omit `not_banned` middleware.
  4. `simulateIncident()`, `simulateTimerAlert()`, and `simulateSpam()` (`lines 85-192`) only check `Auth::check()`, letting any regular citizen inject pre-verified reports (`status => 'verified'`) and alter venue safety scores whenever demo mode is active.
  5. `GET /demo` (`line 34`) is unauthenticated and renders seeded account emails.
- **Realistic Exploitation Scenario:** If `NIGHTLIFE_DEMO_ENABLED=true` is left enabled in staging/production (e.g., if `nightlife:preflight` is skipped), any signed-in citizen can inject verified incidents, and any `safety_admin` (including a banned one) can elevate to `super_admin`.
- **Evidence from Implementation:** `EnsureDemoMode.php:18`: `if (! config('nightlife.demo_enabled', false)) { abort(404); }`. `DemoSimulatorController.php:56, 74`: `abort_unless(Auth::user()->isStaff(), 403); ... Auth::login($user);`.
- **Recommended Remediation:** Fail closed when `app()->isProduction()` in both `EnsureDemoMode` and `DemoSimulatorController`; require `auth` + `not_banned` + `role:super_admin` for `switch`/`reset`/`simulate*`, prohibit `safety_admin` switching into `super_admin`, and call `$request->session()->regenerate()` after `Auth::login()`.
- **Existing Test Coverage:** **Partial** (`DemoModeIsolationTest` checks `NIGHTLIFE_DEMO_ENABLED=false` 404s and ordinary users blocked on `switch`/`reset`, not `isProduction()`, `safety_admin -> super_admin`, `not_banned`, or `simulate*` routes).

---

### NLBD-SEC-006 — Cumulative Per-User Ticket Purchase Limit (`max_per_user`) Bypassed Across Orders
- **Severity:** High
- **Exact File & Line:** `app/Http/Controllers/EventBookingController.php:80-84`
- **Vulnerability / Weakness:** `EventBookingController::store()` only compares the current request's `$requestedQty` against `$tier->max_per_user`. It never sums already-held active/pending tickets (`pending_payment`, `confirmed`, `checked_in`) for that `user_id` and `ticket_tier_id`.
- **Realistic Exploitation Scenario:** An attacker submits repeated `POST /events/{event}/book` requests (each with a fresh `idempotency_key` or omitted key) for `quantity = $tier->max_per_user`, consuming the entire tier's inventory (or holding all seats in `pending_payment` for 10 minutes at a time) in violation of the organizer's `max_per_user` limit.
- **Evidence from Implementation:**
  ```php
  // app/Http/Controllers/EventBookingController.php:80-84
  if ($requestedQty > $tier->max_per_user) {
      throw ValidationException::withMessages([...]);
  }
  ```
- **Recommended Remediation:** Inside the `DB::transaction` (while holding `lockForUpdate()` on `EventTicketTier` / user), sum existing bookings `where('user_id', $userId)->where('ticket_tier_id', $tier->id)->whereIn('status', ['pending_payment', 'confirmed', 'checked_in'])->sum('quantity')` and enforce `($alreadyBooked + $requestedQty) <= $tier->max_per_user`.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-007 — Secondary Script-Breakout & DOM XSS Sinks in Planner, SOS, Live Trip & Near-Me Views
- **Severity:** Medium
- **Exact File & Line:**
  - `resources/views/planner/index.blade.php:91` (`{!! json_encode($stopsData) !!}`)
  - `resources/views/sos/index.blade.php:201-208, 224-246` (`havensList.innerHTML` with raw `${h.name}` and `${h.type}`)
  - `resources/views/trips/track.blade.php:33` (`innerHTML` with `d.last_ping_at` and `d.expires_at`)
  - `resources/views/near-me.blade.php:100` (`href="tel:' + NL.esc(h.phone) + '"` without scheme/phone-char allowlist)
- **Vulnerability / Weakness:** `json_encode()` without `JSON_HEX_TAG` in `<script>` (`planner/index.blade.php:91`) leaves `</script>` unescaped if embedded inside venue names. `sos/index.blade.php:205` interpolates API/OSM/cached `SafeHaven` fields into `innerHTML` without HTML escaping. `trips/track.blade.php:33` uses `innerHTML` rather than DOM element creation (`textContent`), and `near-me.blade.php:100` trusts `SafeHaven.phone` (`Admin\SafeHavenController` validates only `string|max:30`, `ImportHavens.php:64` truncates raw OSM `phone` tag without regex sanitization).
- **Realistic Exploitation Scenario:** Malicious or corrupted OSM import data or an approved venue name containing `</script>` breaks out of the JS context in `planner/index.blade.php` or executes script via `sos/index.blade.php` `innerHTML`.
- **Evidence from Implementation:** `planner/index.blade.php:91`: `const stops = {!! json_encode($stopsData) !!};`. `sos/index.blade.php:205`: `<strong>${h.name}</strong> <span ...>(${h.type})</span>`.
- **Recommended Remediation:** Replace `{!! json_encode(...) !!}` with `@json($stopsData)` (which passes `JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT`), construct DOM nodes via `document.createElement` + `textContent` (or load `NL.esc`) in `sos/index.blade.php` and `trips/track.blade.php`, and validate `SafeHaven.phone` with a strict character allowlist.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-008 — Offline SOS Service Worker & `localStorage` Retain Emergency Contacts After Logout
- **Severity:** Medium
- **Exact File & Line:** `public/sw.js:39-40`, `public/js/sos.js:8-18`, `resources/views/partials/sos.blade.php:5-17`, `app/Http/Controllers/Auth/AuthenticatedSessionController.php:42-51`
- **Vulnerability / Weakness:** To support offline SOS, `public/sw.js` intercepts `/api/emergency-data` (ignoring its `Cache-Control: private, no-store` response header) and `/sos` (authenticated HTML embedding user name, contact names/phones, and CSRF token in `window.NLSOS`) and caches both in browser Cache Storage (`nl-v1`). `public/js/sos.js` also stores `nl_emergency` in `localStorage`. Server-side logout (`AuthenticatedSessionController::destroy`) invalidates the server session but never triggers client-side clearing of `localStorage` or Service Worker Cache Storage.
- **Realistic Exploitation Scenario:** On a shared laptop, café browser, or borrowed mobile device, after User A logs out, User B can inspect `localStorage` / Cache Storage or open `/sos` offline and read User A's name and emergency contact phone numbers.
- **Evidence from Implementation:** `public/sw.js:39-40`: `if (url.pathname === '/api/emergency-data' || url.pathname === '/sos') { event.respondWith(networkFirst(req)); }`.
- **Recommended Remediation:** Trigger an explicit logout cleanup script on logout form submission (and `postMessage` to the Service Worker / clear `localStorage` keys `nl_emergency`, `nl_sos_last`, `nl_sos_queue`, `nl_havens_cache` + delete `caches.delete('nl-v1')`), and avoid caching the full `/sos` HTML document containing inline `window.NLSOS` / CSRF tokens.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-009 — Data Export `GET` Route Weakens Re-Authentication & Risks Query-String Password Leakage
- **Severity:** Medium
- **Exact File & Line:** `app/Http/Controllers/DataPrivacyController.php:21-29`, `routes/web.php:82-83`, `config/nightlife.php:28`
- **Vulnerability / Weakness:** `routes/web.php:82` still exposes `GET /profile/export` pointing to `DataPrivacyController::export()`. In non-production environments (when `NIGHTLIFE_EXPORT_REQUIRE_REAUTH=false`, the default), `GET /profile/export` downloads full personal data without password confirmation. In production (where `app()->isProduction()` forces `current_password`), invoking the `GET` endpoint requires sending `?current_password=...` in the URL query string. Additionally, lines 179–185 write the JSON archive to disk (`private_exports/...`) only to immediately delete it without streaming from disk.
- **Realistic Exploitation Scenario:** A user or script calling `GET /profile/export?current_password=...` logs the user's plaintext password into reverse-proxy access logs, web server logs, browser history, and `TokenMismatchException` URL logs (`bootstrap/app.php:40`). In staging with `export_require_reauth=false`, any single-click CSRF-like navigation or transient XSS reads all personal data without re-authentication.
- **Evidence from Implementation:**
  ```php
  // app/Http/Controllers/DataPrivacyController.php:21-29
  $requireReauth = $request->isMethod('post')
      || app()->isProduction()
      || (bool) config('nightlife.export_require_reauth', false);
  ```
- **Recommended Remediation:** Make `GET /profile/export` redirect to `/profile` (or show confirmation view) and require `POST /profile/export` with mandatory `current_password` validation in **all** environments (or at minimum reject `current_password` over `GET`). Remove unnecessary temporary file write in `DataPrivacyController.php:179-185`.
- **Existing Test Coverage:** **Partial** (`Phase3PrivacyAndRetentionTest` tests JSON content, secret exclusion, and POST/config reauth, not blocking `GET` query-string passwords).

---

### NLBD-SEC-010 — Missing Rate Limiting on Sensitive Auth, Re-Auth, Webhook, Claim & Check-In Endpoints
- **Severity:** Medium
- **Exact File & Line:** `routes/auth.php:18, 35-36, 54, 56`, `routes/web.php:40-41, 46, 81, 202`
- **Vulnerability / Weakness:** The following endpoints lack `throttle` / `RateLimiter` protection:
  - `POST /confirm-password` (`routes/auth.php:54`), `PUT /password` (`routes/auth.php:56`), and `DELETE /profile` (`routes/web.php:81`) — all verify `current_password` with unlimited attempts in an active session.
  - `POST /reset-password` (`routes/auth.php:35-36`) and `POST /register` (`routes/auth.php:18`, which only has Turnstile, no-op when `TURNSTILE_SECRET` is unset outside production).
  - `POST /webhooks/telegram` (`routes/web.php:41`), `POST /legal/takedown` (`routes/web.php:40`), `POST /venues/{venue}/claim` (`routes/web.php:46`), and `POST /admin/events/check-in` (`routes/web.php:202`).
- **Realistic Exploitation Scenario:** With a hijacked or physically unlocked browser session, an attacker can brute-force `current_password` via `/confirm-password` without throttling. Unauthenticated attackers can also flood `/webhooks/telegram` or `/legal/takedown` (in staging/dev without Turnstile).
- **Evidence from Implementation:** `routes/auth.php` attaches `throttle:6,1` only to `forgot-password`, `verify-email`, and `verification.send`; `routes/web.php:41` has no `throttle` middleware unlike `webhooks/payments/mock` (`line 42`).
- **Recommended Remediation:** Apply explicit named rate limiters (`throttle:5,1` / `throttle:10,1` on password-confirmation/update/deletion/reset/register/claim, and `throttle:60,1` or `120,1` on `webhooks/telegram` and `check-in`).
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-011 — Over-Permissive Model Mass Assignment (`User::$fillable` & 26 `$guarded = []` Models) and Unhidden Tokens
- **Severity:** Medium
- **Exact File & Line:** `app/Models/User.php:19-27`, `app/Models/EventBooking.php:15-16` (plus 25 additional models with `protected $guarded = []`)
- **Vulnerability / Weakness:**
  - `User::$fillable` permits mass assignment of `'is_banned'`, `'ban_reason'`, `'admin_managed'`, `'trust_score'`, `'email_verified_at'`, and `'is_adult_confirmed'`. While `ProfileController::update` currently passes `$request->safe()->except(...)` and `RegisteredUserController` passes explicit keys, any future controller refactor using `$request->validated()` or `$request->all()` could allow privilege/moderation bypass.
  - `26 of 28` Eloquent models set `protected $guarded = [];`.
  - `EventBooking` defines no `$hidden` property, so model serialization exposes `qr_token`, `idempotency_key`, and `request_fingerprint`.
- **Realistic Exploitation Scenario:** A future endpoint adding an optional field rule or calling `$user->update($request->all())` / `response()->json($booking)` inadvertently exposes `qr_token` or modifies `is_banned`/`trust_score`.
- **Evidence from Implementation:** `app/Models/User.php:19-25`: `'trust_score', ..., 'is_banned', 'admin_managed', 'ban_reason', 'email_verified_at'`. `app/Models/EventBooking.php:15`: `protected $guarded = [];`.
- **Recommended Remediation:** Remove security-sensitive attributes (`is_banned`, `admin_managed`, `trust_score`, `email_verified_at`, `ban_reason`, `is_adult_confirmed`) from `User::$fillable` (use `forceFill()` in trusted admin/service code), migrate remaining models from `$guarded = []` to explicit `$fillable` allowlists, and add `protected $hidden = ['qr_token', 'idempotency_key', 'request_fingerprint'];` to `EventBooking`.
- **Existing Test Coverage:** **Partial** (only `Trip::$hidden` and `EmergencyContact::$hidden` are tested).

---

### NLBD-SEC-012 — Missing Global HTTP Security Headers, Permissive Default CORS Config & Missing CDN SRI
- **Severity:** Medium
- **Exact File & Line:** `bootstrap/app.php:22-35`, `public/.htaccess:1-25`, `config/cors.php` (unpublished; framework default `allowed_origins => ['*']`), `config/session.php:172`, `resources/views/partials/leaflet.blade.php:2,5`, `resources/views/trips/track.blade.php:6,17`, `resources/views/admin/dashboard.blade.php:400`
- **Vulnerability / Weakness:**
  1. No middleware emits global `X-Frame-Options` / `frame-ancestors`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, `Strict-Transport-Security`, or `Content-Security-Policy` headers (only `ReportPhotoController`, `DataPrivacyController`, and `TripController` add partial local headers).
  2. `config/cors.php` is not published; Laravel's default exposes `api/*` routes with `Access-Control-Allow-Origin: *` (`supports_credentials: false`).
  3. `SESSION_SECURE_COOKIE` defaults to `null` (`config/session.php:172`) and is omitted from `.env.example`.
  4. External CDN `<script>` / `<link>` tags (`unpkg.com/leaflet@1.9.4`, `cdn.jsdelivr.net/npm/chart.js@4`) lack `integrity` (SRI) and `crossorigin="anonymous"` attributes.
- **Realistic Exploitation Scenario:** Without `X-Frame-Options` / CSP `frame-ancestors`, sensitive authenticated pages (SOS, booking pass, admin moderation) can be framed for clickjacking; without CSP/SRI, any injected script or compromised CDN asset executes unrestricted.
- **Evidence from Implementation:** `bootstrap/app.php:22-35` only registers `SetLocale` and `RequestId`. `php artisan config:show cors` returns `allowed_origins: *` on `api/*`.
- **Recommended Remediation:** Register a `SecurityHeaders` middleware in `bootstrap/app.php` emitting `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, `HSTS` (on HTTPS/production), and a phased CSP; publish `config/cors.php` restricting origins; add SRI hashes to CDN assets or bundle locally via Vite; set `SESSION_SECURE_COOKIE=true` in production.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-013 — Incomplete Session/Token Revocation on Password Change, Password Reset & Ban; `MustVerifyEmail` Disabled
- **Severity:** Medium
- **Exact File & Line:** `app/Http/Controllers/Auth/PasswordController.php:16-28`, `app/Http/Controllers/Auth/NewPasswordController.php:43-53`, `app/Http/Controllers/Admin/UserController.php:60-64`, `routes/auth.php:39-59`, `app/Models/User.php:14`
- **Vulnerability / Weakness:**
  1. Updating password in `PasswordController::update()` updates the hash only—it neither rotates `remember_token`, calls `$request->session()->regenerate()`, nor invalidates other active sessions in the `sessions` table. Password reset (`NewPasswordController::store()`) rotates `remember_token` but leaves other active `sessions` rows intact.
  2. Banning a user sets `is_banned = true` (blocked by `not_banned` middleware on `routes/web.php:76`), but does not purge existing `sessions` / `remember_token`, and `routes/auth.php:39-59` omits `not_banned`.
  3. `User` does not implement `Illuminate\Contracts\Auth\MustVerifyEmail`, so `Registered` events never dispatch email verification links and `/profile`, `/sos`, `/trips`, `/events/{event}/book`, `/partner/*`, `/admin/*` do not enforce `verified` (`routes/web.php:76-208`).
- **Realistic Exploitation Scenario:** If an attacker obtained a session cookie or persistent session before a victim changed or reset their compromised password, that session remains valid up to `SESSION_LIFETIME` (120 min) or remember-me expiry. Users can also book tickets or trigger alerts using unverified disposable emails.
- **Evidence from Implementation:** `PasswordController.php:23-27` contains only `$request->user()->update(['password' => ...])`. `User.php:14` does not implement `MustVerifyEmail`.
- **Recommended Remediation:** On password update/reset/ban, delete other DB sessions (`DB::table('sessions')->where('user_id', $user->id)...`), rotate `remember_token`, and regenerate the current session. Implement `MustVerifyEmail` on `User` and enforce `verified` where required (considering UX impact on emergency `sos`/`timer` vs partner/booking flows).
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-014 — Public `/api/heat` Publishes 5-Decimal Coordinates (~1.1 m) & `Report::displayCoords()` Is Unused
- **Severity:** Medium
- **Exact File & Line:** `app/Models/Report.php:141-153`, `app/Http/Controllers/HeatmapController.php:80-88`
- **Vulnerability / Weakness:** `Report::displayCoords()` was implemented to fuzz standalone (non-venue) incident coordinates older than 48h to 3 decimal places (~110 m privacy blur), but a codebase scan confirms it has zero callers. Instead, `HeatmapController::data()` (`GET /api/heat`, unauthenticated public endpoint) calls `$r->coords()` directly and returns coordinates rounded to 5 decimal places (~1.1 m precision).
- **Realistic Exploitation Scenario:** Anyone scraping `/api/heat` can pinpoint exact coordinates (`~1.1 m`) of standalone non-venue reports indefinitely, contradicting the privacy policy documented in `Report.php:137-140`.
- **Evidence from Implementation:** `HeatmapController.php:72, 80-81`: `$c = $r->coords(); ... 'lat' => round($c[0], 5), 'lng' => round($c[1], 5)`.
- **Recommended Remediation:** Use `$r->displayCoords()` inside `HeatmapController::data()` (and consider lower precision / jitter for all non-venue residential locations on public feeds).
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-015 — Unpatched Security Advisories in Composer & NPM Dependencies
- **Severity:** Medium
- **Exact File & Line:** `composer.lock`, `composer.json:10-12`, `package-lock.json`, `package.json:9-20`
- **Vulnerability / Weakness:** Running `composer audit` and `npm audit` identified known CVEs:
  - `laravel/framework` (`v12.69.3`, affected `<12.71.0`): `CVE-2026-128083` (Low — Concurrency Process Task Output Injection; framework code not using `Concurrency::run`, but version is behind patch).
  - `symfony/http-kernel` (`v7.4.x`): `CVE-2026-133743` (Inline Fragments + Forwarded headers URL spoofing).
  - `symfony/routing` (`v7.4.x`): `CVE-2026-133746`, `CVE-2026-133754` (UrlGenerator host injection / external URL generation).
  - `symfony/mailer` (`v7.4.x`): `CVE-2026-133751`, `CVE-2026-133755` (`require_tls` bypass & post-STARTTLS MitM reply injection — directly relevant when SMTP mail is active in production).
  - NPM (`devDependencies` / Vite toolchain): `postcss-selector-parser` (Moderate), `follow-redirects` (High), `shell-quote` / `concurrently` (Critical).
- **Realistic Exploitation Scenario:** Unencrypted/MitM SMTP relay interception on password reset or emergency email alerts (`symfony/mailer` STARTTLS CVEs), or forged host headers via proxy misconfiguration (`symfony/http-kernel` / `routing` CVEs).
- **Recommended Remediation:** Upgrade `laravel/framework` to `>= 12.71.0` and Symfony packages to `>= 7.4.24` (`composer update`), run `npm audit fix`, and enforce `composer audit` + `npm audit` in CI.
- **Existing Test Coverage:** **No.**

---

### NLBD-SEC-016 — Secondary AI Prompt Injection, Unsanitized Error Logging, SMS HTTPS & Non-GD Photo Gaps
- **Severity:** Medium
- **Exact File & Line:**
  - `app/Services/NightPlannerService.php:88-92, 223-226`
  - `app/Services/VenueCoachService.php:25-33`
  - `app/Http/Controllers/Admin/EvidenceAssistantController.php:29`
  - `app/Services/ReportAnalyzer.php:64`
  - `app/Services/GeminiService.php:48-58, 83-94, 114-124`
  - `app/Http/Controllers/Auth/PasswordResetLinkController.php:39`
  - `app/Services/IncidentPhotoService.php:17, 197-200, 258-265`
  - `app/Services/HttpSmsChannel.php:12, 24`
- **Vulnerability / Weakness:**
  1. `NightPlannerService`, `VenueCoachService`, and `EvidenceAssistantController` embed user text, URLs, or unescaped report bodies into Gemini prompts without stripping closing delimiters (`"""`, `</request>`, `</venues>`) — mitigated downstream by Blade escaping and venue ID allowlisting (`NightPlannerService:266`), though planner text fields (`title`, `reason`, `tip`) lack `strip_tags()`.
  2. `ReportAnalyzer.php:64` stores un-scrubbed `$result['summary_en']` in `ai_suggested_rationale` even though `summary_en` (`line 58`) passes through `scrubPersonalInfo()`.
  3. `GeminiService` logs full raw upstream API error bodies (`$res->body()`) and exceptions; `PasswordResetLinkController:39` logs raw SMTP exception messages.
  4. `IncidentPhotoService::stripBinaryMetadata()` only strips JPEG APP1/COM markers and returns PNG/WebP unmodified if GD is absent (`lines 258-265`), storing full raw image bytes for `thumbnail`; `MAX_DIMENSION = 6000` (`line 17`) allows up to ~144 MB GD bitmap allocations per image.
  5. `HttpSmsChannel` reads `SMS_HTTP_ENDPOINT` without enforcing HTTPS in production.
- **Recommended Remediation:** Apply `ReportAnalyzer`-style delimiter neutralization + `<DATA>` wrapping across `NightPlannerService`, `VenueCoachService`, and `EvidenceAssistantController`; scrub `ai_suggested_rationale`; sanitize/truncate upstream error logs; require GD/Imagick in preflight and implement PNG/WebP chunk stripping; cap GD input dimensions or check pixel area; require `https://` for `SMS_HTTP_ENDPOINT` in production.
- **Existing Test Coverage:** **Partial** (`ReportAnalyzer` injection/fallback is tested; PNG/WebP fallback and planner/coach prompt injection are not).

---

### NLBD-SEC-017 — Deleting an Event Organizer Account Cascades to Delete Published Events & Preserved Financial Bookings
- **Severity:** Medium
- **Exact File & Line:** `database/migrations/2026_11_19_000002_create_events_and_bookings_tables.php:15, 55`, `app/Http/Controllers/ProfileController.php:76-119`
- **Vulnerability / Weakness:** Phase 3 migration `2026_12_01_000005` changed `event_bookings.user_id` to `nullOnDelete()` so financial records survive attendee account deletion. However, `events.organizer_id` still uses `cascadeOnDelete()` (`2026_11_19_000002:15`), and `event_bookings.event_id` uses `cascadeOnDelete()` (`line 55`). `ProfileController::destroy()` never blocks or detaches organizer accounts prior to `$user->delete()`.
- **Realistic Exploitation Scenario:** An `event_organizer` (or `venue_partner`) who created an event with paid attendee bookings deletes their account via `/profile`, triggering SQL `ON DELETE CASCADE` that permanently deletes the `Event`, `EventTicketTier`, and **every attendee's `EventBooking` and `PaymentEvent` records** without refunding attendees or preserving financial audit history.
- **Evidence from Implementation:** `2026_11_19_000002_create_events_and_bookings_tables.php:15`: `$table->foreignId('organizer_id')->constrained('users')->cascadeOnDelete();`.
- **Recommended Remediation:** Migrate `events.organizer_id` to `nullable()->nullOnDelete()` (or block account deletion in `ProfileController::destroy()` while the user has upcoming/active organized events with bookings), and verify financial retention via regression test.
- **Existing Test Coverage:** **No** (Phase 3 tested attendee deletion, not organizer deletion).

---

### NLBD-SEC-018 — Consolidated Low & Informational Weaknesses
- **Severity:** Low / Informational

| Sub-ID | Location | Weakness | Existing Test |
|---|---|---|---|
| **NLBD-SEC-018a** | `app/Http/Controllers/Auth/PasswordResetLinkController.php:45-48` | Returns distinct status vs error (`passwords.sent` vs `passwords.user`), permitting email account enumeration on `POST /forgot-password`. | **No** (rate limit tested, not uniform response) |
| **NLBD-SEC-018b** | `app/Http/Controllers/Admin/EventModerationController.php:122-125` | Door check-in accepts 6-char `booking_reference` (`Str::random(6)`) alongside HMAC `qr_token` (`staff`-restricted, but enables reference guessing if brute-forced without check-in rate limit). | **No** |
| **NLBD-SEC-018c** | `app/Models/EventBooking.php:40`, `app/Services/MockPaymentGateway.php:227` | Reuses raw `config('app.key')` as HMAC key instead of `hash_hkdf('sha256', config('app.key'), ...)` or dedicated domain-separated signing key. | **No** |
| **NLBD-SEC-018d** | `app/Http/Controllers/Admin/VenueClaimModerationController.php:23-45` | `approve()` does not assert `$claim->status === 'pending'` or lock claim/venue, allowing re-approval of rejected/withdrawn claims to reassign `venue.owner_id`. | **No** |
| **NLBD-SEC-018e** | `app/Http/Controllers/VenueClaimController.php:38-45`, `ReportController.php:215-227` | Replacing a rejected venue claim leaves the previous file orphaned on `local` disk; withdrawing a pending report runs `$report->delete()` (`ReportPhoto` DB cascade does not trigger Eloquent `ReportPhoto::deleting`, orphaning files on `report_photos` disk—note `ReportPhotoSecurityTest` tests `ReportPhoto::delete`, check cascade vs controller delete). | **Partial** (`ReportPhotoSecurityTest:341`) |
| **NLBD-SEC-018f** | `app/Http/Controllers/Admin/ReportModerationController.php:26-32` | Mutates DB (`assigned_to`, `moderator_due_at`) inside a `GET` handler (`index`). | **No** |
| **NLBD-SEC-018g** | `app/Http/Controllers/Admin/ReportResponseModerationController.php:18, 36` | Persists `$request->input('note')` without validation (`string\|max:500`). | **No** |
| **NLBD-SEC-018h** | `app/Http/Controllers/RouteController.php:23-28`, `VenueController.php:93-111` | `RouteController::index` loads draft/cancelled `Event` by `event_id`/`event_slug` (leaks title/coords); `VenueController::toggleFavorite` allows favoriting unapproved/restricted venues. | **No** |
| **NLBD-SEC-018i** | `app/Http/Middleware/RequestId.php:14-19` | Trusts arbitrary client `X-Request-ID` header directly into `Log::withContext` and HTTP response headers without length/regex validation. | **No** |
| **NLBD-SEC-018j** | `app/Console/Commands/DemoReset.php:40-79` | CLI `demo:reset --yes` lacks `app()->isProduction()` guard (deletes trips, timers, audit logs, photos). | **No** |
| **NLBD-SEC-018k** | `app/Models/AuditLog.php:22-25`, `config/logging.php:64` | `AuditLog` does not record IP/user-agent/`request_id` and omits password-change/contact/check-in events; default `LOG_LEVEL` falls back to `'debug'`. Also `Admin\AuditLogController.php:15` and `Admin\UserController.php:22` do not escape SQL `LIKE` wildcards (`%`, `_`). | **Partial** |
| **NLBD-SEC-018l** | `app/Http/Controllers/ReportAppealController.php:12-26`, `app/Http/Controllers/HeatmapController.php:92-100` | `ReportAppealController` allows appeals on non-rejected reports; `HeatmapController::data()` queries `DarkSpot` without filtering moderation status. | **No** |

---

## 3. Domain-by-Domain Summary of Verified Strong Controls

1. **Authentication & Session Hygiene:** `AuthenticatedSessionController` regenerates session ID on login and invalidates session + CSRF token on logout; `LoginRequest` throttles `email|ip` (5 attempts) and avoids login enumeration; `config/session.php` enables `http_only: true` and `same_site: lax`; `AdminBootstrap` enforces `>= 12`-char passwords and rejects defaults in production; `Admin\UserController` protects `admin_managed` admins and prevents self-demotion/self-ban.
2. **Authorization & Ownership (Core Safety Flows):** Object-level ownership is strictly enforced on `EmergencyContactController`, `TimerController`, `TripController`, `ReportController`, `Partner\VenueController`, `Partner\ReportResponseController`, `EventBookingController`, `DataPrivacyController`, and `ReportPhotoController`; `admin/audit-logs` and `admin/users` are restricted to `super_admin`.
3. **CSRF, SQL Injection & SSRF:** CSRF protection covers all non-webhook state-changing routes; raw SQL expressions use static literals or parameter bindings (zero SQL injection found); outbound HTTP integrations (`GeminiService`, `GeocodingService`, `RouteService`, `AlertService`, `EnsureTurnstile`) call hardcoded HTTPS endpoints with strict Bangladesh coordinate bounds (`20..27`, `88..93`) and environment gating for public OSRM fallback.
4. **File Storage & Photo Security:** `IncidentPhotoService` stores photos outside webroot (`report_photos` private disk) under `Str::random(40)` opaque keys, validates MIME via `finfo_file` + `getimagesize` + dimensions + aspect ratio, re-encodes via GD to strip EXIF/GPS metadata, and `ReportPhotoController` serves with `nosniff`, `X-Frame-Options: SAMEORIGIN`, and `private, no-store` for unpublished photos.
5. **Payment Integrity:** `MockPaymentGateway` is blocked in production (`app()->isProduction()`) and when disabled; webhooks enforce HMAC-SHA256 (`hash_equals`), 300s timestamp window, `provider` + `provider_event_id` uniqueness, minor-unit integer arithmetic, currency matching, finite state machine transitions (`PaymentStateService`), row-level `lockForUpdate()`, and per-user idempotency keys with SHA-256 request fingerprints.
6. **Privacy & Jobs:** `Trip.share_pin` is hashed with `Hash::make()` and verified with HMAC-SHA256 session proofs (`hash_equals`) + dual-layer rate limits; `SafetyController::sos` nulls coordinates in `AuditLog` and uses `Cache::add()` + DB uniqueness; `DataPrivacyController` excludes tokens/PIN hashes/raw payloads; `CheckSafetyTimers` & `CheckStaleTrips` claim rows atomically and release claims only on exception or real delivery failure (`$failed > 0 && $confirmed === 0`); `AnalyzeReportJob` uses `ShouldBeUniqueUntilProcessing` and PII-free `failed()` logs.

---

## 4. Missing Tests

- Stored XSS regression test asserting Leaflet map popups (`venues/show.blade.php`), planner JSON (`planner/index.blade.php`), and SOS haven lists (`sos/index.blade.php`) neutralize `<script>` / HTML payloads.
- Privilege-boundary tests verifying `safety_admin` cannot ban `super_admin`/staff/self via `admin/flags/{flag}/resolve` or `admin/owners/{user}/suspend`, and `Admin\UserController::update` prevents demoting the last `super_admin` to `'user'`, `'venue_partner'`, or `'event_organizer'`.
- Venue owner registration test ensuring unapproved `venue_partner` accounts cannot submit partner events/responses or access unapproved venues before approval.
- Demo isolation tests verifying `EnsureDemoMode` fails closed in `production`, `safety_admin` cannot switch to `super_admin`, banned users are blocked from `/demo/*`, and `simulate*` routes reject non-staff users.
- Booking test verifying `max_per_user` is enforced cumulatively across multiple orders for the same user and tier.
- Security header middleware tests (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, HSTS, CSP).
- Session invalidation tests after password change (`PUT /password`), password reset, and admin user ban, plus rate-limit tests on `/confirm-password`, `/password`, `/profile` delete, `/webhooks/telegram`, and `/reset-password`.
- Organizer account deletion test verifying financial bookings and published events are not silently destroyed via `cascadeOnDelete()`.
- Heatmap coordinate fuzzing test verifying `Report::displayCoords()` is enforced on `/api/heat` for older standalone reports.

---

## 5. Critical Production Blockers & Overall Verdict

### Critical Production Blockers
1. **No Production Payment Gateway:** Only `NonePaymentGateway` and development-only `MockPaymentGateway` exist; paid ticketing cannot process real transactions.
2. **High-Severity Vulnerabilities Open:** Stored XSS (`NLBD-SEC-001`), `safety_admin` ban escalation (`NLBD-SEC-002`), broken last-`super_admin` demotion guard (`NLBD-SEC-003`), unverified `venue_partner` onboarding (`NLBD-SEC-004`), unguarded demo production fallback (`NLBD-SEC-005`), and cumulative `max_per_user` bypass (`NLBD-SEC-006`).
3. **Production Environment, Headers & Advisories Unhardened:** Current runtime runs `APP_ENV=local`, `APP_DEBUG=true`, SQLite, database queue/cache/sessions, `SESSION_SECURE_COOKIE=null`, `LOG_LEVEL=debug` default, zero global security headers, and 6 Composer + 4 NPM audit advisories (`laravel/framework < 12.71.0`, Symfony `http-kernel`/`mailer`/`routing` CVEs).

### Overall Verdict: **FAIL**
While Phases 1–4 substantially hardened trip PINs, private photo storage, payment state integrity, retention pruning, caching, and scheduled alerts (**357/357 tests passing**), **NightLifeBD must NOT be deployed to production** until the High findings, missing rate limits/headers, dependency updates, production infrastructure configuration, and real merchant payment integration are remediated and covered by automated regression tests.
