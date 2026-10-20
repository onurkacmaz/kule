<?php

namespace Database\Seeders;

use Features\Monitoring\Infrastructure\Seeders\MonitoringSeeder;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PlanSeeder::class,
            MonitoringSeeder::class,
        ]);
    }
}
