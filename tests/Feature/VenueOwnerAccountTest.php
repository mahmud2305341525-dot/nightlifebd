<?php

namespace Tests\Feature;

use App\Models\User;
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
            'password' => 'password',
            'password_confirmation' => 'password',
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
            'password' => 'password',
            'password_confirmation' => 'password',
            'account_type' => 'venue_owner',
            'business_name' => 'Safe Cafe',
            'phone' => '+8801712345678',
        ])->assertRedirect(route('partner.dashboard', absolute: false));

        $user = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole('user'));
        $this->assertTrue($user->hasRole('venue_partner'));
        $this->assertDatabaseHas('venue_owner_profiles', ['user_id' => $user->id, 'business_name' => 'Safe Cafe']);
    }

    public function test_owner_fields_are_required_and_role_request_is_ignored(): void
    {
        $this->post('/register', [
            'name' => 'Invalid Owner',
            'email' => 'invalid-owner@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'account_type' => 'venue_owner',
            'role' => 'super_admin',
        ])->assertSessionHasErrors(['business_name', 'phone']);

        $this->assertFalse(User::where('email', 'invalid-owner@example.com')->exists());
    }

    public function test_owner_dashboard_is_role_protected(): void
    {
        $owner = $this->userWithRole('venue_partner');
        $owner->ownerProfile()->create(['business_name' => 'Owner Cafe', 'phone' => '+8801712345678']);
        $this->actingAs($owner)->get('/partner/dashboard')->assertOk();

        $normal = $this->userWithRole('user');
        $this->actingAs($normal)->get('/partner/dashboard')->assertForbidden();
    }
}
