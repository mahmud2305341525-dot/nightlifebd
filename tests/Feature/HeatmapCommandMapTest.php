<?php

namespace Tests\Feature;

use App\Models\DarkSpot;
use App\Models\NewsIncident;
use App\Models\Report;
use App\Models\SafeHaven;
use App\Models\User;
use App\Models\VendorProfile;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class HeatmapCommandMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_api_heat_supports_time_bucket_category_leaderboard_and_feed(): void
    {
        $user = User::factory()->create(['trust_score' => 0.8]);

        Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'category' => 'harassment',
            'severity' => 4,
            'lat' => 23.7465,
            'lng' => 90.3745,
            'body' => 'Evening harassment near Dhanmondi Lake',
            'incident_time' => Carbon::create(2026, 12, 5, 19, 30, 0, 'Asia/Dhaka'),
            'status' => 'verified',
        ]);

        Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'category' => 'theft',
            'severity' => 5,
            'lat' => 23.7937,
            'lng' => 90.4066,
            'body' => 'Phone snatching past midnight in Banani',
            'incident_time' => Carbon::create(2026, 12, 6, 1, 15, 0, 'Asia/Dhaka'),
            'status' => 'verified',
        ]);

        DarkSpot::create([
            'user_id' => $user->id,
            'lat' => 23.7500,
            'lng' => 90.3800,
            'note' => 'Unlit alley',
        ]);

        SafeHaven::create([
            'type' => 'police',
            'name' => 'Dhanmondi Police Station',
            'lat' => 23.7510,
            'lng' => 90.3770,
            'phone' => '999',
        ]);

        NewsIncident::create([
            'title' => 'Waterlogging advisory near Farmgate',
            'category' => 'traffic',
            'severity' => 3,
            'area_name' => 'Farmgate',
            'lat' => 23.7561,
            'lng' => 90.3872,
            'source_name' => 'Dhaka Tribune',
            'source_url' => 'https://example.com/news/1',
            'published_at' => now()->subHour(),
            'expires_at' => now()->addHours(12),
        ]);

        // Filter: harassment only -> excludes theft report & dark spots
        $harRes = $this->getJson(route('api.heat', [
            'time_bucket' => 'evening',
            'category' => 'harassment',
        ]))->assertOk();

        $harRes->assertJsonCount(1, 'incidents')
            ->assertJsonCount(0, 'dark_spots')
            ->assertJsonCount(9, 'area_leaderboard')
            ->assertJsonCount(1, 'safe_havens')
            ->assertJsonPath('incidents.0.category', 'harassment')
            ->assertJsonPath('summary.hotspot_count', 1)
            ->assertJsonPath('summary.dark_spot_count', 0)
            ->assertJsonPath('summary.safe_haven_count', 1)
            ->assertJsonPath('summary.news_advisory_count', 1)
            ->assertJsonStructure([
                'area_leaderboard' => [['name', 'lat', 'lng', 'safety_score', 'grade', 'risk_level', 'reports_count', 'dark_spots_count', 'havens_count', 'live_vendors_count', 'news_count']],
                'feed' => [['id', 'kind', 'title', 'category', 'severity', 'lat', 'lng', 'time_ago', 'area']],
            ]);

        // Filter: lighting only -> includes DarkSpot and excludes harassment/theft
        $lightRes = $this->getJson(route('api.heat', [
            'time_bucket' => 'after_midnight',
            'category' => 'lighting',
        ]))->assertOk();

        $lightRes->assertJsonCount(0, 'incidents')
            ->assertJsonCount(1, 'dark_spots')
            ->assertJsonPath('summary.hotspot_count', 1)
            ->assertJsonPath('summary.dark_spot_count', 1);

        // Filter: theft with after_midnight time_bucket -> includes theft
        $theftRes = $this->getJson(route('api.heat', [
            'time_bucket' => 'after_midnight',
            'category' => 'theft',
        ]))->assertOk();

        $theftRes->assertJsonCount(1, 'incidents')
            ->assertJsonPath('incidents.0.category', 'theft');
    }

    public function test_api_heat_inspect_returns_lifelines_verdict_and_validates_dhaka_bounds(): void
    {
        $user = User::factory()->create(['trust_score' => 0.9]);
        $vendorUser = User::factory()->create();
        $vendorUser->syncRoles(['vendor']);

        VendorProfile::create([
            'user_id' => $vendorUser->id,
            'stall_name' => 'Dhanmondi Chai Spot',
            'vendor_type' => 'coffee_cart',
            'phone' => '+8801711112233',
            'service_area' => 'Dhanmondi',
            'verification_status' => 'approved',
            'is_live' => true,
            'live_lat' => 23.7463,
            'live_lng' => 90.3744,
            'live_until' => now()->addHours(4),
        ]);

        SafeHaven::create(['type' => 'police', 'name' => 'Dhanmondi Police Station', 'lat' => 23.7470, 'lng' => 90.3750, 'phone' => '999']);
        SafeHaven::create(['type' => 'hospital', 'name' => 'Ibn Sina Hospital', 'lat' => 23.7450, 'lng' => 90.3735, 'phone' => '10601']);
        SafeHaven::create(['type' => 'transit_hub', 'name' => 'Shahbagh Metro Station', 'lat' => 23.7390, 'lng' => 90.3955]);

        Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'category' => 'theft',
            'severity' => 4,
            'lat' => 23.7462,
            'lng' => 90.3741,
            'body' => 'Snatching attempt reported near lake road.',
            'incident_time' => now()->subHours(2),
            'status' => 'verified',
        ]);

        DarkSpot::create([
            'user_id' => $user->id,
            'lat' => 23.7460,
            'lng' => 90.3740,
            'note' => 'Broken streetlight',
        ]);

        $res = $this->getJson(route('api.heat.inspect', [
            'lat' => 23.7461,
            'lng' => 90.3742,
            'radius_km' => 1.2,
        ]))->assertOk();

        $res->assertJsonStructure([
            'lat', 'lng', 'radius_km', 'area_label', 'safety_score', 'grade', 'risk_level', 'verdict',
            'counts' => ['reports', 'dark_spots', 'news_advisories', 'live_vendors', 'safe_havens'],
            'category_breakdown',
            'nearest' => [
                'police' => ['name', 'distance_m', 'lat', 'lng'],
                'hospital' => ['name', 'distance_m', 'lat', 'lng'],
                'transit' => ['name', 'distance_m', 'lat', 'lng'],
                'live_vendor' => ['name', 'distance_m', 'lat', 'lng'],
            ],
            'nearest_haven' => ['name', 'type', 'distance_m', 'lat', 'lng', 'address'],
            'recent_items',
        ])
            ->assertJsonPath('counts.reports', 1)
            ->assertJsonPath('counts.dark_spots', 1)
            ->assertJsonPath('counts.live_vendors', 1)
            ->assertJsonPath('nearest.police.name', 'Dhanmondi Police Station')
            ->assertJsonPath('nearest.hospital.name', 'Ibn Sina Hospital')
            ->assertJsonPath('nearest.transit.name', 'Shahbagh Metro Station')
            ->assertJsonPath('nearest.live_vendor.name', 'Dhanmondi Chai Spot')
            ->assertJsonPath('area_label', 'Dhanmondi');

        $score = $res->json('safety_score');
        $this->assertGreaterThanOrEqual(0, $score);
        $this->assertLessThanOrEqual(100, $score);
        $this->assertContains($res->json('grade'), ['A', 'B', 'C', 'D']);

        // Out-of-bounds coordinates rejected with 422
        $this->getJson(route('api.heat.inspect', ['lat' => 51.5074, 'lng' => -0.1278]))->assertUnprocessable();
        $this->getJson(route('api.heat.inspect'))->assertUnprocessable();
    }

    public function test_heatmap_renders_command_center_in_en_and_bn_and_respects_vendor_firewall(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->syncRoles(['user']);

        $this->actingAs($user)->get(route('heatmap.index'))
            ->assertOk()
            ->assertSee('Dhaka Night-Safety Command Center')
            ->assertSee('Solo Night Mode')
            ->assertSee('Dhaka Areas')
            ->assertSee('Zone Audit')
            ->assertSee('Live Feed');

        $this->actingAs($user)->withSession(['locale' => 'bn'])
            ->get(route('heatmap.index'))
            ->assertOk()
            ->assertSee('ঢাকা রাতের নিরাপত্তা কমান্ড সেন্টার')
            ->assertSee('সোলো নাইট মোড')
            ->assertSee('ঢাকার এলাকাসমূহ');

        // /reports/create pre-fills coordinates from query params for regular users
        $this->actingAs($user)->get(route('reports.create', ['lat' => '23.7461', 'lng' => '90.3742']))
            ->assertOk()
            ->assertSee('value="23.7461"', false)
            ->assertSee('value="90.3742"', false);

        // Approved vendor remains blocked from consumer /reports/create and /route
        $vendor = User::factory()->create(['email_verified_at' => now()]);
        $vendor->syncRoles(['vendor']);
        VendorProfile::create([
            'user_id' => $vendor->id,
            'stall_name' => 'Vendor Test Cart',
            'vendor_type' => 'night_grill',
            'phone' => '+8801711112299',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
        ]);

        $this->actingAs($vendor)->get(route('reports.create'))->assertRedirect(route('vendor.dashboard'));
        $this->actingAs($vendor)->get(route('route.index'))->assertRedirect(route('vendor.dashboard'));
    }
}
