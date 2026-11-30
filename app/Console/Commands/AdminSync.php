<?php

namespace App\Console\Commands;

use App\Services\AdminBootstrap;
use Illuminate\Console\Command;

class AdminSync extends Command
{
    protected $signature = 'admin:sync';

    protected $description = 'Synchronize the environment-managed super administrator';

    public function handle(AdminBootstrap $bootstrap): int
    {
        $admin = config('nightlife.admin', []);
        if (blank($admin['email'] ?? null) || blank($admin['password'] ?? null)) {
            $this->warn('ADMIN_EMAIL or ADMIN_PASSWORD is not configured; sync skipped.');

            return self::SUCCESS;
        }

        $bootstrap->sync();
        $this->info('Environment-managed super administrator synchronized.');

        return self::SUCCESS;
    }
}
