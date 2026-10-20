<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonitorCheck>
 */
class MonitorCheckFactory extends Factory
{
    protected $model = MonitorCheck::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monitor_id' => Monitor::factory(),
            'organization_id' => fn (array $attributes) => Monitor::query()->withoutOrganization()->find($attributes['monitor_id'])?->organization_id,
            'status' => CheckStatus::UP,
            'status_code' => 200,
            'response_time_ms' => fake()->numberBetween(50, 800),
            'error' => null,
            'checked_at' => now(),
        ];
    }

    public function forMonitor(Monitor $monitor): static
    {
        return $this->state(fn (array $attributes) => [
            'monitor_id' => $monitor->id,
            'organization_id' => $monitor->organization_id,
        ]);
    }

    public function failed(string $error = 'Connection refused'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CheckStatus::DOWN,
            'status_code' => null,
            'response_time_ms' => null,
            'error' => $error,
        ]);
    }
}
