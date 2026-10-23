<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Shared\Enums\IncidentUpdateStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IncidentUpdate>
 */
class IncidentUpdateFactory extends Factory
{
    protected $model = IncidentUpdate::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'incident_id' => Incident::factory(),
            'organization_id' => fn (array $attributes) => Incident::query()->withoutOrganization()->find($attributes['incident_id'])?->organization_id,
            'status' => IncidentUpdateStatus::INVESTIGATING,
            'message' => 'We are looking into it.',
        ];
    }

    public function forIncident(Incident $incident): static
    {
        return $this->state(fn (array $attributes) => [
            'incident_id' => $incident->id,
            'organization_id' => $incident->organization_id,
        ]);
    }
}
