<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Monitor>
 */
class MonitorFactory extends Factory
{
    protected $model = Monitor::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->words(2, true),
            'type' => MonitorType::HTTP,
            'url' => 'https://'.fake()->domainName().'/health',
            'method' => 'GET',
            'expected_status' => null,
            'keyword' => null,
            'timeout_seconds' => 10,
            'interval_seconds' => 300,
            'failure_threshold' => 1,
            'status' => MonitorStatus::PENDING,
            'consecutive_failures' => 0,
            'is_paused' => false,
            'next_check_at' => null,
        ];
    }

    public function forOrganization(Organization $organization): static
    {
        return $this->state(fn (array $attributes) => [
            'organization_id' => $organization->id,
        ]);
    }

    public function heartbeat(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => MonitorType::HEARTBEAT,
            'url' => null,
            'heartbeat_token' => Str::random(40),
            'heartbeat_grace_seconds' => 60,
        ]);
    }

    public function browser(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => MonitorType::BROWSER,
            'url' => null,
            'browser_steps' => [
                ['type' => 'goto', 'name' => 'Open', 'url' => 'https://shop.example.com'],
                ['type' => 'expect_text', 'text' => 'Order confirmed'],
            ],
        ]);
    }

    public function up(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => MonitorStatus::UP,
            'last_status_change_at' => now()->subHour(),
        ]);
    }

    public function down(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => MonitorStatus::DOWN,
            'consecutive_failures' => 1,
            'last_status_change_at' => now()->subMinutes(5),
        ]);
    }

    public function paused(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_paused' => true,
        ]);
    }

    public function due(): static
    {
        return $this->state(fn (array $attributes) => [
            'next_check_at' => now()->subMinute(),
        ]);
    }
}
