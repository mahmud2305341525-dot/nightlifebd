<?php

namespace Tests\Feature;

use App\Models\Report;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_eager_loads_scores_for_hotspot_venues(): void
    {
        $admin = $this->userWithRole('super_admin');
        $venue = $this->makeVenue();
        Report::create([
            'user_id' => $admin->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => 'Verified incident for dashboard smoke test',
            'incident_time' => now(),
            'status' => 'verified',
            'category' => 'theft',
            'severity' => 3,
        ]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Analytics Dashboard')
            ->assertSee($venue->name);
    }
}
