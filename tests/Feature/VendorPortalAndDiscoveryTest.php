<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventVendorBooth;
use App\Models\User;
use App\Models\VendorDeal;
use App\Models\VendorDealClaim;
use App\Models\VendorMenuItem;
use App\Models\VendorProfile;
use App\Support\PublicCatalogCache;
use Database\Seeders\RoleSeeder;
use Database\Seeders\VendorDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class VendorPortalAndDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createVendor(string $status = 'approved', array $profileOverrides = []): array
    {
        $user = User::factory()->create([
            'password' => Hash::make('StrongPass#2026'),
            'email_verified_at' => now(),
            'is_banned' => false,
        ]);
        $user->syncRoles(['vendor']);

        $profile = VendorProfile::create(array_merge([
            'user_id' => $user->id,
            'stall_name' => 'Dhaka Kebab Cart',
            'vendor_type' => 'night_grill',
            'phone' => '+8801711111111',
            'service_area' => 'Dhanmondi',
            'description' => 'Fresh charcoal grill',
            'verification_status' => $status,
            'safety_badges' => ['well_lit', 'women_friendly'],
            'approved_at' => $status === 'approved' ? now() : null,
        ], $profileOverrides));

        return [$user, $profile];
    }

    public function test_vendor_register_enforces_strong_password_creates_pending_profile_and_lands_on_status(): void
    {
        // Regular /register does NOT mix vendor stall inputs
        $this->get('/register')
            ->assertOk()
            ->assertDontSee('name="stall_name"', false)
            ->assertSee('/vendor/register');

        // Weak password fails validation
        $this->post('/vendor/register', [
            'name' => 'Vendor One',
            'email' => 'weakvendor@example.com',
            'password' => 'weakpass',
            'password_confirmation' => 'weakpass',
            'stall_name' => 'Mirpur Chai Van',
            'vendor_type' => 'coffee_cart',
            'phone' => '+8801712345678',
            'service_area' => 'Mirpur',
        ])->assertSessionHasErrors('password');

        // Strong password creates pending vendor and lands on /vendor/status
        $response = $this->post('/vendor/register', [
            'name' => 'Vendor One',
            'email' => 'strongvendor@example.com',
            'password' => 'StrongPass#2026',
            'password_confirmation' => 'StrongPass#2026',
            'stall_name' => 'Mirpur Chai Van',
            'vendor_type' => 'coffee_cart',
            'phone' => '+8801712345678',
            'service_area' => 'Mirpur',
            'description' => 'Hot masala chai',
        ]);

        $response->assertRedirect(route('vendor.status'));

        $vendorUser = User::where('email', 'strongvendor@example.com')->firstOrFail();
        $this->assertTrue($vendorUser->hasRole('vendor'));
        $this->assertFalse($vendorUser->hasRole('user'));
        $this->assertSame('pending', $vendorUser->vendorProfile->verification_status);

        // Pending vendor cannot access /vendor/dashboard OR regular user /dashboard
        $this->actingAs($vendorUser)->get('/vendor/dashboard')->assertRedirect(route('vendor.status'));
        $this->actingAs($vendorUser)->get('/dashboard')->assertRedirect(route('vendor.status'));
        $this->actingAs($vendorUser)->get('/vendor/status')->assertOk()->assertSee('Mirpur Chai Van');
    }

    public function test_strict_two_way_firewall_isolates_vendor_and_consumer_routes(): void
    {
        [$vendorUser, $vendorProfile] = $this->createVendor('approved');

        $regularUser = User::factory()->create(['email_verified_at' => now()]);
        $regularUser->syncRoles(['user']);

        $partnerUser = User::factory()->create(['email_verified_at' => now()]);
        $partnerUser->syncRoles(['venue_partner']);

        $deal = VendorDeal::create([
            'vendor_profile_id' => $vendorProfile->id,
            'title' => 'Night Chai Deal',
            'discount_label' => '20% OFF',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(4),
            'is_active' => true,
        ]);

        $event = Event::create([
            'title' => 'Night Market Fest',
            'category' => 'night_market',
            'organizer_id' => $partnerUser->id,
            'area' => 'Dhanmondi',
            'address' => 'Road 8/A',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'description' => 'Community night market',
            'status' => 'published',
        ]);

        // Approved vendor visiting consumer GET pages is redirected cleanly to /vendor/dashboard
        foreach ([
            '/dashboard', '/sos', '/timer', '/trips', '/contacts',
            '/reports/create', '/planner', '/route', '/fake-call',
            '/my-bookings', '/near-me', '/profile',
        ] as $consumerGetRoute) {
            $this->actingAs($vendorUser)->get($consumerGetRoute)->assertRedirect(route('vendor.dashboard'));
        }

        // Approved vendor hitting consumer POST / API routes gets 403
        $this->actingAs($vendorUser)->post('/sos')->assertForbidden();
        $this->actingAs($vendorUser)->post('/trips', ['destination' => 'Banani'])->assertForbidden();
        $this->actingAs($vendorUser)->post('/reports', ['body' => 'Test'])->assertForbidden();
        $this->actingAs($vendorUser)->post(route('vendors.deals.claim', $deal))->assertForbidden();
        $this->actingAs($vendorUser)->post(route('vendors.reviews.store', $vendorProfile), ['hygiene_rating' => 5, 'safety_rating' => 5])->assertForbidden();
        $this->actingAs($vendorUser)->post(route('events.book', $event), [])->assertForbidden();
        $this->actingAs($vendorUser)->getJson(route('api.nearest', ['lat' => 23.75, 'lng' => 90.38]))->assertForbidden();

        // Approved vendor blocked from /partner/* and /admin/*
        $this->actingAs($vendorUser)->get('/partner/dashboard')->assertForbidden();
        $this->actingAs($vendorUser)->get('/admin')->assertForbidden();

        // Approved vendor layout excludes consumer SOS & consumer nav links
        $this->actingAs($vendorUser)
            ->get(route('vendor.dashboard'))
            ->assertOk()
            ->assertSee('NightLifeBD Vendor Portal')
            ->assertDontSee('trigger-sos-btn', false)
            ->assertDontSee('sosModal', false)
            ->assertDontSee('Emergency contacts');

        // Regular user and venue_partner blocked from all /vendor/* workspace & status routes
        foreach ([$regularUser, $partnerUser] as $nonVendor) {
            $this->actingAs($nonVendor)->get('/vendor/dashboard')->assertForbidden();
            $this->actingAs($nonVendor)->get('/vendor/menu')->assertForbidden();
            $this->actingAs($nonVendor)->get('/vendor/deals')->assertForbidden();
            $this->actingAs($nonVendor)->get('/vendor/events')->assertForbidden();
            $this->actingAs($nonVendor)->get('/vendor/status')->assertForbidden();
        }

        // Log out before testing guest login endpoints
        auth()->logout();
        $this->post('/vendor/logout');

        // Non-vendor rejected at /vendor/login
        $this->post('/vendor/login', [
            'email' => $regularUser->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        // Vendor logging in via standard /login OR /vendor/login goes to /vendor/dashboard
        $this->post('/login', [
            'email' => $vendorUser->email,
            'password' => 'StrongPass#2026',
        ])->assertRedirect(route('vendor.dashboard', absolute: false));
        auth()->logout();

        $this->post('/vendor/login', [
            'email' => $vendorUser->email,
            'password' => 'StrongPass#2026',
        ])->assertRedirect(route('vendor.dashboard', absolute: false));
    }

    public function test_vendor_go_live_dhaka_bounds_expiry_heatmap_and_near_me(): void
    {
        PublicCatalogCache::forgetHeatmap();
        [$vendorUser, $vendorProfile] = $this->createVendor('approved');

        // Rejects coordinates outside Dhaka Metro bounds
        $this->actingAs($vendorUser)
            ->post(route('vendor.live.start'), [
                'live_lat' => 22.3569,
                'live_lng' => 91.7832,
                'live_area_label' => 'Chittagong',
                'live_crowd_level' => 'busy',
                'duration_hours' => 4,
            ])
            ->assertSessionHasErrors(['live_lat', 'live_lng']);

        // Valid Dhaka GPS check-in goes live
        $this->actingAs($vendorUser)
            ->post(route('vendor.live.start'), [
                'live_lat' => 23.7461,
                'live_lng' => 90.3742,
                'live_area_label' => 'Dhanmondi Lake Road',
                'live_crowd_level' => 'moderate',
                'duration_hours' => 6,
                'safety_badges' => ['well_lit', 'mobile_payment'],
            ])
            ->assertSessionHasNoErrors();

        $vendorProfile->refresh();
        $this->assertTrue($vendorProfile->isCurrentlyLive());

        // Appears on /api/heat live_vendors & /api/nearest-vendors
        $this->getJson(route('api.heat'))
            ->assertOk()
            ->assertJsonFragment([
                'stall_name' => 'Dhaka Kebab Cart',
                'area_label' => 'Dhanmondi Lake Road',
            ]);

        // Switch to regular consumer before calling user-only near-me API
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->syncRoles(['user']);

        $this->actingAs($customer)
            ->getJson(route('api.nearest-vendors', ['lat' => 23.7460, 'lng' => 90.3740]))
            ->assertOk()
            ->assertJsonFragment(['stall_name' => 'Dhaka Kebab Cart']);

        // Expired shifts automatically go offline via command
        $vendorProfile->update(['live_until' => now()->subMinute()]);
        $this->artisan('vendors:expire-live')->assertSuccessful();
        $vendorProfile->refresh();
        $this->assertFalse($vendorProfile->is_live);
    }

    public function test_vendor_menu_flash_deals_reviews_and_directory_filters(): void
    {
        [$vendorUser, $vendorProfile] = $this->createVendor('approved', [
            'is_live' => true,
            'live_lat' => 23.7662,
            'live_lng' => 90.3589,
            'live_area_label' => 'Mohammadpur Town Hall',
            'live_until' => now()->addHours(5),
            'safety_badges' => ['well_lit', 'women_friendly'],
        ]);

        // Menu CRUD + In-Stock/Sold-Out toggle
        $this->actingAs($vendorUser)->post(route('vendor.menu.store'), [
            'name' => 'Beef Bihari Kebab',
            'category' => 'Grill',
            'price_bdt' => 180,
            'is_featured' => 1,
        ])->assertSessionHasNoErrors();

        $menuItem = VendorMenuItem::where('vendor_profile_id', $vendorProfile->id)->firstOrFail();
        $this->assertTrue($menuItem->is_available);

        $this->actingAs($vendorUser)->patch(route('vendor.menu.toggle', $menuItem))->assertSessionHasNoErrors();
        $this->assertFalse($menuItem->fresh()->is_available);

        $this->actingAs($vendorUser)->patch(route('vendor.menu.toggle', $menuItem))->assertSessionHasNoErrors();
        $this->assertTrue($menuItem->fresh()->is_available);

        // Flash Deal creation -> User Claim -> Vendor Redeem
        $this->actingAs($vendorUser)->post(route('vendor.deals.store'), [
            'title' => 'Midnight Kebab Combo',
            'discount_label' => '25% OFF',
            'duration_hours' => 6,
            'max_claims' => 10,
        ])->assertSessionHasNoErrors();

        $deal = VendorDeal::where('vendor_profile_id', $vendorProfile->id)->firstOrFail();

        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->syncRoles(['user']);

        $this->actingAs($customer)
            ->post(route('vendors.deals.claim', $deal))
            ->assertSessionHasNoErrors();

        $claim = VendorDealClaim::where('vendor_deal_id', $deal->id)->where('user_id', $customer->id)->firstOrFail();
        $this->assertStringStartsWith('VND-', $claim->claim_code);

        $this->actingAs($vendorUser)
            ->post(route('vendor.deals.redeem'), ['claim_code' => $claim->claim_code])
            ->assertSessionHasNoErrors();

        $this->assertSame('redeemed', $claim->fresh()->status);

        // Double redemption fails cleanly
        $this->actingAs($vendorUser)
            ->post(route('vendor.deals.redeem'), ['claim_code' => $claim->claim_code])
            ->assertSessionHasErrors('claim_code');

        // User submits Hygiene + Night Safety review
        $this->actingAs($customer)
            ->post(route('vendors.reviews.store', $vendorProfile), [
                'hygiene_rating' => 5,
                'safety_rating' => 4,
                'comment' => 'Clean stall and bright street lights',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($vendorUser)
            ->get(route('vendor.feedback'))
            ->assertOk()
            ->assertSee('Clean stall and bright street lights');

        // Public /vendors BDT budget & safety badge filtering
        $this->get(route('vendors.index', ['live' => 1, 'max_budget' => 200, 'badge' => 'women_friendly']))
            ->assertOk()
            ->assertSee('Dhaka Kebab Cart');

        $this->get(route('vendors.index', ['max_budget' => 50]))
            ->assertOk()
            ->assertDontSee('Dhaka Kebab Cart');

        // Consumer detail page shows Safe Route button
        $this->get(route('vendors.show', $vendorProfile))
            ->assertOk()
            ->assertSee('Get Safe Route Here')
            ->assertSee('Beef Bihari Kebab');
    }

    public function test_admin_moderation_and_event_booth_lifecycle_with_scanner(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->syncRoles(['safety_admin']);

        [$vendorUser, $vendorProfile] = $this->createVendor('pending');

        // Admin approves pending vendor + logs AuditLog
        $this->actingAs($admin)
            ->post(route('admin.vendors.approve', $vendorProfile))
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $vendorProfile->fresh()->verification_status);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'vendor.approved']);

        // Event with vendor booth slots
        $event = Event::create([
            'title' => 'Dhaka Food & Music Night',
            'category' => 'night_market',
            'organizer_id' => $admin->id,
            'area' => 'Banani',
            'address' => 'Banani Playground',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'description' => 'Night food carnival',
            'status' => 'published',
            'vendor_booth_slots' => 5,
            'vendor_booth_fee_bdt' => 1200,
        ]);

        // Vendor applies for booth
        $this->actingAs($vendorUser)
            ->post(route('vendor.events.apply', $event), ['booth_label' => 'Stall B-04'])
            ->assertSessionHasNoErrors();

        $booth = EventVendorBooth::where('event_id', $event->id)->where('vendor_profile_id', $vendorProfile->id)->firstOrFail();
        $this->assertSame('pending', $booth->status);

        // Admin approves booth
        $this->actingAs($admin)
            ->post(route('admin.vendors.booths.approve', $booth))
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $booth->fresh()->status);

        // Paid booth CANNOT self-settle directly when no live/mock gateway is active (SEC-NEW-01)
        $this->actingAs($vendorUser)
            ->post(route('vendor.booths.pay', $booth))
            ->assertSessionHas('error');
        $this->assertSame('approved', $booth->fresh()->status);

        // Gate check-in scanner denies unsettled paid booth
        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => $booth->pass_code])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        // Legitimate free-booth workflow (0 BDT) confirms cleanly and checks in via scanner
        $freeEvent = Event::create([
            'title' => 'Dhaka Community Midnight Fair',
            'category' => 'night_market',
            'organizer_id' => $admin->id,
            'area' => 'Banani',
            'address' => 'Banani Road 11',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(3),
            'description' => 'Free community night stalls',
            'status' => 'published',
            'vendor_booth_slots' => 5,
            'vendor_booth_fee_bdt' => 0,
        ]);

        $this->actingAs($vendorUser)
            ->post(route('vendor.events.apply', $freeEvent), ['booth_label' => 'Free Stall F-01'])
            ->assertSessionHasNoErrors();
        $freeBooth = EventVendorBooth::where('event_id', $freeEvent->id)->where('vendor_profile_id', $vendorProfile->id)->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.vendors.booths.approve', $freeBooth))
            ->assertSessionHasNoErrors();

        $this->actingAs($vendorUser)
            ->post(route('vendor.booths.pay', $freeBooth))
            ->assertSessionHas('status');
        $this->assertSame('paid', $freeBooth->fresh()->status);
        $this->assertSame('free', $freeBooth->fresh()->payment_status);

        $this->actingAs($vendorUser)
            ->get(route('vendor.booths.pass', $freeBooth))
            ->assertOk()
            ->assertSee($freeBooth->pass_code);

        // Admin QR gate scanner checks in VBOOTH-... code cleanly and blocks duplicate scan
        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => $freeBooth->pass_code])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNotNull($freeBooth->fresh()->checked_in_at);

        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => $freeBooth->pass_code])
            ->assertStatus(409)
            ->assertJson(['success' => false]);

        $this->assertGreaterThan(0, AuditLog::where('action', 'vendor_booth.checked_in')->count());
    }

    public function test_vendor_demo_seeder_is_idempotent(): void
    {
        config(['nightlife.demo_enabled' => true]);
        $this->seed(VendorDemoSeeder::class);
        $this->seed(VendorDemoSeeder::class);

        $this->assertSame(4, VendorProfile::count());
        $demoVendor = User::where('email', 'vendor@nightlifebd.test')->firstOrFail();
        $this->assertTrue($demoVendor->hasRole('vendor'));
        $this->assertSame('approved', $demoVendor->vendorProfile->verification_status);
        $this->assertTrue($demoVendor->vendorProfile->isCurrentlyLive());
    }
}
