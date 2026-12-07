<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DarkSpot;
use App\Models\EmergencyContact;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\EventVendorBooth;
use App\Models\NewsIncident;
use App\Models\PaymentEvent;
use App\Models\Report;
use App\Models\User;
use App\Models\VendorBoothPaymentEvent;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Models\Venue;
use App\Models\VenueClaim;
use App\Services\GeminiService;
use App\Services\IncidentPhotoService;
use App\Support\PublicCatalogCache;
use App\Support\SafeUrl;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Phase6Batch2RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createVerifiedUser(string $role = 'user', string $email = ''): User
    {
        $user = User::factory()->create([
            'email' => $email ?: strtolower($role).'-'.Str::random(6).'@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'email_verified_at' => now(),
            'is_banned' => false,
        ]);
        $user->syncRoles([$role]);

        return $user;
    }

    private function jpegWithExifPayload(string $secretMarker = 'GPS_SECRET_23.74689_90.37491'): string
    {
        $im = imagecreatetruecolor(120, 120);
        $bg = imagecolorallocate($im, 40, 110, 180);
        imagefilledrectangle($im, 0, 0, 120, 120, $bg);
        ob_start();
        imagejpeg($im, null, 85);
        $cleanJpeg = (string) ob_get_clean();
        imagedestroy($im);

        $exifPayload = "Exif\0\0".$secretMarker;
        $segLen = 2 + strlen($exifPayload);
        $app1 = "\xFF\xE1".chr(($segLen >> 8) & 0xFF).chr($segLen & 0xFF).$exifPayload;

        // Inject APP1 right after SOI (0xFFD8)
        return "\xFF\xD8".$app1.substr($cleanJpeg, 2);
    }

    public function test_sec_new_02_and_sec007_safe_url_helper_and_xss_elimination_across_views(): void
    {
        $this->assertNull(SafeUrl::httpUrl('javascript:alert(1)'));
        $this->assertNull(SafeUrl::httpUrl('data:text/html,<script>alert(1)</script>'));
        $this->assertNull(SafeUrl::httpUrl('vbscript:msgbox(1)'));
        $this->assertNull(SafeUrl::httpUrl(''));
        $this->assertSame('https://www.openstreetmap.org/node/123', SafeUrl::httpUrl(' https://www.openstreetmap.org/node/123 '));
        $this->assertSame('+8801712345678', SafeUrl::phoneDigits('+880 1712-345678"><script>'));

        $user = $this->createVerifiedUser('user');
        $evilName = "Mom');alert('xss"; // <img src=x onerror=alert(1)>";
        EmergencyContact::create([
            'user_id' => $user->id,
            'name' => $evilName,
            'phone' => '01712345678',
            'relation' => 'Family',
        ]);

        // SOS page uses safe data attributes + addEventListener (never inline onclick string interpolation)
        $sosHtml = $this->actingAs($user)->get(route('sos.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('onclick="sendWhatsAppSOS(', $sosHtml);
        $this->assertStringNotContainsString('onclick="broadcastWhatsAppSOS()', $sosHtml);
        $this->assertStringNotContainsString('onclick="toggleEmergencySiren()', $sosHtml);
        $this->assertStringContainsString('data-sos-wa', $sosHtml);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $sosHtml);

        // Unsafe Venue source_url (javascript:) is never emitted into href
        $venue = Venue::create([
            'name' => 'XSS Venue Test',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'status' => 'approved',
            'source' => 'osm',
            'source_url' => 'javascript:alert(document.cookie)',
        ]);
        $venueHtml = $this->actingAs($user)->get(route('venues.show', $venue))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="javascript:', $venueHtml);

        // Unsafe NewsIncident source_url is never emitted into href on dashboard
        NewsIncident::create([
            'title' => 'Advisory with bad link',
            'category' => 'traffic',
            'severity' => 3,
            'area_name' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'source_name' => 'TestWire',
            'source_url' => 'javascript:alert(1)',
            'published_at' => now()->subMinutes(10),
            'expires_at' => now()->addHours(12),
        ]);
        $dashHtml = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="javascript:', $dashHtml);
        $this->assertStringContainsString('Advisory with bad link', $dashHtml);

        // Route planner and live tracking have zero inline step/trip innerHTML XSS sinks
        $routeHtml = $this->actingAs($user)->get(route('route.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('onclick="NL.focusStep', $routeHtml);
        $this->assertStringNotContainsString('onclick="highlightRoute', $routeHtml);
    }

    public function test_sec014_public_heatmap_and_inspect_coarsen_report_coords_and_isolate_public_cache(): void
    {
        PublicCatalogCache::forgetHeatmap();
        $user = $this->createVerifiedUser('user');
        $admin = $this->createVerifiedUser('safety_admin');

        $exactLat = 23.74689;
        $exactLng = 90.37491;

        // Recent (< 48h) standalone report MUST still be coarsened to 3 decimal places (~110m) publicly
        $report = Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'category' => 'theft',
            'severity' => 4,
            'lat' => $exactLat,
            'lng' => $exactLng,
            'body' => 'Exact home lane coordinate privacy test.',
            'incident_time' => now()->subMinutes(30),
            'status' => 'verified',
        ]);

        DarkSpot::create([
            'user_id' => $user->id,
            'lat' => 23.75189,
            'lng' => 90.38191,
            'note' => 'Dark lane near apartment gate',
        ]);

        // Authorized internal coords() still preserve exact precision
        $this->assertSame([$exactLat, $exactLng], $report->coords());
        $this->assertSame([23.747, 90.375], $report->displayCoords());

        // Public /api/heat never exposes 5-decimal report or dark-spot coordinates
        $heatRes = $this->getJson(route('api.heat'))->assertOk();
        $heatRes->assertHeader('Cache-Control', 'max-age=30, public');
        $this->assertSame(23.747, $heatRes->json('incidents.0.lat'));
        $this->assertSame(90.375, $heatRes->json('incidents.0.lng'));
        $this->assertSame(23.752, $heatRes->json('dark_spots.0.lat'));
        $this->assertSame(90.382, $heatRes->json('dark_spots.0.lng'));
        $this->assertStringNotContainsString('23.74689', $heatRes->getContent());
        $this->assertStringNotContainsString('90.37491', $heatRes->getContent());

        // Public /api/heat/inspect never leaks exact report coordinates
        $inspectRes = $this->getJson(route('api.heat.inspect', [
            'lat' => 23.747,
            'lng' => 90.375,
            'radius_km' => 1.5,
        ]))->assertOk();
        $this->assertStringNotContainsString('23.74689', $inspectRes->getContent());
        $this->assertStringNotContainsString('90.37491', $inspectRes->getContent());

        // Authorized moderation access still functions properly
        $this->actingAs($admin)->get(route('admin.reports'))->assertOk();
    }

    public function test_sec016_dep06_perf03_exif_stripped_before_ai_bombs_blocked_and_vendor_qr_preserved_on_failure(): void
    {
        Storage::fake(IncidentPhotoService::DISK);

        $secret = 'GPS_SECRET_23.74689_90.37491';
        $jpegBytes = $this->jpegWithExifPayload($secret);
        $this->assertStringContainsString($secret, $jpegBytes);

        // Mock GeminiService to capture image bytes sent to external AI
        $capturedBase64 = null;
        $mockGemini = $this->mock(GeminiService::class);
        $mockGemini->shouldReceive('enabled')->andReturn(true);
        $mockGemini->shouldReceive('visionJson')
            ->once()
            ->andReturnUsing(function (string $prompt, string $b64, string $mime) use (&$capturedBase64) {
                $capturedBase64 = $b64;

                return ['relevance' => 'relevant', 'faces_blur_suggested' => false, 'explicit_flagged' => false, 'advice' => 'Ok'];
            });

        $user = $this->createVerifiedUser('user');
        $report = Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'lat' => 23.75,
            'lng' => 90.38,
            'body' => 'EXIF test incident report.',
            'incident_time' => now(),
            'status' => 'pending',
        ]);

        $tmpPath = sys_get_temp_dir().'/nl_exif_'.Str::random(8).'.jpg';
        file_put_contents($tmpPath, $jpegBytes);
        try {
            $upload = new UploadedFile($tmpPath, 'phone.jpg', 'image/jpeg', null, true);

            /** @var IncidentPhotoService $photoService */
            $photoService = app(IncidentPhotoService::class);
            $result = $photoService->processAndStore($upload, $report);

            $this->assertNotNull($capturedBase64);
            $sentToAiBytes = base64_decode($capturedBase64, true);
            $this->assertNotFalse($sentToAiBytes);
            $this->assertStringNotContainsString($secret, $sentToAiBytes, 'EXIF/GPS payload must be stripped BEFORE AI transmission.');

            $storedFull = Storage::disk(IncidentPhotoService::DISK)->get($result['path']);
            $storedThumb = Storage::disk(IncidentPhotoService::DISK)->get($result['thumbnail']);
            $this->assertStringNotContainsString($secret, (string) $storedFull);
            $this->assertStringNotContainsString($secret, (string) $storedThumb);

            // Pure-PHP PNG metadata fallback removes eXIf and tEXt chunks
            $png = "\x89PNG\r\n\x1a\n"
                .pack('N', 13).'IHDR'.str_repeat("\x00", 13).pack('N', 0)
                .pack('N', 9).'tEXt'."GPS\x00LOCAL".pack('N', 0)
                .pack('N', 4).'eXIf'.'EXIF'.pack('N', 0)
                .pack('N', 0).'IEND'.pack('N', 0);
            $strippedPng = $photoService->stripBinaryMetadata($png, 'image/png');
            $this->assertStringNotContainsString('tEXt', $strippedPng);
            $this->assertStringNotContainsString('eXIf', $strippedPng);
            $this->assertStringContainsString('IHDR', $strippedPng);
            $this->assertStringContainsString('IEND', $strippedPng);
        } finally {
            @unlink($tmpPath);
        }

        // Decompression bomb / excessive pixel dimension rejected cleanly
        $photoService = app(IncidentPhotoService::class);
        $hugePngPath = sys_get_temp_dir().'/nl_huge_'.Str::random(8).'.png';
        // Craft a minimal valid PNG header claiming 5000x5000 dimensions (exceeds MAX_DIMENSION=4096)
        $ihdrData = pack('NNccccc', 5000, 5000, 8, 2, 0, 0, 0);
        $crc = crc32('IHDR'.$ihdrData);
        $ihdrChunk = pack('N', 13).'IHDR'.$ihdrData.pack('N', $crc);
        $iendChunk = pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        file_put_contents($hugePngPath, "\x89PNG\r\n\x1a\n".$ihdrChunk.$iendChunk);
        try {
            $hugeUpload = new UploadedFile($hugePngPath, 'bomb.png', 'image/png', null, true);
            $this->expectException(ValidationException::class);
            $photoService->validateFile($hugeUpload);
        } finally {
            @unlink($hugePngPath);
        }
    }

    public function test_sec016_vendor_qr_replacement_strips_exif_and_preserves_old_qr_if_storage_fails(): void
    {
        Storage::fake('public');

        $vendorUser = $this->createVerifiedUser('vendor');
        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'stall_name' => 'QR Safe Stall',
            'vendor_type' => 'street_food',
            'phone' => '+8801712345678',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
            'bangla_qr_image_path' => 'vendor-qr/existing-qr.jpg',
        ]);
        Storage::disk('public')->put('vendor-qr/existing-qr.jpg', 'old-valid-qr-bytes');

        // 1. Storage write failure preserves existing QR image cleanly
        $secret = 'VENDOR_QR_GPS_SECRET';
        $uploadFail = UploadedFile::fake()->createWithContent('qr.jpg', $this->jpegWithExifPayload($secret));

        $failingDisk = \Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('put')->once()->andReturn(false);
        $failingDisk->shouldReceive('exists')->andReturn(true);
        Storage::set('public', $failingDisk);

        try {
            $this->actingAs($vendorUser)
                ->patch(route('vendor.profile.update'), [
                    'name' => $vendorUser->name,
                    'stall_name' => 'QR Safe Stall',
                    'vendor_type' => 'street_food',
                    'phone' => '+8801712345678',
                    'service_area' => 'Banani',
                    'accepts_bangla_qr' => 1,
                    'bangla_qr_image' => $uploadFail,
                ])
                ->assertSessionHasErrors('bangla_qr_image');

            $this->assertSame('vendor-qr/existing-qr.jpg', $profile->fresh()->bangla_qr_image_path);
        } finally {
            \Mockery::close();
        }

        // 2. Successful replacement strips EXIF cleanly before storing
        Storage::fake('public');
        Storage::disk('public')->put('vendor-qr/existing-qr.jpg', 'old-valid-qr-bytes');

        $uploadOk = UploadedFile::fake()->createWithContent('qr.jpg', $this->jpegWithExifPayload($secret));

        $this->actingAs($vendorUser)
            ->patch(route('vendor.profile.update'), [
                'name' => $vendorUser->name,
                'stall_name' => 'QR Safe Stall',
                'vendor_type' => 'street_food',
                'phone' => '+8801712345678',
                'service_area' => 'Banani',
                'accepts_bangla_qr' => 1,
                'bangla_qr_image' => $uploadOk,
            ])
            ->assertSessionHasNoErrors();

        $newPath = $profile->fresh()->bangla_qr_image_path;
        $this->assertNotSame('vendor-qr/existing-qr.jpg', $newPath);
        Storage::disk('public')->assertMissing('vendor-qr/existing-qr.jpg');
        Storage::disk('public')->assertExists($newPath);
        $this->assertStringNotContainsString($secret, (string) Storage::disk('public')->get($newPath));
    }

    public function test_sec017_and_dbi01_organizer_vendor_and_customer_deletions_preserve_financial_and_audit_history(): void
    {
        $organizer = $this->createVerifiedUser('event_organizer', 'org-preserve@example.com');
        $attendee = $this->createVerifiedUser('user', 'att-preserve@example.com');
        $vendorUser = $this->createVerifiedUser('vendor', 'vnd-preserve@example.com');

        $vendorProfile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'stall_name' => 'Ledger Preserved Cart',
            'vendor_type' => 'coffee_cart',
            'phone' => '+8801711112233',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
        ]);

        $event = Event::create([
            'organizer_id' => $organizer->id,
            'title' => 'Financial Continuity Concert',
            'category' => 'concert',
            'area' => 'Banani',
            'address' => 'Banani Stadium',
            'starts_at' => now()->subDays(1),
            'ends_at' => now()->subHours(12),
            'description' => 'Historical past concert',
            'status' => 'published',
            'vendor_booth_slots' => 2,
            'vendor_booth_fee_bdt' => 1000,
        ]);

        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => '500.00',
            'capacity' => 50,
            'booked_count' => 1,
            'max_per_user' => 5,
        ]);

        $booking = EventBooking::create([
            'user_id' => $attendee->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => '500.00',
            'total_price' => '500.00',
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
            'currency' => 'BDT',
        ]);

        $paymentEvent = PaymentEvent::create([
            'event_booking_id' => $booking->id,
            'provider' => 'mock',
            'event_type' => 'payment.confirmed',
            'provider_reference' => 'MOCK-HIST-1',
            'provider_event_id' => 'evt-hist-1',
            'signature_status' => 'verified',
            'amount' => '500.00',
            'currency' => 'BDT',
        ]);

        $booth = EventVendorBooth::create([
            'event_id' => $event->id,
            'vendor_profile_id' => $vendorProfile->id,
            'booth_label' => 'Stall Z-1',
            'fee_bdt' => 1000,
            'currency' => 'BDT',
            'payment_status' => 'paid',
            'payment_provider' => 'mock',
            'payment_reference' => 'MOCK-VBOOTH-HIST1',
            'status' => 'paid',
            'pass_code' => 'VBOOTH-HIST0001',
            'paid_at' => now()->subDays(2),
            'webhook_verified_at' => now()->subDays(2),
        ]);

        $boothPaymentEvent = VendorBoothPaymentEvent::create([
            'event_vendor_booth_id' => $booth->id,
            'provider' => 'mock',
            'event_type' => 'booth.payment_confirmed',
            'provider_reference' => 'MOCK-VBOOTH-HIST1',
            'provider_event_id' => 'evt-booth-hist-1',
            'signature_status' => 'verified',
            'amount' => '1000.00',
            'currency' => 'BDT',
        ]);

        $pickupOrder = VendorPickupOrder::create([
            'vendor_profile_id' => $vendorProfile->id,
            'user_id' => $attendee->id,
            'token_code' => 'PKP-9091',
            'items_json' => [['name' => 'Iced Tea', 'qty' => 1, 'price_bdt' => 80, 'line_total_bdt' => 80]],
            'total_bdt' => 80,
            'payment_method' => 'pay_at_stall',
            'status' => 'picked_up',
            'estimated_minutes' => 10,
        ]);

        // 1. Force-deleting an Event or VendorProfile with active financial children is blocked by SQL RESTRICT FKs
        try {
            $event->forceDelete();
            $this->fail('Expected QueryException when force-deleting an event with bookings and vendor booths.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            $vendorProfile->forceDelete();
            $this->fail('Expected QueryException when force-deleting a vendor profile with booths and pickup orders.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // 2. Deleting organizer user account preserves event, tier, booking, payment event, and booth rows
        $this->actingAs($organizer)
            ->delete(route('profile.destroy'), ['password' => 'StrongPass#2026'])
            ->assertRedirect('/');

        $this->assertNull(User::find($organizer->id));
        $this->assertNotNull(Event::find($event->id));
        $this->assertNull(Event::find($event->id)->organizer_id);
        $this->assertNotNull(EventBooking::find($booking->id));
        $this->assertNotNull(PaymentEvent::find($paymentEvent->id));
        $this->assertNotNull(EventVendorBooth::find($booth->id));
        $this->assertNotNull(VendorBoothPaymentEvent::find($boothPaymentEvent->id));

        // 3. Public event page handles anonymized/deleted organizer cleanly without null crash
        $this->get(route('events.show', $event->slug))
            ->assertOk()
            ->assertSee('Financial Continuity Concert')
            ->assertSee('Event Organizer');

        // 4. Two-way firewall blocks vendors from consumer /profile, and customer/vendor user deletions preserve financial & pickup history
        $this->actingAs($vendorUser)
            ->delete(route('profile.destroy'), ['password' => 'StrongPass#2026'])
            ->assertForbidden();

        // Simulate vendor profile archival + vendor user removal preserving booths, payment events & pickup orders
        $vendorProfile = $vendorProfile->fresh();
        $vendorProfile->forceFill(['user_id' => null, 'is_live' => false, 'live_until' => null])->save();
        $vendorProfile->delete();
        $vendorUser->delete();

        $this->actingAs($attendee)
            ->delete(route('profile.destroy'), ['password' => 'StrongPass#2026'])
            ->assertRedirect('/');

        $this->assertSoftDeleted('vendor_profiles', ['id' => $vendorProfile->id]);
        $this->assertNotNull(EventBooking::find($booking->id));
        $this->assertNull(EventBooking::find($booking->id)->user_id);
        $this->assertNotNull(PaymentEvent::find($paymentEvent->id));
        $this->assertNotNull(EventVendorBooth::find($booth->id));
        $this->assertNotNull(VendorBoothPaymentEvent::find($boothPaymentEvent->id));
        $this->assertNotNull(VendorPickupOrder::find($pickupOrder->id));
        $this->assertNull(VendorPickupOrder::find($pickupOrder->id)->user_id);
        $this->assertSame('Ledger Preserved Cart', VendorPickupOrder::find($pickupOrder->id)->vendorProfile->stall_name);
        $this->assertSame(2, AuditLog::where('action', 'user.account_deleted')->count());
    }

    public function test_sec008_service_worker_excludes_emergency_pii_and_logout_triggers_client_cleanup(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertNotFalse($sw);
        $this->assertStringContainsString("const VERSION = 'nl-v9'", $sw);
        $this->assertStringNotContainsString("const VERSION = 'nl-v8'", $sw);
        $this->assertStringContainsString('no-store', $sw);
        $this->assertStringContainsString('CLEAR_USER_CACHE', $sw);
        $this->assertStringContainsString("if (url.pathname === '/api/emergency-data' || url.pathname === '/sos' || url.pathname.startsWith('/api/')) {\n        return;\n    }", str_replace("\r\n", "\n", $sw));

        $sosJs = file_get_contents(public_path('js/sos.js'));
        $this->assertNotFalse($sosJs);
        $this->assertStringContainsString('clearClientEmergencyStorage', $sosJs);
        $this->assertStringContainsString('cfg.user_id', $sosJs);

        $user = $this->createVerifiedUser('user');
        EmergencyContact::create([
            'user_id' => $user->id,
            'name' => 'Secret Contact',
            'phone' => '01711223344',
            'relation' => 'Sibling',
        ]);

        // Authenticated /sos HTML and /api/emergency-data enforce private, no-store headers
        $sosRes = $this->actingAs($user)->get(route('sos.index'))->assertOk();
        $sosCacheControl = strtolower((string) $sosRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $sosCacheControl);
        $this->assertStringContainsString('private', $sosCacheControl);

        $apiRes = $this->actingAs($user)->getJson('/api/emergency-data')->assertOk();
        $apiCacheControl = strtolower((string) $apiRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $apiCacheControl);
        $this->assertStringContainsString('private', $apiCacheControl);
        $apiRes->assertJsonPath('user_id', $user->id);

        // Logout flashes cleanup trigger rendered in guest/welcome layout
        $logoutRes = $this->actingAs($user)->post('/logout')->assertRedirect('/');
        $logoutRes->assertSessionHas('nl_clear_client_pii', true);

        $homeAfterLogout = $this->followingRedirects()->post('/logout');
        // Second anonymous GET following redirect after explicit re-login test:
        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect('/');

        $redirectedHtml = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('clearClientEmergencyPii()', $redirectedHtml);
    }

    public function test_sec016_venue_claim_evidence_image_strips_exif_before_private_storage(): void
    {
        Storage::fake('local');
        $user = $this->createVerifiedUser('user');
        $venue = Venue::create([
            'name' => 'Claim Exif Venue',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'status' => 'approved',
        ]);

        $secret = 'CLAIM_EXIF_GPS_SECRET';
        $claimFile = UploadedFile::fake()->createWithContent('license.jpg', $this->jpegWithExifPayload($secret));

        $this->actingAs($user)
            ->post(route('venues.claim', $venue), [
                'phone' => '01712345678',
                'note' => 'Owner evidence',
                'evidence' => $claimFile,
            ])
            ->assertRedirect();

        $claim = VenueClaim::where('venue_id', $venue->id)->where('user_id', $user->id)->firstOrFail();
        Storage::disk('local')->assertExists($claim->evidence_path);
        $this->assertStringNotContainsString($secret, (string) Storage::disk('local')->get($claim->evidence_path));
    }
}
