# NightLifeBD — Phase 8, Batch 4C: Independent Security Hardening Verification

**Verification Date:** 2026-12-07  
**Mode:** Strict Read-Only Independent Audit (zero edits to application code, routes, configuration, migrations, tests, dependencies, or existing reports)  
**Project:** `C:\capstone demo 2\nightlifebd-main` (`Laravel 12.75.0`, `PHP 8.2.12`)  
**Payment & Demo Boundary:** `NIGHTLIFE_PAYMENTS_DRIVER=none`, `NIGHTLIFE_DEMO_ENABLED=false` in production

---

## 1. Exact Files Inspected

- `docs/PHASE8_BATCH4_PRODUCTION_DEPLOYMENT_READINESS_AUDIT.md`, `docs/PHASE8_BATCH3A_CROSS_DATABASE_VERIFICATION.md`, `docs/PHASE8_BATCH3E_FINAL_REGRESSION_COVERAGE.md` (note: `docs/PHASE8_BATCH4B_SECURITY_POLISH_REPORT.md` does not exist on disk).
- `app/Providers/AppServiceProvider.php` (`L34–106`)
- `routes/web.php` (`L41–195`)
- `resources/views/events/show.blade.php` (`L470–560`) and `resources/views/route/index.blade.php` (`L300–425`)
- `app/Support/LogRedactor.php` (`L1–31`)
- `app/Services/GeminiService.php`, `app/Services/GooglePlacesEnricherService.php`, `app/Services/LiveEnvironmentService.php`, `app/Services/LiveTrafficService.php`, `app/Services/AlertService.php`, plus exception-logging scan across all `app/Services/*.php`
- `app/Http/Middleware/SecurityHeaders.php` (`L1–58`)
- `tests/Feature/Phase8Batch4BHardeningTest.php` (`L1–165`)

---

## 2. Verification Methods & Findings

### 2.1 Rate-Limit Verification
- **Telegram Webhook (`POST /webhooks/telegram`):** Attached `throttle:telegram-webhook` (`Limit::perMinute(120)->by('telegram-webhook:'.$request->ip())` in `AppServiceProvider.php:82-84`). Keyed strictly by `$request->ip()` (cannot be spoofed via user-supplied Telegram payload fields), allows 120 req/min per IP for legitimate Telegram Bot API retries/deliveries, and blocks flood/brute-force attempts (`429` at 121st request).
- **Vendor Registration (`POST /vendor/register`):** Attached `['turnstile', 'throttle:vendor-register']` (`Limit::perMinute(10)->by('vendor-register:'.$request->ip())` in `AppServiceProvider.php:86-88`). Operationally reasonable for legitimate retries while preventing automated spam.
- **Emergency Data (`GET /api/emergency-data`):** Attached `throttle:emergency-data` (`Limit::perMinute(60)->by('emergency-data:'.$userKey.'|'.$request->ip())` in `AppServiceProvider.php:90-94`). Separates authenticated user ID and IP; 60 req/min does not interfere with emergency SOS/offline-sync refreshes.
- **Timer Mutating Endpoints (`POST /timer/{timer}/confirm`, `DELETE /timer/{timer}`):** Both mutating endpoints use `throttle:timer-action` (`Limit::perMinute(30)->by('timer-action:'.$userKey.'|'.$request->ip())` in `AppServiceProvider.php:96-100`). `POST /timer` already uses `throttle:10,1,timer-store`, and `GET /timer` is read-only; no mutating timer endpoint is omitted.
- **Limitation (LOW):** In PHPUnit `RateLimiter` tests, `REMOTE_ADDR` is simulated; behind a reverse proxy in production, `TRUSTED_PROXIES` must be configured accurately so `$request->ip()` reflects the real client/Telegram IP rather than the proxy IP.

### 2.2 JavaScript Escaping Verification
- Inspected `resources/views/events/show.blade.php` (`L470–560`) and `resources/views/route/index.blade.php` (`L300–425`):
  - `obj.grade` is now wrapped in `NL.esc(obj.grade)` (`show.blade.php:523`, `route/index.blade.php:350`), matching `NL.esc(safest.grade)` in the Cost of Safety summary.
  - Translation strings inside JS expressions use `@json(__('Grade'))` and `@json(__('Unrated'))`, preventing apostrophe/quote syntax breaks in Blade-generated JS.
  - Numeric metrics (`distance_km`, `duration_min`, `incidents`, `dark_spots`, `havens`, `risk_per_km`, `extra_min`, `extra_km`, `unverified_alerts`) are wrapped in `Number(...)`. If a malformed non-numeric string were injected, `Number(...)` evaluates safely to `NaN` rather than HTML markup.
  - Surrounding template strings (`NL.esc(obj.label)`, `NL.esc(obj.recommendation_reason)`, `NL.esc(d.summary)`, `NL.esc(d.confidence.disclaimer)`, `NL.esc(w)`, `NL.esc(d.source)`) and `NL.esc` in `public/js/nl-map.js` (verified via Node VM: `<img src=x onerror=alert(1)>` -> `&lt;img src=x onerror=alert(1)&gt;`) leave no unsafe HTML interpolation paths in these builders.

