# NightLifeBD — Phase 3 Privacy & Data Protection Remediation Report

**Date**: December 1, 2026  
**Scope**: Complete Phase 3 privacy & data protection remediation and independent security review across data export, incident photo publication, location privacy, emergency contacts, account deletion, audit logging, API responses, and automated data retention.  
**Status**: Completed & Independently Verified (all Phase 1 and Phase 2 protections preserved intact).

---

## 1. Phase 1 & Phase 2 Preservation

- Pre-Phase-3 SQLite database backup created at `database/backups/database.sqlite.remediation_p3_backup`.
- Baseline before Phase 3 changes confirmed at **332 passed (1,479 assertions)** (`51.59s`).
- Zero Phase 1 security/reliability logic or Phase 2 payment state machine logic was modified (`PaymentStateService`, `MockPaymentGateway`, `EventBookingController`, `ExpirePaymentBookings` untouched).

---

## 2. Independent Privacy Review Findings Across All 7 Areas

### Area 1 — Location Privacy
- **Confirmed Protections**:
  - `TripController::show`, `ping`, and `end` enforce `abort_unless($trip->user_id === $request->user()->id, 403)`.
  - `TripController::ping`, `track`, `verifyPin`, and `trackData` enforce `$trip->isActive()` and return HTTP `410` once ended or expired; `track` and `trackData` enforce atomic `max_views` limits (`410` on exhaustion) and HMAC-verified `trip_pin_{id}` session proofs (`403` without valid PIN verification).
  - `Trip` hides `share_pin` in `$hidden` and enforces one-way hashing (`Hash::make()` / `Hash::check()`).
  - `RouteService` redacts coordinates from failure warnings (`RouteScoringTest::test_coordinate_redaction_sanitizes_latitude_and_longitude_in_logs`).
  - `HeatmapController::data` and `feed` expose only verified incident data (`round(..., 5)`), without reporter identity or raw phone/email fields.
- **Issues Discovered & Fixed**:
  1. **Raw GPS Coordinates Stored Permanently in `AuditLog`**: `SafetyController::sos()` recorded raw `$d['lat']` and `$d['lng']` into permanent `audit_logs`. Fixed to store `'lat' => null, 'lng' => null, 'has_coordinates' => isset($d['lat'], $d['lng'])` so permanent audit logs do not retain historical user GPS coordinates (while active emergency contacts still receive the live location message during dispatch).
  2. **Missing `no-store` Cache Headers on Live Tracking Endpoints**: `TripController::show()`, `track()` (active view), and `trackData()` lacked cache prevention headers. Added `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`, `Pragma: no-cache`, and `Expires: 0`.
  - *(Note: `CheckStaleTrips` includes last known coordinates inside emergency contact notifications only when a trip stalls >15m — intentional safety workflow, audited with aggregate delivery counts only.)*

### Area 2 — Emergency Contact Privacy
- **Confirmed Protections**:
  - `EmergencyContactController`: `index()` scopes queries to the signed-in user; `store()` scopes unique-phone and max-5 rules per `user_id`; `telegramLink()` and `destroy()` enforce `abort_unless($contact->user_id === $request->user()->id, 403)`; no public or shared update route exists.
  - `telegramWebhook()` requires constant-time validation (`hash_equals`) of `X-Telegram-Bot-Api-Secret-Token`.
  - `AlertService::notifyContacts()` notifies each verified contact individually without exposing one contact's phone/email/Telegram ID to other contacts.
- **Issues Discovered & Fixed**:
  1. **Missing `$hidden` Attributes on `EmergencyContact`**: Added `protected $hidden = ['telegram_verification_token', 'telegram_chat_id'];` to `app/Models/EmergencyContact.php` to prevent accidental exposure in model serialization.
  2. **Unredacted Exception Errors in `AlertService` & `HttpSmsChannel`**: Transport exceptions could expose Telegram bot URLs/tokens or contact emails/phone numbers in `Log::warning` and `alert_deliveries.error`. Added `sanitizeError()` in `AlertService` and phone redaction in `HttpSmsChannel` masking Telegram bot tokens (`bot[REDACTED]`), email addresses (`[email]`), and Bangladesh mobile numbers (`[phone]`).

### Area 3 — Account Deletion (`ProfileController::destroy`)
- **Confirmed Protections**:
  - `Report::where('user_id', $userId)->update(['user_id' => null, 'is_anonymous' => true])` anonymizes community safety reports and reviews while preserving safety scoring and incident evidence.
  - Unpublished/pending `ReportPhoto` records attached to anonymized reports retain `is_public = false` (`403` to public/strangers; moderator-only).
  - Private personal records (`emergency_contacts`, `trips`, `trip_pings`) are deleted, and held ticket capacity on future bookings is decremented.
