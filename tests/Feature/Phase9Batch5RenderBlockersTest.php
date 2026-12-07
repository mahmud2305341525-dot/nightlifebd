<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VendorProfile;
use App\Models\Venue;
use App\Models\VenueClaim;
use App\Services\AccountDeletionService;
use Database\Seeders\RoleSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class Phase9Batch5RenderBlockersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_venue_claim_and_account_deletion_use_private_uploads_disk(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $user->assignRole('user');

        $venue = Venue::create([
            'name' => 'Dhaka Spot',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'status' => 'approved',
        ]);

        $evidence = UploadedFile::fake()->image('ownership.jpg', 200, 200);

        $this->actingAs($user)
            ->post(route('venues.claim', $venue), [
                'phone' => '01712345678',
                'email' => 'owner@example.com',
                'note' => 'Ownership proof',
                'evidence' => $evidence,
            ])
            ->assertRedirect();

        $claim = VenueClaim::where('user_id', $user->id)->firstOrFail();
        Storage::disk('local')->assertExists($claim->evidence_path);

        // Also seed an expired private_exports file and verify prune-retention cleans it
        Storage::disk('local')->put("private_exports/{$user->id}/old.json", '{}');
        touch(Storage::disk('local')->path("private_exports/{$user->id}/old.json"), now()->subHours(3)->getTimestamp());

        $this->assertSame(0, Artisan::call('nightlife:prune-retention'));
        Storage::disk('local')->assertMissing("private_exports/{$user->id}/old.json");

        // Account deletion removes the venue_claims evidence
        app(AccountDeletionService::class)->deleteAccount($user);
        Storage::disk('local')->assertMissing($claim->evidence_path);
    }

    public function test_vendor_qr_streaming_enforces_authorization_and_streams_s3_without_path(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('vendor');
        $other = User::factory()->create();
        $other->assignRole('user');

        $profile = VendorProfile::create([
            'user_id' => $owner->id,
            'stall_name' => 'Banani Chai',
            'vendor_type' => 'tea_stall',
            'phone' => '01712345678',
            'service_area' => 'Banani',
            'verification_status' => 'pending',
            'accepts_bangla_qr' => true,
            'bangla_qr_image_path' => 'vendor-qr/sample_qr.png',
        ]);

        config(['filesystems.disks.vendor_qr.driver' => 's3']);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'PNG_QR_BYTES');
        rewind($stream);

        $mockDisk = Mockery::mock(FilesystemAdapter::class);
        $mockDisk->shouldReceive('exists')->with('vendor-qr/sample_qr.png')->andReturn(true);
        $mockDisk->shouldReceive('mimeType')->with('vendor-qr/sample_qr.png')->andReturn('image/png');
        $mockDisk->shouldReceive('readStream')->with('vendor-qr/sample_qr.png')->andReturn($stream);
        $mockDisk->shouldNotReceive('path');

        Storage::shouldReceive('disk')->with('vendor_qr')->andReturn($mockDisk);

        $this->get(route('vendors.qr', $profile))->assertForbidden();
        $this->actingAs($other)->get(route('vendors.qr', $profile))->assertForbidden();

        $ownerRes = $this->actingAs($owner)->get(route('vendors.qr', $profile));
        $ownerRes->assertOk();
        $ownerRes->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('no-store', (string) $ownerRes->headers->get('Cache-Control'));
        $this->assertSame('PNG_QR_BYTES', $ownerRes->streamedContent());
    }

    public function test_vendor_qr_legacy_public_fallback_serves_approved_vendor_qr(): void
    {
        Storage::fake('public');

        $owner = User::factory()->create();
        $owner->assignRole('vendor');

        $profile = VendorProfile::create([
            'user_id' => $owner->id,
            'stall_name' => 'Banani Chai',
            'vendor_type' => 'tea_stall',
            'phone' => '01712345678',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
            'accepts_bangla_qr' => true,
            'bangla_qr_image_path' => 'vendor-qr/sample_qr.png',
        ]);

        $fakeQr = UploadedFile::fake()->image('legacy_qr.png', 150, 150);
        Storage::disk('public')->put('vendor-qr/sample_qr.png', file_get_contents($fakeQr->getPathname()));

        $publicRes = $this->get(route('vendors.qr', $profile));
        $publicRes->assertOk();
        $this->assertStringContainsString('public', (string) $publicRes->headers->get('Cache-Control'));
    }

    public function test_render_blueprint_and_logging_and_trusted_proxies_follow_production_requirements(): void
    {
        $renderYaml = file_get_contents(base_path('render.yaml'));
        $this->assertIsString($renderYaml);
        $this->assertStringNotContainsString('generateValue: true', $renderYaml);
        $this->assertStringContainsString("key: APP_KEY\n        sync: false", str_replace("\r\n", "\n", $renderYaml));
        $this->assertStringContainsString('value: stderr', $renderYaml);
        $this->assertStringContainsString('PRIVATE_STORAGE_DRIVER', $renderYaml);
        $this->assertStringContainsString('VENDOR_QR_DRIVER', $renderYaml);
        $this->assertStringContainsString('NIGHTLIFE_PAYMENTS_DRIVER', $renderYaml);
        $this->assertStringContainsString('value: none', $renderYaml);
        $this->assertStringContainsString('NIGHTLIFE_DEMO_ENABLED', $renderYaml);

        $this->assertArrayHasKey('stderr', config('logging.channels'));

        // Empty trusted proxies must reject spoofed X-Forwarded-For / X-Forwarded-Proto
        config(['trustedproxy.proxies' => []]);
        $untrusted = $this->withServerVariables([
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->get('/health/live');
        $untrusted->assertOk();
        $this->assertSame('10.0.0.5', request()->ip());
        $this->assertFalse(request()->isSecure());

        // Configured Render proxy IP resolves client IP and HTTPS state via TrustProxies middleware
        config(['trustedproxy.proxies' => ['10.0.0.5']]);
        $trusted = $this->withServerVariables([
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->get('/health/live');
        $trusted->assertOk();
        $this->assertSame('203.0.113.99', request()->ip());
        $this->assertTrue(request()->isSecure());

        config(['trustedproxy.proxies' => []]);
    }
}
