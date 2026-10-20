<?php

namespace Features\Monitoring\Infrastructure\Seeders;

use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Illuminate\Database\Seeder;

class MonitoringSeeder extends Seeder
{
    /**
     * Create the monitoring permissions and merge the monitoring limits and
     * features into the boilerplate's plan catalogue (matched by slug).
     */
    public function run(): void
    {
        MonitoringPermissions::ensureAll();

        foreach (config('monitoring.plans', []) as $slug => $catalogue) {
            $plan = Plan::query()->where('slug', $slug)->first();

            if (! $plan) {
                continue;
            }

            $plan->forceFill([
                'limits' => [...($plan->limits ?? []), ...$catalogue['limits']],
                'features' => array_values(array_unique([...($plan->features ?? []), ...$catalogue['features']])),
            ])->save();
        }
    }
}
