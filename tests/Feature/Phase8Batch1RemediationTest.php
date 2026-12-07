<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\Report;
use App\Models\ReportAppeal;
use App\Models\ReportFlag;
use App\Models\SafeHaven;
use App\Models\User;
use App\Models\VendorProfile;
use App\Models\Venue;
use App\Models\VenueOwnerProfile;
use App\Support\PublicCatalogCache;
use App\Support\SafeUrl;
use Database\Seeders\RoleSeeder;
use Database\Seeders\VendorDemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class Phase8Batch1RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_crit01_safe_haven_crud_validation_and_authorization(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('safety_admin');

        $citizen = User::factory()->create(['email_verified_at' => now()]);
        $citizen->assignRole('user');

        PublicCatalogCache::safeHavens();

        // Unauthorized users denied
        $this->post(route('admin.safe-havens.store'), [
            'name' => 'Guest Haven',
            'type' => 'police',
            'lat' => 23.79,
            'lng' => 90.41,
        ])->assertRedirect(route('login'));

        $this->actingAs($citizen)->post(route('admin.safe-havens.store'), [
            'name' => 'Citizen Haven',
            'type' => 'police',
            'lat' => 23.79,
            'lng' => 90.41,
        ])->assertForbidden();

        // Admin creates a valid safe haven (no bogus `address` field)
        $this->actingAs($admin)->post(route('admin.safe-havens.store'), [
            'name' => 'Banani Police Box',
            'type' => 'police',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'phone' => '999',
            'source' => 'manual_verified',
        ])->assertRedirect()->assertSessionHas('status');

        $haven = SafeHaven::where('name', 'Banani Police Box')->firstOrFail();
        $this->assertSame('police', $haven->type);
        $this->assertSame('manual_verified', $haven->source);
        $this->assertTrue(AuditLog::where('action', 'safe_haven.created')->exists());

        // Admin updates the safe haven cleanly
        $this->actingAs($admin)->patch(route('admin.safe-havens.update', $haven), [
            'name' => 'Banani Main Police Station',
            'type' => 'hospital',
            'lat' => 23.7941,
            'lng' => 90.4071,
            'phone' => '+8801711000999',
            'source' => '',
        ])->assertRedirect()->assertSessionHas('status');

        $haven->refresh();
        $this->assertSame('Banani Main Police Station', $haven->name);
        $this->assertSame('hospital', $haven->type);
        $this->assertSame('manual', $haven->source);
        $this->assertTrue(AuditLog::where('action', 'safe_haven.updated')->exists());

        // Invalid lengths & invalid enum type rejected
        $this->actingAs($admin)->post(route('admin.safe-havens.store'), [
            'name' => 'Bad Haven',
            'type' => str_repeat('a', 25),
            'lat' => 95.0,
            'lng' => 90.4,
            'source' => str_repeat('s', 35),
        ])->assertSessionHasErrors(['type', 'lat', 'source']);
    }

    public function test_crit02_appeal_approval_workflow_and_edge_cases(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('safety_admin');

        $reporter = User::factory()->create(['email_verified_at' => now()]);
        $reporter->assignRole('user');

        $venue = Venue::create([
            'name' => 'Gulshan Test Cafe',
            'category' => 'cafe',
            'area' => 'Gulshan',
            'lat' => 23.7925,
            'lng' => 90.4078,
            'price_tier' => 2,
            'status' => 'approved',
        ]);

        $report = Report::create([
            'user_id' => $reporter->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Dim lighting outside the gate.',
            'lat' => 23.7925,
            'lng' => 90.4078,
            'category' => 'dark_road',
            'severity' => 3,
            'incident_time' => now()->subHour(),
            'status' => 'rejected',
            'needs_review' => true,
        ]);

        $appeal = ReportAppeal::create([
            'report_id' => $report->id,
            'user_id' => $reporter->id,
            'reason' => 'Evidence confirmed by photos.',
            'status' => 'pending',
        ]);

        // Unauthorized user denied
        $this->actingAs($reporter)
            ->post(route('admin.appeals.approve', $appeal))
            ->assertForbidden();

        // Admin approval succeeds and writes verified_by (never nonexistent moderated_by)
        $this->actingAs($admin)
            ->post(route('admin.appeals.approve', $appeal))
            ->assertRedirect()
            ->assertSessionHas('status');

        $appeal->refresh();
        $report->refresh();
        $this->assertSame('approved', $appeal->status);
        $this->assertSame($admin->id, $appeal->reviewed_by);
        $this->assertSame('verified', $report->status);
        $this->assertSame($admin->id, $report->verified_by);
        $this->assertNotNull($report->verified_at);
        $this->assertFalse((bool) $report->needs_review);
        $this->assertTrue(AuditLog::where('action', 'report_appeal.approved')->exists());

        // Re-approving or rejecting an already reviewed appeal is rejected cleanly
        $this->actingAs($admin)
            ->post(route('admin.appeals.reject', $appeal))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('approved', $appeal->fresh()->status);

        // Appeal referencing a soft-deleted report fails gracefully without throwing 500
        $deletedReport = Report::create([
            'user_id' => $reporter->id,
            'kind' => 'incident',
            'body' => 'Report soon withdrawn.',
            'lat' => 23.79,
            'lng' => 90.41,
            'category' => 'other',
            'severity' => 2,
            'incident_time' => now(),
            'status' => 'rejected',
        ]);
        $orphanAppeal = ReportAppeal::create([
            'report_id' => $deletedReport->id,
            'user_id' => $reporter->id,
            'reason' => 'Appeal before deletion.',
            'status' => 'pending',
        ]);
        $deletedReport->delete();

        $this->actingAs($admin)
            ->post(route('admin.appeals.approve', $orphanAppeal))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('pending', $orphanAppeal->fresh()->status);
    }

    public function test_crit03_admin_dashboard_metrics_work_cleanly_on_sqlite(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now(), 'is_banned' => false]);
        $admin->assignRole('super_admin');

        $banned = User::factory()->create(['email_verified_at' => now(), 'is_banned' => true]);
        $banned->assignRole('user');

        Report::create([
            'user_id' => $banned->id,
            'kind' => 'incident',
            'body' => 'Verified report for timing metric.',
            'lat' => 23.79,
            'lng' => 90.41,
            'category' => 'other',
            'severity' => 2,
            'incident_time' => now()->subHours(2),
            'created_at' => now()->subHours(4),
            'verified_at' => now()->subHours(2),
            'status' => 'verified',
        ]);

        $res = $this->actingAs($admin)->get(route('admin.dashboard'));
        $res->assertOk();
        $res->assertViewHas('bannedUsers', 1);
        $this->assertNotNull($res->viewData('avgResolutionHours'));
    }

    public function test_high01_vendor_demo_seeder_enforces_demo_and_production_guards_and_preflight_checks_vendor_demo_emails(): void
    {
        config(['nightlife.demo_enabled' => false]);
        $this->seed(VendorDemoSeeder::class);
        $this->assertSame(0, User::count());
        $this->assertSame(0, VendorProfile::count());

        config(['nightlife.demo_enabled' => true]);
        app()->detectEnvironment(fn () => 'production');
        try {
            $this->expectException(\RuntimeException::class);
            app(VendorDemoSeeder::class)->run();
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_high01_preflight_warns_when_vendor_demo_account_exists(): void
    {
        User::factory()->create(['email' => 'vendor@nightlifebd.test']);

        $this->artisan('nightlife:preflight')
            ->expectsOutputToContain('default demo accounts exist')
            ->assertExitCode(0);
    }

    public function test_high02_and_high03_leaflet_tooltip_dom_safety_and_safe_url_validation(): void
    {
        $this->assertNull(SafeUrl::httpUrl('//evil.example'));
        $this->assertNull(SafeUrl::httpUrl('/\\evil.example'));
        $this->assertNull(SafeUrl::httpUrl('https://evil.example\\path'));
        $this->assertNull(SafeUrl::httpUrl('javascript:alert(1)'));
        $this->assertNull(SafeUrl::httpUrl("\x00https://trusted.example"));
        $this->assertNull(SafeUrl::httpUrl('https://user:pass@evil.example/path'));
        $this->assertNull(SafeUrl::httpUrl(''));
        $this->assertNull(SafeUrl::httpUrl('not a url'));
        $this->assertSame('https://trusted.example/menu?a=1', SafeUrl::httpUrl(' https://trusted.example/menu?a=1 '));

        // Approved vendor live console uses DOM textContent for stall tooltip rather than bindTooltip(string)
        $vendorUser = User::factory()->create(['email_verified_at' => now()]);
        $vendorUser->assignRole('vendor');
        VendorProfile::create([
            'user_id' => $vendorUser->id,
            'stall_name' => '<img src=x onerror=alert(1)> Cart',
            'vendor_type' => 'tea_stall',
            'phone' => '+8801712345678',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
        ]);

        $liveRes = $this->actingAs($vendorUser)->get(route('vendor.live'));
        $liveRes->assertOk();
        $liveRes->assertSee('stallTooltipEl.textContent =', false);
        $liveRes->assertSee('marker.bindTooltip(stallTooltipEl', false);

        // Venues view uses SafeUrl::httpUrl and suppresses unsafe website schemes
        $badVenue = Venue::create([
            'name' => 'Unsafe Link Lounge',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.79,
            'lng' => 90.41,
            'price_tier' => 2,
            'status' => 'approved',
            'website' => 'https://user:pass@evil.example/phish',
        ]);
        $goodVenue = Venue::create([
            'name' => 'Trusted Cafe',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.791,
            'lng' => 90.411,
            'price_tier' => 2,
            'status' => 'approved',
            'website' => 'https://trusted.example/page',
        ]);

        $this->get(route('venues.show', $badVenue))->assertOk()->assertDontSee('evil.example');
        $this->get(route('venues.show', $goodVenue))->assertOk()->assertSee('https://trusted.example/page');
    }

    public function test_runtime_regressions_lazy_loading_and_soft_deleted_report_flag_resolve(): void
    {
        Model::preventLazyLoading(true);

        // 1. AuthenticatedSessionController::store as approved venue_partner
        $partner = User::factory()->create([
            'email' => 'partner-lazy@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'email_verified_at' => now(),
        ]);
        $partner->assignRole('venue_partner');
        VenueOwnerProfile::create([
            'user_id' => $partner->id,
            'business_name' => 'Partner Club',
            'phone' => '+8801711112222',
            'verification_status' => 'approved',
        ]);

        $this->post('/login', [
            'email' => 'partner-lazy@example.com',
            'password' => 'StrongPass#2026',
        ])->assertRedirect(route('partner.dashboard', absolute: false));
        $this->post('/logout');

        // 2. VerifyEmailController::__invoke as unverified vendor
        $unverifiedVendor = User::factory()->create([
            'email' => 'vendor-verify@example.com',
            'email_verified_at' => null,
        ]);
        $unverifiedVendor->assignRole('vendor');
        VendorProfile::create([
            'user_id' => $unverifiedVendor->id,
            'stall_name' => 'Verify Tea Stall',
            'vendor_type' => 'tea_stall',
            'phone' => '+8801711113333',
            'service_area' => 'Banani',
            'verification_status' => 'pending',
        ]);

        $verifyUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $unverifiedVendor->id,
            'hash' => sha1($unverifiedVendor->getEmailForVerification()),
        ]);
        $this->actingAs($unverifiedVendor)->get($verifyUrl)->assertRedirectContains(route('vendor.status', absolute: false));

        // 3. EventModerationController::verifyCheckIn on already-checked-in booking
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('super_admin');

        $event = Event::create([
            'title' => 'Concert Checkin Lazy',
            'description' => 'Testing check-in eager load.',
            'category' => 'concert',
            'area' => 'Banani',
            'address' => 'Banani Rd 11',
            'lat' => 23.79,
            'lng' => 90.41,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(3),
            'status' => 'published',
        ]);
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'Free Entry',
            'price' => 0,
            'capacity' => 20,
            'booked_count' => 1,
            'max_per_user' => 2,
        ]);
        $attendee = User::factory()->create(['email_verified_at' => now()]);
        $attendee->assignRole('user');
        $booking = EventBooking::create([
            'user_id' => $attendee->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => 0,
            'total_price' => 0,
            'payment_method' => 'free',
            'payment_status' => 'free',
            'status' => 'checked_in',
            'checked_in_at' => now()->subMinutes(5),
            'checked_in_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => $booking->qr_token])
            ->assertStatus(409)
            ->assertJsonPath('booking.status', 'checked_in');

        // 4. Admin\VendorModerationController::approve without lazy-loading $vendor->user
        $pendingOwner = User::factory()->create(['email_verified_at' => now()]);
        $pendingProfile = VendorProfile::create([
            'user_id' => $pendingOwner->id,
            'stall_name' => 'Lazy Approve Stall',
            'vendor_type' => 'food_cart',
            'phone' => '+8801711114444',
            'service_area' => 'Dhanmondi',
            'verification_status' => 'pending',
        ]);
        $this->actingAs($admin)
            ->post(route('admin.vendors.approve', $pendingProfile))
            ->assertRedirect()
            ->assertSessionHas('status');
        $this->assertTrue($pendingOwner->fresh()->hasRole('vendor'));

        // 5. ReportFlagModerationController::resolve & index when flagged report is soft-deleted
        $flagger = User::factory()->create(['email_verified_at' => now()]);
        $flagger->assignRole('user');
        $softReport = Report::create([
            'user_id' => $attendee->id,
            'kind' => 'incident',
            'body' => 'Flagged then soft-deleted report.',
            'lat' => 23.79,
            'lng' => 90.41,
            'category' => 'other',
            'severity' => 2,
            'incident_time' => now(),
            'status' => 'pending',
        ]);
        $flag = ReportFlag::create([
            'report_id' => $softReport->id,
            'user_id' => $flagger->id,
            'reason' => 'spam',
            'status' => 'pending',
        ]);
        $softReport->delete();

        $this->actingAs($admin)->get(route('admin.flags.index'))->assertOk();
        $this->actingAs($admin)
            ->post(route('admin.flags.resolve', $flag), ['action' => 'reject_report'])
            ->assertRedirect()
            ->assertSessionHas('status');
        $this->assertSame('resolved', $flag->fresh()->status);
    }
}
