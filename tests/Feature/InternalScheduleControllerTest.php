<?php

namespace Tests\Feature;

use App\Http\Controllers\InternalScheduleController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class InternalScheduleControllerTest extends TestCase
{
    public function test_schedule_endpoint_is_not_registered_with_web_middleware(): void
    {
        $route = Route::getRoutes()->getByAction(
            InternalScheduleController::class
        );

        $this->assertNotNull($route);
        $this->assertSame([], $route->gatherMiddleware());
    }

    public function test_schedule_endpoint_is_hidden_when_secret_is_not_configured(): void
    {
        config(['vercel.cron_secret' => '']);

        $this->get('/internal/schedule/run')->assertNotFound();
    }

    public function test_schedule_endpoint_rejects_an_invalid_secret(): void
    {
        config(['vercel.cron_secret' => 'correct-secret']);

        $this->withHeader('Authorization', 'Bearer wrong-secret')
            ->get('/internal/schedule/run')
            ->assertForbidden();
    }

    public function test_schedule_endpoint_runs_with_a_valid_bearer_secret(): void
    {
        config(['vercel.cron_secret' => 'correct-secret']);

        Artisan::shouldReceive('call')
            ->once()
            ->with('schedule:run')
            ->andReturn(0);
        Artisan::shouldReceive('output')
            ->once()
            ->andReturn('Scheduled tasks completed.');

        $this->withHeader('Authorization', 'Bearer correct-secret')
            ->getJson('/internal/schedule/run')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'output' => 'Scheduled tasks completed.',
            ])
            ->assertJsonStructure(['ok', 'ran_at', 'output']);
    }

    public function test_schedule_endpoint_accepts_a_query_secret(): void
    {
        config(['vercel.cron_secret' => 'correct-secret']);

        Artisan::shouldReceive('call')
            ->once()
            ->with('schedule:run')
            ->andReturn(0);
        Artisan::shouldReceive('output')
            ->once()
            ->andReturn('');

        $this->getJson('/internal/schedule/run?key=correct-secret')
            ->assertOk()
            ->assertJson(['ok' => true]);
    }
}
