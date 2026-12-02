<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeReportJob;
use App\Models\DarkSpot;
use App\Models\EmergencyContact;
use App\Models\Event;
use App\Models\EventTicketTier;
use App\Models\Report;
use App\Models\SafeHaven;
use App\Models\SafetyTimer;
use App\Models\Trip;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueScore;
use App\Services\AlertService;
use App\Services\IncidentEvaluationService;
use App\Services\ReportAnalyzer;
use App\Support\PublicCatalogCache;
use App\Support\TimeBucket;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class Phase4PerformanceAndArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_loads_without_lazy_loading_violation_when_events_have_venues_and_scores(): void
    {
        $user = $this->userWithRole('user');
        $venueSafe = $this->makeVenue(['name' => 'Safe Venue', 'safety_score' => 85, 'badge' => 'safe']);
        $venueCaution = $this->makeVenue(['name' => 'Caution Venue', 'safety_score' => 30, 'badge' => 'caution']);
        $bucket = TimeBucket::current();

        VenueScore::create([
            'venue_id' => $venueSafe->id,
            'bucket' => $bucket,
            'score' => 85,
            'badge' => 'safe',
            'explanation' => 'High lighting',
            'report_count' => 2,
        ]);
        VenueScore::create([
            'venue_id' => $venueCaution->id,
            'bucket' => $bucket,
            'score' => 30,
            'badge' => 'caution',
            'explanation' => 'Caution score',
            'report_count' => 4,
        ]);

        $event = Event::create([
            'venue_id' => $venueSafe->id,
            'organizer_id' => $user->id,
            'title' => 'Concert With Venue',
            'category' => 'concert',
            'description' => 'Testing eager-loaded venue scores',
            'area' => 'Banani',
            'address' => 'Road 11',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(3),
            'status' => 'published',
        ]);
        EventTicketTier::create(['event_id' => $event->id, 'name' => 'GA', 'price' => 0, 'capacity' => 50]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->actingAs($user)->get(route('dashboard'));
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $res->assertOk();
        $res->assertSee('Concert With Venue');
        $res->assertSee('Caution Venue');
        $this->assertLessThanOrEqual(15, $queryCount);
    }

    public function test_venue_badge_filtering_and_moderation_lists_are_paginated_in_database(): void
    {
        $admin = $this->userWithRole('safety_admin');
        $partner = $this->userWithRole('venue_partner');
        $bucket = TimeBucket::current();

        for ($i = 1; $i <= 16; $i++) {
            $v = $this->makeVenue([
                'owner_id' => $partner->id,
                'name' => sprintf('Venue %02d', $i),
                'status' => 'approved',
                'safety_score' => 85,
                'badge' => 'safe',
            ]);
            VenueScore::create([
                'venue_id' => $v->id,
                'bucket' => $bucket,
                'score' => 85,
                'badge' => 'safe',
                'explanation' => 'Good lighting',
                'report_count' => 1,
            ]);
        }

        $res = $this->get(route('venues.index', ['badge' => 'safe']))->assertOk();
        $venues = $res->viewData('venues');
        $this->assertInstanceOf(LengthAwarePaginator::class, $venues);
        $this->assertCount(12, $venues->items());

        // Moderation & partner lists are also paginated cleanly
        $modRes = $this->actingAs($admin)->get(route('admin.venues', ['status' => 'approved']))->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $modRes->viewData('venues'));

        $partnerRes = $this->actingAs($partner)->get(route('partner.venues.index'))->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $partnerRes->viewData('venues'));
    }

    public function test_public_catalog_and_heatmap_caches_populate_and_invalidate_on_mutations(): void
    {
        Cache::flush();

        $venue1 = $this->makeVenue(['name' => 'Banani Cafe', 'area' => 'Banani', 'status' => 'approved']);
        $areas1 = PublicCatalogCache::venueAreas();
        $this->assertTrue($areas1->contains('Banani'));
        $this->assertTrue(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));

        // Creating a new approved venue invalidates venueAreas automatically
        $this->makeVenue(['name' => 'Gulshan Bistro', 'area' => 'Gulshan', 'status' => 'approved']);
        $this->assertFalse(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));
        $areas2 = PublicCatalogCache::venueAreas();
        $this->assertTrue($areas2->contains('Gulshan'));

        // Heatmap feed caches publicly and invalidates when a verified report is created
        $user = User::factory()->create();
        $feed1 = $this->getJson(route('api.feed'));
        $feed1->assertOk();
        $this->assertStringContainsString('public', (string) $feed1->headers->get('Cache-Control'));
        $this->assertCount(0, $feed1->json());

        Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue1->id,
            'kind' => 'incident',
            'body' => 'Verified recent street harassment warning.',
            'category' => 'harassment',
            'severity' => 4,
            'status' => 'verified',
            'incident_time' => now()->subMinutes(15),
        ]);

        $feed2 = $this->getJson(route('api.feed'))->assertOk();
        $this->assertCount(1, $feed2->json());
    }

    public function test_emergency_data_cache_isolation_and_safe_haven_cache_invalidation(): void
    {
        $userA = $this->userWithRole('user');
        $userB = $this->userWithRole('user');
        EmergencyContact::create(['user_id' => $userA->id, 'name' => 'Alice Contact', 'phone' => '01711111111']);
        EmergencyContact::create(['user_id' => $userB->id, 'name' => 'Bob Contact', 'phone' => '01822222222']);

        SafeHaven::create(['type' => 'police', 'name' => 'Banani Thana', 'lat' => 23.79, 'lng' => 90.40]);

        $resA = $this->actingAs($userA)->getJson(route('api.emergency'))->assertOk();
        $this->assertStringContainsString('no-store', (string) $resA->headers->get('Cache-Control'));
        $this->assertSame('Alice Contact', $resA->json('contacts.0.name'));
        $this->assertCount(1, $resA->json('havens'));

        $resB = $this->actingAs($userB)->getJson(route('api.emergency'))->assertOk();
        $this->assertSame('Bob Contact', $resB->json('contacts.0.name'));

        // New haven invalidates public SafeHaven catalog cache
        SafeHaven::create(['type' => 'hospital', 'name' => 'Gulshan Clinic', 'lat' => 23.80, 'lng' => 90.41]);
        $resA2 = $this->actingAs($userA)->getJson(route('api.emergency'))->assertOk();
        $this->assertCount(2, $resA2->json('havens'));
    }

    public function test_analyze_report_job_implements_uniqueness_retries_timeout_and_safe_failure_state(): void
    {
        $job = new AnalyzeReportJob(42);
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('analyze-report-42', $job->uniqueId());
        $this->assertSame(3, $job->tries);
        $this->assertSame(60, $job->timeout);
        $this->assertSame([10, 30], $job->backoff());

        $user = User::factory()->create();
        $report = Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'body' => 'Report to test safe job failure marking',
            'incident_time' => now(),
            'status' => 'pending',
            'needs_review' => false,
        ]);

        (new AnalyzeReportJob($report->id))->failed(new RuntimeException('Simulated failure'));
        $report->refresh();
        $this->assertTrue((bool) $report->needs_review);
        $this->assertSame('failed', $report->analysis_source);
    }

    public function test_health_endpoints_separate_liveness_readiness_and_authorized_diagnostics(): void
    {
        Http::fake(); // Must never be invoked by public /health or /health/live

        // 1. Liveness endpoint executes zero database queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $live = $this->getJson(route('health.live'))->assertOk();
        $liveQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $live->assertJson(['status' => 'ok']);
        $this->assertCount(0, $liveQueries);

        // 2. Public readiness does not call upstream HTTP providers or expose topology fields
        $ready = $this->getJson(route('health'))->assertOk();
        $ready->assertJson([
            'status' => 'ok',
            'checks' => [
                'database' => 'ok',
                'cache' => 'ok',
                'storage' => 'ok',
            ],
        ]);
        $ready->assertJsonMissingPath('checks.queue_pending');
        $ready->assertJsonMissingPath('checks.gemini');
        $ready->assertJsonMissingPath('checks.telegram');
        Http::assertNothingSent();

        // 3. Detailed diagnostics requires staff authorization
        $regularUser = $this->userWithRole('user');
        $staff = $this->userWithRole('safety_admin');

        $this->getJson(route('admin.health.details'))->assertStatus(401);
        $this->actingAs($regularUser)->getJson(route('admin.health.details'))->assertForbidden();

        $diag = $this->actingAs($staff)->getJson(route('admin.health.details'))->assertOk();
        $diag->assertJsonStructure([
            'status',
            'timestamp',
            'checks' => ['database', 'cache', 'storage', 'scheduler', 'queue', 'gemini', 'routing', 'telegram', 'mail', 'sms'],
        ]);
    }

    public function test_admin_and_partner_dashboards_remain_bounded_and_accurate(): void
    {
        $admin = $this->userWithRole('super_admin');
        $partner = $this->userWithRole('venue_partner');
        $venue = $this->makeVenue(['owner_id' => $partner->id, 'status' => 'approved', 'safety_score' => 75]);

        Report::create([
            'user_id' => $admin->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Verified test incident for admin analytics.',
            'category' => 'theft',
            'ai_category' => 'theft',
            'severity' => 3,
            'ai_severity' => 3,
            'status' => 'verified',
            'verified_at' => now(),
            'incident_time' => now()->subHour(),
            'analysis_source' => 'keyword',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
        $adminQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(25, $adminQueries);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($partner)->get(route('partner.dashboard'))->assertOk();
        $partnerQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(16, $partnerQueries);
    }

    public function test_cache_invalidation_handles_events_dark_spots_transactions_and_live_ticket_availability(): void
    {
        Cache::flush();
        $organizer = $this->userWithRole('event_organizer');
        $customer = $this->userWithRole('user');
        $venue = $this->makeVenue(['name' => 'Cache Tx Venue', 'area' => 'Banani', 'status' => 'approved']);

        // Prime venueAreas cache
        $this->assertTrue(PublicCatalogCache::venueAreas()->contains('Banani'));
        $this->assertTrue(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));

        // Failed DB transaction must NOT prematurely clear cached public catalog
        try {
            DB::transaction(function () {
                Venue::create([
                    'name' => 'Rolled Back Venue',
                    'category' => 'cafe',
                    'area' => 'Mirpur',
                    'lat' => 23.80,
                    'lng' => 90.36,
                    'status' => 'approved',
                ]);
                throw new RuntimeException('Simulated rollback');
            });
        } catch (RuntimeException) {
        }
        $this->assertTrue(Cache::has(PublicCatalogCache::VENUE_AREAS_KEY));

        // Event creation invalidates EVENT_AREAS_KEY
        $event = Event::create([
            'venue_id' => $venue->id,
            'organizer_id' => $organizer->id,
            'title' => 'Banani Live Night',
            'category' => 'concert',
            'description' => 'Testing event cache and live tier capacity.',
            'area' => 'Banani',
            'address' => 'Road 11',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'status' => 'published',
        ]);
        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'GA',
            'price' => 0,
            'capacity' => 5,
            'booked_count' => 0,
        ]);

        $this->assertTrue(PublicCatalogCache::eventAreas()->contains('Banani'));
        $event->update(['area' => 'Uttara']);
        $this->assertFalse(Cache::has(PublicCatalogCache::EVENT_AREAS_KEY));
        $this->assertTrue(PublicCatalogCache::eventAreas()->contains('Uttara'));

        // DarkSpot creation invalidates heatmap cache immediately
        $heatBefore = $this->getJson(route('api.heat'))->assertOk()->json('dark_spots');
        $this->assertCount(0, $heatBefore);
        DarkSpot::create(['user_id' => $customer->id, 'lat' => 23.79, 'lng' => 90.40, 'status' => 'community']);
        $heatAfter = $this->getJson(route('api.heat'))->assertOk()->json('dark_spots');
        $this->assertCount(1, $heatAfter);

        // Live booking availability is never cached stale across page loads
        $this->actingAs($customer)->post(route('events.book', $event), [
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'payment_method' => 'free',
        ])->assertRedirect();

        $this->assertSame(2, $tier->fresh()->booked_count);
        $this->actingAs($customer)->get(route('events.show', $event->slug))
            ->assertOk()
            ->assertSee('3 remaining');
    }

    public function test_safety_timer_and_stale_trip_release_claim_on_total_delivery_failure_and_recover(): void
    {
        $user = $this->userWithRole('user');
        $user->emergencyContacts()->create([
            'name' => 'Mom',
            'phone' => '01712345678',
            'email' => 'mom@example.com',
        ]);

        $timer = SafetyTimer::create(['user_id' => $user->id, 'due_at' => now()->subMinutes(5)]);
        $trip = Trip::create([
            'user_id' => $user->id,
            'token' => str_repeat('r', 40),
            'kind' => 'trip',
            'expires_at' => now()->addHour(),
            'last_ping_at' => now()->subMinutes(20),
        ]);

        $mockAlerts = Mockery::mock(AlertService::class);
        $mockAlerts->shouldReceive('notifyContacts')
            ->once()
            ->andThrow(new RuntimeException('Transient SMTP outage'));
        $mockAlerts->shouldReceive('notifyContacts')
            ->once()
            ->andReturn([
                'contacts_count' => 1,
                'contacts' => 1,
                'email' => 0,
                'telegram' => 0,
                'delivery' => [
                    'telegram' => ['attempted' => 0, 'confirmed' => 0, 'failed' => 0],
                    'email' => ['attempted' => 1, 'confirmed' => 0, 'failed' => 1],
                    'sms' => ['attempted' => 0, 'confirmed' => 0, 'failed' => 0],
                ],
                'summary' => 'Failed: 1',
                'is_simulation' => false,
            ]);
        $mockAlerts->shouldReceive('notifyContacts')
            ->twice()
            ->andReturn([
                'contacts_count' => 1,
                'contacts' => 1,
                'email' => 1,
                'telegram' => 0,
                'delivery' => [
                    'telegram' => ['attempted' => 0, 'confirmed' => 0, 'failed' => 0],
                    'email' => ['attempted' => 1, 'confirmed' => 1, 'failed' => 0],
                    'sms' => ['attempted' => 0, 'confirmed' => 0, 'failed' => 0],
                ],
                'summary' => 'Email: 1 sent',
                'is_simulation' => false,
            ]);
        $this->app->instance(AlertService::class, $mockAlerts);

        // First tick: exception on timer and total delivery failure on trip both release claims cleanly
        Artisan::call('safety:check-timers');
        Artisan::call('trips:check-stale');

        $this->assertNull($timer->fresh()->alerted_at);
        $this->assertNull($trip->fresh()->stale_alerted_at);

        // Recovery tick succeeds once and marks both alerted + audited
        Artisan::call('safety:check-timers');
        Artisan::call('trips:check-stale');

        $this->assertNotNull($timer->fresh()->alerted_at);
        $this->assertNotNull($trip->fresh()->stale_alerted_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'timer.alert', 'user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'trip.stale_alerted', 'user_id' => $user->id]);

        // Third tick is strictly idempotent (zero extra calls)
        Artisan::call('safety:check-timers');
        Artisan::call('trips:check-stale');
    }

    public function test_analyze_report_job_uniqueness_deduplicates_same_report_and_allows_distinct_reports(): void
    {
        Config::set('queue.default', 'database');
        Config::set('nightlife.use_queue', true);
        DB::table('jobs')->delete();

        $user = User::factory()->create();
        $r1 = Report::create(['user_id' => $user->id, 'kind' => 'incident', 'body' => 'Report one body text', 'incident_time' => now(), 'status' => 'pending']);
        $r2 = Report::create(['user_id' => $user->id, 'kind' => 'incident', 'body' => 'Report two body text', 'incident_time' => now(), 'status' => 'pending']);

        $job = new AnalyzeReportJob($r1->id);
        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertInstanceOf(ShouldBeUnique::class, $job);

        // Repeated dispatches for r1 are deduplicated; r2 is queued independently
        AnalyzeReportJob::send($r1->id);
        AnalyzeReportJob::send($r1->id);
        AnalyzeReportJob::send($r2->id);

        $this->assertSame(2, DB::table('jobs')->count());

        // Missing/withdrawn report does not throw during execution
        (new AnalyzeReportJob(999999))->handle(app(ReportAnalyzer::class));
        $this->assertTrue(true);
    }

    public function test_pagination_preserves_query_filters_and_chunked_evaluation_is_exact(): void
    {
        $bucket = TimeBucket::current();
        for ($i = 1; $i <= 14; $i++) {
            $v = $this->makeVenue(['name' => sprintf('FilterVenue %02d', $i), 'status' => 'approved', 'safety_score' => 80, 'badge' => 'safe']);
            VenueScore::create([
                'venue_id' => $v->id,
                'bucket' => $bucket,
                'score' => 80,
                'badge' => 'safe',
                'explanation' => 'Well lit',
                'report_count' => 1,
            ]);
        }

        $resPage1 = $this->get(route('venues.index', ['badge' => 'safe']))->assertOk();
        $resPage1->assertSee('badge=safe', false);

        $resPage2 = $this->get(route('venues.index', ['badge' => 'safe', 'page' => 2]))->assertOk();
        $this->assertCount(2, $resPage2->viewData('venues')->items());

        // Verify chunked evaluation accuracy
        $user = User::factory()->create();
        Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'body' => 'Match test',
            'category' => 'theft',
            'ai_category' => 'theft',
            'severity' => 4,
            'ai_severity' => 4,
            'analysis_source' => 'gemini',
            'status' => 'verified',
            'incident_time' => now(),
        ]);
        Report::create([
            'user_id' => $user->id,
            'kind' => 'incident',
            'body' => 'Mismatch test',
            'category' => 'harassment',
            'ai_category' => 'other',
            'severity' => 3,
            'ai_severity' => 2,
            'analysis_source' => 'keyword',
            'status' => 'verified',
            'incident_time' => now(),
        ]);

        $metrics = app(IncidentEvaluationService::class)->evaluateProductionDecisions();
        $this->assertSame(2, $metrics['total_moderated']);
        $this->assertSame(0.5, $metrics['overall_accuracy']);
        $this->assertSame(0.5, $metrics['severity_exact_match']);
        $this->assertSame(0.5, $metrics['severity_mae']);
        $this->assertSame(1, $metrics['source_breakdown']['gemini']['count']);
        $this->assertSame(1.0, $metrics['source_breakdown']['gemini']['accuracy']);
    }
}