### 2.3 `LogRedactor` Verification
- Inspected `app/Support/LogRedactor.php` (`L1–31`) and scanned all `getMessage(` occurrences across `app/Services/*.php`:
  - **Covered patterns:** `api_key=`, `key=`, `token=`, `secret=`, `access_token=`, `signature=` (case-insensitive `/i`, consumes URL-encoded `%XX` characters up to `&`, whitespace, `,`, or `;`), Google/Gemini `AIza...` keys, `Bearer ...` tokens, and `bot\d+:...` Telegram bot tokens; collapses whitespace and truncates cleanly at 180 chars without destroying hostnames, HTTP status codes, or error context.
  - **Call sites:** `GeminiService`, `GooglePlacesEnricherService`, `LiveEnvironmentService`, and all 3 `LiveTrafficService` catch blocks route through `LogRedactor::sanitize()`. `AlertService` (`sanitizeError`), `HttpSmsChannel`, and `RouteService` (`sanitizeForLog`) also scrub tokens/phones/emails; `LiveNewsIncidentService:325` logs only public RSS URLs.
  - **Minor Edge Case (LOW):** The `\b` word boundary before `(?:api_?key|...)` matches standard `?key=` / `&key=` query parameters, but would not match a prefixed custom param like `my_secret=`. No current service uses such a parameter name.

### 2.4 CSP & Synchronous Notification Limitations
- **CSP (`app/Http/Middleware/SecurityHeaders.php:38–57`):**
  - Enforces `default-src 'self'`, `base-uri 'self'`, `form-action 'self'`, `frame-ancestors 'self'`, `object-src 'none'`, plus explicit CDN allowlists for Leaflet, MapLibre, Chart.js, Bunny/Google Fonts, and Cloudflare Turnstile.
  - **MEDIUM Limitation:** `script-src` still includes `'unsafe-inline' 'unsafe-eval'` (`L47`) and `style-src` includes `'unsafe-inline'` (`L48`) to support Alpine.js expression evaluation and inline Blade scripts. Removing these requires migrating inline scripts to Vite modules post-launch.
- **`AlertService::notifyContacts()` (`app/Services/AlertService.php:38–275`):**
  - **Semantics & Failure Handling:** Runs synchronously across Email (`Mail::raw`), Telegram (`Http::timeout(8)`), and SMS (`SmsChannel`), recording per-contact `AlertDelivery` rows and returning exact channel statuses (`confirmed`, `partial`, `failed`, `logged_local`, `sent`, `not_configured`, `is_simulation`, `summary`). Does not auto-retry; surfaces failures immediately so the user sees whether to fall back to manual SMS/WhatsApp/999.
  - **Duplicate Risk:** Mitigated upstream by `SafetyController::sos()` (`Cache::add()` 60s lock + `SosRequest` DB unique constraint).
  - **Launch Assessment:** Acceptable for initial launch **provided** per-user emergency contact limits remain bounded (`ContactLimitTest`) and PHP `max_execution_time >= 60s` is configured (worst-case 5 unresponsive Telegram contacts × 8s timeout = ~40s). Asynchronous dispatch with status polling is recommended post-launch.

### 2.5 Payment & Demo Constraints
- Verified `config/nightlife.php` (`payments_driver => 'none'`), `AppServiceProvider` (binds `NonePaymentGateway` unless non-prod + `demo_enabled` + `mock`), `EventBookingController` (rejects `totalMinor > 0` under `none`, `mockWebhook` returns `404` in production), `Vendor\EventBoothController` (blocks paid booth settlement under `none`/`mock` in production), and `EnsureDemoMode` (`404` in production). Free bookings remain functional.

---

## 3. Verification Results

All checks ran non-destructively after the Batch 4B edits (temporary `10.4.32-MariaDB` daemon and scratch datadir were shut down and deleted afterward; primary DB untouched):

| Check | Engine / Environment | Result |
|---|---|---|
| `php artisan test tests/Feature/Phase8Batch4BHardeningTest.php` | `SQLite 3.39.2` | **5 passed (238 assertions)** |
| `php artisan test` *(full suite)* | `SQLite 3.39.2` | **470 passed (3,569 assertions)**, 0 failed, 0 skipped |
| `php artisan test` *(full suite)* | `MariaDB 10.4.32` (strict SQL mode) | **470 passed (3,569 assertions)**, 0 failed, 0 skipped |
| `composer lint` (`pint`) | `PHP 8.2.12` | **Passed** (`exit 0`) |
| `composer audit` | Composer lockfile | **0 advisories** (`exit 0`) |
| `npm audit` | npm lockfile | **0 vulnerabilities** (`exit 0`) |
| `npm run build` | Vite `7.3.7` | **Built cleanly** (`59 modules`, `2.89s`, `exit 0`) |

---

## 4. Findings by Severity

- **Critical:** None.
- **High:** None.
- **Medium:**
  1. `SecurityHeaders.php:47-48` retains `'unsafe-inline' 'unsafe-eval'` in `script-src` (documented post-launch Vite refactor).
  2. Oracle MySQL 8.0 and PostgreSQL 15+ remain unexecuted locally (staging/CI verification required if selected).
- **Low:**
  1. `AlertService::notifyContacts()` synchronous execution latency under multiple unresponsive Telegram contacts (mitigated by bounded contact count and `max_execution_time >= 60s`).
  2. `TRUSTED_PROXIES` must be configured in production for accurate per-IP rate limiting on `telegram-webhook` / `vendor-register`.
  3. `LogRedactor::sanitize()` `\b` prefix would not match underscore-prefixed parameter names like `my_secret=`.
  4. `docs/PHASE8_BATCH4B_SECURITY_POLISH_REPORT.md` was not present on disk (Batch 4B changes were verified directly from source and tests).

---

## 5. Closure Assessment

All Batch 4B security polish items (webhook/endpoint throttling, `NL.esc(obj.grade)` + `Number(...)` JS escaping, and `LogRedactor` secret scrubbing) are independently verified and backed by passing SQLite and strict `MariaDB 10.4.32` suites (`470 passed, 3,569 assertions`). No separate remediation batch is required before staging, provided the documented CSP, synchronous-alert, proxy, and MySQL 8/PostgreSQL 15+ staging checks are tracked.

**BATCH 4B VERIFIED WITH DOCUMENTED LIMITATIONS**