- **Critical Issues Discovered & Fixed**:
  1. **Destructive Financial & Payment Record Cascade (`event_bookings` -> `payment_events`)**: Schema FK `event_bookings.user_id` used `cascadeOnDelete()`, meaning `$user->delete()` destroyed financial booking records and cascaded deletion to `payment_events`. Added migration `2026_12_01_000005_preserve_financial_bookings_on_user_delete.php` changing `event_bookings.user_id` to `nullable()->nullOnDelete()`, and updated `ProfileController::destroy()` inside `DB::transaction(..., 3)` to release future seat capacity, cancel upcoming unpaid/unused passes, disassociate `event_bookings.user_id = null`, explicitly purge `safetyTimers`, `eventNotifications`, `SosRequest`, `AlertDelivery`, and `private_exports/{userId}`, and record `AuditLog::record(null, 'user.account_deleted', [...counts...])` without PII.
  2. **`SessionGuard::logout()` Re-Insert Race Prevented**: Verified via SQL trace that calling `Auth::logout()` *after* `$user->delete()` triggers `cycleRememberToken()` -> `$user->save()`, which re-inserts the deleted model row when `$user->exists === false`. Placed `Auth::logout()` immediately *before* the deletion transaction and invalidated/regenerated session afterward.
  3. **Null-Safe UI Rendering for Deleted Users**: Updated `resources/views/events/pass.blade.php`, `app/Http/Controllers/Admin/EventModerationController.php`, and `resources/views/admin/reports.blade.php` to handle nullable `user` relations safely (`$booking->user?->name`, `$r->user?->name`).

### Area 4 — Audit Logging
- **Confirmed Protections**:
  - Moderation (`report.*`, `report_photo.*`, `report_flag.*`, `report_appeal.*`, `takedown.*`, `venue_claim.*`, `venue.*`, `venue_owner.*`, `event.*`), user exports (`user.data_exported`), retention pruning (`retention.pruned`), account deletion (`user.account_deleted`), payment state transitions, and SOS dispatch (`sos.triggered`) are recorded via `AuditLog::record`.
  - `GET /admin/audit-logs` is strictly protected by `['auth', 'not_banned', 'role:super_admin']`; ordinary users and `safety_admin` moderators cannot view or modify audit logs (`403`).
- **Issues Discovered & Fixed**:
  - Removed raw `lat`/`lng` storage from `sos.triggered` `AuditLog` metadata and ensured `user.data_exported`, `user.account_deleted`, and `retention.pruned` record zero user PII or secrets.
  - *(Note: `DemoSimulatorController` is isolated behind `EnsureDemoMode` which aborts in production; `DemoReset` is a local demo CLI command.)*

### Area 5 — API Response Privacy
- **Inspected Endpoints**:
  - `/api/emergency-data` (`SafetyController::emergencyData`): Authenticated only; projects `contacts` via `only(['name', 'phone', 'relation'])`, excluding email and Telegram secrets.
  - `/api/heat`, `/api/feed` (`HeatmapController`): Verified reports only; rounded coordinates, no user identifiers/emails/phones.
  - `/track/{trip}/data` (`TripController::trackData`): Active + PIN-verified + view-limited; `share_pin` hidden; `no-store` cache headers added.
  - `/api/nearest`, `/route/compute`, `/route/geocode-assist`, `/api/notifications/unread-count`, `/admin/events/check-in`: Authorized server-side without sensitive credential/PII leakage.

### Area 6 — Retention Command Safety (`PruneRetentionData` & `PurgeTrips`)
- **Configurable Policy Windows & Rationale (`config/nightlife.php` `retention`)**:

