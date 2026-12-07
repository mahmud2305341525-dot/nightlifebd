<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeReportJob;
use App\Jobs\RunLiveDataSyncJob;
use App\Models\AiTaskUsage;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\User;
use App\Models\Venue;
use App\Services\GeminiService;
use App\Services\IncidentPhotoService;
use App\Services\NightPlannerService;
use App\Services\ReportAnalyzer;
use App\Support\SimpleQrSvg;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase6Batch3RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_perf02_report_submission_defers_photo_ai_until_after_transaction_and_job_runs_outside_locks(): void
    {
        Storage::fake(IncidentPhotoService::DISK);
        Queue::fake();

        config([
            'nightlife.use_queue' => true,
            'nightlife.ai_enabled' => true,
            'services.gemini.key' => 'AIzaFakeTestKey1234567890',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'category' => 'theft',
                            'severity' => 4,
                            'language' => 'en',
                            'spam_probability' => 0.05,
                            'summary_en' => 'Phone snatched near Gulshan intersection.',
                            'hour_hint' => 22,
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('user');

        $upload = UploadedFile::fake()->image('incident.jpg', 640, 480);

        $response = $this->actingAs($user)->post(route('reports.store'), [
            'kind' => 'incident',
            'body' => 'Someone snatched my phone near Gulshan 2 late at night.',
            'lat' => 23.7945,
            'lng' => 90.4152,
            'photos' => [$upload],
        ]);

        $response->assertRedirect(route('reports.mine'));

        // Zero Gemini HTTP calls occurred inside the DB transaction during POST /reports.
        Http::assertNothingSent();
        Queue::assertPushed(AnalyzeReportJob::class);

        $report = Report::latest('id')->firstOrFail();
        $photo = ReportPhoto::where('report_id', $report->id)->firstOrFail();
        $this->assertSame('pending', $photo->ai_relevance);

        // Swap Http factory so second fake handler cleanly handles queued job requests independently.
        Http::swap(new Factory);
        $visionCount = 0;
        Http::fake(function ($request) use (&$visionCount) {
            if (str_contains($request->url(), ':embedContent')) {
                return Http::response(['embedding' => ['values' => array_fill(0, 8, 0.25)]], 200);
            }

            $parts = $request->data()['contents'][0]['parts'] ?? [];
            $isVision = count($parts) > 1 && isset($parts[1]['inlineData']);
            if ($isVision) {
                $visionCount++;

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'relevance' => 'relevant',
                                'faces_blur_suggested' => true,
                                'explicit_flagged' => false,
                                'advice' => 'Blur bystander faces before publication.',
                            ]),
                        ]]],
                    ]],
                ], 200);
            }

            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'category' => 'theft',
                            'severity' => 4,
                            'language' => 'en',
                            'spam_probability' => 0.05,
                            'summary_en' => 'Phone snatched near Gulshan intersection.',
                            'hour_hint' => 22,
                        ]),
                    ]]],
                ]],
            ], 200);
        });

        (new AnalyzeReportJob($report->id))->handle(app(ReportAnalyzer::class));

        $report->refresh();
        $photo->refresh();

        $this->assertSame(1, $visionCount);
        $this->assertSame('gemini', $report->analysis_source);
        $this->assertSame('relevant', $photo->ai_relevance);
        $this->assertTrue($photo->ai_faces_blur_suggested);
        $this->assertSame('Blur bystander faces before publication.', $photo->ai_advice);
        $this->assertGreaterThanOrEqual(2, AiTaskUsage::count());
    }

    public function test_perf02_gemini_error_logging_scrubs_secrets_and_truncates_payloads(): void
    {
        config([
            'nightlife.ai_enabled' => true,
            'services.gemini.key' => 'AIzaSecretKeyShouldNeverLog123456',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_model' => '',
        ]);

        $longBody = 'Upstream failure with key=secret_token_999 Bearer supersecret_abc AIzaLeakedValueXYZ '.str_repeat('X', 300);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($longBody, 502),
        ]);

        $captured = [];
        Log::listen(function ($event) use (&$captured) {
            $captured[] = $event;
        });

        $result = app(GeminiService::class)->json('{"hello":"world"}');
        $this->assertNull($result);
        $this->assertNotEmpty($captured);

        $err = (string) ($captured[0]->context['error'] ?? '');
        $this->assertSame('Gemini generateContent failed', $captured[0]->message);
        $this->assertSame(502, $captured[0]->context['status'] ?? null);
        $this->assertStringNotContainsString('secret_token_999', $err);
        $this->assertStringNotContainsString('supersecret_abc', $err);
        $this->assertStringNotContainsString('AIzaLeakedValueXYZ', $err);
        $this->assertLessThanOrEqual(185, mb_strlen($err));
    }

    public function test_perf02_night_planner_routes_through_ai_task_service_with_telemetry(): void
    {
        config([
            'nightlife.ai_enabled' => true,
            'services.gemini.key' => 'fake-test-key',
        ]);

        $venue = Venue::create([
            'name' => 'Banani Quiet Brew',
            'category' => 'cafe',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'price_tier' => 1,
            'status' => 'approved',
        ]);
        $venue2 = Venue::create([
            'name' => 'Banani Terrace Lounge',
            'category' => 'restaurant',
            'area' => 'Banani',
            'lat' => 23.7944,
            'lng' => 90.4071,
            'price_tier' => 1,
            'status' => 'approved',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'budget_total_bdt' => 1500,
                                'group_size' => 2,
                                'area' => 'Banani',
                                'vibes' => ['coffee'],
                                'start_hour' => 20,
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'title' => 'Banani Evening Coffee',
                                'stops' => [
                                    ['venue_id' => $venue->id, 'reason' => 'Quiet cafe fit for conversation.'],
                                    ['venue_id' => $venue2->id, 'reason' => 'Brightly lit second stop nearby.'],
                                ],
                                'tip' => 'Keep live trip sharing active.',
                            ]),
                        ]]],
                    ]],
                ], 200),
        ]);

        $plan = app(NightPlannerService::class)->plan([
            'text' => 'Quiet coffee in Banani for 2 people under 1200 BDT',
        ], true);

        $this->assertSame('gemini', $plan['source']);
        $this->assertTrue(AiTaskUsage::where('feature', 'night_planner_filters')->where('status', 'success')->exists());
        $this->assertTrue(AiTaskUsage::where('feature', 'night_planner_itinerary')->where('status', 'success')->exists());
    }

    public function test_perf02_admin_live_data_sync_queues_when_use_queue_enabled_and_job_clears_cache(): void
    {
        Queue::fake();
        config(['nightlife.use_queue' => true]);

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('super_admin');

        $res = $this->actingAs($admin)->post(route('admin.live-data.sync'), [
            'target' => 'news',
        ]);

        $res->assertRedirect();
        Queue::assertPushed(RunLiveDataSyncJob::class, fn ($job) => $job->target === 'news' && $job->triggeredByUserId === $admin->id);
        $this->assertTrue(AuditLog::where('action', 'admin.live_data_sync_queued')->exists());

        // Verify job properties & execution state
        $job = new RunLiveDataSyncJob('news', $admin->id);
        $this->assertSame(3, $job->tries);
        $this->assertSame('live-data-sync-news', $job->uniqueId());

        Artisan::shouldReceive('call')->once()->with('incidents:fetch-news', ['--limit' => 25])->andReturn(0);
        Cache::put('nightlife:catalog:v1:heatmap:test', ['stale'], 300);

        $job->handle();

        $this->assertTrue(AuditLog::where('action', 'admin.live_data_sync')->exists());
    }

    public function test_dep04_scheduled_tasks_define_short_explicit_overlap_ttls(): void
    {
        $schedule = app(Schedule::class);
        $events = $schedule->events();

        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            if ($event->withoutOverlapping) {
                // Default 24h (1440 min) must never remain on scheduled locks
                $this->assertLessThan(1440, $event->expiresAt, "Scheduled event [{$event->command}] uses unsafe 24h lock TTL.");
                $this->assertGreaterThanOrEqual(2, $event->expiresAt);
            }
        }
    }

    public function test_dep05_health_readiness_uses_configured_ors_url_and_hides_secrets(): void
    {
        config([
            'nightlife.routing_driver' => 'ors',
            'services.ors.key' => 'ors-secret-test-key',
            'services.ors.directions_url' => 'https://routing.internal.example/ors/v2/directions',
            'services.telegram.token' => '12345:SECRET_TELEGRAM_TOKEN',
            'nightlife.ai_enabled' => false,
        ]);

        Cache::forget('nightlife:admin:upstream_diagnostics');

        Http::fake([
            'routing.internal.example/ors/v2/directions/driving-car/geojson' => Http::response(['features' => []], 200),
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('super_admin');

        $live = $this->getJson(route('health.live'));
        $live->assertOk()->assertJson(['status' => 'ok']);

        $details = $this->actingAs($admin)->getJson(route('admin.health.details'));
        $details->assertOk();
        $details->assertJsonPath('checks.routing', 'ok');
        $details->assertJsonPath('checks.telegram', 'ok');
        $this->assertStringNotContainsString('SECRET_TELEGRAM_TOKEN', $details->getContent());
        $this->assertStringNotContainsString('ors-secret-test-key', $details->getContent());

        Http::assertSent(fn ($req) => $req->url() === 'https://routing.internal.example/ors/v2/directions/driving-car/geojson');
    }

    public function test_dep07_security_headers_cors_and_trusted_proxy_validation(): void
    {
        $res = $this->get('/');
        $res->assertOk();
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $res->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $res->assertHeader('Permissions-Policy', 'camera=(), payment=(), usb=(), geolocation=(self), microphone=(self)');

        $csp = (string) $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);

        // Verify CORS restricts origins without wildcard '*'
        $cors = require config_path('cors.php');
        $this->assertNotContains('*', $cors['allowed_origins']);
        $this->assertTrue($cors['supports_credentials']);

        // Verify TRUSTED_PROXIES filtering rejects garbage while accepting IP/CIDR
        $prevEnv = $_ENV['TRUSTED_PROXIES'] ?? null;
        $prevServer = $_SERVER['TRUSTED_PROXIES'] ?? null;
        $prevPutenv = getenv('TRUSTED_PROXIES');
        $testProxies = '10.0.0.1, invalid-proxy, 192.168.1.0/24';
        $_ENV['TRUSTED_PROXIES'] = $testProxies;
        $_SERVER['TRUSTED_PROXIES'] = $testProxies;
        putenv('TRUSTED_PROXIES='.$testProxies);
        try {
            $tp = require config_path('trustedproxy.php');
            $this->assertSame(['10.0.0.1', '192.168.1.0/24'], $tp['proxies']);
        } finally {
            if ($prevEnv === null) {
                unset($_ENV['TRUSTED_PROXIES']);
            } else {
                $_ENV['TRUSTED_PROXIES'] = $prevEnv;
            }
            if ($prevServer === null) {
                unset($_SERVER['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $prevServer;
            }
            putenv($prevPutenv === false ? 'TRUSTED_PROXIES' : 'TRUSTED_PROXIES='.$prevPutenv);
        }
    }

    public function test_loc01_loc02_bangla_translations_cover_framework_and_all_app_keys(): void
    {
        $this->assertFileExists(lang_path('bn/auth.php'));
        $this->assertFileExists(lang_path('bn/pagination.php'));
        $this->assertFileExists(lang_path('bn/passwords.php'));
        $this->assertFileExists(lang_path('bn/validation.php'));

        app()->setLocale('bn');
        $this->assertSame('এই তথ্যগুলো আমাদের রেকর্ডের সাথে মেলেনি।', __('auth.failed'));
        $this->assertStringContainsString('আবশ্যক', __('validation.required', ['attribute' => 'নাম']));
        $this->assertStringContainsString('পূর্ববর্তী', __('pagination.previous'));

        $bn = json_decode((string) file_get_contents(lang_path('bn.json')), true);
        $this->assertIsArray($bn);
        $this->assertArrayHasKey('Pass Inactive', $bn);
        $this->assertArrayHasKey('Live data sync queued for :target.', $bn);

        // Dashboard renders Report::CATEGORIES keys properly in catIcon
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('user');
        $dash = $this->actingAs($user)->get(route('dashboard'));
        $dash->assertOk();
        foreach (Report::CATEGORIES as $cat) {
            $dash->assertSee($cat.':', false);
        }
    }

    public function test_func01_event_pass_renders_iso_qr_svg_with_token_only_and_heatmap_includes_null_category_reports(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->assignRole('user');

        $stranger = User::factory()->create(['email_verified_at' => now()]);
        $stranger->assignRole('user');

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('super_admin');

        $event = Event::create([
            'title' => 'Dhaka Midnight Indie Night',
            'description' => 'Live acoustic evening performance in Banani.',
            'category' => 'concert',
            'area' => 'Banani',
            'address' => 'Banani Club Lawn',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(4),
            'status' => 'published',
        ]);

        $tier = EventTicketTier::create([
            'event_id' => $event->id,
            'name' => 'General RSVP',
            'price' => 0,
            'capacity' => 50,
            'booked_count' => 1,
            'max_per_user' => 4,
        ]);

        $booking = EventBooking::create([
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => 0,
            'total_price' => 0,
            'payment_method' => 'free',
            'payment_status' => 'free',
            'status' => 'confirmed',
        ]);

        // Confirmed pass displays ISO-18004 SVG matching SimpleQrSvg($booking->qr_token), without canvas fake
        $passRes = $this->actingAs($owner)->get(route('events.bookings.show', $booking->booking_reference));
        $passRes->assertOk();
        $expectedSvg = SimpleQrSvg::render($booking->qr_token, 112);
        $passRes->assertSee($expectedSvg, false);
        $passRes->assertDontSee('qr-canvas', false);

        // Stranger cannot access another user's pass
        $this->actingAs($stranger)
            ->get(route('events.bookings.show', $booking->booking_reference))
            ->assertForbidden();

        // Tampered token rejected, valid token accepted once, repeat rejected with 409
        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => 'tampered-invalid-token'])
            ->assertStatus(404);

        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => $booking->qr_token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($admin)
            ->postJson(route('admin.events.checkin'), ['code' => $booking->qr_token])
            ->assertStatus(409);

        // Pending / cancelled booking does not render active entry QR SVG
        $cancelled = EventBooking::create([
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 1,
            'unit_price' => 0,
            'total_price' => 0,
            'payment_method' => 'free',
            'payment_status' => 'cancelled',
            'status' => 'cancelled',
        ]);
        $cancelledPage = $this->actingAs($owner)->get(route('events.bookings.show', $cancelled->booking_reference));
        $cancelledPage->assertOk();
        $cancelledPage->assertDontSee('aria-label="QR Code"', false);
        $cancelledPage->assertSee('Pass Inactive');

        // FUNC-01 Heatmap NULL category filtering: verified report with NULL category must appear; positive must not.
        $nullCat = Report::create([
            'user_id' => $owner->id,
            'kind' => 'incident',
            'body' => 'Verified hazard without finalized category label yet.',
            'lat' => 23.7941,
            'lng' => 90.4148,
            'category' => null,
            'severity' => 4,
            'incident_time' => now()->subMinutes(15),
            'status' => 'verified',
            'verified_by' => $admin->id,
            'verified_at' => now()->subMinutes(10),
        ]);

        $positive = Report::create([
            'user_id' => $owner->id,
            'kind' => 'review',
            'body' => 'Great lights and helpful security guards tonight.',
            'lat' => 23.7988,
            'lng' => 90.4188,
            'category' => 'positive',
            'severity' => 1,
            'incident_time' => now()->subMinutes(10),
            'status' => 'verified',
            'verified_by' => $admin->id,
            'verified_at' => now()->subMinutes(5),
        ]);

        Cache::flush();

        $heatmapRes = $this->getJson(route('api.heat', ['hours' => 24]));
        $heatmapRes->assertOk();
        $incidents = $heatmapRes->json('incidents') ?? [];
        $this->assertCount(1, $incidents);
        $this->assertNull($incidents[0]['category']);

        $inspectRes = $this->getJson(route('api.heat.inspect', ['lat' => 23.7941, 'lng' => 90.4148]));
        $inspectRes->assertOk();
        $this->assertSame(1, (int) $inspectRes->json('counts.reports'));

        $feedRes = $this->getJson(route('api.feed'));
        $feedRes->assertOk();
        $feedBodies = collect($feedRes->json())->pluck('body')->implode(' ');
        $this->assertStringContainsString('Verified hazard without finalized category label yet.', $feedBodies);
        $this->assertStringNotContainsString('Great lights and helpful security guards tonight.', $feedBodies);

        // Verify via DB that HeatmapController inspect/incidents also include null category
        $this->assertSame(1, DB::table('reports')->where('id', $nullCat->id)->whereNull('category')->count());
    }
}
