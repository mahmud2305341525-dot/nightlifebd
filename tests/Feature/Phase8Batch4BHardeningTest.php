<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\SafetyTimer;
use App\Models\User;
use App\Services\LiveTrafficService;
use App\Support\LogRedactor;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Tests\TestCase;

class Phase8Batch4BHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_telegram_webhook_is_rate_limited_without_blocking_normal_traffic(): void
    {
        $ip = '203.0.113.10';
        RateLimiter::clear('telegram-webhook:'.$ip);

        // Normal traffic within limit succeeds (403/200 depending on secret, never 429)
        $first = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/webhooks/telegram', ['message' => ['text' => '/start']]);
        $this->assertNotSame(429, $first->getStatusCode());

        // Hit remaining 119 slots of the 120/min limiter
        for ($i = 0; $i < 119; $i++) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/webhooks/telegram', ['message' => ['text' => '/start']]);
            $this->assertNotSame(429, $res->getStatusCode());
        }

        // 121st request in the same minute from same IP must be throttled
        $throttled = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/webhooks/telegram', ['message' => ['text' => '/start']]);
        $throttled->assertStatus(429);
    }

    public function test_vendor_register_is_rate_limited_by_ip(): void
    {
        $ip = '203.0.113.20';
        RateLimiter::clear('vendor-register:'.$ip);

        for ($i = 0; $i < 10; $i++) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->post('/vendor/register', []);
            $this->assertNotSame(429, $res->getStatusCode());
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/vendor/register', [])
            ->assertStatus(429);
    }

    public function test_emergency_data_and_timer_action_endpoints_are_rate_limited(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $ip = '203.0.113.30';

        RateLimiter::clear('emergency-data:'.$user->id.'|'.$ip);
        RateLimiter::clear('timer-action:'.$user->id.'|'.$ip);

        // emergency-data allows 60/min
        for ($i = 0; $i < 60; $i++) {
            $res = $this->actingAs($user)
                ->withServerVariables(['REMOTE_ADDR' => $ip])
                ->getJson('/api/emergency-data');
            $res->assertOk();
        }
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/emergency-data')
            ->assertStatus(429);

        // timer-action allows 30/min across confirm & destroy
        $timer = SafetyTimer::create([
            'user_id' => $user->id,
            'note' => 'Walk home',
            'due_at' => now()->addMinutes(20),
        ]);

        for ($i = 0; $i < 30; $i++) {
            $res = $this->actingAs($user)
                ->withServerVariables(['REMOTE_ADDR' => $ip])
                ->post("/timer/{$timer->id}/confirm");
            $this->assertNotSame(429, $res->getStatusCode());
        }

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->delete("/timer/{$timer->id}")
            ->assertStatus(429);
    }

    public function test_route_and_event_views_escape_obj_grade_with_nl_esc(): void
    {
        $organizer = User::factory()->create();
        $event = Event::create([
            'organizer_id' => $organizer->id,
            'title' => 'Safe Concert Night',
            'slug' => 'safe-concert-night-b4b',
            'description' => 'Live concert',
            'address' => 'Dhaka Arena, Banani',
            'area' => 'Banani',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'status' => 'published',
        ]);

        $routeHtml = $this->get('/route')->assertOk()->getContent();
        $this->assertStringContainsString('NL.esc(obj.grade)', $routeHtml);
        $this->assertStringNotContainsString("'@lang('Grade') ' + obj.grade", $routeHtml);
        $this->assertStringContainsString('Number(obj.distance_km)', $routeHtml);

        $eventHtml = $this->get('/events/'.$event->slug)->assertOk()->getContent();
        $this->assertStringContainsString('NL.esc(obj.grade)', $eventHtml);
        $this->assertStringNotContainsString("'@lang('Grade') ' + obj.grade", $eventHtml);
        $this->assertStringContainsString('Number(obj.distance_km)', $eventHtml);
    }

    public function test_log_redactor_and_live_traffic_service_scrub_api_keys_from_exception_logs(): void
    {
        $scrubbed = LogRedactor::sanitize(
            'cURL error 28: https://api.tomtom.com/flow?key=SECRET_TOMTOM_999&api_key=AIzaSyDummyKey1234567890 Authorization: Bearer topsecret123'
        );

        $this->assertStringNotContainsString('SECRET_TOMTOM_999', $scrubbed);
        $this->assertStringNotContainsString('AIzaSyDummyKey1234567890', $scrubbed);
        $this->assertStringNotContainsString('topsecret123', $scrubbed);
        $this->assertStringContainsString('[REDACTED]', $scrubbed);

        config([
            'nightlife.live_traffic_enabled' => true,
            'services.tomtom.key' => 'TOMTOM_LIVE_SECRET_KEY',
        ]);
        Http::fake(fn () => throw new RuntimeException(
            'Failed requesting https://api.tomtom.com/traffic/services/4/flowSegmentData/absolute/10/json?key=TOMTOM_LIVE_SECRET_KEY&point=23.81,90.41'
        ));

        Log::spy();
        $service = app(LiveTrafficService::class);
        $this->assertNull($service->flowSegment(23.81, 90.41));

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(function (string $msg): bool {
                return str_contains($msg, 'TomTom flow segment unavailable:')
                    && ! str_contains($msg, 'TOMTOM_LIVE_SECRET_KEY')
                    && str_contains($msg, 'key=[REDACTED]');
            });
    }
}
