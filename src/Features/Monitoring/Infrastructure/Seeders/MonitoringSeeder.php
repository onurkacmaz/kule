<?php

namespace Features\Monitoring\Infrastructure\Seeders;

use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Illuminate\Database\Seeder;

class MonitoringSeeder extends Seeder
{
    /**
     * Create the monitoring permissions. The monitoring limits and features
     * reach the plans through PlanSeeder::extend() (see the service provider);
     * DatabaseSeeder runs this seeder after the core ones.
     */
    public function run(): void
    {
        MonitoringPermissions::ensureAll();
    }
}
