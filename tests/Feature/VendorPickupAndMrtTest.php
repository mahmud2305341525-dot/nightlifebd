<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\SafeHaven;
use App\Models\User;
use App\Models\VendorMenuItem;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Services\MrtScheduleService;
use App\Support\PublicCatalogCache;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Database\Seeders\VendorDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VendorPickupAndMrtTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createLiveVendor(string $stallName = 'Dhanmondi Chai & Kebab', bool $acceptsBanglaQr = true): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->syncRoles(['vendor']);

        $profile = VendorProfile::create([
            'user_id' => $user->id,
            'stall_name' => $stallName,
            'vendor_type' => 'night_grill',
            'phone' => '+8801711112233',
            'service_area' => 'Dhanmondi',
            'verification_status' => 'approved',
            'accepts_bangla_qr' => $acceptsBanglaQr,
            'bangla_qr_merchant_label' => $acceptsBanglaQr ? $stallName.' — Bangla QR' : null,
            'is_live' => true,
            'live_lat' => 23.7461,
            'live_lng' => 90.3742,
            'live_area_label' => 'Dhanmondi 8/A',
            'live_until' => now()->addHours(6),
            'approved_at' => now(),
        ]);

        return [$user, $profile];
    }

    public function test_user_pickup_reservation_server_bdt_calculation_sold_out_rejection_and_cancel_rules(): void
    {
        [, $vendorProfile] = $this->createLiveVendor();
        [, $otherVendor] = $this->createLiveVendor('Other Stall', false);

        $kebab = VendorMenuItem::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Beef Kebab',
            'price_bdt' => 180,
            'is_available' => true,
        ]);
        $chai = VendorMenuItem::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Masala Tea',
            'price_bdt' => 60,
            'is_available' => true,
        ]);
        $soldOut = VendorMenuItem::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Luchi Platter',
            'price_bdt' => 90,
            'is_available' => false,
        ]);
        $otherItem = VendorMenuItem::create([
            'vendor_profile_id' => $otherVendor->id,
            'name' => 'Other Item',
            'price_bdt' => 100,
            'is_available' => true,
        ]);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->syncRoles(['user']);

        // Rejects sold-out item
        $this->actingAs($user)->post(route('vendors.pickup.store', $vendorProfile), [
            'items' => [$soldOut->id => 1],
            'payment_method' => 'pay_at_stall',
        ])->assertSessionHasErrors('items');

        // Rejects menu item belonging to another vendor
        $this->actingAs($user)->post(route('vendors.pickup.store', $vendorProfile), [
            'items' => [$otherItem->id => 1],
            'payment_method' => 'pay_at_stall',
        ])->assertSessionHasErrors('items');

        // Valid pickup reservation computes 2*180 + 1*60 = 420 strictly on server
        $this->actingAs($user)->post(route('vendors.pickup.store', $vendorProfile), [
            'items' => [
                $kebab->id => 2,
                $chai->id => 1,
            ],
            'payment_method' => 'bangla_qr',
            'notes' => 'Less chili',
            'total_bdt' => 1, // ignored client value
        ])->assertRedirect(route('pickups.index'));

        $order = VendorPickupOrder::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(420, $order->total_bdt);
        $this->assertSame('queued', $order->status);
        $this->assertStringStartsWith('PKP-', $order->token_code);

        // User can cancel while queued
        $this->actingAs($user)
            ->patch(route('pickups.cancel', $order))
            ->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);

        // Second reservation transitions to preparing -> user cancellation blocked
        $order2 = VendorPickupOrder::create([
            'vendor_profile_id' => $vendorProfile->id,
            'user_id' => $user->id,
            'token_code' => 'PKP-9991',
            'items_json' => [['item_id' => $chai->id, 'name' => $chai->name, 'price_bdt' => 60, 'qty' => 1, 'line_total_bdt' => 60]],
            'total_bdt' => 60,
            'payment_method' => 'pay_at_stall',
            'status' => 'preparing',
        ]);

        $this->actingAs($user)
            ->patch(route('pickups.cancel', $order2))
            ->assertSessionHas('error');
        $this->assertSame('preparing', $order2->fresh()->status);
    }

    public function test_vendor_queue_progression_cross_vendor_isolation_and_two_way_firewall(): void
    {
        [$vendorUser, $vendorProfile] = $this->createLiveVendor();
        [$otherVendorUser] = $this->createLiveVendor('Rival Cart', false);

        $item = VendorMenuItem::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Chicken Roll',
            'price_bdt' => 120,
            'is_available' => true,
        ]);

        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->syncRoles(['user']);

        $partner = User::factory()->create(['email_verified_at' => now()]);
        $partner->syncRoles(['venue_partner']);

        $order = VendorPickupOrder::create([
            'vendor_profile_id' => $vendorProfile->id,
            'user_id' => $customer->id,
            'token_code' => 'PKP-5001',
            'items_json' => [['item_id' => $item->id, 'name' => 'Chicken Roll', 'price_bdt' => 120, 'qty' => 1, 'line_total_bdt' => 120]],
            'total_bdt' => 120,
            'payment_method' => 'pay_at_stall',
            'status' => 'queued',
        ]);

        // Vendor sees order queue in vendor layout WITHOUT MRT widget
        $this->actingAs($vendorUser)
            ->get(route('vendor.orders.index'))
            ->assertOk()
            ->assertSee('PKP-5001')
            ->assertSee('NightLifeBD Vendor Portal')
            ->assertDontSee('MRT Line 6');

        // Vendor progresses status: queued -> preparing -> ready -> picked_up
        $this->actingAs($vendorUser)->patch(route('vendor.orders.status', $order), [
            'status' => 'preparing',
            'estimated_minutes' => 15,
        ])->assertSessionHasNoErrors();
        $this->assertSame('preparing', $order->fresh()->status);
        $this->assertSame(15, $order->fresh()->estimated_minutes);

        $this->actingAs($vendorUser)->patch(route('vendor.orders.status', $order), [
            'status' => 'ready',
        ])->assertSessionHasNoErrors();
        $this->assertSame('ready', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->ready_at);

        $this->actingAs($vendorUser)->patch(route('vendor.orders.status', $order), [
            'status' => 'picked_up',
        ])->assertSessionHasNoErrors();
        $this->assertSame('picked_up', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->picked_up_at);

        // Cross-vendor isolation: rival vendor gets 403
        $this->actingAs($otherVendorUser)
            ->patch(route('vendor.orders.status', $order), ['status' => 'cancelled'])
            ->assertForbidden();

        // Regular user and venue_partner blocked from /vendor/orders
        $this->actingAs($customer)->get(route('vendor.orders.index'))->assertForbidden();
        $this->actingAs($partner)->get(route('vendor.orders.index'))->assertForbidden();

        // Vendor blocked from consumer pickup reservation & /my-pickups
        $this->actingAs($vendorUser)->get(route('pickups.index'))->assertRedirect(route('vendor.dashboard'));
        $this->actingAs($vendorUser)->post(route('vendors.pickup.store', $vendorProfile), [
            'items' => [$item->id => 1],
            'payment_method' => 'pay_at_stall',
        ])->assertForbidden();
        $this->actingAs($vendorUser)->patch(route('pickups.cancel', $order))->assertForbidden();
    }

    public function test_bangla_qr_upload_validation_and_directory_cashless_filter(): void
    {
        Storage::fake('public');

        [$vendorUser, $vendorProfile] = $this->createLiveVendor('QR Grill Cart', false);
        $this->createLiveVendor('Cash Only Cart', false);

        // Rejects invalid file type
        $this->actingAs($vendorUser)->patch(route('vendor.profile.update'), [
            'name' => $vendorUser->name,
            'stall_name' => $vendorProfile->stall_name,
            'vendor_type' => $vendorProfile->vendor_type,
            'phone' => $vendorProfile->phone,
            'service_area' => $vendorProfile->service_area,
            'accepts_bangla_qr' => 1,
            'bangla_qr_image' => UploadedFile::fake()->create('bad.pdf', 100, 'application/pdf'),
        ])->assertSessionHasErrors('bangla_qr_image');

        // Uploads valid PNG image
        $qrFile = UploadedFile::fake()->image('stall-qr.png', 240, 240);
        $this->actingAs($vendorUser)->patch(route('vendor.profile.update'), [
            'name' => $vendorUser->name,
            'stall_name' => $vendorProfile->stall_name,
            'vendor_type' => $vendorProfile->vendor_type,
            'phone' => $vendorProfile->phone,
            'service_area' => $vendorProfile->service_area,
            'accepts_bangla_qr' => 1,
            'bangla_qr_merchant_label' => 'QR Grill — Bangla QR',
            'bangla_qr_image' => $qrFile,
        ])->assertSessionHasNoErrors();

        $vendorProfile->refresh();
        $this->assertTrue($vendorProfile->accepts_bangla_qr);
        $this->assertNotNull($vendorProfile->bangla_qr_image_path);
        Storage::disk('public')->assertExists($vendorProfile->bangla_qr_image_path);

        // Public /vendors?bangla_qr=1 includes QR Grill Cart and excludes Cash Only Cart
        $this->get(route('vendors.index', ['bangla_qr' => 1]))
            ->assertOk()
            ->assertSee('QR Grill Cart')
            ->assertSee('Bangla QR Accepted')
            ->assertDontSee('Cash Only Cart');

        $this->get(route('vendors.show', $vendorProfile))
            ->assertOk()
            ->assertSee('QR Grill — Bangla QR');
    }

    public function test_mrt_schedule_service_windows_and_ui_rendering_in_en_and_bn(): void
    {
        PublicCatalogCache::forgetHavens();
        SafeHaven::create([
            'type' => 'transit_hub',
            'name' => 'Farmgate Metro Station',
            'lat' => 23.7561,
            'lng' => 90.3872,
        ]);

        $mrt = app(MrtScheduleService::class);

        // Saturday 14:00 (Sat–Thu daytime -> running)
        $satDay = Carbon::create(2026, 12, 5, 14, 0, 0, 'Asia/Dhaka');
        $resDay = $mrt->status($satDay, 23.7560, 90.3870);
        $this->assertSame('running', $resDay['status']);
        $this->assertFalse($resDay['recommend_road_route']);
        $this->assertSame('Farmgate Metro Station', $resDay['nearest_station']['name']);

        // Saturday 21:20 (<= 45 min until 21:50 Uttara->Motijheel -> closing_soon)
        $satLate = Carbon::create(2026, 12, 5, 21, 20, 0, 'Asia/Dhaka');
        $resLate = $mrt->status($satLate);
        $this->assertSame('closing_soon', $resLate['status']);
        $this->assertTrue($resLate['recommend_road_route']);
        $this->assertSame(30, $resLate['directions']['uttara_to_motijheel']['minutes_left']);

        // Saturday 22:45 (after 22:30 -> closed)
        $satClosed = Carbon::create(2026, 12, 5, 22, 45, 0, 'Asia/Dhaka');
        $resClosed = $mrt->status($satClosed);
        $this->assertSame('closed', $resClosed['status']);
        $this->assertTrue($resClosed['recommend_road_route']);
        $this->assertNotNull($resClosed['next_opening_label']);

        // Friday 14:30 -> closed until 15:00; Friday 15:00 -> running
        $friPreOpen = Carbon::create(2026, 12, 4, 14, 30, 0, 'Asia/Dhaka');
        $this->assertSame('closed', $mrt->status($friPreOpen)['status']);
        $this->assertStringContainsString('03:00 PM', $mrt->status($friPreOpen)['next_opening_label']);

        $friOpen = Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Dhaka');
        $this->assertSame('running', $mrt->status($friOpen)['status']);

        // Renders on /dashboard, /route, and /planner in EN and BN
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->syncRoles(['user']);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('MRT Line 6');
        $this->actingAs($user)->get(route('route.index'))->assertOk()->assertSee('MRT Line 6');
        $this->actingAs($user)->get(route('planner.index'))->assertOk()->assertSee('MRT Line 6');

        $this->actingAs($user)->withSession(['locale' => 'bn'])->get(route('dashboard'))->assertOk()->assertSee('এমআরটি লাইন ৬');
        $this->actingAs($user)->withSession(['locale' => 'bn'])->get(route('route.index'))->assertOk()->assertSee('এমআরটি লাইন ৬');
        $this->actingAs($user)->withSession(['locale' => 'bn'])->get(route('planner.index'))->assertOk()->assertSee('এমআরটি লাইন ৬');
    }

    public function test_vendor_demo_seeder_includes_bangla_qr_and_sample_pickup_token(): void
    {
        config(['nightlife.demo_enabled' => true]);
        $this->seed(VendorDemoSeeder::class);
        $this->seed(VendorDemoSeeder::class);

        $this->assertGreaterThanOrEqual(2, VendorProfile::where('accepts_bangla_qr', true)->count());
        $this->assertSame(1, VendorPickupOrder::where('token_code', 'PKP-1001')->count());
    }

    public function test_live_pickup_sync_endpoints_enforce_strict_firewall_and_return_scoped_json(): void
    {
        $customerA = User::factory()->create(['email_verified_at' => now()]);
        $customerA->syncRoles(['user']);

        $customerB = User::factory()->create(['email_verified_at' => now()]);
        $customerB->syncRoles(['user']);

        $partner = User::factory()->create(['email_verified_at' => now()]);
        $partner->syncRoles(['user', 'venue_partner']);

        [$vendorUserA, $profileA] = $this->createLiveVendor('Live Sync Cart A');
        [$vendorUserB, $profileB] = $this->createLiveVendor('Live Sync Cart B');

        $itemA = VendorMenuItem::create([
            'vendor_profile_id' => $profileA->id,
            'name' => 'Beef Kebab Plate',
            'price_bdt' => 120,
            'is_available' => true,
        ]);
        $itemB = VendorMenuItem::create([
            'vendor_profile_id' => $profileB->id,
            'name' => 'Tandoori Tea',
            'price_bdt' => 60,
            'is_available' => true,
        ]);

        $orderA = VendorPickupOrder::create([
            'vendor_profile_id' => $profileA->id,
            'user_id' => $customerA->id,
            'token_code' => 'PKP-7001',
            'items_json' => [['item_id' => $itemA->id, 'name' => $itemA->name, 'price_bdt' => 120, 'qty' => 1, 'line_total_bdt' => 120]],
            'total_bdt' => 120,
            'payment_method' => 'pay_at_stall',
            'status' => 'preparing',
            'estimated_minutes' => 8,
        ]);

        VendorPickupOrder::create([
            'vendor_profile_id' => $profileB->id,
            'user_id' => $customerB->id,
            'token_code' => 'PKP-7002',
            'items_json' => [['item_id' => $itemB->id, 'name' => $itemB->name, 'price_bdt' => 60, 'qty' => 2, 'line_total_bdt' => 120]],
            'total_bdt' => 120,
            'payment_method' => 'bangla_qr',
            'status' => 'queued',
        ]);

        // Consumer /my-pickups/live returns only customerA's token
        $this->actingAs($customerA)
            ->getJson(route('pickups.live'))
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonFragment(['token_code' => 'PKP-7001', 'status' => 'preparing', 'estimated_minutes' => 8])
            ->assertJsonMissing(['token_code' => 'PKP-7002']);

        // Vendor blocked from consumer /my-pickups/live (403 JSON + redirect browser)
        $this->actingAs($vendorUserA)->getJson(route('pickups.live'))->assertForbidden();
        $this->actingAs($vendorUserA)->get(route('pickups.live'))->assertRedirect(route('vendor.dashboard'));

        // Vendor /vendor/orders/live returns only vendorA's orders + active_count
        $this->actingAs($vendorUserA)
            ->getJson(route('vendor.orders.live'))
            ->assertOk()
            ->assertJsonPath('active_count', 1)
            ->assertJsonCount(1, 'orders')
            ->assertJsonFragment(['id' => $orderA->id, 'token_code' => 'PKP-7001'])
            ->assertJsonMissing(['token_code' => 'PKP-7002']);

        // Regular user and venue_partner blocked from /vendor/orders/live
        $this->actingAs($customerA)->getJson(route('vendor.orders.live'))->assertForbidden();
        $this->actingAs($partner)->getJson(route('vendor.orders.live'))->assertForbidden();
    }

    public function test_vendor_operational_map_radar_prep_broadcast_and_counter_kit_with_strict_firewall(): void
    {
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $customer->syncRoles(['user']);

        $partner = User::factory()->create(['email_verified_at' => now()]);
        $partner->syncRoles(['user', 'venue_partner']);

        [$vendorUser, $vendorProfile] = $this->createLiveVendor('Banani Flame Grill', false);

        $item = VendorMenuItem::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => 'Smoked Beef Chaap',
            'price_bdt' => 180,
            'is_available' => true,
        ]);

        $concert = Event::create([
            'organizer_id' => $partner->id,
            'title' => 'Banani Winter Soundfest',
            'category' => 'concert',
            'description' => 'Live evening outdoor rock show in Banani.',
            'area' => 'Banani',
            'address' => 'Banani Stadium Ground',
            'lat' => 23.7949,
            'lng' => 90.4055,
            'starts_at' => now()->addDays(2)->setTime(19, 0),
            'ends_at' => now()->addDays(2)->setTime(23, 0),
            'status' => 'published',
            'vendor_booth_slots' => 8,
            'vendor_booth_fee_bdt' => 1500,
        ]);

        // Approved vendor updates prep_time_minutes & live_announcement via PATCH /vendor/live/status
        $this->actingAs($vendorUser)
            ->patch(route('vendor.live.status'), [
                'prep_time_minutes' => 25,
                'live_announcement' => 'Fresh Beef Chaap off the grill — Rd 11 corner <script>alert(1)</script>',
            ])
            ->assertSessionHasNoErrors();

        $vendorProfile->refresh();
        $this->assertSame(25, $vendorProfile->prep_time_minutes);
        $this->assertSame('Fresh Beef Chaap off the grill — Rd 11 corner <script>alert(1)</script>', $vendorProfile->live_announcement);

        // Public /vendors/{vendor} renders prep badge & safely escaped announcement
        $this->get(route('vendors.show', $vendorProfile))
            ->assertOk()
            ->assertSee('~25 min prep')
            ->assertSee('Live from the Stall')
            ->assertSee('Fresh Beef Chaap off the grill — Rd 11 corner')
            ->assertDontSee('<script>alert(1)</script>', false);

        // New PKP-* pickup token inherits prep_time_minutes as estimated_minutes
        $this->actingAs($customer)
            ->post(route('vendors.pickup.store', $vendorProfile), [
                'items' => [$item->id => 1],
                'payment_method' => 'pay_at_stall',
            ])
            ->assertRedirect(route('pickups.index'));

        $pickupOrder = VendorPickupOrder::where('vendor_profile_id', $vendorProfile->id)->firstOrFail();
        $this->assertSame(25, $pickupOrder->estimated_minutes);

        // /vendor/live renders map container & upcoming concert footfall radar
        $this->actingAs($vendorUser)
            ->get(route('vendor.live'))
            ->assertOk()
            ->assertSee('id="vendor-live-map"', false)
            ->assertSee('Tonight &amp; Upcoming Crowd Hotspots', false)
            ->assertSee($concert->title)
            ->assertSee('Apply for Booth');

        // /vendor/counter-kit renders printable standee + SVG QR for approved vendor and blocks non-vendors
        $this->actingAs($vendorUser)
            ->get(route('vendor.counter-kit'))
            ->assertOk()
            ->assertSee('Banani Flame Grill')
            ->assertSee('Verified on NightLifeBD')
            ->assertSee('Scan for Live Menu, Hygiene Score &amp; Quick Pickup Token', false)
            ->assertSee('<svg ', false);

        $this->actingAs($customer)->get(route('vendor.counter-kit'))->assertForbidden();
        $this->actingAs($partner)->get(route('vendor.counter-kit'))->assertForbidden();
        $this->actingAs($customer)->patch(route('vendor.live.status'), ['prep_time_minutes' => 15])->assertForbidden();
    }
}
