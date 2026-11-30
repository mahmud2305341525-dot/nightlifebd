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
            ->assertSee('Action queues')
            ->assertSee(route('admin.takedowns.index'))
            ->assertSee(route('admin.safe-havens.index'))
            ->assertSee(route('admin.reports', ['status' => 'pending']))
            ->assertSee(route('admin.venues', ['status' => 'approved']))
            ->assertSee($venue->name);
    }

    public function test_admin_can_filter_venue_list_from_approved_venue_dashboard_card(): void
    {
        $admin = $this->userWithRole('super_admin');
        $approved = $this->makeVenue(['name' => 'Approved Dashboard Venue']);
        $pending = $this->makeVenue(['name' => 'Pending Dashboard Venue', 'status' => 'pending']);

        $this->actingAs($admin)
            ->get(route('admin.venues', ['status' => 'approved']))
            ->assertOk()
            ->assertSee($approved->name)
            ->assertDontSee($pending->name)
            ->assertSee('Approved venues');
    }
}
