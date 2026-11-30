<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\AdminBootstrap;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $admin = config('nightlife.admin', []);
        if (blank($admin['email'] ?? null) || blank($admin['password'] ?? null)) {
            $this->command?->warn('ADMIN_EMAIL or ADMIN_PASSWORD is not configured; env admin sync skipped.');

            return;
        }
        app(AdminBootstrap::class)->sync();
        foreach (User::whereHas('venues')->get() as $owner) {
            if (! $owner->hasRole('venue_partner')) {
                $owner->assignRole('venue_partner');
            }
        }
    }
}
