<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationChannel>
 */
class NotificationChannelFactory extends Factory
{
    protected $model = NotificationChannel::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->words(2, true),
            'type' => NotificationChannelType::SLACK,
            'config' => ['webhook_url' => 'https://hooks.slack.com/services/T000/B000/'.fake()->regexify('[A-Za-z0-9]{24}')],
            'events' => null,
            'is_default' => true,
            'is_enabled' => true,
        ];
    }

    public function forOrganization(Organization $organization): static
    {
        return $this->state(fn () => ['organization_id' => $organization->id]);
    }

    public function ofType(NotificationChannelType $type, array $config): static
    {
        return $this->state(fn () => ['type' => $type, 'config' => $config]);
    }

    public function notDefault(): static
    {
        return $this->state(fn () => ['is_default' => false]);
    }
}
