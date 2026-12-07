# NightLifeBD — Phase 9, Batch 2: Private Storage Migration Plan (S3-Compatible)

**Date:** 2026-12-07  
**Mode:** Strict Read-Only Design Plan (zero code or dependency edits in Batch 2)

---

## 1. Current Local Filesystem Assumptions Found

Codebase scan (`Storage::`, `->path(`, `storage_path(` across `app/`):
- **Already Flysystem-Abstracted:** `IncidentPhotoService.php` (`put`, `get`, `exists`, `delete` on `report_photos`), `ReportPhoto.php` (`deleting` hook), `HealthController.php` (`put`/`get`/`delete`), `VenueClaimController.php` (`local`), `AccountDeletionService.php` (`local`), `PruneRetentionData.php` (`local`), `DataPrivacyController.php` (`local`), `Vendor\ProfileController.php` (`public`).
- **Blockers for S3 on Render:**
  1. `composer.json` does **not** include `league/flysystem-aws-s3-v3`.
  2. `config/filesystems.php:41-47` hardcodes `report_photos` to `'driver' => 'local'` (`storage/app/private/incident_photos`), and `local` (`L33-39`) / `public` (`L49-56`) are also hardcoded to local paths.
  3. `app/Http/Controllers/ReportPhotoController.php:60,73` calls `$disk->path($relPath)` and `response()->file(...)` (which assumes a local POSIX path; S3 Flysystem adapters do not support `path()`).

---

## 2. Target S3-Compatible Private Storage Design

1. **Dependency:** Install `league/flysystem-aws-s3-v3` (`^3.0`) in `composer.json`.
2. **Disk Configuration (`config/filesystems.php`):**
   - Keep `report_photos` defaulting to `local` for local dev/tests (`REPORT_PHOTOS_DRIVER=local`), and support `s3` when `REPORT_PHOTOS_DRIVER=s3` (using private bucket + `prefix => 'incident_photos'`, `'visibility' => 'private'`).
   - Similarly allow `VENUE_CLAIMS_DISK` / `PRIVATE_STORAGE_DISK` (`local` locally, `s3` on Render with private prefix `venue_claims/` and `private_exports/`) and `PUBLIC_STORAGE_DISK` (or serve `vendor-qr/` via controller/public CDN bucket).
   - **Strict Rule:** Private buckets for `report_photos` and `venue_claims` must block all public/anonymous S3 ACLs and bucket policies (`Block Public Access` enabled).
3. **Authorized Stream Delivery (`ReportPhotoController::show()`):**
   - Preserve exact authorization order (`isPublic` (`verified && is_public`) OR `isStaff()` OR `report->user_id === $user->id`, else `403`).
   - Replace unconditional `$disk->path($relPath)` with driver-aware delivery:
     - If the resolved disk uses `'local'` driver -> `response()->file($disk->path($relPath), $headers)`.
     - Otherwise (e.g., `'s3'`) -> `response()->stream(fn () => fpassthru($stream), 200, $headers)` using `$disk->readStream($relPath)` (closing the stream cleanly) with identical `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, and `Cache-Control: private, no-cache, no-store, must-revalidate` (non-public) / `public, max-age=86400` (public) headers.
4. **Metadata Stripping, Thumbnails & Cleanup:**
   - `IncidentPhotoService::prepareSanitizedImages()` continues stripping EXIF/XMP/trailing JPEG bytes in PHP memory/GD before calling `$disk->put($fullPath, ..., 'private')` and `$disk->put($thumbPath, ..., 'private')`.
   - `ReportPhoto` `deleting` hook, `AccountDeletionService::deleteAccount()`, and `PruneRetentionData` continue calling `$disk->delete(...)` cleanly across S3 without orphan files.
5. **Existing Stored Photos Migration:**
   - For a **brand-new** Render launch, no legacy files exist to migrate.
   - If migrating an existing local instance, sync `storage/app/private/incident_photos/{photos,thumbs}` -> `s3://<private-bucket>/incident_photos/{photos,thumbs}`, `storage/app/private/venue_claims` -> `s3://<private-bucket>/venue_claims`, and `storage/app/public/vendor-qr` -> `vendor-qr/` **before** switching `REPORT_PHOTOS_DRIVER=s3`, verifying object counts and checksums before retiring local storage.
