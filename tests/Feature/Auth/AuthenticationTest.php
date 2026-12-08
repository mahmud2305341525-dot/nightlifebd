<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\VendorProfile;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => '  '.strtoupper($user->email).'  ',
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_banned_users_cannot_create_a_login_session(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('NightLife@2026!'),
            'is_banned' => true,
        ]);

        $this->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'NightLife@2026!',
        ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_vendor_portal_switchers_guest_nav_and_vendor_login_redirect(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee(route('vendor.login', absolute: false))
            ->assertSee('Street Vendor Portal');

        $this->get('/vendor/login')
            ->assertOk()
            ->assertSee(route('login', absolute: false))
            ->assertSee('Nightlife User / Venue Owner');

        $this->get('/')
            ->assertOk()
            ->assertSee(route('vendor.login', absolute: false))
            ->assertSee('Vendor Login')
            ->assertSee('Vendor Portal');

        $this->seed(RoleSeeder::class);

        $vendor = User::factory()->create([
            'password' => Hash::make('Vendor@2026!'),
            'email_verified_at' => now(),
            'is_banned' => false,
        ]);
        $vendor->syncRoles(['vendor']);

        VendorProfile::create([
            'user_id' => $vendor->id,
            'stall_name' => 'Banani Night Cart',
            'vendor_type' => 'night_grill',
            'phone' => '+8801711112233',
            'service_area' => 'Banani',
            'description' => 'Late-night street grill',
            'verification_status' => 'approved',
            'approved_at' => now(),
        ]);

        $this->post('/vendor/login', [
            'email' => $vendor->email,
            'password' => 'Vendor@2026!',
        ])->assertRedirect(route('vendor.dashboard', absolute: false));

        $this->assertAuthenticatedAs($vendor);
        $this->get('/dashboard')->assertRedirect(route('vendor.dashboard', absolute: false));

        $this->post('/logout');
        $this->assertGuest();

        $this->post('/login', [
            'email' => $vendor->email,
            'password' => 'Vendor@2026!',
        ])->assertRedirect(route('vendor.dashboard', absolute: false));

        $this->assertAuthenticatedAs($vendor);
        $this->get('/dashboard')->assertRedirect(route('vendor.dashboard', absolute: false));
    }
}