| Data Class | Default Retention | Env Key | Operational & Safety Rationale |
|---|---|---|---|
| Trip pings & last coords | `72 hours` post end/expiry | `NIGHTLIFE_RETENTION_TRIP_PINGS_HOURS` | Retains short follow-up window for overdue-trip investigations, then purges high-frequency GPS trails. |
| SOS idempotency cache | `24 hours` post expiry | `NIGHTLIFE_RETENTION_SOS_HOURS` | `sos_requests` caches 60s double-tap responses only; **permanent SOS & delivery evidence lives in `audit_logs` (retained) and `alert_deliveries` (90 days)**, so pruning `sos_requests` never destroys safety investigation evidence. |
| Alert delivery telemetry | `90 days` | `NIGHTLIFE_RETENTION_ALERT_DELIVERIES_DAYS` | Supports 3-month incident & delivery reliability audits before aging out contact delivery metadata. |
| Event notifications | `60 days` (read or ended events) | `NIGHTLIFE_RETENTION_EVENT_NOTIFICATIONS_DAYS` | Unread notifications for active/upcoming events are preserved; read/past notices age out after 60 days. |
| Rejected report photos | `30 days` post rejection | `NIGHTLIFE_RETENTION_REJECTED_PHOTOS_DAYS` | Preserves rejected uploads during moderation review/appeal window, excluding pending and recently updated appeals. |
| Private temp export files | `60 minutes` | `NIGHTLIFE_RETENTION_TEMP_EXPORTS_MINUTES` | Immediate `finally` cleanup removes temporary export JSON; 60m sweep cleans crash orphans and empty dirs. |
| Audit, Booking, Payment logs | **Retained (`true`)** | — | Required for security forensics, financial reconciliation, and legal auditability. |

- **Hardening Verified in `PruneRetentionData.php` & `ReportPhoto.php`**:
  1. **Appeal Protection**: `rejectedPhotoQuery` strictly excludes any report with `pending` appeals **or** appeals updated within the retention window (`updated_at >= $rejectedPhotoCutoff`), and filters `is_public = false`.
  2. **Filesystem Failure Atomicity**: `ReportPhoto::deleting` returns `false` (aborting SQLite/MySQL row deletion) if an existing disk file refuses deletion, and `PruneRetentionData` wraps each `$photo->delete()` in `try/catch (\Throwable)` logging only `report_photo_id` + exception class so disk failures cannot create orphaned files or silent DB mismatches.
  3. **Dry-Run Parity & Idempotency**: `--dry-run` evaluates the exact same query filters and `$staleExportFiles` filter; repeated runs yield `0` deletions and do not emit redundant `retention.pruned` audit logs.
  4. **Scheduled Execution**: Registered daily in `routes/console.php` (`Schedule::command('nightlife:prune-retention')->daily()`) alongside hourly `trips:purge`. Requires `php artisan schedule:run` every minute via cron/Supervisor in production.

### Area 7 — Photograph Publication
- **Confirmed & Verified Protections**:
  - `ReportPhotoController::show()` applies identical authorization (`$report->status === 'verified' && (bool) $photo->is_public`, or report author, or `isStaff()`) and cache headers (`no-store, private` unless explicitly published) for both `'full'` and `'thumb'` variants.
  - Only `safety_admin` / `super_admin` (`role:safety_admin|super_admin`) can access `publishPhoto` (`POST /admin/reports/photos/{photo}/publish`) and `unpublishPhoto` (`POST /admin/reports/photos/{photo}/unpublish`), returning `422` for unverified reports.
  - Rejecting a report via `ReportModerationController::decide()` automatically resets all attached photos (`is_public => false, published_at => null, published_by => null`).
  - Publication & unpublication actions are logged in `AuditLog` (`report_photo.published`, `report_photo.unpublished`).
  - Historical `report_photos` rows safely default to `is_public = false` on migration (fail-closed privacy until moderator review).
  - Pure-PHP fallback `IncidentPhotoService::stripJpegExif()` strips APP1–APP15 and COM markers with strict segment bounds checking.

---

## 3. Remediations Implemented (Data Export Included)

- **`DataPrivacyController::export()`**: Complete user-scoped JSON export covering `owner_profile`, `safety_timers`, `event_bookings`, `favorite_venues`, `event_notifications`, `venue_claims`, `report_flags`, `report_appeals`, `sos_requests`, `account`, `emergency_contacts`, `reports`, and `trips`; omits all secrets/hashes/tokens; stages temporarily on private `local` disk with `finally` cleanup; returns `no-store`, `Pragma: no-cache`, and `X-Content-Type-Options: nosniff`; enforces password reauthentication on `POST /profile/export` and when in production or `export_require_reauth=true`.

---

## 4. Files Modified / Added

### Added
- `database/migrations/2026_12_01_000004_add_publication_controls_to_report_photos_table.php`
- `database/migrations/2026_12_01_000005_preserve_financial_bookings_on_user_delete.php`
- `app/Console/Commands/PruneRetentionData.php`
- `tests/Feature/Phase3PrivacyAndRetentionTest.php`
- `docs/PHASE3_PRIVACY_REMEDIATION_REPORT.md`

