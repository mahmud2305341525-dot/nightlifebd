<?php

namespace Tests\Feature;

use App\Models\NewsIncident;
use App\Models\SafeHaven;
use App\Models\Venue;
use App\Services\LiveEnvironmentService;
use App\Services\LiveNewsIncidentService;
use App\Services\RouteService;
use App\Support\PublicCatalogCache;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveDataIntegrationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_open_meteo_weather_and_aqi_are_parsed_cached_and_displayed_with_graceful_fallback(): void
    {
        config(['nightlife.live_environment_enabled' => true]);
        Cache::flush();

        Http::fake([
            'https://api.open-meteo.com/v1/forecast*' => Http::response([
                'current' => [
                    'temperature_2m' => 27.4,
                    'apparent_temperature' => 30.1,
                    'precipitation_probability' => 80,
                    'rain' => 3.5,
                    'weather_code' => 63,
                    'visibility' => 4500,
                    'wind_speed_10m' => 14.2,
                ],
                'hourly' => [
                    'precipitation_probability' => [70, 80, 75, 60, 40, 20],
                    'rain' => [2.0, 3.5, 1.5, 0.5, 0.0, 0.0],
                    'weather_code' => [61, 63, 61, 3, 2, 1],
                    'visibility' => [4500, 4000, 5000, 7000, 8000, 9000],
                ],
            ], 200),
            'https://air-quality-api.open-meteo.com/v1/air-quality*' => Http::response([
                'current' => [
                    'us_aqi' => 172,
                    'pm2_5' => 92.4,
                    'pm10' => 140.0,
                ],
            ], 200),
        ]);

        $svc = app(LiveEnvironmentService::class);
        $first = $svc->dhakaSnapshot();

        $this->assertTrue($first['available']);
        $this->assertSame(27.4, $first['weather']['temperature_c']);
        $this->assertSame(172, $first['air_quality']['us_aqi']);
        $this->assertSame('rain', $first['advisory']['level']);
        $this->assertSame('Heavy Rain Risk', $first['advisory']['label']);
        $this->assertTrue($first['advisory']['indoor_recommended']);

        // Second call must hit cache (exact 2 HTTP requests total, not 4)
        $second = $svc->dhakaSnapshot();
        $this->assertSame($first['fetched_at'], $second['fetched_at']);
        Http::assertSentCount(2);

        // Dashboard renders the live weather + AQI card
        $user = $this->userWithRole('user');
        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Dhaka Tonight')
            ->assertSee('Heavy Rain Risk')
            ->assertSee('172');

        // Night planner warns on rooftop stops during rain/AQI advisory
        $this->makeVenue(['name' => 'Skyline Rooftop', 'category' => 'rooftop', 'area' => 'Banani', 'vibe_tags' => 'rooftop,view']);
        $this->post(route('planner.generate'), [
            'text' => 'rooftop in Banani',
            'area' => 'Banani',
            'hour' => 20,
        ])->assertOk()
            ->assertSee('Heavy Rain Risk');
    }

    public function test_open_meteo_degrades_gracefully_when_upstream_fails(): void
    {
        config(['nightlife.live_environment_enabled' => true]);
        Cache::flush();

        Http::fake([
            'https://api.open-meteo.com/*' => Http::response([], 503),
            'https://air-quality-api.open-meteo.com/*' => Http::response([], 503),
        ]);

        $offline = app(LiveEnvironmentService::class)->dhakaSnapshot();
        $this->assertFalse($offline['available']);
        $this->assertSame('unavailable', $offline['advisory']['level']);
    }

    public function test_news_rss_fetching_deduplicates_filters_noise_resolves_bilingual_dhaka_areas_and_renders(): void
    {
        $recentDate = now()->subHours(2)->toRssString();
        $staleDate = now()->subDays(10)->toRssString();

        $rssXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Dhaka Safety News</title>
    <item>
      <title>Mugging gang arrested near Banani road 11 late night</title>
      <link>https://news.example.com/banani-mugging-1</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Daily Dhaka</source>
      <description>Police detained muggers after late-night snatching near Banani.</description>
    </item>
    <item>
      <title>মিরপুরে সড়ক দুর্ঘটনায় আহত ২ জন</title>
      <link>https://news.example.com/mirpur-accident-bn</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Bangla Daily</source>
      <description>মিরপুর ১০ নম্বর এলাকায় বাসের ধাক্কায় সড়ক দুর্ঘটনা ঘটেছে।</description>
    </item>
    <item>
      <title>Late-night warehouse fire breaks out in Dhaka city</title>
      <link>https://news.example.com/dhaka-fire-generic</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Dhaka Tribune</source>
      <description>Firefighters rushed to douse a warehouse fire in Dhaka.</description>
    </item>
    <item>
      <title>Dhaka lodges protest over army report as India calls unrest internal</title>
      <link>https://news.example.com/diplomatic-noise</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Politics Desk</source>
      <description>Foreign ministry officials held bilateral diplomacy talks.</description>
    </item>
    <item>
      <title>Political aide denied bail by High Court in Dhaka</title>
      <link>https://news.example.com/court-noise</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Court Beat</source>
      <description>Hearing ahead of election in parliament constituency.</description>
    </item>
    <item>
      <title>Fire kills 5 staff at Russian nuclear research center - Dhaka Tribune</title>
      <link>https://news.example.com/russian-publisher-false-positive</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Dhaka Tribune</source>
      <description>Fire kills 5 staff at Russian nuclear research center   Dhaka Tribune</description>
    </item>
    <item>
      <title>China tunnel fire kills 26, world's deadliest in years - Dhaka Tribune</title>
      <link>https://news.example.com/china-publisher-false-positive</link>
      <pubDate>{$recentDate}</pubDate>
      <source>Dhaka Tribune</source>
      <description>China tunnel fire kills 26 Dhaka Tribune</description>
    </item>
    <item>
      <title>Old news article outside 7 day retention window</title>
      <link>https://news.example.com/old-article</link>
      <pubDate>{$staleDate}</pubDate>
      <source>Daily Dhaka</source>
      <description>Mugging in Gulshan last month.</description>
    </item>
  </channel>
</rss>
XML;

        config([
            'nightlife.news_rss_feeds' => ['https://news.google.com/rss/search?q=Dhaka'],
        ]);

        Http::fake([
            'https://news.google.com/*' => Http::response($rssXml, 200, ['Content-Type' => 'application/xml']),
        ]);

        $this->artisan('incidents:fetch-news --limit=10')->assertSuccessful();

        $this->assertSame(3, NewsIncident::count());

        $banani = NewsIncident::where('source_url', 'https://news.example.com/banani-mugging-1')->firstOrFail();
        $this->assertSame('mugging', $banani->category);
        $this->assertSame('Banani', $banani->area_name);
        $this->assertEqualsWithDelta(23.7937, (float) $banani->lat, 0.001);

        $mirpurBn = NewsIncident::where('source_url', 'https://news.example.com/mirpur-accident-bn')->firstOrFail();
        $this->assertSame('road_accident', $mirpurBn->category);
        $this->assertSame('Mirpur', $mirpurBn->area_name);
        $this->assertEqualsWithDelta(23.8223, (float) $mirpurBn->lat, 0.001);

        $genericDhaka = NewsIncident::where('source_url', 'https://news.example.com/dhaka-fire-generic')->firstOrFail();
        $this->assertSame('fire', $genericDhaka->category);
        $this->assertSame('Dhaka', $genericDhaka->area_name);
        $this->assertNull($genericDhaka->lat);
        $this->assertNull($genericDhaka->lng);

        // Diplomatic, court, and publisher-suffix international noise must never be saved
        $this->assertDatabaseMissing('news_incidents', ['source_url' => 'https://news.example.com/diplomatic-noise']);
        $this->assertDatabaseMissing('news_incidents', ['source_url' => 'https://news.example.com/court-noise']);
        $this->assertDatabaseMissing('news_incidents', ['source_url' => 'https://news.example.com/russian-publisher-false-positive']);
        $this->assertDatabaseMissing('news_incidents', ['source_url' => 'https://news.example.com/china-publisher-false-positive']);

        // Re-running must deduplicate saved URLs and skip old/irrelevant items
        $stats = app(LiveNewsIncidentService::class)->fetchAndStore(10);
        $this->assertSame(0, $stats['saved']);
        $this->assertSame(3, $stats['skipped_duplicate']);
        $this->assertSame(1, $stats['skipped_old']);
        $this->assertSame(4, $stats['skipped_irrelevant']);

        // Dashboard shows all 3 advisories including generic Dhaka fire
        $user = $this->userWithRole('user');
        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Mugging gang arrested near Banani road 11 late night')
            ->assertSee('Late-night warehouse fire breaks out in Dhaka city');

        // Heatmap API exposes only geolocated advisories (Banani + Mirpur = 2) separately from community incidents
        $heatRes = $this->getJson(route('api.heat'))->assertOk();
        $heatRes->assertJsonCount(2, 'news_advisories');
        $heatRes->assertJsonFragment(['area_name' => 'Banani', 'category' => 'mugging']);
        $heatRes->assertJsonFragment(['area_name' => 'Mirpur', 'category' => 'road_accident']);
        $heatRes->assertJsonCount(0, 'incidents');

        // Heatmap UI includes toggle
        $this->get(route('heatmap.index'))
            ->assertOk()
            ->assertSee('Live News Advisories');
    }

    public function test_osm_venue_metadata_transit_import_and_google_places_enricher_and_price_filter(): void
    {
        // 1) Overpass OSM venue & transit import
        Http::fake([
            'https://overpass-api.de/api/interpreter' => Http::sequence()
                ->push([
                    'elements' => [
                        [
                            'type' => 'node',
                            'id' => 91001,
                            'lat' => 23.7945,
                            'lon' => 90.4055,
                            'tags' => [
                                'name' => 'Banani Espresso Bar',
                                'amenity' => 'cafe',
                                'addr:suburb' => 'Banani',
                                'opening_hours' => '09:00-23:00',
                                'phone' => '+8801711000000',
                                'website' => 'https://espresso.example.com',
                                'cuisine' => 'coffee;bakery',
                                'price_range' => '৳৳৳',
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'elements' => [
                        [
                            'type' => 'node',
                            'id' => 92001,
                            'lat' => 23.7510,
                            'lon' => 90.3930,
                            'tags' => [
                                'name:en' => 'Karwan Bazar Metro Station',
                                'railway' => 'station',
                                'station' => 'subway',
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $this->artisan('venues:import --transit')->assertSuccessful();

        $venue = Venue::where('source_id', 'node/91001')->firstOrFail();
        $this->assertSame(3, $venue->price_tier);
        $this->assertSame('09:00-23:00', $venue->opening_hours);
        $this->assertSame('coffee, bakery', $venue->cuisine);
        $this->assertSame('+8801711000000', $venue->phone);
        $this->assertSame('https://espresso.example.com', $venue->website);

        $this->assertDatabaseHas('safe_havens', [
            'type' => 'transit_hub',
            'name' => 'Karwan Bazar Metro Station',
            'source' => 'osm_transit',
        ]);

        // 2) Google Places enricher skips cleanly without API key
        config(['services.google_places.key' => null]);
        $this->artisan('venues:enrich-places')->expectsOutputToContain('GOOGLE_PLACES_API_KEY is not configured')->assertSuccessful();

        // 3) Google Places enricher updates unsynced venues first and respects --limit when key is configured
        config(['services.google_places.key' => 'fake-google-places-key', 'nightlife.google_places_daily_limit' => 10]);
        $luxuryVenue = $this->makeVenue([
            'name' => 'Skyline Dining',
            'area' => 'Gulshan',
            'price_tier' => 3,
            'avg_cost_bdt' => 1500,
        ]);

        Http::fake([
            'https://places.googleapis.com/v1/places:searchText' => Http::response([
                'places' => [[
                    'id' => 'ChIJFakePlaceId123',
                    'displayName' => ['text' => 'Skyline Dining'],
                    'priceLevel' => 'PRICE_LEVEL_VERY_EXPENSIVE',
                    'priceRange' => [
                        'startPrice' => ['currencyCode' => 'BDT', 'units' => '1800'],
                        'endPrice' => ['currencyCode' => 'BDT', 'units' => '2600'],
                    ],
                    'rating' => 4.6,
                    'userRatingCount' => 312,
                    'regularOpeningHours' => [
                        'weekdayDescriptions' => ['Monday: 9:00 AM – 11:00 PM', 'Tuesday: 9:00 AM – 11:00 PM'],
                    ],
                ]],
            ], 200),
        ]);

        $this->artisan('venues:enrich-places --limit=1')->assertSuccessful();

        $luxuryVenue->refresh();
        $this->assertSame('ChIJFakePlaceId123', $luxuryVenue->google_place_id);
        $this->assertSame(4, $luxuryVenue->price_tier);
        $this->assertSame(2200, $luxuryVenue->avg_cost_bdt);
        $this->assertEqualsWithDelta(4.6, (float) $luxuryVenue->external_rating, 0.01);
        $this->assertSame(312, $luxuryVenue->external_rating_count);

        // Venues index price=4 and price_tier=4 filter identically & detail page displays enriched fields
        $this->get(route('venues.index', ['price' => 4]))
            ->assertOk()
            ->assertSee('Skyline Dining')
            ->assertSee('2,200')
            ->assertDontSee('Banani Espresso Bar');

        $this->get(route('venues.index', ['price_tier' => 4]))
            ->assertOk()
            ->assertSee('Skyline Dining')
            ->assertSee('2,200')
            ->assertDontSee('Banani Espresso Bar');

        $this->get(route('venues.show', $venue))
            ->assertOk()
            ->assertSee('coffee, bakery')
            ->assertSee('09:00-23:00');

        $this->get(route('venues.show', $luxuryVenue))
            ->assertOk()
            ->assertSee('4.6');
    }

    public function test_tomtom_traffic_adjusts_eta_when_configured_and_falls_back_when_empty_and_admin_sync_works(): void
    {
        Cache::flush();

        // Mock OSRM baseline route
        $fakeOsrmPayload = [
            'code' => 'Ok',
            'routes' => [[
                'distance' => 5000.0,
                'duration' => 600.0,
                'geometry' => [
                    'coordinates' => [
                        [90.3900, 23.7500],
                        [90.4000, 23.7700],
                        [90.4100, 23.7900],
                    ],
                ],
            ]],
        ];

        // Case A: Without TOMTOM_API_KEY -> keeps baseline OSRM duration
        config(['services.tomtom.key' => null, 'nightlife.live_traffic_enabled' => true]);
        Http::fake([
            'https://router.project-osrm.org/*' => Http::response($fakeOsrmPayload, 200),
        ]);

        $baseline = app(RouteService::class)->compute(23.7500, 90.3900, 23.7900, 90.4100, 'night', 'driving');
        $this->assertFalse($baseline['traffic']['adjusted']);
        $this->assertSame(600, $baseline['routes'][0]['duration_s']);

        // Case B: With TOMTOM_API_KEY -> congestion doubles ETA and attaches warning
        Cache::flush();
        config(['services.tomtom.key' => 'fake-tomtom-key', 'nightlife.live_traffic_enabled' => true]);
        Http::fake([
            'https://router.project-osrm.org/*' => Http::response($fakeOsrmPayload, 200),
            'https://api.tomtom.com/traffic/services/4/flowSegmentData/*' => Http::response([
                'flowSegmentData' => [
                    'currentSpeed' => 15,
                    'freeFlowSpeed' => 45,
                ],
            ], 200),
            'https://api.tomtom.com/traffic/services/5/incidentDetails*' => Http::response([
                'incidents' => [[
                    'geometry' => ['type' => 'Point', 'coordinates' => [90.4000, 23.7700]],
                    'properties' => [
                        'id' => 'TT-1',
                        'iconCategory' => 6,
                        'delay' => 300,
                        'events' => [['description' => 'Heavy congestion near Banani']],
                    ],
                ]],
            ], 200),
        ]);

        $liveTraffic = app(RouteService::class)->compute(23.7500, 90.3900, 23.7900, 90.4100, 'night', 'driving');
        $this->assertTrue($liveTraffic['traffic']['adjusted']);
        $this->assertGreaterThan(600, $liveTraffic['routes'][0]['duration_s']);
        $this->assertStringContainsString('Heavy congestion near Banani', implode(' ', $liveTraffic['traffic']['warnings']));

        // Admin Live Data Integrations panel & manual sync RBAC
        $regularUser = $this->userWithRole('user');
        $this->actingAs($regularUser)
            ->post(route('admin.live-data.sync'), ['target' => 'news'])
            ->assertForbidden();

        $admin = $this->userWithRole('super_admin');
        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Live Data Integrations')
            ->assertSee('Open-Meteo Weather & AQI');
    }

    public function test_heigit_ors_tomtom_calculate_route_and_tile_proxy(): void
    {
        Cache::flush();
        config(['services.ors.key' => 'fake-ors-key', 'services.tomtom.key' => 'fake-tomtom-key', 'nightlife.live_traffic_enabled' => true]);

        Http::fake([
            'https://api.heigit.org/openrouteservice/v2/directions/*' => Http::response([
                'features' => [[
                    'geometry' => [
                        'coordinates' => [
                            [90.4078, 23.7925],
                            [90.3910, 23.7700],
                            [90.3742, 23.7461],
                        ],
                    ],
                    'properties' => [
                        'summary' => [
                            'distance' => 9681.0,
                            'duration' => 658.0,
                        ],
                    ],
                ]],
            ], 200),
            'https://api.tomtom.com/routing/1/calculateRoute/*' => Http::response([
                'routes' => [[
                    'summary' => [
                        'travelTimeInSeconds' => 900,
                        'noTrafficTravelTimeInSeconds' => 600,
                        'trafficDelayInSeconds' => 300,
                    ],
                ]],
            ], 200),
            'https://api.tomtom.com/traffic/services/5/incidentDetails*' => Http::response(['incidents' => []], 200),
            'https://api.tomtom.com/traffic/map/4/tile/flow/relative0/*' => Http::response('PNG_BYTES', 200, ['Content-Type' => 'image/png']),
        ]);

        $orsResult = app(RouteService::class)->compute(23.7925, 90.4078, 23.7461, 90.3742, 'night', 'driving');
        $this->assertStringContainsString('OpenRouteService (driving)', $orsResult['source']);
        $this->assertTrue($orsResult['traffic']['adjusted']);
        $this->assertGreaterThanOrEqual(900, $orsResult['routes'][0]['duration_s']);
        $this->assertStringContainsString('Live traffic delay', implode(' ', $orsResult['traffic']['warnings']));

        $this->get('/api/traffic/tiles/13/6152/3585.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_route_planner_caps_dropdown_at_100_venues_and_renders_geocode_search(): void
    {
        PublicCatalogCache::forgetVenues();

        for ($i = 1; $i <= 105; $i++) {
            Venue::create([
                'name' => sprintf('Dhaka Venue %03d', $i),
                'category' => 'cafe',
                'area' => 'Banani',
                'lat' => 23.7900 + ($i * 0.0001),
                'lng' => 90.4000 + ($i * 0.0001),
                'price_tier' => 2,
                'status' => 'approved',
                'is_restricted' => false,
                'verification_level' => 'verified',
            ]);
        }

        $res = $this->get(route('route.index'))
            ->assertOk()
            ->assertSee('id="b-search"', false)
            ->assertSee('id="b-venue"', false);

        $html = $res->getContent();
        $this->assertSame(1, preg_match('/<select id="b-venue"[^>]*>(.*?)<\/select>/s', $html, $matches));
        $optionCount = preg_match_all('/<option value="[^"]+">/', $matches[1]);
        $this->assertSame(100, $optionCount);
    }

    public function test_tomtom_map_tile_proxy_serves_views_caches_and_never_leaks_key(): void
    {
        Cache::flush();
        config(['services.tomtom.key' => 'secret-tomtom-test-key']);

        Http::fake([
            'https://api.tomtom.com/map/1/tile/basic/main/13/6152/3585.png*' => Http::response('STREET_512_PNG', 200, ['Content-Type' => 'image/png']),
            'https://api.tomtom.com/map/1/tile/basic/night/13/6152/3585.png*' => Http::response('NIGHT_PNG', 200, ['Content-Type' => 'image/png']),
            'https://api.tomtom.com/map/1/tile/hybrid/main/13/6152/3585.png*' => Http::response('HYBRID_PNG', 200, ['Content-Type' => 'image/png']),
        ]);

        $street = $this->get('/api/map-tiles/basic/main/13/6152/3585.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeaderMissing('Set-Cookie');
        $this->assertSame('STREET_512_PNG', $street->getContent());

        // Cached hit should not issue a second upstream HTTP request.
        $this->get('/api/map-tiles/basic/main/13/6152/3585.png')
            ->assertOk()
            ->assertContent('STREET_512_PNG');

        $this->get('/api/map-tiles/basic/night/13/6152/3585.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertContent('NIGHT_PNG');

        $this->get('/api/map-tiles/hybrid/main/13/6152/3585.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertContent('HYBRID_PNG');

        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/tile/basic/main/13/6152/3585.png')
            && str_contains($request->url(), 'tileSize=512')
            && str_contains($request->url(), 'key=secret-tomtom-test-key'));

        $this->get('/api/map-tiles/invalid/main/13/6152/3585.png')->assertNotFound();
        $this->get('/api/map-tiles/basic/day/13/6152/3585.png')->assertNotFound();
        $this->get('/api/map-tiles/basic/night/25/6152/3585.png')->assertNotFound();

        $routeRes = $this->get(route('route.index'))
            ->assertOk()
            ->assertSee('<meta name="nl-map-tiles" content="1">', false);
        $this->assertStringNotContainsString('secret-tomtom-test-key', $routeRes->getContent());

        config(['services.tomtom.key' => '']);
        $this->get('/api/map-tiles/basic/night/13/6152/3585.png')->assertNotFound();
        $this->get(route('route.index'))
            ->assertOk()
            ->assertSee('<meta name="nl-map-tiles" content="0">', false);
    }

    public function test_route_compute_includes_corridor_havens_and_turn_by_turn_steps(): void
    {
        Cache::flush();
        config(['services.ors.key' => 'fake-ors-steps-key', 'services.tomtom.key' => '']);

        SafeHaven::create([
            'type' => 'police',
            'name' => 'Banani Police Corridor Station',
            'lat' => 23.7926,
            'lng' => 90.4079,
            'phone' => '999',
        ]);
        SafeHaven::create([
            'type' => 'hospital',
            'name' => 'Far Away Hospital',
            'lat' => 23.8600,
            'lng' => 90.4900,
            'phone' => '10666',
        ]);

        Http::fake([
            'https://api.heigit.org/openrouteservice/v2/directions/*' => Http::response([
                'features' => [[
                    'geometry' => [
                        'coordinates' => [
                            [90.4078, 23.7925],
                            [90.3910, 23.7700],
                            [90.3742, 23.7461],
                        ],
                    ],
                    'properties' => [
                        'summary' => ['distance' => 6200.0, 'duration' => 540.0],
                        'segments' => [[
                            'steps' => [
                                [
                                    'instruction' => 'Head south on Kemal Ataturk Ave',
                                    'distance' => 1250.4,
                                    'duration' => 140.0,
                                    'way_points' => [0, 1],
                                ],
                                [
                                    'instruction' => 'Turn right onto Satmasjid Rd',
                                    'distance' => 4949.6,
                                    'duration' => 400.0,
                                    'way_points' => [1, 2],
                                ],
                            ],
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $res = $this->postJson(route('route.compute'), [
            'from_lat' => 23.7925,
            'from_lng' => 90.4078,
            'to_lat' => 23.7461,
            'to_lng' => 90.3742,
            'bucket' => 'night',
            'mode' => 'driving',
        ])->assertOk();

        $res->assertJsonFragment(['name' => 'Banani Police Corridor Station', 'type' => 'police', 'address' => '999'])
            ->assertJsonMissing(['name' => 'Far Away Hospital'])
            ->assertJsonFragment(['instruction' => 'Head south on Kemal Ataturk Ave', 'distance_m' => 1250, 'lat' => 23.7925, 'lng' => 90.4078]);
    }
}
