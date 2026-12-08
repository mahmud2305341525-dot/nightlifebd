<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
        $response->assertSee('Password strength');
        $response->assertSee('At least 8 characters');
        $response->assertSee('Generate strong password');
    }

    public function test_registration_screen_renders_bengali_password_strength_translations(): void
    {
        $response = $this->withSession(['locale' => 'bn'])->get('/register');

        $response->assertStatus(200);
        $response->assertSee('পাসওয়ার্ডের শক্তি');
        $response->assertSee('কমপক্ষে ৮টি অক্ষর');
        $response->assertSee('শক্তিশালী পাসওয়ার্ড তৈরি করুন');
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => '  TEST@Example.COM  ',
            'password' => 'NightLife@2026!',
            'password_confirmation' => 'NightLife@2026!',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function weakPasswordProvider(): array
    {
        return [
            'too short' => ['Nl@1a', 'at least 8 characters'],
            'missing uppercase' => ['nightlife@2026!', 'uppercase and one lowercase letter'],
            'missing lowercase' => ['NIGHTLIFE@2026!', 'uppercase and one lowercase letter'],
            'missing numbers' => ['NightLife@Pass!', 'at least one number'],
            'missing symbols' => ['NightLife2026A', 'at least one symbol'],
            'missing letters' => ['12345678!@#', 'at least one letter'],
        ];
    }

    #[DataProvider('weakPasswordProvider')]
    public function test_registration_rejects_weak_passwords_with_specific_messages(string $weakPassword, string $expectedErrorFragment): void
    {
        $response = $this->from('/register')->post('/register', [
            'name' => 'Weak Password User',
            'email' => 'weak@example.com',
            'password' => $weakPassword,
            'password_confirmation' => $weakPassword,
        ]);

        $response->assertRedirect('/register');
        $response->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->assertFalse(User::where('email', 'weak@example.com')->exists());

        $errors = session('errors')->get('password');
        $this->assertTrue(
            collect($errors)->contains(fn (string $message) => str_contains($message, $expectedErrorFragment)),
            'Expected validation error containing "'.$expectedErrorFragment.'", got: '.implode(' | ', $errors)
        );
    }

    public function test_registration_portals_show_clear_account_types_and_fresh_vendor_can_relogin(): void
    {
        $this->get('/register')
            ->assertOk()
            ->assertSee('Nightlife User')
            ->assertSee('Brick-and-Mortar Venue Owner')
            ->assertSee('Street &amp; Pop-Up Vendors', false)
            ->assertSee(route('vendor.register', absolute: false))
            ->assertSee('Street Vendor Portal');

        $this->get('/vendor/register')
            ->assertOk()
            ->assertSee(route('register', absolute: false))
            ->assertSee('Nightlife User / Venue Owner');

        $this->post('/vendor/register', [
            'name' => 'Fresh Street Vendor',
            'email' => 'freshvendor@example.com',
            'password' => 'VendorPass#2026',
            'password_confirmation' => 'VendorPass#2026',
            'stall_name' => 'Gulshan Tea Express',
            'vendor_type' => 'coffee_cart',
            'phone' => '+8801712345679',
            'service_area' => 'Gulshan',
            'description' => 'Hot tandoori chai',
        ])->assertRedirect(route('vendor.status'));

        $vendor = User::where('email', 'freshvendor@example.com')->firstOrFail();
        $this->assertTrue($vendor->hasRole('vendor'));
        $this->assertFalse($vendor->hasRole('user'));
        $this->assertNotNull($vendor->vendorProfile);
        $this->assertSame('pending', $vendor->vendorProfile->verification_status);

        $this->post('/vendor/logout')->assertRedirect(route('vendor.login'));
        $this->assertGuest();

        $this->post('/vendor/login', [
            'email' => 'freshvendor@example.com',
            'password' => 'VendorPass#2026',
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('vendor.status', absolute: false));

        $this->assertAuthenticatedAs($vendor);
    }
}