### Modified
- `app/Http/Controllers/DataPrivacyController.php`
- `app/Http/Controllers/ReportPhotoController.php`
- `app/Http/Controllers/ReportController.php`
- `app/Http/Controllers/VenueController.php`
- `app/Http/Controllers/Admin/ReportModerationController.php`
- `app/Http/Controllers/Admin/EventModerationController.php`
- `app/Http/Controllers/ProfileController.php`
- `app/Http/Controllers/SafetyController.php`
- `app/Http/Controllers/TripController.php`
- `app/Models/Report.php`
- `app/Models/ReportPhoto.php`
- `app/Models/EmergencyContact.php`
- `app/Services/IncidentPhotoService.php`
- `app/Services/AlertService.php`
- `app/Services/HttpSmsChannel.php`
- `app/Console/Commands/PurgeTrips.php`
- `config/nightlife.php` & `.env.example`
- `routes/web.php` & `routes/console.php`
- `resources/views/profile/edit.blade.php`, `resources/views/admin/reports.blade.php`, `resources/views/reports/mine.blade.php`, `resources/views/events/pass.blade.php`
- `tests/Feature/ReportPhotoSecurityTest.php` *(updated `test_verified_report_photos_are_accessible_to_public` fixture creation only with `'is_public' => true, 'published_at' => now()` while retaining all assertions intact)*

---

## 5. Tests Added & Exact Post-Fix Results

### Regression Tests Added (`tests/Feature/Phase3PrivacyAndRetentionTest.php` — 14 tests)
1. `test_unauthenticated_user_cannot_export_personal_data`
2. `test_personal_data_export_includes_all_user_sections_excludes_secrets_and_isolates_other_users`
3. `test_personal_data_export_enforces_password_reauth_when_configured_or_submitted_via_post`
4. `test_verified_report_does_not_auto_publish_photos_to_public_or_venue_page`
5. `test_moderator_explicit_photo_publication_and_unpublication_workflow`
6. `test_strip_binary_metadata_removes_exif_iptc_com_and_handles_truncated_jpeg`
7. `test_purge_trips_respects_configured_retention_hours`
8. `test_prune_retention_command_cleans_expired_privacy_data_and_preserves_financial_and_audit_logs`
9. `test_retention_prune_command_is_registered_daily_in_schedule`
10. `test_sos_audit_log_redacts_raw_gps_coordinates_and_trip_endpoints_set_no_store_headers`
11. `test_emergency_contacts_isolate_other_users_and_hide_telegram_secrets`
12. `test_account_deletion_anonymizes_reports_cleans_private_data_and_preserves_financial_and_audit_records`
13. `test_ordinary_users_and_moderators_cannot_access_audit_logs`
14. `test_retention_prune_is_idempotent_matches_dry_run_and_keeps_db_consistent_on_disk_failure`

### Verification Runs Executed After Final Code Changes
- **PHP Syntax Check (`php -l`)**: 0 syntax errors across all modified/added PHP files.
- **Blade Views (`php artisan view:cache; php artisan view:clear`)**: Passed.
- **Laravel Pint (`vendor\bin\pint --test`)**: Passed (`{"tool":"pint","result":"passed"}`).
- **Migrations**: `migrate`, `migrate:rollback --step=1`, and re-`migrate` passed cleanly on both `2026_12_01_000004` and `2026_12_01_000005`.
- **Complete Laravel Test Suite (`php artisan test`)**:
  - **346 passed (1,648 assertions)**, **0 failures**, **0 skipped**, Duration: **48.56s**.

---

## 6. Remaining Risks & Operational Requirements

- **Historical Photos Default to Private (`is_public = false`)**: Existing verified reports with photos require explicit moderator approval via Admin Reports -> **Publish** before appearing publicly on venue pages.
- **Account Deletion FK Rollback Caveat**: Rolling back migration `2026_12_01_000005` (`user_id -> nullable(false)`) should not be executed in production if any deleted-user bookings already exist with `user_id = null`.
- **Production Scheduler & Queue Worker**: `nightlife:prune-retention` (`daily()`) and `trips:purge` (`hourly()`) depend on a system cron invoking `php artisan schedule:run` every minute in production.
- **Legal/Account Erasure Beyond Operational Retention**: `ProfileController::destroy` and `TakedownModerationController` handle immediate user erasure and legal takedown requests, while `nightlife:prune-retention` handles automated routine data aging.
