<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventTicketTier;
use App\Models\EventVendorBooth;
use App\Models\User;
use App\Models\VendorBoothPaymentEvent;
use App\Models\VendorMenuItem;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Models\VendorReview;
use App\Services\LiveNewsIncidentService;
use App\Services\MockPaymentGateway;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase6Batch1RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createApprovedVendor(string $email = 'vendor-b1@example.com'): array
    {
        $user = User::factory()->create([
            'email' => $email,
            'phone' => '+880 1712-345678',
            'password' => Hash::make('StrongPass#2026'),
            'email_verified_at' => now(),
            'is_banned' => false,
        ]);
        $user->syncRoles(['vendor']);

        $profile = VendorProfile::create([
            'user_id' => $user->id,
            'stall_name' => 'Batch1 Chai Cart',
            'vendor_type' => 'coffee_cart',
            'phone' => '+880 1712-345678',
            'service_area' => 'Banani',
            'description' => 'Fresh cardamom chai',
            'verification_status' => 'approved',
            'approved_at' => now(),
        ]);

        return [$user, $profile];
    }

    private function createAdmin(): User
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->syncRoles(['super_admin']);

        return $admin;
    }

    private function createPublishedBoothEvent(User $organizer, int $slots = 3, int $feeBdt = 1200): Event
    {
        return Event::create([
            'title' => 'Dhaka Late Night Pop-Up '.Str::random(4),
            'category' => 'night_market',
            'organizer_id' => $organizer->id,
            'area' => 'Banani',
            'address' => 'Banani Road 11',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(3),
            'description' => 'Night market showcase',
            'status' => 'published',
            'vendor_booth_slots' => $slots,
            'vendor_booth_fee_bdt' => $feeBdt,
        ]);
    }

    private function signedWebhookPayload(array $overrides): array
    {
        $payload = array_merge([
            'currency' => 'BDT',
            'event_type' => 'payment.confirmed',
            'event_id' => 'evt-booth-'.Str::random(10),
            'timestamp' => (string) now()->timestamp,
        ], $overrides);

        return [$payload, MockPaymentGateway::signPayload($payload)];
    }

    public function test_dep01_public_catalog_cache_forget_all_clears_all_catalog_keys_and_bumps_heatmap_version(): void
    {
        PublicCatalogCache::welcomeStats();
        PublicCatalogCache::venueAreas();
        PublicCatalogCache::eventAreas();
        PublicCatalogCache::approvedPublicVenues();
        PublicCatalogCache::routeDropdownVenues(100);
        PublicCatalogCache::approvedVenuesForReporting();
        PublicCatalogCache::safeHavens();
        PublicCatalogCache::cautionVenues(TimeBucket::current());
        $beforeHeatmapVersion = PublicCatalogCache::heatmapVersion();

        $this->assertTrue(Cache::has(PublicCatalogCache::WELCOME_STATS_KEY));
        $this->assertTrue(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));
        $this->assertTrue(Cache::has(PublicCatalogCache::EVENT_AREAS_KEY));
        $this->assertTrue(Cache::has(PublicCatalogCache::PUBLIC_VENUES_KEY));
        $this->assertTrue(Cache::has(PublicCatalogCache::ROUTE_DROPDOWN_VENUES_KEY.':100'));
        $this->assertTrue(Cache::has(PublicCatalogCache::REPORTING_VENUES_KEY));
        $this->assertTrue(Cache::has(PublicCatalogCache::SAFE_HAVENS_KEY));

        PublicCatalogCache::forgetAll();

        $this->assertFalse(Cache::has(PublicCatalogCache::WELCOME_STATS_KEY));
        $this->assertFalse(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));
        $this->assertFalse(Cache::has(PublicCatalogCache::EVENT_AREAS_KEY));
        $this->assertFalse(Cache::has(PublicCatalogCache::PUBLIC_VENUES_KEY));
        $this->assertFalse(Cache::has(PublicCatalogCache::ROUTE_DROPDOWN_VENUES_KEY.':100'));
        $this->assertFalse(Cache::has(PublicCatalogCache::REPORTING_VENUES_KEY));
        $this->assertFalse(Cache::has(PublicCatalogCache::SAFE_HAVENS_KEY));
        $this->assertNotSame($beforeHeatmapVersion, PublicCatalogCache::heatmapVersion());
    }

    public function test_dep01_admin_live_data_sync_succeeds_clears_cache_and_records_audit_log(): void
    {
        $admin = $this->createAdmin();

        PublicCatalogCache::welcomeStats();
        PublicCatalogCache::venueAreas();
        $beforeVersion = PublicCatalogCache::heatmapVersion();

        $this->mock(LiveNewsIncidentService::class, function ($mock) {
            $mock->shouldReceive('fetchAndStore')
                ->once()
                ->with(25)
                ->andReturn([
                    'fetched' => 4,
                    'saved' => 2,
                    'skipped_duplicate' => 1,
                    'skipped_old' => 0,
                    'skipped_irrelevant' => 1,
                ]);
        });

        $this->actingAs($admin)
            ->post(route('admin.live-data.sync'), ['target' => 'news'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertFalse(Cache::has(PublicCatalogCache::WELCOME_STATS_KEY));
        $this->assertFalse(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));
        $this->assertNotSame($beforeVersion, PublicCatalogCache::heatmapVersion());

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'admin.live_data_sync',
        ]);
    }

    public function test_dep02_vendor_registration_and_profile_update_persist_long_bangladesh_phones(): void
    {
        $longPhone = '+880 1712-345678';
        $updatedPhone = '+880 (018) 1998-7654';

        $this->post('/vendor/register', [
            'name' => 'Phone Length Vendor',
            'email' => 'longphone@example.com',
            'password' => 'StrongPass#2026',
            'password_confirmation' => 'StrongPass#2026',
            'stall_name' => 'Banglamotor Tea Cart',
            'vendor_type' => 'coffee_cart',
            'phone' => $longPhone,
            'service_area' => 'Farmgate',
        ])->assertRedirect(route('vendor.status'));

        $user = User::where('email', 'longphone@example.com')->firstOrFail();
        $this->assertSame($longPhone, $user->phone);
        $this->assertSame($longPhone, $user->vendorProfile->phone);

        $user->forceFill(['email_verified_at' => now()])->save();
        $user->vendorProfile->update(['verification_status' => 'approved', 'approved_at' => now()]);

        $this->actingAs($user)
            ->patch(route('vendor.profile.update'), [
                'name' => 'Phone Length Vendor',
                'stall_name' => 'Banglamotor Tea Cart',
                'vendor_type' => 'coffee_cart',
                'phone' => $updatedPhone,
                'service_area' => 'Farmgate',
                'description' => 'Updated phone test',
            ])
            ->assertRedirect();

        $this->assertSame($updatedPhone, $user->fresh()->phone);
        $this->assertSame($updatedPhone, $user->vendorProfile->fresh()->phone);

        // Max 30-character persistence check matching vendor_profiles.phone schema length
        $thirtyCharPhone = str_repeat('0171234567', 3);
        $user->update(['phone' => $thirtyCharPhone]);
        $this->assertSame($thirtyCharPhone, $user->fresh()->phone);
    }

    public function test_sec_new_01_paid_booth_blocked_when_gateway_none_or_mock_in_production(): void
    {
        $admin = $this->createAdmin();
        [$vendorUser, $vendorProfile] = $this->createApprovedVendor();
        $event = $this->createPublishedBoothEvent($admin, 3, 1500);

        $booth = EventVendorBooth::create([
            'event_id' => $event->id,
            'vendor_profile_id' => $vendorProfile->id,
            'booth_label' => 'Paid Stall A-01',
            'fee_bdt' => 1500,
            'currency' => 'BDT',
            'payment_status' => 'unpaid',
            'status' => 'approved',
            'pass_code' => EventVendorBooth::generateUniquePassCode(),
        ]);

        // 1. Default NIGHTLIFE_PAYMENTS_DRIVER=none blocks direct settlement
        config(['nightlife.payments_driver' => 'none', 'nightlife.demo_enabled' => false]);
        $this->actingAs($vendorUser)
            ->post(route('vendor.booths.pay', $booth))
            ->assertRedirect()
            ->assertSessionHas('error');

        $fresh = $booth->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame('unpaid', $fresh->payment_status);
        $this->assertNull($fresh->payment_reference);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'vendor_booth.paid']);

        // 2. Even if payments_driver=mock and demo_enabled=true, production environment strictly blocks paid/mock settlement
        $this->app->detectEnvironment(fn () => 'production');
        try {
            config(['nightlife.payments_driver' => 'mock', 'nightlife.demo_enabled' => true]);

            $this->actingAs($vendorUser)
                ->withSession(['_token' => 'prod-csrf'])
                ->post(route('vendor.booths.pay', $booth), ['_token' => 'prod-csrf'])
                ->assertRedirect()
                ->assertSessionHas('error');

            $this->assertSame('approved', $booth->fresh()->status);

            // Production must NEVER accept a mock reference as real settlement
            $booth->forceFill([
                'status' => 'paid',
                'payment_status' => 'paid',
                'payment_provider' => 'mock',
                'payment_reference' => 'MOCK-'.$booth->pass_code,
                'paid_at' => now(),
                'webhook_verified_at' => now(),
            ])->save();

            $this->assertFalse($booth->fresh()->hasRealSettlement());
            $this->assertFalse($booth->fresh()->canCheckIn());

            $this->actingAs($admin)
                ->withSession(['_token' => 'prod-csrf'])
                ->withHeader('X-CSRF-TOKEN', 'prod-csrf')
                ->postJson(route('admin.events.checkin'), ['code' => $booth->pass_code])
                ->assertStatus(422)
                ->assertJson(['success' => false]);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_sec_new_01_mock_booth_payment_requires_verified_webhook_ownership_amount_currency_and_idempotency(): void
    {
        config([
            'nightlife.demo_enabled' => true,
            'nightlife.payments_driver' => 'mock',
            'nightlife.currency' => 'BDT',
        ]);

        $admin = $this->createAdmin();
        [$vendorUser, $vendorProfile] = $this->createApprovedVendor('owner-vendor@example.com');
        [$otherVendor] = $this->createApprovedVendor('other-vendor@example.com');
        $event = $this->createPublishedBoothEvent($admin, 4, 1200);

        $booth = EventVendorBooth::create([
            'event_id' => $event->id,
            'vendor_profile_id' => $vendorProfile->id,
            'booth_label' => 'Verified Stall B-02',
            'fee_bdt' => 1200,
            'currency' => 'BDT',
            'payment_status' => 'unpaid',
            'status' => 'approved',
            'pass_code' => EventVendorBooth::generateUniquePassCode(),
        ]);

        // Ownership enforcement on pay endpoint
        $this->actingAs($otherVendor)
            ->post(route('vendor.booths.pay', $booth))
            ->assertForbidden();

        // Initiating payment moves payment_status=pending, NOT status=paid
        $this->actingAs($vendorUser)
            ->post(route('vendor.booths.pay', $booth))
            ->assertRedirect()
            ->assertSessionHas('status');

        $booth->refresh();
        $this->assertSame('approved', $booth->status);
        $this->assertSame('pending', $booth->payment_status);
        $this->assertSame('mock', $booth->payment_provider);
        $this->assertStringStartsWith('MOCK-VBOOTH-', $booth->payment_reference);
        $this->assertFalse($booth->hasRealSettlement());

        // Bad signature rejected
        [$badSigPayload] = $this->signedWebhookPayload([
            'provider_reference' => $booth->payment_reference,
            'amount' => '1200.00',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, 'forged-signature')
            ->postJson(route('payments.mock.webhook'), $badSigPayload)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Signature not verified']);

        // Amount mismatch rejected
        [$wrongAmount, $wrongAmountSig] = $this->signedWebhookPayload([
            'provider_reference' => $booth->payment_reference,
            'amount' => '100.00',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $wrongAmountSig)
            ->postJson(route('payments.mock.webhook'), $wrongAmount)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment amount mismatch']);

        // Currency mismatch rejected
        [$wrongCurr, $wrongCurrSig] = $this->signedWebhookPayload([
            'provider_reference' => $booth->payment_reference,
            'amount' => '1200.00',
            'currency' => 'USD',
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $wrongCurrSig)
            ->postJson(route('payments.mock.webhook'), $wrongCurr)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Payment currency mismatch']);

        // Booth ownership mismatch in callback payload rejected
        [$wrongOwner, $wrongOwnerSig] = $this->signedWebhookPayload([
            'provider_reference' => $booth->payment_reference,
            'amount' => '1200.00',
            'vendor_profile_id' => $otherVendor->vendorProfile->id,
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $wrongOwnerSig)
            ->postJson(route('payments.mock.webhook'), $wrongOwner)
            ->assertStatus(422)
            ->assertJson(['status' => 'rejected', 'message' => 'Booth ownership mismatch']);

        $this->assertSame('approved', $booth->fresh()->status);

        // Verified callback confirms payment -> marks paid with verified timestamp + AuditLog
        [$okPayload, $okSig] = $this->signedWebhookPayload([
            'provider_reference' => $booth->payment_reference,
            'amount' => '1200.00',
            'vendor_profile_id' => $vendorProfile->id,
        ]);
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $okSig)
            ->postJson(route('payments.mock.webhook'), $okPayload)
            ->assertOk()
            ->assertJson(['status' => 'confirmed', 'pass_code' => $booth->pass_code]);

        $confirmed = $booth->fresh();
        $this->assertSame('paid', $confirmed->status);
        $this->assertSame('paid', $confirmed->payment_status);
        $this->assertNotNull($confirmed->webhook_verified_at);
        $this->assertTrue($confirmed->hasRealSettlement());

        // Duplicate callback with same event_id is idempotently deduplicated
        $this->withHeader(MockPaymentGateway::SIGNATURE_HEADER, $okSig)
            ->postJson(route('payments.mock.webhook'), $okPayload)
            ->assertOk()
            ->assertJson(['status' => 'already_processed']);

        $this->assertSame(
            1,
            VendorBoothPaymentEvent::where('event_vendor_booth_id', $booth->id)
                ->where('event_type', 'booth.payment_confirmed')
                ->count()
        );
        $this->assertSame(1, AuditLog::where('action', 'vendor_booth.paid')->count());
    }

    public function test_dbi03_and_sec_new_03_parent_event_row_locks_without_aggregate_for_update_and_prevents_overselling(): void
    {
        $admin = $this->createAdmin();
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->syncRoles(['user']);

        $event = $this->createPublishedBoothEvent($admin, 1, 0);
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'General Entry',
            'price' => 0,
            'capacity' => 2,
            'booked_count' => 0,
            'max_per_user' => 2,
        ]);

        // 1. Booking locks parent Event row and does NOT emit FOR UPDATE on SUM(quantity)
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->actingAs($customer)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'free',
        ])->assertRedirect();

        $queries = array_map(fn ($q) => strtolower($q['query'] ?? ''), DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertTrue(
            collect($queries)->contains(fn ($q) => str_contains($q, 'from "events"') || str_contains($q, 'from `events`')),
            'Expected parent Event row lock query during booking.'
        );
        $this->assertFalse(
            collect($queries)->contains(fn ($q) => str_contains($q, 'sum(') && str_contains($q, 'for update')),
            'Aggregate SUM(quantity) query must never use FOR UPDATE for PostgreSQL compatibility.'
        );

        // 2. Vendor booth capacity locks parent Event row & blocks concurrent overselling beyond 1 slot
        [$vendor1] = $this->createApprovedVendor('slot-v1@example.com');
        [$vendor2] = $this->createApprovedVendor('slot-v2@example.com');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->actingAs($vendor1)
            ->post(route('vendor.events.apply', $event), ['booth_label' => 'Slot 1'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $boothQueries = array_map(fn ($q) => strtolower($q['query'] ?? ''), DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertTrue(
            collect($boothQueries)->contains(fn ($q) => str_contains($q, 'from "events"') || str_contains($q, 'from `events`')),
            'Expected parent Event row query inside booth capacity transaction.'
        );

        $this->actingAs($vendor2)
            ->post(route('vendor.events.apply', $event), ['booth_label' => 'Slot 2'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(1, EventVendorBooth::where('event_id', $event->id)->count());

        // 3. Moderator cannot revert/reject an already paid booth
        $booth = EventVendorBooth::where('event_id', $event->id)->firstOrFail();
        $booth->update(['status' => 'approved']);
        $this->actingAs($vendor1)->post(route('vendor.booths.pay', $booth))->assertSessionHas('status');
        $this->assertSame('paid', $booth->fresh()->status);

        $this->actingAs($admin)->post(route('admin.vendors.booths.reject', $booth))->assertSessionHas('error');
        $this->actingAs($admin)->post(route('admin.vendors.booths.approve', $booth))->assertSessionHas('error');
        $this->assertSame('paid', $booth->fresh()->status);
    }

    public function test_perf01_fresh_session_vendor_login_and_portal_pages_do_not_trigger_lazy_loading(): void
    {
        Model::preventLazyLoading(true);

        [$vendorUser, $profile] = $this->createApprovedVendor('fresh-session@example.com');
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->syncRoles(['user']);

        VendorMenuItem::create([
            'vendor_profile_id' => $profile->id,
            'name' => 'Masala Tea',
            'category' => 'Drinks',
            'price_bdt' => 40,
            'is_available' => true,
        ]);
        VendorPickupOrder::create([
            'vendor_profile_id' => $profile->id,
            'user_id' => $customer->id,
            'token_code' => VendorPickupOrder::generateUniqueToken(),
            'items_json' => [['name' => 'Masala Tea', 'qty' => 1, 'price_bdt' => 40, 'line_total_bdt' => 40]],
            'total_bdt' => 40,
            'payment_method' => 'pay_at_stall',
            'status' => 'queued',
            'estimated_minutes' => 10,
        ]);
        VendorReview::create([
            'vendor_profile_id' => $profile->id,
            'user_id' => $customer->id,
            'hygiene_rating' => 5,
            'safety_rating' => 5,
            'comment' => 'Great stall',
        ]);

        // Authenticate through real HTTP POST login, then clear cached in-memory guard
        // so GET /vendor/dashboard re-hydrates a fresh User model from session + DB.
        $this->post('/vendor/login', [
            'email' => $vendorUser->email,
            'password' => 'StrongPass#2026',
        ])->assertRedirect(route('vendor.dashboard', absolute: false));

        $this->app['auth']->forgetGuards();

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->get(route('vendor.dashboard'))->assertOk()->assertSee('Batch1 Chai Cart');

        $dashboardQueries = array_map(fn ($q) => strtolower($q['query'] ?? ''), DB::getQueryLog());
        DB::disableQueryLog();

        $vendorProfileQueries = collect($dashboardQueries)
            ->filter(fn ($q) => str_contains($q, 'from "vendor_profiles"') || str_contains($q, 'from `vendor_profiles`'))
            ->count();
        $this->assertSame(1, $vendorProfileQueries, 'Expected vendor_profiles to be queried exactly once per dashboard request.');

        $pickupOrderQueries = collect($dashboardQueries)
            ->filter(fn ($q) => str_contains($q, 'from "vendor_pickup_orders"') || str_contains($q, 'from `vendor_pickup_orders`'))
            ->count();
        $this->assertSame(1, $pickupOrderQueries, 'Expected vendor_pickup_orders KPI+badge to execute a single combined query.');

        foreach ([
            route('vendor.live'),
            route('vendor.events.index'),
            route('vendor.menu.index'),
            route('vendor.deals.index'),
            route('vendor.orders.index'),
            route('vendor.feedback'),
            route('vendor.profile.edit'),
            route('vendor.counter-kit'),
        ] as $vendorRoute) {
            $this->get($vendorRoute)->assertOk();
        }
    }

    public function test_config_nightlife_retains_single_authoritative_use_queue_setting(): void
    {
        $rawConfig = file_get_contents(config_path('nightlife.php'));
        $this->assertNotFalse($rawConfig);
        $this->assertSame(1, preg_match_all("/'use_queue'\s*=>/", $rawConfig));
        $this->assertIsBool(config('nightlife.use_queue'));
    }
}
