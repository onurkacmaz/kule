<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Incident>
 */
class IncidentFactory extends Factory
{
    protected $model = Incident::class;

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
            'status' => IncidentStatus::OPEN,
            'cause' => 'HTTP 503',
            'started_at' => now()->subMinutes(10),
            'resolved_at' => null,
        ];
    }

    public function forMonitor(Monitor $monitor): static
    {
        return $this->state(fn (array $attributes) => [
            'monitor_id' => $monitor->id,
            'organization_id' => $monitor->organization_id,
        ]);
    }

    public function resolved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => IncidentStatus::RESOLVED,
            'resolved_at' => now(),
        ]);
    }
}
