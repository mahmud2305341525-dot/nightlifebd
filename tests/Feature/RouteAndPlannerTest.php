<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Services\AiTaskService;
use App\Services\GeminiService;
use App\Services\LiveEnvironmentService;
use App\Services\LocalAnalyzer;
use App\Services\NightPlannerService;
use App\Services\SafetyScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RouteAndPlannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_route_endpoint_prefers_the_route_that_avoids_a_verified_incident(): void
    {
        $u = $this->userWithRole('user', ['trust_score' => 0.9]);
        // incident sits on the "direct" road only
        Report::create(['user_id' => $u->id, 'body' => 'phone snatched', 'lat' => 23.7801, 'lng' => 90.405, 'incident_time' => now()->subDay()->setTime(23, 0),
            'status' => 'verified', 'category' => 'theft', 'severity' => 4]);

        Http::fake(['router.project-osrm.org/*' => Http::response(['routes' => [
            ['distance' => 1000, 'duration' => 120, 'geometry' => ['coordinates' => [[90.40, 23.78], [90.405, 23.78], [90.41, 23.78]]]],
            ['distance' => 1150, 'duration' => 150, 'geometry' => ['coordinates' => [[90.40, 23.78], [90.405, 23.786], [90.41, 23.78]]]],
        ]])]);

        $res = $this->postJson('/route/compute', ['from_lat' => 23.78, 'from_lng' => 90.40, 'to_lat' => 23.78, 'to_lng' => 90.41, 'bucket' => 'night'])->assertOk();
        $this->assertSame(0, $res->json('fastest'));
        $this->assertSame(1, $res->json('safest'));
        $this->assertSame(1, $res->json('routes.0.incidents'));
        $this->assertSame(0, $res->json('routes.1.incidents'));
    }

    public function test_route_endpoint_degrades_gracefully_when_routing_is_down(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        $this->postJson('/route/compute', ['from_lat' => 23.78, 'from_lng' => 90.40, 'to_lat' => 23.79, 'to_lng' => 90.41])
            ->assertStatus(503)->assertJsonStructure(['error']);
    }

    public function test_planner_understands_bangla_request(): void
    {
        $f = app(NightPlannerService::class)->extractFilters(['text' => '৩ জন, ৩০০০ টাকা, শান্ত জায়গা, ধানমন্ডি']);
        $this->assertSame(3, $f['group']);
        $this->assertSame(3000, $f['budget']);
        $this->assertSame('Dhanmondi', $f['area']);
        $this->assertContains('quiet', $f['vibes']);
    }

    public function test_planner_and_discovery_browser_requests_stay_on_the_deployed_origin(): void
    {
        config(['app.url' => 'https://stale-host.example']);

        $this->get('/planner')
            ->assertOk()
            ->assertSee('action="/planner"', false);

        $this->get('/near-me')
            ->assertOk()
            ->assertSee('fetch(`/api/nearest?', false)
            ->assertSee('fetch(`/api/nearest-vendors?', false)
            ->assertSee('href = `/route?', false);

        $this->get('/heatmap')
            ->assertOk()
            ->assertSee('fetch(`/api/heat?', false)
            ->assertSee('fetch(`/api/heat/inspect?', false);
    }

    public function test_planner_respects_budget_and_excludes_caution_venues(): void
    {
        $ok = $this->makeVenue(['name' => 'Quiet Cafe', 'area' => 'Dhanmondi', 'price_tier' => 1, 'vibe_tags' => 'quiet,coffee']);
        $bad = $this->makeVenue(['name' => 'Risky Spot', 'area' => 'Dhanmondi', 'price_tier' => 1, 'has_cctv' => false, 'has_guard' => false, 'lighting' => 1]);
        $u = $this->userWithRole('user', ['trust_score' => 0.9]);
        foreach (range(1, 4) as $_) {
            Report::create(['user_id' => $u->id, 'venue_id' => $bad->id, 'body' => 'harassment', 'incident_time' => now()->subDay()->setTime(21, 30),
                'status' => 'verified', 'category' => 'harassment', 'severity' => 4]);
        }
        $svc = app(SafetyScoreService::class);
        $svc->recalcVenue($ok);
        $svc->recalcVenue($bad);

        $res = $this->post('/planner', ['text' => 'quiet place', 'budget' => 1000, 'group' => 2, 'area' => 'Dhanmondi', 'hour' => 21])->assertOk();
        $res->assertSee('Quiet Cafe');
        $res->assertDontSee('Risky Spot');
    }

    public function test_planner_shows_no_plan_when_the_budget_cannot_cover_any_venue(): void
    {
        $this->makeVenue(['name' => 'Budget Cafe', 'price_tier' => 1]);

        $this->post('/planner', ['budget' => 100, 'group' => 2, 'hour' => 21])
            ->assertOk()
            ->assertSee('too low for any combination')
            ->assertDontSee('Budget Cafe');
    }

    public function test_planner_falls_back_when_ai_repeats_a_venue(): void
    {
        $first = $this->makeVenue(['name' => 'First Cafe', 'area' => 'Dhanmondi']);
        $this->makeVenue(['name' => 'Second Cafe', 'area' => 'Dhanmondi']);

        $duplicatePlan = [
            'title' => 'Repeated stop',
            'stops' => [
                ['venue_id' => $first->id, 'reason' => 'First visit.'],
                ['venue_id' => $first->id, 'reason' => 'Repeated visit.'],
            ],
            'tip' => 'Stay safe.',
        ];
        $gemini = \Mockery::mock(GeminiService::class);
        $gemini->shouldReceive('enabled')->twice()->andReturn(true);
        $ai = \Mockery::mock(AiTaskService::class);
        $ai->shouldReceive('json')->times(3)->andReturn(null, $duplicatePlan, $duplicatePlan);

        $planner = new NightPlannerService(
            $gemini,
            app(LocalAnalyzer::class),
            app(LiveEnvironmentService::class),
            $ai,
        );
        $result = $planner->plan(['text' => 'quiet place', 'area' => 'Dhanmondi', 'budget' => 5000], true);
        $venueIds = collect($result['plan']['stops'])->pluck('venue.id');

        $this->assertSame('rules', $result['source']);
        $this->assertCount(2, $venueIds->unique());
    }
}
