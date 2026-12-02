<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTurnstile;
use App\Models\AlertDelivery;
use App\Models\EmergencyContact;
use App\Models\Report;
use App\Models\SosRequest;
use App\Models\Trip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase1RemediationSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /* =========================================================================
     * A. Tracking PIN Security
     * ========================================================================= */

    public function test_trip_share_pin_is_hashed_in_database_and_hidden_from_serialization(): void
    {
        $user = $this->userWithRole('user');

        $this->actingAs($user)->post('/trips', [
            'kind' => 'trip',
            'duration' => 60,
            'destination' => 'Dhanmondi',
            'share_pin' => '4829',
        ])->assertRedirect();

        $trip = Trip::firstOrFail();
        $rawPin = DB::table('trips')->where('id', $trip->id)->value('share_pin');

        $this->assertNotSame('4829', $rawPin);
        $this->assertTrue(Hash::check('4829', (string) $rawPin));
        $this->assertArrayNotHasKey('share_pin', $trip->toArray());
        $this->assertStringNotContainsString((string) $rawPin, $trip->toJson());

        // Public JSON telemetry endpoint never exposes share_pin hash before or after unlock
        $this->post('/track/'.$trip->token.'/pin', ['pin' => '4829'])
            ->assertRedirect(route('track.show', $trip->token));

        $dataRes = $this->getJson('/track/'.$trip->token.'/data')->assertOk();
        $dataRes->assertJsonMissing(['share_pin' => $rawPin]);
        $this->assertStringNotContainsString((string) $rawPin, $dataRes->getContent());
    }

    public function test_trip_pin_incorrect_expired_inactive_and_brute_force_throttling(): void
    {
        $user = $this->userWithRole('user');
        $trip = $user->trips()->create([
            'token' => Str::random(40),
            'kind' => 'trip',
            'destination' => 'Banani',
            'expires_at' => now()->addHour(),
            'share_pin' => '1357',
            'last_lat' => 23.7900,
            'last_lng' => 90.4000,
        ]);

        // Incorrect PIN fails and does not unlock telemetry
        $this->post('/track/'.$trip->token.'/pin', ['pin' => '0000'])
            ->assertSessionHasErrors('pin');
        $this->getJson('/track/'.$trip->token.'/data')->assertStatus(403);

        // 4 more failed attempts reach the 5-failure threshold
        for ($i = 1; $i <= 4; $i++) {
            $this->post('/track/'.$trip->token.'/pin', ['pin' => '000'.$i])
                ->assertSessionHasErrors('pin');
        }

        // 6th attempt (even with the correct PIN) is throttled with 429
        $this->post('/track/'.$trip->token.'/pin', ['pin' => '1357'])
            ->assertStatus(429);

        // Ended (inactive) trip returns 410
        $trip->update(['ended_at' => now()->subSecond()]);
        $this->get('/track/'.$trip->token)->assertStatus(410);
        $this->post('/track/'.$trip->token.'/pin', ['pin' => '1357'])->assertStatus(410);

        // Expired trip returns 410
        $expired = $user->trips()->create([
            'token' => Str::random(40),
            'kind' => 'trip',
            'expires_at' => now()->subMinute(),
            'share_pin' => '2468',
        ]);
        $this->get('/track/'.$expired->token)->assertStatus(410);
        $this->post('/track/'.$expired->token.'/pin', ['pin' => '2468'])->assertStatus(410);

        // Distributed multi-IP brute-force ceiling locks out after 20 total failures on a trip
        $distributedTrip = $user->trips()->create([
            'token' => Str::random(40),
            'kind' => 'trip',
            'expires_at' => now()->addHour(),
            'share_pin' => '9911',
        ]);
        for ($i = 0; $i < 20; $i++) {
            $ip = '198.51.100.'.($i + 1);
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->post('/track/'.$distributedTrip->token.'/pin', ['pin' => '0000'])
                ->assertSessionHasErrors('pin');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.250'])
            ->post('/track/'.$distributedTrip->token.'/pin', ['pin' => '9911'])
            ->assertStatus(429);
    }

    public function test_legacy_plaintext_pin_migration_hashes_existing_pins_without_breaking_links(): void
    {
        $user = $this->userWithRole('user');
        $token = Str::random(40);

        // Simulate a legacy plaintext row written prior to PIN hashing
        $tripId = DB::table('trips')->insertGetId([
            'user_id' => $user->id,
            'token' => $token,
            'kind' => 'trip',
            'destination' => 'Uttara',
            'expires_at' => now()->addHour(),
            'share_pin' => '5566',
            'view_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_01_000001_hash_existing_trip_share_pins.php');
        $migration->up();

        $migratedPin = DB::table('trips')->where('id', $tripId)->value('share_pin');
        $this->assertNotSame('5566', $migratedPin);
        $this->assertTrue(Hash::check('5566', (string) $migratedPin));

        // Existing active tracking link continues working with the original PIN
        $this->post("/track/{$token}/pin", ['pin' => '5566'])
            ->assertRedirect(route('track.show', $token));
        $this->get("/track/{$token}")->assertOk();
    }

    /* =========================================================================
     * B & C. Active Trip & Safety Timer Concurrency / Expiry Handling
     * ========================================================================= */

    public function test_expired_safety_timer_does_not_block_new_timer_and_active_limit_holds(): void
    {
        $user = $this->userWithRole('user');

        // Expired unconfirmed timer from earlier
        $user->safetyTimers()->create([
            'due_at' => now()->subMinutes(10),
            'note' => 'Old expired timer',
        ]);

        // User can start a new active timer since the previous one already expired
        $this->actingAs($user)->post('/timer', [
            'due_at' => now()->addMinutes(30)->toDateTimeString(),
            'note' => 'Current walk home',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('safety_timers', 2);

        // Second simultaneous active timer is rejected
        $this->actingAs($user)->post('/timer', [
            'due_at' => now()->addMinutes(45)->toDateTimeString(),
            'note' => 'Duplicate active timer',
        ])->assertSessionHasErrors('due_at');

        $this->assertDatabaseCount('safety_timers', 2);
    }

    public function test_expired_trip_does_not_block_new_trip_creation(): void
    {
        $user = $this->userWithRole('user');

        $user->trips()->create([
            'token' => Str::random(40),
            'kind' => 'trip',
            'expires_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($user)->post('/trips', [
            'kind' => 'ride',
            'duration' => 30,
            'destination' => 'Gulshan',
        ])->assertRedirect();

        $this->assertDatabaseCount('trips', 2);
    }

    /* =========================================================================
     * D. SOS Atomic Idempotency & Failure Reporting
     * ========================================================================= */

    public function test_sos_persistent_idempotency_blocks_duplicates_even_across_cache_resets(): void
    {
        Config::set('mail.default', 'array');
        $user = $this->userWithRole('user');
        $user->emergencyContacts()->create([
            'name' => 'Brother',
            'phone' => '01712345678',
            'email' => 'brother@example.com',
        ]);

        $first = $this->actingAs($user)->postJson('/sos', [
            'lat' => 23.78,
            'lng' => 90.40,
            'request_id' => 'req-atomic-001',
        ])->assertOk();

        $first->assertJson(['ok' => true, 'is_duplicate' => false]);
        $this->assertDatabaseCount('sos_requests', 1);
        $this->assertDatabaseCount('alert_deliveries', 1);

        // Simulate cache reset / different worker process where Cache::add would miss
        Cache::flush();

        $duplicate = $this->actingAs($user)->postJson('/sos', [
            'lat' => 23.78,
            'lng' => 90.40,
            'request_id' => 'req-atomic-001',
        ])->assertOk();

        $duplicate->assertJson(['is_duplicate' => true, 'email' => 0, 'telegram' => 0]);
        $this->assertDatabaseCount('alert_deliveries', 1);

        // Legitimate new SOS with a distinct request_id succeeds
        $next = $this->actingAs($user)->postJson('/sos', [
            'lat' => 23.79,
            'lng' => 90.41,
            'request_id' => 'req-atomic-002',
        ])->assertOk();

        $next->assertJson(['ok' => true, 'is_duplicate' => false]);
        $this->assertDatabaseCount('alert_deliveries', 2);
    }

    public function test_sos_reports_failure_accurately_when_all_configured_channels_fail(): void
    {
        Config::set('services.telegram.token', 'tg-secret-token');
        $user = $this->userWithRole('user');
        $user->emergencyContacts()->create([
            'name' => 'Telegram Contact',
            'phone' => '01712345678',
            'telegram_chat_id' => '99887766',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => false], 500),
        ]);

        $res = $this->actingAs($user)->postJson('/sos', [
            'lat' => 23.78,
            'lng' => 90.40,
            'request_id' => 'req-fail-001',
        ])->assertOk();

        $res->assertJson([
            'ok' => false,
            'delivery_status' => 'failed',
            'delivery_confirmed' => false,
            'telegram' => 0,
        ]);

        $this->assertSame('failed', AlertDelivery::firstOrFail()->status);
        $this->assertSame('failed', SosRequest::firstOrFail()->status);
    }

    /* =========================================================================
     * E. Trusted Proxy Configuration
     * ========================================================================= */

    public function test_spoofed_forwarded_for_header_is_ignored_when_no_trusted_proxies_configured(): void
    {
        Config::set('trustedproxy.proxies', []);

        $res = $this->withHeaders([
            'X-Forwarded-For' => '203.0.113.55',
            'X-Forwarded-Host' => 'evil.attacker.example',
            'X-Forwarded-Proto' => 'https',
        ])->get('/health');

        $res->assertOk();
        $this->assertSame('127.0.0.1', request()->ip());
        $this->assertNotSame('evil.attacker.example', request()->getHost());
    }

    public function test_explicit_trusted_proxy_honors_forwarded_client_ip(): void
    {
        Config::set('trustedproxy.proxies', ['127.0.0.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.77'])
            ->get('/health')
            ->assertOk();

        $this->assertSame('203.0.113.77', request()->ip());
    }

    /* =========================================================================
     * F. Turnstile CAPTCHA Fail-Closed Behavior
     * ========================================================================= */

    public function test_turnstile_fails_closed_when_enforced_and_secret_missing(): void
    {
        Config::set('services.turnstile.enforce', true);
        Config::set('services.turnstile.secret', '');

        $res = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'turnstile-missing@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $res->assertSessionHasErrors('captcha');
        $this->assertDatabaseMissing('users', ['email' => 'turnstile-missing@example.com']);

        // Even when TURNSTILE_ENFORCE=false, production environment must fail closed if secret is missing
        Config::set('services.turnstile.enforce', false);
        $originalEnv = app()->environment();
        app()['env'] = 'production';
        try {
            $middleware = new EnsureTurnstile;
            $req = Request::create('/reports', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $blocked = $middleware->handle($req, fn () => response('passed'));
            $this->assertSame(503, $blocked->getStatusCode());
        } finally {
            app()['env'] = $originalEnv;
        }
    }

    public function test_turnstile_validates_tokens_and_rejects_invalid_or_unavailable_provider(): void
    {
        Config::set('services.turnstile.enforce', true);
        Config::set('services.turnstile.secret', 'turnstile-secret-xyz');

        // 1. Missing token
        $this->postJson('/legal/takedown', [])->assertStatus(422);

        // 2. Provider rejects invalid token
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => false,
                'error-codes' => ['invalid-input-response'],
            ], 200),
        ]);

        Log::spy();

        $middleware = new EnsureTurnstile;
        $reqFail = Request::create('/reports', 'POST', ['cf-turnstile-response' => 'secret-user-token-value']);
        $resFail = $middleware->handle($reqFail, fn () => response('passed'));
        $this->assertNotEquals('passed', $resFail->getContent());

        // Ensure neither secret nor full token was written to logs
        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
            $serialized = json_encode($context);

            return ! str_contains($serialized, 'turnstile-secret-xyz')
                && ! str_contains($serialized, 'secret-user-token-value');
        });

        // 3. Provider network timeout fails closed
        Http::fake(function () {
            throw new ConnectionException('Timeout');
        });
        $reqTimeout = Request::create('/reports', 'POST', ['cf-turnstile-response' => 'another-token'], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $resTimeout = $middleware->handle($reqTimeout, fn () => response('passed'));
        $this->assertSame(503, $resTimeout->getStatusCode());

        // 4. Valid verification succeeds
        Http::swap(new Factory);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true], 200),
        ]);
        $reqOk = Request::create('/reports', 'POST', ['cf-turnstile-response' => 'valid-token']);
        $resOk = $middleware->handle($reqOk, fn () => response('passed'));
        $this->assertSame('passed', $resOk->getContent());
    }

    /* =========================================================================
     * G. Location Ping Protection
     * ========================================================================= */

    public function test_trip_ping_protects_frequency_duplicates_timestamps_and_rate_limits(): void
    {
        $owner = $this->userWithRole('user');
        $other = $this->userWithRole('user');
        $trip = $owner->trips()->create([
            'token' => str_repeat('p', 40),
            'expires_at' => now()->addHour(),
        ]);

        // Unauthorized ping blocked
        $this->actingAs($other)->postJson("/trips/{$trip->token}/ping", [
            'lat' => 23.7800,
            'lng' => 90.4000,
        ])->assertForbidden();

        // Future timestamp rejected
        $this->actingAs($owner)->postJson("/trips/{$trip->token}/ping", [
            'lat' => 23.7800,
            'lng' => 90.4000,
            'recorded_at' => now()->addHours(2)->toIso8601String(),
        ])->assertStatus(422);

        // First legitimate ping stores row
        $this->actingAs($owner)->postJson("/trips/{$trip->token}/ping", [
            'lat' => 23.7800,
            'lng' => 90.4000,
        ])->assertOk();
        $this->assertDatabaseCount('trip_pings', 1);

        // Immediate rapid-fire ping (< 3s) is rejected with 429
        $this->actingAs($owner)->postJson("/trips/{$trip->token}/ping", [
            'lat' => 23.7850,
            'lng' => 90.4050,
        ])->assertStatus(429);

        // After 10 seconds with near-identical coordinates, ping succeeds without creating duplicate trip_pings row
        $this->travel(10)->seconds();
        $this->actingAs($owner)->postJson("/trips/{$trip->token}/ping", [
            'lat' => 23.78001,
            'lng' => 90.40001,
        ])->assertOk()->assertJson(['ok' => true, 'deduplicated' => true]);
        $this->assertDatabaseCount('trip_pings', 1);

        // Per-user + per-trip rate limit triggers 429 when exceeding 12 requests per minute
        for ($i = 0; $i < 12; $i++) {
            $res = $this->actingAs($owner)->postJson("/trips/{$trip->token}/ping", [
                'lat' => 23.7900 + ($i * 0.001),
                'lng' => 90.4100,
            ]);
            if ($res->getStatusCode() === 429) {
                break;
            }
        }
        $this->actingAs($owner)->postJson("/trips/{$trip->token}/ping", [
            'lat' => 23.8100,
            'lng' => 90.4200,
        ])->assertStatus(429);
    }

    /* =========================================================================
     * H & I. Emergency Contact & Report Cooldown Concurrency Guards
     * ========================================================================= */

    public function test_emergency_contact_limit_and_report_cooldown_are_strictly_enforced(): void
    {
        Mail::fake();
        $user = $this->userWithRole('user');
        $venue = $this->makeVenue(['status' => 'approved']);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->post('/contacts', [
                'name' => "Contact {$i}",
                'phone' => '0171234567'.$i,
            ])->assertSessionHasNoErrors();
        }
        $this->actingAs($user)->post('/contacts', [
            'name' => 'Sixth',
            'phone' => '01712345679',
        ])->assertSessionHasErrors('phone');
        $this->assertSame(5, EmergencyContact::where('user_id', $user->id)->count());

        // First report for venue succeeds
        $this->actingAs($user)->post('/reports', [
            'kind' => 'incident',
            'venue_id' => $venue->id,
            'body' => 'Poor lighting outside the rear parking entrance.',
        ])->assertRedirect('/my-reports');

        // Second report for the same venue within 24 hours is blocked by cooldown
        $this->actingAs($user)->post('/reports', [
            'kind' => 'incident',
            'venue_id' => $venue->id,
            'body' => 'Trying to submit a second report immediately.',
        ])->assertSessionHasErrors('venue_id');

        $this->assertSame(1, Report::where('user_id', $user->id)->where('venue_id', $venue->id)->count());
    }
}
