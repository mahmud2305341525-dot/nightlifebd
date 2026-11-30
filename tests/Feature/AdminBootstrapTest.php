<?php

namespace Tests\Feature;

use App\Services\AdminBootstrap;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminBootstrapTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sync_creates_an_admin_and_applies_password_changes_idempotently(): void
    {
        $this->seed(RoleSeeder::class);

        config(['nightlife.admin' => [
            'name' => 'Configured Admin',
            'email' => 'configured-admin@example.test',
            'password' => 'First-admin-password-2026',
        ]]);

        $bootstrap = app(AdminBootstrap::class);
        $admin = $bootstrap->sync();
        $this->assertNotNull($admin);
        $this->assertTrue(Hash::check('First-admin-password-2026', $admin->password));
        $this->assertTrue($admin->hasRole('super_admin'));
        $firstHash = $admin->password;

        $bootstrap->sync();
        $this->assertSame($firstHash, $admin->fresh()->password);

        config(['nightlife.admin.password' => 'Changed-admin-password-2026']);
        $bootstrap->sync();
        $this->assertTrue(Hash::check('Changed-admin-password-2026', $admin->fresh()->password));
    }
}
