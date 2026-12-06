<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\Report;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VenueOwnerAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_normal_registration_remains_a_user(): void
    {
        $this->post('/register', [
            'name' => 'Normal User',
            'email' => 'normal@example.com',
            'password' => 'NightLife@2026!',
            'password_confirmation' => 'NightLife@2026!',
        ])->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'normal@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole('user'));
        $this->assertFalse($user->hasRole('venue_partner'));
        $this->assertNull($user->ownerProfile);
    }

    public function test_owner_registration_creates_profile_and_roles(): void
    {
        $this->post('/register', [
            'name' => 'Venue Owner',
            'email' => 'owner@example.com',
            'password' => 'NightLife@2026!',
            'password_confirmation' => 'NightLife@2026!',
            'account_type' => 'venue_owner',
            'business_name' => 'Safe Cafe',
            'phone' => '+8801712345678',
        ])->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole('user'));
        $this->assertFalse($user->hasRole('venue_partner'));
        $this->assertDatabaseHas('venue_owner_profiles', [
            'user_id' => $user->id,
            'business_name' => 'Safe Cafe',
            'verification_status' => 'pending',
        ]);
        $this->actingAs($user)->get('/partner/dashboard')->assertRedirect(route('verification.notice'));
        $user->markEmailAsVerified();
        $this->actingAs($user->fresh())->get('/partner/dashboard')->assertForbidden();
    }

    public function test_owner_fields_are_required_and_role_request_is_ignored(): void
    {
        $this->post('/register', [
            'name' => 'Invalid Owner',
            'email' => 'invalid-owner@example.com',
            'password' => 'NightLife@2026!',
            'password_confirmation' => 'NightLife@2026!',
            'account_type' => 'venue_owner',
            'role' => 'super_admin',
        ])->assertSessionHasErrors(['business_name', 'phone']);

        $this->assertFalse(User::where('email', 'invalid-owner@example.com')->exists());
    }

    public function test_owner_dashboard_is_role_protected(): void
    {
        $owner = $this->userWithRole('venue_partner');
        $owner->ownerProfile()->updateOrCreate(
            ['user_id' => $owner->id],
            ['business_name' => 'Owner Cafe', 'phone' => '+8801712345678', 'verification_status' => 'approved']
        );
        $this->actingAs($owner)->get('/partner/dashboard')->assertOk();

        $normal = $this->userWithRole('user');
        $this->actingAs($normal)->get('/partner/dashboard')->assertForbidden();
    }

    public function test_owner_dashboard_shows_shortcuts_and_counts_all_owned_events(): void
    {
        $owner = $this->userWithRole('venue_partner');
        $venue = $this->makeVenue(['owner_id' => $owner->id]);
        $firstEvent = null;

        for ($i = 1; $i <= 11; $i++) {
            $event = Event::create([
                'venue_id' => $venue->id,
                'organizer_id' => $owner->id,
                'title' => "Owner event {$i}",
                'slug' => "owner-event-{$i}",
                'category' => 'concert',
                'description' => 'Owner dashboard metrics test event.',
                'area' => 'Gulshan',
                'address' => 'Gulshan, Dhaka',
                'starts_at' => now()->addDays($i),
                'ends_at' => now()->addDays($i)->addHours(2),
                'status' => 'published',
            ]);

            $firstEvent ??= $event;
        }

        $tier = EventTicketTier::create([
            'event_id' => $firstEvent->id,
            'name' => 'General',
            'price' => 300,
            'capacity' => 20,
            'booked_count' => 3,
            'max_per_user' => 5,
        ]);
        EventBooking::create([
            'user_id' => $owner->id,
            'event_id' => $firstEvent->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 3,
            'unit_price' => 300,
            'total_price' => 900,
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);
        EventBooking::create([
            'user_id' => $owner->id,
            'event_id' => $firstEvent->id,
            'ticket_tier_id' => $tier->id,
            'quantity' => 2,
            'unit_price' => 300,
            'total_price' => 600,
            'payment_status' => 'pending',
            'status' => 'pending_payment',
        ]);

        $response = $this->actingAs($owner)->get(route('partner.dashboard'));

        $response->assertOk()
            ->assertSee(route('partner.venues.create'))
            ->assertSee(route('partner.events.create'))
            ->assertViewHas('kpis', fn (array $kpis) => $kpis['upcoming_events'] === 11
                && $kpis['tickets_sold'] === 3
                && $kpis['ticket_revenue'] === 900.0);
    }

    public function test_owner_reply_deep_link_filters_to_an_owned_verified_report(): void
    {
        $owner = $this->userWithRole('venue_partner');
        $venue = $this->makeVenue(['owner_id' => $owner->id]);
        $selectedReport = $this->makeVerifiedReport($owner, $venue, 'Selected report for reply test');
        $otherReport = $this->makeVerifiedReport($owner, $venue, 'Different report should be filtered');

        $this->actingAs($owner)
            ->get(route('partner.responses.index', ['report' => $selectedReport->id]))
            ->assertOk()
            ->assertSee($selectedReport->body)
            ->assertDontSee($otherReport->body);
    }

    private function makeVerifiedReport(User $user, Venue $venue, string $body): Report
    {
        return Report::create([
            'user_id' => $user->id,
            'venue_id' => $venue->id,
            'kind' => 'incident',
            'body' => $body,
            'incident_time' => now(),
            'status' => 'verified',
            'category' => 'theft',
            'severity' => 2,
        ]);
    }
}
