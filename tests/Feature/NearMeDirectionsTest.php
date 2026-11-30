<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NearMeDirectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_nearby_haven_directions_open_the_internal_route_finder(): void
    {
        $this->get(route('near-me'))
            ->assertOk()
            ->assertSee(route('route.index'))
            ->assertSee('from_lat: String(me.lat)')
            ->assertSee('to_lat: String(h.lat)')
            ->assertSee('View route')
            ->assertDontSee('google.com/maps/dir');
    }

    public function test_route_finder_accepts_a_prefilled_start_and_destination(): void
    {
        $this->get(route('route.index', [
            'from_lat' => '23.78',
            'from_lng' => '90.40',
            'to_lat' => '23.79',
            'to_lng' => '90.41',
            'venue_name' => 'Nearby Safe Haven',
        ]))
            ->assertOk()
            ->assertSee('prefill.from_lat')
            ->assertSee('Computing safe routes');
    }
}
