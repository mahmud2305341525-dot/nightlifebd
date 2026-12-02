<?php

namespace Tests\Feature;

use App\Models\AlertDelivery;
use App\Models\AuditLog;
use App\Models\EmergencyContact;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventNotification;
use App\Models\EventTicketTier;
use App\Models\PaymentEvent;
use App\Models\Report;
use App\Models\ReportAppeal;
use App\Models\ReportFlag;
use App\Models\ReportPhoto;
use App\Models\SafetyTimer;
use App\Models\SosRequest;
use App\Models\Trip;
use App\Models\TripPing;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueClaim;
use App\Models\VenueOwnerProfile;
use App\Services\IncidentPhotoService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class Phase3PrivacyAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_user_cannot_export_personal_data(): void
    {
        $this->get(route('profile.export'))->assertRedirect(route('login'));
        $this->post(route('profile.export.confirmed'))->assertRedirect(route('login'));
    }

    public function test_personal_data_export_includes_all_user_sections_excludes_secrets_and_isolates_other_users(): void
    {
        Storage::fake('local');

        $user = User::factory()->create([
            'password' => Hash::make('MySecretPass!99'),
            'remember_token' => 'REMEMBER-SECRET-XYZ',
        ]);
        $otherUser = User::factory()->create([
            'name' => 'Other Private Person',
            'email' => 'other-private@example.com',
        ]);

        $venue = $this->makeVenue([
            'name' => 'Banani Safe Lounge',
            'area' => 'Banani',
        ]);

        VenueOwnerProfile::create([
            'user_id' => $user->id,
            'business_name' => 'My Dhaka Hospitality Ltd',
            'phone' => '01700000011',
            'trade_license_no' => 'TL-9988',
            'business_address' => 'Banani, Dhaka',
            'verification_status' => 'pending',
        ]);

        EmergencyContact::create([
            'user_id' => $user->id,
            'name' => 'Trusted Sister',
            'phone' => '01711112222',
            'relation' => 'sister',
            'email' => 'sister@example.com',
            'telegram_verification_token' => 'SECRET-TG-LINK-TOKEN',
            'telegram_chat_id' => '999888777',
            'verification_status' => 'verified',
        ]);

        $report = Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Own safety incident export check',
            'category' => 'harassment',
            'severity' => 3,
            'status' => 'pending',
            'incident_time' => now()->subHour(),
        ]);

        $otherReport = Report::create([
            'user_id' => $otherUser->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'OTHER-USER-REPORT-SHOULD-NOT-EXPORT',
            'category' => 'other',
            'severity' => 2,
            'status' => 'pending',
            'incident_time' => now()->subHour(),
        ]);

        $trip = Trip::create([
            'user_id' => $user->id,
            'token' => 'secret-trip-link-token-1234567890abcdef',
            'kind' => 'walk',
            'destination' => 'Gulshan 2',
            'vehicle_plate' => 'DHK-9999',
            'share_pin' => Hash::make('4321'),
            'expires_at' => now()->addHour(),
        ]);
        TripPing::create(['trip_id' => $trip->id, 'lat' => 23.79, 'lng' => 90.40]);

        SafetyTimer::create([
            'user_id' => $user->id,
            'note' => 'Walk home timer',
            'due_at' => now()->addMinutes(20),
        ]);
        SafetyTimer::create([
            'user_id' => $otherUser->id,
            'note' => 'OTHER-USER-TIMER',
            'due_at' => now()->addMinutes(20),
        ]);

        $event = Event::create([
            'venue_id' => $venue->id,
            'organizer_id' => $otherUser->id,
            'title' => 'Acoustic Dhaka Night',
            'category' => 'live_music',
            'description' => 'Live acoustic showcase',
            'area' => 'Banani',
            'address' => 'Road 11',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'status' => 'published',
        ]);
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'General',
            'price' => 500,
            'capacity' => 50,
            'booked_count' => 1,
        ]);

        EventBooking::create([
            'booking_reference' => 'NL-EVT-EXP001',
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => '500.00',
            'total_price' => '500.00',
            'currency' => 'BDT',
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'qr_token' => 'SECRET-QR-TOKEN-DO-NOT-EXPORT',
            'idempotency_key' => 'SECRET-IDEMPOTENCY-KEY-DO-NOT-EXPORT',
            'status' => 'confirmed',
        ]);
        EventBooking::create([
            'booking_reference' => 'NL-EVT-OTHER99',
            'user_id' => $otherUser->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => '500.00',
            'total_price' => '500.00',
            'currency' => 'BDT',
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);

        $user->favoriteVenues()->attach($venue->id, ['created_at' => now()]);

        EventNotification::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'title' => 'Doors open soon',
            'message' => 'Arrive 15 minutes early.',
            'is_read' => false,
        ]);

        VenueClaim::create([
            'venue_id' => $venue->id,
            'user_id' => $user->id,
            'evidence_path' => 'claims/internal-secret-doc.pdf',
            'phone' => '01700000011',
            'email' => $user->email,
            'note' => 'Owner verification request',
            'status' => 'pending',
        ]);

        ReportFlag::create([
            'report_id' => $otherReport->id,
            'user_id' => $user->id,
            'reason' => 'spam',
            'details' => 'Looks promotional',
            'status' => 'pending',
        ]);

        ReportAppeal::create([
            'report_id' => $report->id,
            'user_id' => $user->id,
            'reason' => 'Additional witness context available',
            'status' => 'pending',
        ]);

        SosRequest::create([
            'user_id' => $user->id,
            'request_id' => 'sos-req-001',
            'status' => 'completed',
            'summary' => 'SOS alerted 1 contact',
            'response_payload' => ['internal_token' => 'hidden'],
            'expires_at' => now()->addHours(12),
        ]);

        $response = $this->actingAs($user)->post(route('profile.export.confirmed'), [
            'current_password' => 'MySecretPass!99',
        ]);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertHeader('Pragma', 'no-cache');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $raw = $response->getContent();
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('MySecretPass!99', $raw);
        $this->assertStringNotContainsString('REMEMBER-SECRET-XYZ', $raw);
        $this->assertStringNotContainsString('SECRET-TG-LINK-TOKEN', $raw);
        $this->assertStringNotContainsString('999888777', $raw);
        $this->assertStringNotContainsString('secret-trip-link-token-1234567890abcdef', $raw);
        $this->assertStringNotContainsString('SECRET-QR-TOKEN-DO-NOT-EXPORT', $raw);
        $this->assertStringNotContainsString('SECRET-IDEMPOTENCY-KEY-DO-NOT-EXPORT', $raw);
        $this->assertStringNotContainsString('claims/internal-secret-doc.pdf', $raw);
        $this->assertStringNotContainsString('OTHER-USER-REPORT-SHOULD-NOT-EXPORT', $raw);
        $this->assertStringNotContainsString('OTHER-USER-TIMER', $raw);
        $this->assertStringNotContainsString('NL-EVT-OTHER99', $raw);

        $data = json_decode($raw, true);
        $this->assertSame(JSON_ERROR_NONE, json_last_error());
        $this->assertSame('My Dhaka Hospitality Ltd', $data['owner_profile']['business_name']);
        $this->assertCount(1, $data['safety_timers']);
        $this->assertCount(1, $data['event_bookings']);
        $this->assertSame('NL-EVT-EXP001', $data['event_bookings'][0]['booking_reference']);
        $this->assertCount(1, $data['favorite_venues']);
        $this->assertCount(1, $data['event_notifications']);
        $this->assertCount(1, $data['venue_claims']);
        $this->assertCount(1, $data['report_flags']);
        $this->assertCount(1, $data['report_appeals']);
        $this->assertCount(1, $data['sos_requests']);
        $this->assertNotEmpty($data['export_metadata']['excluded_data']);

        // Private temp export file must have been cleaned up immediately in finally
        $this->assertCount(0, Storage::disk('local')->allFiles("private_exports/{$user->id}"));

        // Audit log must exist and contain no email/phone/tokens
        $audit = AuditLog::where('user_id', $user->id)->where('action', 'user.data_exported')->latest('id')->first();
        $this->assertNotNull($audit);
        $auditJson = json_encode($audit->meta);
        $this->assertStringNotContainsString($user->email, (string) $auditJson);
        $this->assertStringNotContainsString('MySecretPass!99', (string) $auditJson);
    }

    public function test_personal_data_export_enforces_password_reauth_when_configured_or_submitted_via_post(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('CorrectPass!1'),
        ]);

        // POST export always requires valid current_password
        $this->actingAs($user)
            ->post(route('profile.export.confirmed'), ['current_password' => 'WrongPass!1'])
            ->assertSessionHasErrors('current_password');

        // When reauth is required by config (or production env), GET export also enforces current_password
        Config::set('nightlife.export_require_reauth', true);

        $this->actingAs($user)
            ->getJson(route('profile.export'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->actingAs($user)
            ->get(route('profile.export', ['current_password' => 'CorrectPass!1']))
            ->assertOk();
    }

    public function test_verified_report_does_not_auto_publish_photos_to_public_or_venue_page(): void
    {
        Storage::fake(IncidentPhotoService::DISK);

        $author = $this->userWithRole('user');
        $stranger = $this->userWithRole('user');
        $staff = $this->userWithRole('safety_admin');
        $venue = $this->makeVenue(['status' => 'approved', 'is_restricted' => false]);

        $report = Report::create([
            'user_id' => $author->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Verified incident report whose evidence must stay private by default.',
            'category' => 'harassment',
            'severity' => 4,
            'incident_time' => now(),
            'status' => 'verified',
        ]);

        Storage::disk(IncidentPhotoService::DISK)->put('photos/private_verified.jpg', 'full-bytes');
        Storage::disk(IncidentPhotoService::DISK)->put('thumbs/private_verified.jpg', 'thumb-bytes');

        $photo = ReportPhoto::create([
            'report_id' => $report->id,
            'path' => 'photos/private_verified.jpg',
            'thumbnail' => 'thumbs/private_verified.jpg',
            'size_bytes' => 100,
        ]);

        $this->assertFalse((bool) $photo->is_public);

        // Guest and stranger are denied on BOTH full and thumb
        $this->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'full']))->assertForbidden();
        $this->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'thumb']))->assertForbidden();
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'full']))->assertForbidden();
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'thumb']))->assertForbidden();

        // Venue public page must NOT render unpublished photo URLs
        $venuePage = $this->get(route('venues.show', $venue))->assertOk();
        $venuePage->assertDontSee($photo->thumbUrl());
        $venuePage->assertDontSee($photo->url());

        // Author and moderator still retain private access with strict no-store headers
        $authorResp = $this->actingAs($author)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'thumb']))->assertOk();
        $this->assertStringContainsString('no-store', (string) $authorResp->headers->get('Cache-Control'));

        $staffResp = $this->actingAs($staff)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'full']))->assertOk();
        $this->assertStringContainsString('no-store', (string) $staffResp->headers->get('Cache-Control'));
    }

    public function test_moderator_explicit_photo_publication_and_unpublication_workflow(): void
    {
        Storage::fake(IncidentPhotoService::DISK);

        $author = $this->userWithRole('user');
        $stranger = $this->userWithRole('user');
        $staff = $this->userWithRole('safety_admin');
        $venue = $this->makeVenue(['status' => 'approved', 'is_restricted' => false]);

        $report = Report::create([
            'user_id' => $author->id,
            'venue_id' => $venue->id,
            'kind' => 'review',
            'rating' => 5,
            'body' => 'Great street lighting outside the venue.',
            'category' => 'positive',
            'severity' => 1,
            'incident_time' => now(),
            'status' => 'pending',
        ]);

        Storage::disk(IncidentPhotoService::DISK)->put('photos/mod_pub.jpg', 'full-bytes');
        Storage::disk(IncidentPhotoService::DISK)->put('thumbs/mod_pub.jpg', 'thumb-bytes');

        $photo = ReportPhoto::create([
            'report_id' => $report->id,
            'path' => 'photos/mod_pub.jpg',
            'thumbnail' => 'thumbs/mod_pub.jpg',
            'size_bytes' => 128,
            'is_public' => false,
        ]);

        // Regular users cannot invoke publish/unpublish
        $this->actingAs($author)->post(route('admin.reports.photos.publish', $photo))->assertForbidden();

        // Cannot publish photo while report is pending
        $this->actingAs($staff)->postJson(route('admin.reports.photos.publish', $photo))->assertStatus(422);
        $this->assertFalse($photo->fresh()->is_public);

        // Verifying report still keeps photo private until explicitly published
        $this->actingAs($staff)->post(route('admin.reports.verify', $report))->assertRedirect();
        $this->assertSame('verified', $report->fresh()->status);
        $this->assertFalse($photo->fresh()->is_public);
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'thumb']))->assertForbidden();

        // Moderator explicitly publishes photo
        $this->actingAs($staff)->post(route('admin.reports.photos.publish', $photo))->assertRedirect();
        $photo->refresh();
        $this->assertTrue($photo->is_public);
        $this->assertSame($staff->id, $photo->published_by);
        $this->assertNotNull($photo->published_at);

        // Stranger / public viewer can now view full + thumb and sees it on venue page
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'thumb']))->assertOk();
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'full']))->assertOk();
        $this->actingAs($stranger)->get(route('venues.show', $venue))->assertOk()->assertSee($photo->thumbUrl(), false);

        // AuditLog captured publication
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $staff->id,
            'action' => 'report_photo.published',
        ]);

        // Unpublishing reverts public visibility immediately
        $this->actingAs($staff)->post(route('admin.reports.photos.unpublish', $photo))->assertRedirect();
        $this->assertFalse($photo->fresh()->is_public);
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $photo, 'variant' => 'thumb']))->assertForbidden();
        $this->actingAs($stranger)->get(route('venues.show', $venue))->assertOk()->assertDontSee($photo->thumbUrl());
    }

    public function test_strip_binary_metadata_removes_exif_iptc_com_and_handles_truncated_jpeg(): void
    {
        $service = app(IncidentPhotoService::class);

        $app0 = "\xFF\xE0\x00\x07JFIF\x00";
        $app1 = "\xFF\xE1\x00\x0EEXIF-GPS-LAT";
        $app13 = "\xFF\xED\x00\x0DIPTC-SECRET";
        $com = "\xFF\xFE\x00\x09COMMENT";
        $sos = "\xFF\xDA\x00\x08SCANBYTES\xFF\xD9";

        $syntheticJpeg = "\xFF\xD8".$app0.$app1.$app13.$com.$sos;
        $cleaned = $service->stripBinaryMetadata($syntheticJpeg, 'image/jpeg');

        $this->assertStringContainsString('JFIF', $cleaned);
        $this->assertStringContainsString('SCANBYTES', $cleaned);
        $this->assertStringNotContainsString('EXIF-GPS-LAT', $cleaned);
        $this->assertStringNotContainsString('IPTC-SECRET', $cleaned);
        $this->assertStringNotContainsString('COMMENT', $cleaned);

        // Malformed/truncated segment must not trigger out-of-bounds offset exception
        $truncated = "\xFF\xD8\xFF\xE1\x00";
        $result = $service->stripBinaryMetadata($truncated, 'image/jpeg');
        $this->assertSame("\xFF\xD8", $result);
    }

    public function test_purge_trips_respects_configured_retention_hours(): void
    {
        $user = User::factory()->create();

        Config::set('nightlife.retention.trip_pings_hours', 12);

        $tripOld = Trip::create([
            'user_id' => $user->id,
            'token' => str_repeat('a', 40),
            'kind' => 'walk',
            'last_lat' => 23.79,
            'last_lng' => 90.40,
            'expires_at' => now()->subHours(13),
            'ended_at' => now()->subHours(13),
        ]);
        TripPing::create(['trip_id' => $tripOld->id, 'lat' => 23.79, 'lng' => 90.40]);

        $tripRecent = Trip::create([
            'user_id' => $user->id,
            'token' => str_repeat('b', 40),
            'kind' => 'walk',
            'last_lat' => 23.80,
            'last_lng' => 90.41,
            'expires_at' => now()->subHours(6),
            'ended_at' => now()->subHours(6),
        ]);
        TripPing::create(['trip_id' => $tripRecent->id, 'lat' => 23.80, 'lng' => 90.41]);

        $this->artisan('trips:purge')->assertSuccessful();

        $this->assertSame(0, TripPing::where('trip_id', $tripOld->id)->count());
        $this->assertNull($tripOld->fresh()->last_lat);
        $this->assertSame(1, TripPing::where('trip_id', $tripRecent->id)->count());
        $this->assertNotNull($tripRecent->fresh()->last_lat);
    }

    public function test_prune_retention_command_cleans_expired_privacy_data_and_preserves_financial_and_audit_logs(): void
    {
        Storage::fake(IncidentPhotoService::DISK);
        Storage::fake('local');

        $user = User::factory()->create();
        $user2 = User::factory()->create();
        $venue = $this->makeVenue();
        $photoDisk = Storage::disk(IncidentPhotoService::DISK);

        // 1. SOS requests (24h retention)
        $expiredSos = SosRequest::create([
            'user_id' => $user->id,
            'request_id' => 'sos-expired',
            'status' => 'completed',
            'expires_at' => now()->subHours(30),
        ]);
        $freshSos = SosRequest::create([
            'user_id' => $user->id,
            'request_id' => 'sos-fresh',
            'status' => 'completed',
            'expires_at' => now()->subHours(2),
        ]);

        // 2. Alert deliveries (90d retention)
        $oldDelivery = AlertDelivery::create([
            'user_id' => $user->id,
            'channel' => 'mail',
            'status' => 'sent',
        ]);
        AlertDelivery::where('id', $oldDelivery->id)->update(['created_at' => now()->subDays(95)]);
        $recentDelivery = AlertDelivery::create([
            'user_id' => $user->id,
            'channel' => 'mail',
            'status' => 'sent',
        ]);

        // 3. Event notifications (60d retention for read or ended event)
        $event = Event::create([
            'venue_id' => $venue->id,
            'organizer_id' => $user->id,
            'title' => 'Retention Event',
            'category' => 'concert',
            'description' => 'Retention check',
            'area' => 'Banani',
            'address' => 'Road 11',
            'starts_at' => now()->subDays(70),
            'ends_at' => now()->subDays(69),
            'status' => 'completed',
        ]);
        $oldNotification = EventNotification::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'title' => 'Old Read Reminder',
            'message' => 'Old event ended',
            'is_read' => true,
        ]);
        EventNotification::where('id', $oldNotification->id)->update(['created_at' => now()->subDays(65)]);
        $freshNotification = EventNotification::create([
            'user_id' => $user2->id,
            'event_id' => $event->id,
            'title' => 'Fresh Reminder',
            'message' => 'Fresh message',
            'is_read' => false,
        ]);

        // 4. Rejected report photos (30d retention ONLY when no pending appeal)
        $rejectedReport = Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Rejected old report without appeal',
            'incident_time' => now()->subDays(40),
            'status' => 'rejected',
        ]);
        Report::where('id', $rejectedReport->id)->update(['updated_at' => now()->subDays(35)]);
        $photoDisk->put('photos/old_rejected.jpg', 'old-bytes');
        $photoDisk->put('thumbs/old_rejected.jpg', 'old-thumb');
        $oldRejectedPhoto = ReportPhoto::create([
            'report_id' => $rejectedReport->id,
            'path' => 'photos/old_rejected.jpg',
            'thumbnail' => 'thumbs/old_rejected.jpg',
            'size_bytes' => 50,
            'created_at' => now()->subDays(35),
        ]);

        $appealedRejectedReport = Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Rejected old report WITH pending appeal',
            'incident_time' => now()->subDays(40),
            'status' => 'rejected',
        ]);
        Report::where('id', $appealedRejectedReport->id)->update(['updated_at' => now()->subDays(35)]);
        ReportAppeal::create([
            'report_id' => $appealedRejectedReport->id,
            'user_id' => $user->id,
            'reason' => 'Evidence needs another look',
            'status' => 'pending',
        ]);
        $photoDisk->put('photos/appealed_rejected.jpg', 'keep-bytes');
        $photoDisk->put('thumbs/appealed_rejected.jpg', 'keep-thumb');
        $appealedPhoto = ReportPhoto::create([
            'report_id' => $appealedRejectedReport->id,
            'path' => 'photos/appealed_rejected.jpg',
            'thumbnail' => 'thumbs/appealed_rejected.jpg',
            'size_bytes' => 50,
            'created_at' => now()->subDays(35),
        ]);

        // 5. Temp private exports (>60 min)
        $localDisk = Storage::disk('local');
        $localDisk->put('private_exports/99/stale.json', '{}');
        touch($localDisk->path('private_exports/99/stale.json'), now()->subHours(2)->getTimestamp());
        $localDisk->put('private_exports/99/fresh.json', '{}');

        // 6. Preserved financial & audit records (even > 180 days old)
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'GA',
            'price' => 200,
            'capacity' => 50,
            'booked_count' => 1,
        ]);
        $booking = EventBooking::create([
            'booking_reference' => 'NL-EVT-RET001',
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => '200.00',
            'total_price' => '200.00',
            'currency' => 'BDT',
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);
        EventBooking::where('id', $booking->id)->update(['created_at' => now()->subDays(200)]);

        $paymentEvent = PaymentEvent::create([
            'event_booking_id' => $booking->id,
            'provider' => 'mock_bkash',
            'provider_reference' => 'REF-OLD-200D',
            'provider_event_id' => 'EVT-OLD-200D',
            'event_type' => 'webhook_verified',
            'amount' => '200.00',
            'currency' => 'BDT',
            'signature_status' => 'verified',
        ]);
        PaymentEvent::where('id', $paymentEvent->id)->update(['created_at' => now()->subDays(200)]);

        $audit = AuditLog::record($user->id, 'legacy.audit.event', ['keep' => true]);
        AuditLog::where('id', $audit->id)->update(['created_at' => now()->subDays(200)]);

        // Dry run must NOT delete anything
        $this->artisan('nightlife:prune-retention --dry-run')->assertSuccessful();
        $this->assertDatabaseHas('sos_requests', ['id' => $expiredSos->id]);
        $this->assertDatabaseHas('report_photos', ['id' => $oldRejectedPhoto->id]);
        $this->assertTrue($localDisk->exists('private_exports/99/stale.json'));

        // Live prune
        $this->artisan('nightlife:prune-retention')->assertSuccessful();

        $this->assertDatabaseMissing('sos_requests', ['id' => $expiredSos->id]);
        $this->assertDatabaseHas('sos_requests', ['id' => $freshSos->id]);

        $this->assertDatabaseMissing('alert_deliveries', ['id' => $oldDelivery->id]);
        $this->assertDatabaseHas('alert_deliveries', ['id' => $recentDelivery->id]);

        $this->assertDatabaseMissing('event_notifications', ['id' => $oldNotification->id]);
        $this->assertDatabaseHas('event_notifications', ['id' => $freshNotification->id]);

        $this->assertDatabaseMissing('report_photos', ['id' => $oldRejectedPhoto->id]);
        $this->assertFalse($photoDisk->exists('photos/old_rejected.jpg'));
        $this->assertFalse($photoDisk->exists('thumbs/old_rejected.jpg'));

        $this->assertDatabaseHas('report_photos', ['id' => $appealedPhoto->id]);
        $this->assertTrue($photoDisk->exists('photos/appealed_rejected.jpg'));

        $this->assertFalse($localDisk->exists('private_exports/99/stale.json'));
        $this->assertTrue($localDisk->exists('private_exports/99/fresh.json'));

        // Financial and audit records remain intact
        $this->assertDatabaseHas('event_bookings', ['id' => $booking->id]);
        $this->assertDatabaseHas('payment_events', ['id' => $paymentEvent->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $audit->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'retention.pruned']);
    }

    public function test_retention_prune_command_is_registered_daily_in_schedule(): void
    {
        $events = collect(app(Schedule::class)->events());
        $pruneEvent = $events->first(fn ($e) => str_contains($e->command, 'nightlife:prune-retention'));

        $this->assertNotNull($pruneEvent);
        $this->assertSame('0 0 * * *', $pruneEvent->expression);
    }

    public function test_sos_audit_log_redacts_raw_gps_coordinates_and_trip_endpoints_set_no_store_headers(): void
    {
        $user = $this->userWithRole('user');
        $user->emergencyContacts()->create([
            'name' => 'Mom',
            'phone' => '01712345678',
            'email' => 'mom@example.com',
        ]);

        $this->actingAs($user)->postJson('/sos', [
            'lat' => 23.784123,
            'lng' => 90.415987,
        ])->assertOk();

        $log = AuditLog::where('action', 'sos.triggered')->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertNull($log->meta['lat']);
        $this->assertNull($log->meta['lng']);
        $this->assertTrue($log->meta['has_coordinates']);

        $trip = Trip::create([
            'user_id' => $user->id,
            'token' => str_repeat('x', 40),
            'kind' => 'trip',
            'last_lat' => 23.78,
            'last_lng' => 90.41,
            'expires_at' => now()->addHour(),
        ]);

        $ownerView = $this->actingAs($user)->get(route('trips.show', $trip->token))->assertOk();
        $this->assertStringContainsString('no-store', (string) $ownerView->headers->get('Cache-Control'));

        $trackView = $this->get(route('track.show', $trip->token))->assertOk();
        $this->assertStringContainsString('no-store', (string) $trackView->headers->get('Cache-Control'));

        $trackJson = $this->getJson(route('track.data', $trip->token))->assertOk();
        $this->assertStringContainsString('no-store', (string) $trackJson->headers->get('Cache-Control'));
    }

    public function test_emergency_contacts_isolate_other_users_and_hide_telegram_secrets(): void
    {
        Config::set('services.telegram.token', '123456789:ABC_SECRET_BOT_TOKEN_XYZ');

        Http::fake([
            'https://api.telegram.org/*' => fn () => throw new \RuntimeException('Connection error to https://api.telegram.org/bot123456789:ABC_SECRET_BOT_TOKEN_XYZ/sendMessage for 01711112222'),
        ]);

        $owner = $this->userWithRole('user');
        $attacker = $this->userWithRole('user');

        $contact = EmergencyContact::create([
            'user_id' => $owner->id,
            'name' => 'Hidden Contact',
            'phone' => '01711112222',
            'relation' => 'sibling',
            'email' => 'secret-contact@example.com',
            'telegram_chat_id' => '555666777',
            'telegram_verification_token' => 'VERIFY-SECRET-TOKEN',
            'verification_status' => 'verified',
        ]);

        // Another user cannot link Telegram or delete owner's contact
        $this->actingAs($attacker)->post(route('contacts.telegram-link', $contact))->assertForbidden();
        $this->actingAs($attacker)->delete(route('contacts.destroy', $contact))->assertForbidden();
        $this->assertDatabaseHas('emergency_contacts', ['id' => $contact->id]);

        // Model serialization hides Telegram tokens/chat_id
        $serialized = $contact->toArray();
        $this->assertArrayNotHasKey('telegram_verification_token', $serialized);
        $this->assertArrayNotHasKey('telegram_chat_id', $serialized);

        // API endpoint hides email & telegram fields
        $apiData = $this->actingAs($owner)->getJson(route('api.emergency'))->assertOk()->json();
        $this->assertSame(['name', 'phone', 'relation'], array_keys($apiData['contacts'][0]));

        // Exception errors during alert dispatch sanitize Telegram bot token and contact PII
        $this->actingAs($owner)->postJson('/sos', ['lat' => 23.78, 'lng' => 90.41])->assertOk();
        $delivery = AlertDelivery::where('user_id', $owner->id)->where('channel', 'telegram')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('ABC_SECRET_BOT_TOKEN_XYZ', (string) $delivery->error);
        $this->assertStringNotContainsString('01711112222', (string) $delivery->error);
        $this->assertStringContainsString('bot[REDACTED]', (string) $delivery->error);
    }

    public function test_account_deletion_anonymizes_reports_cleans_private_data_and_preserves_financial_and_audit_records(): void
    {
        Storage::fake(IncidentPhotoService::DISK);

        $organizer = $this->userWithRole('event_organizer');
        $user = User::factory()->create([
            'email' => 'delete-me@example.com',
            'password' => Hash::make('MyPass123!'),
        ]);
        $stranger = $this->userWithRole('user');
        $venue = $this->makeVenue();

        $pendingReport = Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Private unverified report before account deletion',
            'incident_time' => now()->subHour(),
            'status' => 'pending',
            'is_anonymous' => false,
        ]);

        Storage::disk(IncidentPhotoService::DISK)->put('photos/del_pending.jpg', 'bytes');
        Storage::disk(IncidentPhotoService::DISK)->put('thumbs/del_pending.jpg', 'thumb');
        $pendingPhoto = ReportPhoto::create([
            'report_id' => $pendingReport->id,
            'path' => 'photos/del_pending.jpg',
            'thumbnail' => 'thumbs/del_pending.jpg',
            'size_bytes' => 50,
            'is_public' => false,
        ]);

        $trip = Trip::create([
            'user_id' => $user->id,
            'token' => str_repeat('z', 40),
            'kind' => 'walk',
            'expires_at' => now()->addHour(),
        ]);
        TripPing::create(['trip_id' => $trip->id, 'lat' => 23.78, 'lng' => 90.41]);
        $user->emergencyContacts()->create(['name' => 'Sister', 'phone' => '01755556666']);
        SafetyTimer::create(['user_id' => $user->id, 'due_at' => now()->addMinutes(30)]);
        SosRequest::create([
            'user_id' => $user->id,
            'request_id' => 'del-sos-01',
            'status' => 'dispatched',
            'expires_at' => now()->addMinute(),
        ]);

        $event = Event::create([
            'venue_id' => $venue->id,
            'organizer_id' => $organizer->id,
            'title' => 'Preserved Financial Event',
            'category' => 'concert',
            'description' => 'Account deletion financial integrity check',
            'area' => 'Banani',
            'address' => 'Road 11',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHours(4),
            'status' => 'published',
        ]);
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 1000,
            'capacity' => 20,
            'booked_count' => 2,
        ]);
        $booking = EventBooking::create([
            'booking_reference' => 'NL-EVT-DEL001',
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'unit_price' => '1000.00',
            'total_price' => '2000.00',
            'currency' => 'BDT',
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);
        $paymentEvent = PaymentEvent::create([
            'event_booking_id' => $booking->id,
            'provider' => 'mock_bkash',
            'provider_reference' => 'REF-DEL-01',
            'provider_event_id' => 'EVT-DEL-01',
            'event_type' => 'webhook_verified',
            'amount' => '2000.00',
            'currency' => 'BDT',
            'signature_status' => 'verified',
        ]);

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'MyPass123!'])
            ->assertRedirect('/');

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseCount('emergency_contacts', 0);
        $this->assertDatabaseCount('trips', 0);
        $this->assertDatabaseCount('trip_pings', 0);
        $this->assertDatabaseCount('safety_timers', 0);
        $this->assertDatabaseCount('sos_requests', 0);

        // Community report anonymized; private photo remains staff-only
        $pendingReport->refresh();
        $this->assertNull($pendingReport->user_id);
        $this->assertTrue((bool) $pendingReport->is_anonymous);
        $this->actingAs($stranger)->get(route('reports.photos.show', ['photo' => $pendingPhoto, 'variant' => 'full']))->assertForbidden();

        // Financial booking & payment audit trail preserved with null user_id and released seats
        $booking->refresh();
        $this->assertNull($booking->user_id);
        $this->assertSame('cancelled', $booking->status);
        $this->assertSame(0, $tier->fresh()->booked_count);
        $this->assertDatabaseHas('payment_events', ['id' => $paymentEvent->id, 'event_booking_id' => $booking->id]);

        // Anonymized booking & report views render cleanly for organizer/staff without user relation crashes
        $this->actingAs($organizer)->get(route('events.bookings.show', $booking->booking_reference))->assertOk();
        $staff = $this->userWithRole('safety_admin');
        $this->actingAs($staff)->get(route('admin.reports', ['status' => 'pending']))->assertOk();

        // Deletion event audited without user PII
        $delAudit = AuditLog::where('action', 'user.account_deleted')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('delete-me@example.com', json_encode($delAudit->meta));
    }

    public function test_ordinary_users_and_moderators_cannot_access_audit_logs(): void
    {
        $regularUser = $this->userWithRole('user');
        $moderator = $this->userWithRole('safety_admin');
        $superAdmin = $this->userWithRole('super_admin');

        $this->actingAs($regularUser)->get(route('admin.audit-logs.index'))->assertForbidden();
        $this->actingAs($moderator)->get(route('admin.audit-logs.index'))->assertForbidden();
        $this->actingAs($superAdmin)->get(route('admin.audit-logs.index'))->assertOk();
    }

    public function test_retention_prune_is_idempotent_matches_dry_run_and_keeps_db_consistent_on_disk_failure(): void
    {
        Storage::fake(IncidentPhotoService::DISK);

        $user = User::factory()->create();
        $venue = $this->makeVenue();
        $photoDisk = Storage::disk(IncidentPhotoService::DISK);

        $expiredSos = SosRequest::create([
            'user_id' => $user->id,
            'request_id' => 'idem-sos',
            'status' => 'completed',
            'expires_at' => now()->subHours(48),
        ]);

        // Rejected report with recently resolved appeal must still be protected within retention window
        $recentAppealReport = Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Recently resolved appeal protects evidence photo',
            'incident_time' => now()->subDays(40),
            'status' => 'rejected',
        ]);
        Report::where('id', $recentAppealReport->id)->update(['updated_at' => now()->subDays(35)]);
        $appeal = ReportAppeal::create([
            'report_id' => $recentAppealReport->id,
            'user_id' => $user->id,
            'reason' => 'Appeal reviewed 5 days ago',
            'status' => 'rejected',
        ]);
        ReportAppeal::where('id', $appeal->id)->update(['updated_at' => now()->subDays(5)]);
        $photoDisk->put('photos/recent_appeal.jpg', 'bytes');
        $photoDisk->put('thumbs/recent_appeal.jpg', 'thumb');
        $protectedPhoto = ReportPhoto::create([
            'report_id' => $recentAppealReport->id,
            'path' => 'photos/recent_appeal.jpg',
            'thumbnail' => 'thumbs/recent_appeal.jpg',
            'size_bytes' => 50,
            'created_at' => now()->subDays(35),
        ]);

        $this->assertSame(0, Artisan::call('nightlife:prune-retention --dry-run'));
        $dryOutput = Artisan::output();
        $this->assertStringContainsString('"sos_requests":1', $dryOutput);
        $this->assertStringContainsString('"rejected_report_photos":0', $dryOutput);

        // Actual run removes the dry-run count
        $this->assertSame(0, Artisan::call('nightlife:prune-retention'));
        $liveOutput = Artisan::output();
        $this->assertStringContainsString('"sos_requests":1', $liveOutput);
        $this->assertStringContainsString('"rejected_report_photos":0', $liveOutput);

        $this->assertDatabaseMissing('sos_requests', ['id' => $expiredSos->id]);
        $this->assertDatabaseHas('report_photos', ['id' => $protectedPhoto->id]);

        // Second run is strictly idempotent and writes no redundant audit log
        $auditCountBefore = AuditLog::where('action', 'retention.pruned')->count();
        $this->assertSame(0, Artisan::call('nightlife:prune-retention'));
        $this->assertStringContainsString('"sos_requests":0', Artisan::output());
        $this->assertSame($auditCountBefore, AuditLog::where('action', 'retention.pruned')->count());

        // Simulate filesystem delete failure: ReportPhoto record remains rather than desyncing DB/disk
        $failingDisk = Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('exists')->with('photos/recent_appeal.jpg')->andReturn(true);
        $failingDisk->shouldReceive('delete')->with('photos/recent_appeal.jpg')->andReturn(false);
        Storage::shouldReceive('disk')->with(IncidentPhotoService::DISK)->andReturn($failingDisk);

        $this->assertFalse($protectedPhoto->delete());
        $this->assertDatabaseHas('report_photos', ['id' => $protectedPhoto->id]);
    }
}
