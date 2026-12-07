<?php

namespace Tests\Feature;

use App\Http\Controllers\DemoSimulatorController;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\EventVendorBooth;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Models\VendorMenuItem;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Models\Venue;
use App\Models\VenueOwnerProfile;
use App\Services\AccountDeletionService;
use App\Services\NightPlannerService;
use App\Services\SafetyScoreService;
use App\Support\PortableQuery;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

class Phase8Batch3RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_isolated_sqlite_full_migration_rollback_and_reapply_preserves_data_and_indexes(): void
    {
        $tmpDb = sys_get_temp_dir().'/nl_b3_mig_'.Str::random(10).'.sqlite';
        touch($tmpDb);

        $origConfig = config('database.connections.sqlite_b3_test');
        try {
            config([
                'database.connections.sqlite_b3_test' => [
                    'driver' => 'sqlite',
                    'database' => $tmpDb,
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
            ]);

            $prevDefault = DB::getDefaultConnection();
            DB::setDefaultConnection('sqlite_b3_test');

            try {
                // Full forward migration
                $upCode = Artisan::call('migrate', ['--database' => 'sqlite_b3_test', '--force' => true]);
                $this->assertSame(0, $upCode);

                // Seed rows exercising 2026_12_06_000002 (price_tier = 4 & null) and 2026_11_22_000006
                $userId = DB::table('users')->insertGetId([
                    'name' => 'Mig User',
                    'email' => 'mig@example.com',
                    'password' => Hash::make('StrongPass#2026'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $venue4Id = DB::table('venues')->insertGetId([
                    'name' => 'Tier 4 Lounge',
                    'category' => 'lounge',
                    'area' => 'Gulshan',
                    'price_tier' => 4,
                    'lat' => 23.7925,
                    'lng' => 90.4078,
                    'google_place_id' => 'gp-tier4',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $venueNullId = DB::table('venues')->insertGetId([
                    'name' => 'Null Tier Cafe',
                    'category' => 'cafe',
                    'area' => 'Banani',
                    'price_tier' => null,
                    'lat' => 23.7937,
                    'lng' => 90.4066,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Rollback top 8 migrations cleanly through 2026_12_06_000002
                $rb1 = Artisan::call('migrate:rollback', ['--database' => 'sqlite_b3_test', '--step' => 8, '--force' => true]);
                $this->assertSame(0, $rb1);

                // Existing venues preserved & price_tier clamped cleanly to [1, 3] without NULLs
                $this->assertSame(3, (int) DB::table('venues')->where('id', $venue4Id)->value('price_tier'));
                $this->assertSame(2, (int) DB::table('venues')->where('id', $venueNullId)->value('price_tier'));
                $this->assertFalse(Schema::connection('sqlite_b3_test')->hasColumn('venues', 'google_place_id'));
                $this->assertFalse(Schema::connection('sqlite_b3_test')->hasIndex('venues', 'venues_google_place_id_index'));

                // Remove data before tightening reports.user_id non-null in earlier historical migrations,
                // then roll back ALL remaining migrations down to zero cleanly (tests 2026_11_22_000006 & legacy downs)
                DB::table('venues')->delete();
                DB::table('users')->where('id', $userId)->delete();

                $rbAll = Artisan::call('migrate:rollback', ['--database' => 'sqlite_b3_test', '--force' => true]);
                $this->assertSame(0, $rbAll);
                $this->assertFalse(Schema::connection('sqlite_b3_test')->hasTable('venues'));
                $this->assertFalse(Schema::connection('sqlite_b3_test')->hasTable('reports'));

                // Re-apply complete migration stack up to latest
                $reUp = Artisan::call('migrate', ['--database' => 'sqlite_b3_test', '--force' => true]);
                $this->assertSame(0, $reUp);
                $this->assertTrue(Schema::connection('sqlite_b3_test')->hasColumn('venues', 'google_place_id'));
                $this->assertTrue(Schema::connection('sqlite_b3_test')->hasIndex('venues', 'venues_google_place_id_index'));
                $this->assertTrue(Schema::connection('sqlite_b3_test')->hasColumn('reports', 'assigned_to'));
                $this->assertTrue(Schema::connection('sqlite_b3_test')->hasIndex('reports', 'reports_moderator_due_at_index'));
            } finally {
                DB::setDefaultConnection($prevDefault);
                DB::purge('sqlite_b3_test');
            }
        } finally {
            config(['database.connections.sqlite_b3_test' => $origConfig]);
            @unlink($tmpDb);
        }

        // Verify migration sources never issue blind MySQL-only `DROP CHECK` to PostgreSQL
        $m1 = (string) file_get_contents(database_path('migrations/2026_11_18_000001_add_integrity_constraints_and_foreign_keys.php'));
        $m2 = (string) file_get_contents(database_path('migrations/2026_12_06_000002_add_venue_metadata_and_price_tier_columns.php'));
        $this->assertStringContainsString('DROP CONSTRAINT IF EXISTS', $m1);
        $this->assertStringContainsString('DROP CONSTRAINT IF EXISTS', $m2);
        $this->assertStringContainsString('TABLE_CONSTRAINTS', $m2);
    }

    public function test_portable_query_compiles_driver_specific_ilike_like_escape_and_expressions(): void
    {
        $pdo = new PDO('sqlite::memory:');

        // SQLite grammar
        $sqConn = new Connection($pdo, '', '', ['driver' => 'sqlite']);
        $sqConn->setQueryGrammar(new SQLiteGrammar($sqConn));
        $sqBuilder = new QueryBuilder($sqConn, $sqConn->getQueryGrammar(), $sqConn->getPostProcessor());
        PortableQuery::whereContains($sqBuilder->from('venues'), 'name', '50%_foo!bar');
        $this->assertSame('select * from "venues" where "name" like ? ESCAPE \'!\'', $sqBuilder->toSql());
        $this->assertSame(['%50!%!_foo!!bar%'], $sqBuilder->getBindings());
        $this->assertSame('"is_available" = 1', PortableQuery::isTrue('is_available', $sqConn));
        $this->assertSame('DATE("created_at")', PortableQuery::dateColumnExpr('created_at', $sqConn));

        // MySQL grammar
        $myConn = new Connection($pdo, '', '', ['driver' => 'mysql']);
        $myConn->setQueryGrammar(new MySqlGrammar($myConn));
        $myBuilder = new QueryBuilder($myConn, $myConn->getQueryGrammar(), $myConn->getPostProcessor());
        PortableQuery::whereContains($myBuilder->from('venues'), 'name', 'Dhanmondi');
        $this->assertSame('select * from `venues` where `name` like ? ESCAPE \'!\'', $myBuilder->toSql());
        $this->assertSame(['%Dhanmondi%'], $myBuilder->getBindings());
        $this->assertSame('`is_available` = 1', PortableQuery::isTrue('is_available', $myConn));
        $this->assertSame('DATE(`created_at`)', PortableQuery::dateColumnExpr('created_at', $myConn));

        // PostgreSQL grammar
        $pgConn = new Connection($pdo, '', '', ['driver' => 'pgsql']);
        $pgConn->setQueryGrammar(new PostgresGrammar($pgConn));
        $pgBuilder = new QueryBuilder($pgConn, $pgConn->getQueryGrammar(), $pgConn->getPostProcessor());
        PortableQuery::whereContains($pgBuilder->from('venues'), 'name', 'Dhanmondi');
        $this->assertSame('select * from "venues" where "name" ilike ? ESCAPE \'!\'', $pgBuilder->toSql());
        $this->assertSame(['%Dhanmondi%'], $pgBuilder->getBindings());
        $this->assertSame('"is_available" IS TRUE', PortableQuery::isTrue('is_available', $pgConn));
        $this->assertSame('CAST("created_at" AS DATE)', PortableQuery::dateColumnExpr('created_at', $pgConn));

        // Whitespace-only or empty search skips filtering cleanly
        $emptyBuilder = new QueryBuilder($pgConn, $pgConn->getQueryGrammar(), $pgConn->getPostProcessor());
        PortableQuery::whereContains($emptyBuilder->from('venues'), 'name', '   ');
        $this->assertSame('select * from "venues"', $emptyBuilder->toSql());
        $this->assertSame([], $emptyBuilder->getBindings());
    }

    public function test_case_insensitive_search_handles_case_bangla_wildcards_empty_input_and_pagination(): void
    {
        $admin = User::factory()->create(['name' => 'Root Moderator', 'email' => 'rootmod@example.com', 'email_verified_at' => now()]);
        $admin->assignRole('super_admin');

        $alice = User::factory()->create(['name' => 'Alice Dhanmondi', 'email' => 'ALICE.Search@Example.com', 'email_verified_at' => now()]);
        $alice->assignRole('venue_partner');
        VenueOwnerProfile::create([
            'user_id' => $alice->id,
            'business_name' => 'Alice Hospitality',
            'phone' => '+8801711111111',
            'verification_status' => 'pending',
        ]);

        $bob = User::factory()->create(['name' => '50%_Bob!User', 'email' => 'bob.tea_house@example.com', 'email_verified_at' => now()]);
        $bob->assignRole('vendor');
        $bobWildcardVendor = VendorProfile::create([
            'user_id' => $bob->id,
            'stall_name' => '৫০% ফুচকা স্টল Tea_House',
            'vendor_type' => 'fuchka_stall',
            'phone' => '+8801722222222',
            'service_area' => 'Dhanmondi',
            'live_area_label' => 'Lake Road 50% Zone',
            'description' => 'Crispy tea_house snacks in ধানমন্ডি',
            'verification_status' => 'approved',
        ]);

        $decoyUser = User::factory()->create(['name' => '500 BobXUser', 'email' => 'bobXtea@example.com', 'email_verified_at' => now()]);
        $decoyUser->assignRole('vendor');
        $decoyVendor = VendorProfile::create([
            'user_id' => $decoyUser->id,
            'stall_name' => '500 Fuchka TeaXHouse',
            'vendor_type' => 'tea_stall',
            'phone' => '+8801733333333',
            'service_area' => 'Banani',
            'live_area_label' => 'Banani Road 11',
            'description' => 'Plain stall',
            'verification_status' => 'approved',
        ]);

        $vDhanmondi = Venue::create([
            'name' => '50% Rooftop Tea_House',
            'category' => 'rooftop',
            'area' => 'Dhanmondi',
            'lat' => 23.7465,
            'lng' => 90.3760,
            'price_tier' => 2,
            'status' => 'approved',
        ]);
        $vBangla = Venue::create([
            'name' => 'ধানমন্ডি কফি আড্ডা',
            'category' => 'cafe',
            'area' => 'Dhanmondi 27',
            'lat' => 23.7510,
            'lng' => 90.3770,
            'price_tier' => 1,
            'status' => 'approved',
        ]);
        $vDecoy = Venue::create([
            'name' => '500 Rooftop TeaXHouse',
            'category' => 'rooftop',
            'area' => 'Gulshan',
            'lat' => 23.7925,
            'lng' => 90.4078,
            'price_tier' => 3,
            'status' => 'approved',
        ]);

        $ev1 = Event::create([
            'venue_id' => $vDhanmondi->id,
            'organizer_id' => $alice->id,
            'title' => 'Acoustic Night 50% Special',
            'category' => 'live_music',
            'description' => 'ধানমন্ডি সঙ্গীত সন্ধ্যা tea_house session',
            'area' => 'Dhanmondi',
            'address' => 'Road 27 Dhanmondi',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(3),
            'status' => 'published',
        ]);
        $evDecoy = Event::create([
            'venue_id' => $vDecoy->id,
            'organizer_id' => $alice->id,
            'title' => '500 Gala Concert TeaXHouse',
            'category' => 'live_music',
            'description' => 'Standard concert',
            'area' => 'Gulshan',
            'address' => 'Road 90',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'status' => 'published',
        ]);

        AuditLog::record($admin->id, 'custom.case_CHECK_50%', ['k' => 'v']);
        AuditLog::record($admin->id, 'custom.case_500', ['k' => 'v']);

        // 1. Venue::scopeFilter mixed case, Bangla, wildcard `%` / `_` escaping, empty input, exact area
        $this->assertSame([$vDhanmondi->id], Venue::filter(['q' => 'rOoFtOp tEa_hOuSe'])->pluck('id')->all());
        $this->assertSame([$vDhanmondi->id], Venue::filter(['q' => '50%'])->pluck('id')->all());
        $this->assertSame([$vBangla->id], Venue::filter(['q' => 'ধানমন্ডি কফি'])->pluck('id')->all());
        $this->assertCount(3, Venue::filter(['q' => '   '])->get());
        // Exact area match stays exact (must not turn into partial LIKE match for 'Dhanmondi 27')
        $this->assertSame([$vDhanmondi->id], Venue::filter(['area' => 'Dhanmondi'])->pluck('id')->all());

        // 2. EventController::index (/events?q=...)
        $this->get(route('events.index', ['q' => 'aCoUsTiC nIgHt']))->assertOk()->assertSee($ev1->title)->assertDontSee($evDecoy->title);
        $this->get(route('events.index', ['q' => '50%']))->assertOk()->assertSee($ev1->title)->assertDontSee($evDecoy->title);
        $this->get(route('events.index', ['q' => 'ধানমন্ডি সঙ্গীত']))->assertOk()->assertSee($ev1->title)->assertDontSee($evDecoy->title);
        $this->get(route('events.index', ['q' => '   ']))->assertOk()->assertSee($ev1->title)->assertSee($evDecoy->title);

        // 3. VendorDirectoryController::index (/vendors?q=...&area=...)
        $this->get(route('vendors.index', ['q' => 'TEA_HOUSE']))->assertOk()->assertSee('৫০% ফুচকা স্টল')->assertDontSee($decoyVendor->stall_name);
        $this->get(route('vendors.index', ['q' => 'ফুচকা']))->assertOk()->assertSee($bobWildcardVendor->stall_name)->assertDontSee($decoyVendor->stall_name);
        $this->get(route('vendors.index', ['area' => '50% zOnE']))->assertOk()->assertSee($bobWildcardVendor->stall_name)->assertDontSee($decoyVendor->stall_name);

        // 4. NightPlannerService::retrieve() lowercase / mixed case area retrieval
        $planner = app(NightPlannerService::class);
        $filters = $planner->extractFilters(['text' => 'quiet rooftop in dHaNmOnDi']);
        $found = $planner->retrieve($filters, 'night', true);
        $this->assertTrue($found->contains('id', $vDhanmondi->id));
        $this->assertFalse($found->contains('id', $vDecoy->id));

        // 5. Admin controllers (Users, Owners, Vendors, AuditLogs) case + wildcard + pagination safety
        $this->actingAs($admin)
            ->get(route('admin.users', ['q' => 'alice.search']))
            ->assertOk()
            ->assertSee($alice->email)
            ->assertDontSee($bob->email);

        $this->actingAs($admin)
            ->get(route('admin.users', ['q' => '50%_Bob!']))
            ->assertOk()
            ->assertSee($bob->email)
            ->assertDontSee($decoyUser->email);

        $this->actingAs($admin)
            ->get(route('admin.owners.index', ['q' => 'ALICE']))
            ->assertOk()
            ->assertSee($alice->email);

        $this->actingAs($admin)
            ->get(route('admin.vendors.index', ['q' => 'tea_house']))
            ->assertOk()
            ->assertSee($bobWildcardVendor->stall_name)
            ->assertDontSee($decoyVendor->stall_name);

        $this->actingAs($admin)
            ->get(route('admin.audit-logs.index', ['action' => 'CHECK_50%']))
            ->assertOk()
            ->assertSee('custom.case_CHECK_50%')
            ->assertDontSee('custom.case_500');

        // 6. DemoSimulatorController::simulateIncident finds Dhanmondi venue reliably
        config(['nightlife.demo_enabled' => true]);
        app()->instance('env', 'local');
        $this->actingAs($admin);
        app(DemoSimulatorController::class)->simulateIncident(request(), app(SafetyScoreService::class));
        $this->assertDatabaseHas('reports', ['user_id' => $admin->id, 'category' => 'theft']);
    }

    public function test_dashboard_moderation_queries_and_transactional_locking_integrity(): void
    {
        $admin = User::factory()->create(['email' => 'lockadmin@example.com', 'email_verified_at' => now()]);
        $admin->assignRole('super_admin');

        $customer = User::factory()->create(['email' => 'lockuser@example.com', 'password' => Hash::make('StrongPass#2026'), 'email_verified_at' => now()]);
        $customer->assignRole('user');

        $vendorUser = User::factory()->create(['email' => 'lockvendor@example.com', 'email_verified_at' => now()]);
        $vendorUser->assignRole('vendor');
        $vendor = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'stall_name' => 'Lock Chai',
            'vendor_type' => 'tea_stall',
            'phone' => '+8801711334455',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
            'is_live' => true,
            'live_lat' => 23.7937,
            'live_lng' => 90.4066,
            'live_until' => now()->addHour(),
        ]);
        $menuItem = VendorMenuItem::create([
            'vendor_profile_id' => $vendor->id,
            'name' => 'Masala Tea',
            'price_bdt' => 40,
            'is_available' => true,
        ]);

        // Cross-DB dashboard & moderation routes render without SQL errors
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('admin.reports'))->assertOk();
        $this->actingAs($vendorUser)->get(route('vendor.dashboard'))->assertOk();

        // Free ticket booking respects capacity and idempotency lock without overbooking
        $event = Event::create([
            'organizer_id' => $admin->id,
            'title' => 'Locked Night Meetup',
            'category' => 'live_music',
            'description' => 'Limited seating meetup',
            'area' => 'Banani',
            'address' => 'Road 11',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(2),
            'status' => 'published',
            'vendor_booth_slots' => 2,
            'vendor_booth_fee_bdt' => 500,
        ]);
        $freeTier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'Free RSVP',
            'price' => 0,
            'capacity' => 2,
            'max_per_user' => 5,
            'booked_count' => 0,
        ]);

        $this->actingAs($customer)
            ->post(route('events.book', $event), [
                'ticket_tier_id' => $freeTier->id,
                'quantity' => 2,
                'payment_method' => 'free',
                'idempotency_key' => 'lock-key-1',
            ])
            ->assertRedirect();

        $this->assertSame(2, $freeTier->fresh()->booked_count);

        // Replaying identical idempotency key returns existing booking without incrementing booked_count
        $this->actingAs($customer)
            ->post(route('events.book', $event), [
                'ticket_tier_id' => $freeTier->id,
                'quantity' => 2,
                'payment_method' => 'free',
                'idempotency_key' => 'lock-key-1',
            ])
            ->assertRedirect();

        $this->assertSame(2, $freeTier->fresh()->booked_count);

        // Paid tier remains disabled under NIGHTLIFE_PAYMENTS_DRIVER=none
        $paidTier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'VIP Pass',
            'price' => 500,
            'capacity' => 10,
            'booked_count' => 0,
        ]);
        $this->actingAs($customer)
            ->post(route('events.book', $event), [
                'ticket_tier_id' => $paidTier->id,
                'quantity' => 1,
                'payment_method' => 'bkash',
                'idempotency_key' => 'lock-paid-1',
            ])
            ->assertSessionHasErrors('payment_method');
        $this->assertSame(0, $paidTier->fresh()->booked_count);

        // Booth moderation uses transaction + lockForUpdate and blocks overwriting settled booths
        $booth = EventVendorBooth::create([
            'event_id' => $event->id,
            'vendor_profile_id' => $vendor->id,
            'booth_label' => 'A1',
            'fee_bdt' => 500,
            'currency' => 'BDT',
            'payment_status' => 'paid',
            'status' => 'paid',
            'pass_code' => 'NL-VND-LOCK01',
        ]);
        $this->actingAs($admin)->post(route('admin.vendors.booths.approve', $booth))->assertSessionHas('error');
        $this->actingAs($admin)->post(route('admin.vendors.booths.reject', $booth))->assertSessionHas('error');
        $this->assertSame('paid', $booth->fresh()->status);

        // Pickup order rejects sold-out menu item and offline vendor transactionally cleanly
        $menuItem->update(['is_available' => false]);
        $this->actingAs($customer)
            ->post(route('vendors.pickup.store', $vendor), [
                'items' => [$menuItem->id => 1],
                'payment_method' => 'pay_at_stall',
            ])
            ->assertSessionHasErrors('items');
        $this->assertSame(0, VendorPickupOrder::where('vendor_profile_id', $vendor->id)->count());

        $vendor->update(['is_live' => false]);
        $menuItem->update(['is_available' => true]);
        $this->actingAs($customer)
            ->post(route('vendors.pickup.store', $vendor), [
                'items' => [$menuItem->id => 1],
                'payment_method' => 'pay_at_stall',
            ])
            ->assertSessionHas('error');
        $this->assertSame(0, VendorPickupOrder::where('vendor_profile_id', $vendor->id)->count());

        // AccountDeletionService preserves booking/payment/order history & releases tier count safely
        $booking = EventBooking::where('user_id', $customer->id)->firstOrFail();
        PaymentEvent::create([
            'event_booking_id' => $booking->id,
            'provider' => 'free',
            'event_type' => 'booking.confirmed',
            'provider_reference' => 'FREE-LOCK',
            'provider_event_id' => 'evt-lock-1',
            'signature_status' => 'verified',
            'amount' => '0.00',
            'currency' => 'BDT',
        ]);

        app(AccountDeletionService::class)->deleteAccount($customer);
        $this->assertNull(User::find($customer->id));
        $this->assertSame(0, $freeTier->fresh()->booked_count);
        $this->assertNotNull(EventBooking::find($booking->id));
        $this->assertSame(1, PaymentEvent::where('event_booking_id', $booking->id)->count());
    }
}
