<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaintenanceWindow>
 */
class MaintenanceWindowFactory extends Factory
{
    protected $model = MaintenanceWindow::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'title' => 'Database upgrade',
            'description' => null,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
        ];
    }

    public function forOrganization(Organization $organization): static
    {
        return $this->state(fn () => ['organization_id' => $organization->id]);
    }

    public function active(): static
    {
        return $this->state(fn () => ['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    }
}
