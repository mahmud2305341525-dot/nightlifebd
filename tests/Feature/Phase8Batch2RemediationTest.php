<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DarkSpot;
use App\Models\EmergencyContact;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\PaymentEvent;
use App\Models\Report;
use App\Models\User;
use App\Models\VendorDeal;
use App\Models\VendorMenuItem;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Models\Venue;
use App\Models\VenueClaim;
use App\Services\AccountDeletionService;
use App\Services\IncidentPhotoService;
use App\Support\Geo;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Phase8Batch2RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function jpegWithExifAndTrailingBytes(string $exifSecret, string $trailingSecret = ''): string
    {
        $im = imagecreatetruecolor(80, 80);
        imagefill($im, 0, 0, imagecolorallocate($im, 35, 85, 160));
        ob_start();
        imagejpeg($im, null, 85);
        $raw = (string) ob_get_clean();
        imagedestroy($im);

        $exifPayload = "Exif\x00\x00".$exifSecret."\x00";
        $app1 = "\xFF\xE1".pack('n', strlen($exifPayload) + 2).$exifPayload;

        return "\xFF\xD8".$app1.substr($raw, 2).$trailingSecret;
    }

    private function pngWithMetadataChunks(string $secret): string
    {
        $im = imagecreatetruecolor(80, 80);
        imagefill($im, 0, 0, imagecolorallocate($im, 15, 160, 95));
        ob_start();
        imagepng($im, null, 6);
        $raw = (string) ob_get_clean();
        imagedestroy($im);

        $iendPos = strrpos($raw, 'IEND');
        $insertAt = $iendPos - 4;
        $textData = "Comment\x00".$secret;
        $textChunk = pack('N', strlen($textData)).'tEXt'.$textData.pack('N', crc32('tEXt'.$textData));
        $exifChunk = pack('N', strlen($secret)).'eXIf'.$secret.pack('N', crc32('eXIf'.$secret));

        return substr($raw, 0, $insertAt).$textChunk.$exifChunk.substr($raw, $insertAt);
    }

    public function test_high04_image_sanitization_strips_exif_chunks_and_trailing_bytes_and_rejects_malformed_inputs(): void
    {
        /** @var IncidentPhotoService $photoService */
        $photoService = app(IncidentPhotoService::class);

        // 1. JPEG with EXIF APP1 + trailing polyglot payload after EOI -> both stripped cleanly
        $exifSecret = 'GPS_EXIF_23.74689_90.37491';
        $trailingSecret = 'TRAILING_POLYGLOT_AFTER_EOI';
        $jpegBytes = $this->jpegWithExifAndTrailingBytes($exifSecret, $trailingSecret);

        $tmpJpg = sys_get_temp_dir().'/nl_b2_'.Str::random(8).'.jpg';
        file_put_contents($tmpJpg, $jpegBytes);
        try {
            $sanitizedJpg = $photoService->sanitizeSingleImage(new UploadedFile($tmpJpg, 'cam.jpg', 'image/jpeg', null, true), 800);
            $this->assertStringNotContainsString($exifSecret, $sanitizedJpg['bytes']);
            $this->assertStringNotContainsString($trailingSecret, $sanitizedJpg['bytes']);
            $this->assertSame('jpg', $sanitizedJpg['extension']);
            $this->assertTrue(str_ends_with($sanitizedJpg['bytes'], "\xFF\xD9"));

            // Pure-PHP JPEG stripper also strips APP1 + trailing EOI bytes cleanly
            $binJpg = $photoService->stripBinaryMetadata($jpegBytes, 'image/jpeg');
            $this->assertStringNotContainsString($exifSecret, $binJpg);
            $this->assertStringNotContainsString($trailingSecret, $binJpg);
            $this->assertTrue(str_ends_with($binJpg, "\xFF\xD9"));
        } finally {
            @unlink($tmpJpg);
        }

        // 2. PNG with tEXt & eXIf metadata chunks -> stripped via GD and pure-PHP fallback
        $pngSecret = 'PNG_METADATA_SECRET_DHAKA';
        $pngBytes = $this->pngWithMetadataChunks($pngSecret);
        $tmpPng = sys_get_temp_dir().'/nl_b2_'.Str::random(8).'.png';
        file_put_contents($tmpPng, $pngBytes);
        try {
            $sanitizedPng = $photoService->sanitizeSingleImage(new UploadedFile($tmpPng, 'meta.png', 'image/png', null, true), 800);
            $this->assertStringNotContainsString($pngSecret, $sanitizedPng['bytes']);
            $this->assertStringNotContainsString('eXIf', $sanitizedPng['bytes']);
            $this->assertSame('png', $sanitizedPng['extension']);

            $binPng = $photoService->stripBinaryMetadata($pngBytes, 'image/png');
            $this->assertStringNotContainsString($pngSecret, $binPng);
            $this->assertStringNotContainsString('eXIf', $binPng);
            $this->assertStringNotContainsString('tEXt', $binPng);
        } finally {
            @unlink($tmpPng);
        }

        // 3. WebP with EXIF/XMP/ICCP chunks and VP8X flags -> stripped and flags cleared
        $vp8xPayload = chr(0x2C).str_repeat("\x00", 9);
        $vp8Chunk = 'VP8 '.pack('V', 4).'abcd';
        $exifChunk = 'EXIF'.pack('V', 10).'WEBB_EXIF!';
        $xmpChunk = 'XMP '.pack('V', 8).'WEBP_XMP';
        $iccpChunk = 'ICCP'.pack('V', 4).'ICC1';
        $webpBody = 'VP8X'.pack('V', 10).$vp8xPayload.$vp8Chunk.$exifChunk.$xmpChunk.$iccpChunk;
        $syntheticWebp = 'RIFF'.pack('V', 4 + strlen($webpBody)).'WEBP'.$webpBody;

        $strippedWebp = $photoService->stripBinaryMetadata($syntheticWebp, 'image/webp');
        $this->assertStringNotContainsString('WEBB_EXIF!', $strippedWebp);
        $this->assertStringNotContainsString('WEBP_XMP', $strippedWebp);
        $this->assertStringNotContainsString('ICC1', $strippedWebp);
        $this->assertStringContainsString('VP8 ', $strippedWebp);
        $vp8xPos = strpos($strippedWebp, 'VP8X');
        $this->assertNotFalse($vp8xPos);
        $this->assertSame(0, ord($strippedWebp[$vp8xPos + 8]) & 0x2C);

        // If runtime GD supports imagewebp, test full UploadedFile WebP sanitization too
        if (function_exists('imagewebp')) {
            $im = imagecreatetruecolor(60, 60);
            imagefill($im, 0, 0, imagecolorallocate($im, 90, 40, 120));
            ob_start();
            imagewebp($im, null, 80);
            $realWebp = (string) ob_get_clean();
            imagedestroy($im);
            $riffBody = substr($realWebp, 12).'EXIF'.pack('V', 10).'SECRETWEBP';
            $realWebpWithExif = 'RIFF'.pack('V', 4 + strlen($riffBody)).'WEBP'.$riffBody;
            $tmpWebp = sys_get_temp_dir().'/nl_b2_'.Str::random(8).'.webp';
            file_put_contents($tmpWebp, $realWebpWithExif);
            try {
                $sanitizedWebp = $photoService->sanitizeSingleImage(new UploadedFile($tmpWebp, 'shot.webp', 'image/webp', null, true), 800);
                $this->assertStringNotContainsString('SECRETWEBP', $sanitizedWebp['bytes']);
                $this->assertStringNotContainsString('EXIF', $sanitizedWebp['bytes']);
            } finally {
                @unlink($tmpWebp);
            }
        }

        // 4. Malformed / truncated PNG and WebP never return raw bytes; they throw ValidationException
        $truncatedPng = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.str_repeat("\x00", 13).pack('N', 0).pack('N', 9999).'tEXt'.'PARTIAL';
        $truncatedWebp = 'RIFF'.pack('V', 500).'WEBP'.'EXIF'.pack('V', 999).'TRUNC';
        foreach ([['data' => $truncatedPng, 'mime' => 'image/png'], ['data' => $truncatedWebp, 'mime' => 'image/webp']] as $case) {
            try {
                $photoService->stripBinaryMetadata($case['data'], $case['mime']);
                $this->fail('Expected ValidationException for truncated stream.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }

        // 5. Oversized dimensions & pixel count exceeding 12.5 MP rejected
        $hugePng = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'.pack('NNccccc', 3600, 3600, 8, 2, 0, 0, 0).pack('N', 0)
            .pack('N', 0).'IEND'.pack('N', 0);
        $tmpHuge = sys_get_temp_dir().'/nl_b2_huge_'.Str::random(8).'.png';
        file_put_contents($tmpHuge, $hugePng);
        try {
            $photoService->sanitizeSingleImage(new UploadedFile($tmpHuge, 'bomb.png', 'image/png', null, true));
            $this->fail('Expected ValidationException for 12.96MP image.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        } finally {
            @unlink($tmpHuge);
        }
    }

    public function test_high04_venue_claim_content_inspection_blocks_pdf_extension_exif_bypass_and_cleans_up_on_failure(): void
    {
        Storage::fake('local');

        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('user');

        $venue = Venue::create([
            'name' => 'Claim Check Venue',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'price_tier' => 2,
            'status' => 'approved',
        ]);

        // 1. JPEG containing EXIF secret renamed as `.pdf` -> server finfo detects image/jpeg, strips EXIF, stores `.jpg`
        $secret = 'RENAMED_PDF_EXIF_SECRET_23.79';
        $spoofedNameUpload = UploadedFile::fake()->createWithContent('license.pdf', $this->jpegWithExifAndTrailingBytes($secret));

        $this->actingAs($user)
            ->post(route('venues.claim', $venue), [
                'phone' => '01712345678',
                'note' => 'Bypass test',
                'evidence' => $spoofedNameUpload,
            ])
            ->assertRedirect();

        $claim = VenueClaim::where('venue_id', $venue->id)->where('user_id', $user->id)->firstOrFail();
        $this->assertStringEndsWith('.jpg', $claim->evidence_path);
        $stored = (string) Storage::disk('local')->get($claim->evidence_path);
        $this->assertStringNotContainsString($secret, $stored);

        // 2. Real PDF renamed with `.jpg` extension -> rejected strictly, no orphaned file stored
        $user2 = User::factory()->create(['email_verified_at' => now()]);
        $user2->assignRole('user');
        $pdfNamedJpg = UploadedFile::fake()->createWithContent('fake.jpg', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $beforeCount = count(Storage::disk('local')->allFiles('venue_claims'));

        $this->actingAs($user2)
            ->post(route('venues.claim', $venue), [
                'phone' => '01712345679',
                'evidence' => $pdfNamedJpg,
            ])
            ->assertSessionHasErrors('evidence');

        $this->assertSame($beforeCount, count(Storage::disk('local')->allFiles('venue_claims')));

        // 3. Corrupt JPEG bytes matching magic bytes but unreadable by GD -> rejected, no stored orphan
        $corruptJpg = UploadedFile::fake()->createWithContent('corrupt.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00BROKEN");
        $this->actingAs($user2)
            ->post(route('venues.claim', $venue), [
                'phone' => '01712345679',
                'evidence' => $corruptJpg,
            ])
            ->assertSessionHasErrors('evidence');

        $this->assertSame($beforeCount, count(Storage::disk('local')->allFiles('venue_claims')));
    }

    public function test_high05_heatmap_inspect_computes_distance_from_coarsened_coordinates_not_exact_coordinates(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('user');

        $exactLat = 23.74689;
        $exactLng = 90.37491;
        Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'body' => 'Exact position must not leak via inspect distance_m.',
            'lat' => $exactLat,
            'lng' => $exactLng,
            'category' => 'theft',
            'severity' => 4,
            'incident_time' => now()->subMinutes(20),
            'status' => 'verified',
        ]);

        DarkSpot::create([
            'user_id' => $user->id,
            'lat' => 23.75189,
            'lng' => 90.38191,
            'note' => 'Dark lane near corner',
        ]);

        $probeLat = 23.74950;
        $probeLng = 90.37850;
        Cache::flush();

        $inspectRes = $this->getJson(route('api.heat.inspect', [
            'lat' => $probeLat,
            'lng' => $probeLng,
            'radius_km' => 1.5,
        ]))->assertOk();

        $inspectRes->assertHeader('Cache-Control', 'max-age=30, public');
        $items = collect($inspectRes->json('recent_items'));

        $reportItem = $items->firstWhere('kind', 'report');
        $this->assertNotNull($reportItem);
        $this->assertSame(23.747, $reportItem['lat']);
        $this->assertSame(90.375, $reportItem['lng']);

        $expectedCoarsenedReportDist = (int) round(Geo::distance($probeLat, $probeLng, 23.747, 90.375));
        $exactReportDist = (int) round(Geo::distance($probeLat, $probeLng, $exactLat, $exactLng));
        $this->assertNotSame($expectedCoarsenedReportDist, $exactReportDist);
        $this->assertSame($expectedCoarsenedReportDist, $reportItem['distance_m']);

        $darkItem = $items->firstWhere('kind', 'dark_spot');
        $this->assertNotNull($darkItem);
        $this->assertSame(23.752, $darkItem['lat']);
        $this->assertSame(90.382, $darkItem['lng']);
        $expectedCoarsenedDarkDist = (int) round(Geo::distance($probeLat, $probeLng, 23.752, 90.382));
        $this->assertSame($expectedCoarsenedDarkDist, $darkItem['distance_m']);
    }

    public function test_high06_user_soft_deleted_reports_owner_phones_bookings_claim_cleanup_and_session_invalidation(): void
    {
        Storage::fake('local');

        $user = User::factory()->create([
            'email' => 'owner-delete@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'email_verified_at' => now(),
        ]);
        $user->assignRole(['user', 'venue_partner']);
        $user->ownerProfile()->create([
            'business_name' => 'Gulshan Sky Deck',
            'phone' => '+880 1712-345678',
            'verification_status' => 'approved',
        ]);

        // 1. Venue-owner international phone update works and syncs users.phone
        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'business_name' => 'Gulshan Sky Deck Updated',
                'phone' => '+880 1811-223344',
                'trade_license_no' => 'TL-909',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasNoErrors();

        $this->assertSame('+880 1811-223344', $user->fresh()->phone);
        $this->assertSame('+880 1811-223344', $user->ownerProfile()->first()->phone);

        // 2. Soft-deleted report referenced by another user's duplicate_of FK (restrictOnDelete) + claim evidence file + upcoming booking
        $other = User::factory()->create(['email_verified_at' => now()]);
        $other->assignRole('user');

        $softDeletedReport = Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'body' => 'Soft deleted parent report.',
            'lat' => 23.79,
            'lng' => 90.41,
            'category' => 'theft',
            'severity' => 4,
            'incident_time' => now()->subHour(),
            'status' => 'pending',
        ]);
        Report::create([
            'user_id' => $other->id,
            'duplicate_of' => $softDeletedReport->id,
            'kind' => 'incident',
            'body' => 'Corroborating duplicate report.',
            'lat' => 23.79,
            'lng' => 90.41,
            'category' => 'theft',
            'severity' => 4,
            'incident_time' => now()->subMinutes(50),
            'status' => 'pending',
        ]);
        $softDeletedReport->delete();

        $venue = Venue::create([
            'name' => 'Claim Cleanup Venue',
            'category' => 'cafe',
            'area' => 'Gulshan',
            'lat' => 23.79,
            'lng' => 90.41,
            'price_tier' => 2,
            'status' => 'approved',
        ]);
        Storage::disk('local')->put('venue_claims/owner-proof.pdf', '%PDF-1.4 test');
        VenueClaim::create([
            'venue_id' => $venue->id,
            'user_id' => $user->id,
            'evidence_path' => 'venue_claims/owner-proof.pdf',
            'status' => 'pending',
        ]);

        EmergencyContact::create(['user_id' => $user->id, 'name' => 'Mom', 'phone' => '01700000001']);

        $event = Event::create([
            'organizer_id' => $user->id,
            'title' => 'Owned Night Show',
            'description' => 'Event organized by deleting user.',
            'category' => 'concert',
            'area' => 'Gulshan',
            'address' => 'Rd 71',
            'lat' => 23.79,
            'lng' => 90.41,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'status' => 'published',
        ]);
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'VIP',
            'price' => 500,
            'capacity' => 10,
            'booked_count' => 1, // Simulates concurrent lower tier count than booking qty (2)
            'max_per_user' => 4,
        ]);
        $booking = EventBooking::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'unit_price' => 500,
            'total_price' => 1000,
            'payment_method' => 'mock_bkash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);
        $paymentEvent = PaymentEvent::create([
            'event_booking_id' => $booking->id,
            'provider' => 'mock',
            'event_type' => 'payment.confirmed',
            'provider_reference' => 'MOCK-DEL-1',
            'provider_event_id' => 'evt-del-1',
            'signature_status' => 'verified',
            'amount' => '1000.00',
            'currency' => 'BDT',
        ]);

        // Unauthorized export check (guest & wrong password) + valid export check
        Auth::logout();
        $this->post(route('profile.export.confirmed'), ['current_password' => 'StrongPass#2026'])->assertRedirect(route('login'));
        $this->actingAs($user)
            ->post(route('profile.export.confirmed'), ['current_password' => 'WrongPass'])
            ->assertSessionHasErrors('current_password');

        $exportRes = $this->actingAs($user)
            ->post(route('profile.export.confirmed'), ['current_password' => 'StrongPass#2026'])
            ->assertOk();
        $exportJson = json_decode((string) $exportRes->getContent(), true);
        $this->assertSame($user->id, $exportJson['account']['id']);
        $this->assertArrayHasKey('vendor_pickup_orders_placed', $exportJson);

        // Delete account -> soft-deleted report anonymized, claim proof removed, session invalidated, PII purge flashed, financial history preserved
        $delRes = $this->actingAs($user)
            ->delete(route('profile.destroy'), ['password' => 'StrongPass#2026'])
            ->assertRedirect('/')
            ->assertSessionHas('nl_clear_client_pii', true);

        $this->assertGuest();
        $this->get(route('profile.edit'))->assertRedirect(route('login'));

        $this->assertNull(User::find($user->id));
        $freshSoftReport = Report::withTrashed()->findOrFail($softDeletedReport->id);
        $this->assertNull($freshSoftReport->user_id);
        $this->assertTrue($freshSoftReport->is_anonymous);
        Storage::disk('local')->assertMissing('venue_claims/owner-proof.pdf');

        // Financial/organizer records preserved cleanly and tier count clamped at 0 without underflow
        $this->assertSame(0, $tier->fresh()->booked_count);
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertNull($booking->fresh()->user_id);
        $this->assertNotNull(PaymentEvent::find($paymentEvent->id));
        $this->assertNull(Event::withTrashed()->findOrFail($event->id)->organizer_id);

        // Idempotent repeat AccountDeletionService call does not throw
        app(AccountDeletionService::class)->deleteAccount($user);
        $this->assertSame(1, AuditLog::where('action', 'user.account_deleted')->count());
    }

    public function test_high06_vendor_gdpr_export_and_deletion_work_without_opening_consumer_firewall(): void
    {
        $vendorUser = User::factory()->create([
            'email' => 'vendor-gdpr@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'email_verified_at' => now(),
        ]);
        $vendorUser->assignRole('vendor');
        $vendorProfile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'stall_name' => 'Privacy Halim Cart',
            'vendor_type' => 'food_cart',
            'phone' => '+8801711889900',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
            'is_live' => true,
            'live_lat' => 23.7937,
            'live_lng' => 90.4066,
            'live_until' => now()->addHours(2),
        ]);
        $item = VendorMenuItem::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Beef Halim',
            'price_bdt' => 180,
            'is_available' => true,
        ]);
        VendorDeal::create([
            'vendor_profile_id' => $vendorProfile->id,
            'title' => 'Midnight Bowl',
            'discount_label' => '20% OFF',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(3),
            'is_active' => true,
        ]);

        $otherVendorUser = User::factory()->create(['email_verified_at' => now()]);
        $otherVendorUser->assignRole('vendor');
        VendorProfile::create([
            'user_id' => $otherVendorUser->id,
            'stall_name' => 'OTHER_SECRET_STALL',
            'vendor_type' => 'tea_stall',
            'phone' => '+8801711000000',
            'service_area' => 'Mirpur',
            'verification_status' => 'approved',
        ]);

        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->assignRole('user');
        $pickup = VendorPickupOrder::create([
            'vendor_profile_id' => $vendorProfile->id,
            'user_id' => $customer->id,
            'token_code' => 'PKP-PRIV1',
            'items_json' => [['item_id' => $item->id, 'name' => 'Beef Halim', 'qty' => 1, 'price_bdt' => 180, 'line_total_bdt' => 180]],
            'total_bdt' => 180,
            'payment_method' => 'pay_at_stall',
            'status' => 'queued',
            'estimated_minutes' => 10,
        ]);

        // Consumer profile/export remains firewall-blocked for vendors (403)
        $this->actingAs($vendorUser)->post(route('profile.export.confirmed'), ['current_password' => 'StrongPass#2026'])->assertForbidden();

        // Wrong password rejected on vendor export
        $this->actingAs($vendorUser)->post(route('vendor.privacy.export.confirmed'), ['current_password' => 'Wrong'])->assertSessionHasErrors('current_password');

        // Vendor privacy export returns own stall/menu/deal/pickup records cleanly and omits other vendor data
        $exportRes = $this->actingAs($vendorUser)
            ->post(route('vendor.privacy.export.confirmed'), ['current_password' => 'StrongPass#2026'])
            ->assertOk();
        $this->assertStringContainsString('Privacy Halim Cart', $exportRes->getContent());
        $this->assertStringNotContainsString('OTHER_SECRET_STALL', $exportRes->getContent());

        // Citizen cannot access vendor privacy routes
        $this->actingAs($customer)->post(route('vendor.privacy.export.confirmed'), ['current_password' => 'password'])->assertForbidden();

        // Vendor account deletion archives profile safely, preserves pickup order & booth history, clears client PII, invalidates session
        $this->actingAs($vendorUser)
            ->delete(route('vendor.privacy.destroy'), ['password' => 'StrongPass#2026'])
            ->assertRedirect(route('vendor.login'))
            ->assertSessionHas('nl_clear_client_pii', true);

        $this->assertGuest();
        $this->actingAs($otherVendorUser)->get(route('vendor.dashboard'))->assertOk();
        $this->assertNull(User::find($vendorUser->id));

        $archived = VendorProfile::withTrashed()->findOrFail($vendorProfile->id);
        $this->assertTrue($archived->trashed());
        $this->assertNull($archived->user_id);
        $this->assertFalse($archived->is_live);
        $this->assertNotNull(VendorPickupOrder::find($pickup->id));
    }
}
