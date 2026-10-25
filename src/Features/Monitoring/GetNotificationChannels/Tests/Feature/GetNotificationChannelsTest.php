<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

it('lists the organization channels with their credentials masked', function (): void {
    $this->travelTo(now()->subMinute());
    $email = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::EMAIL, ['addresses' => ['ops@example.com']])
        ->create(['name' => 'Ops inbox']);
    $this->travelBack();
    $discord = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::DISCORD, ['webhook_url' => 'https://discord.com/api/webhooks/1/secret-token-value'])
        ->create(['name' => 'Discord']);
    Monitor::factory()->forOrganization($this->organization)->create()->notificationChannels()->attach($discord);
    NotificationChannel::factory()->create();

    ($this->api)(MonitoringFixtures::member($this->organization))->getJson('/api/v1/notification-channels')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $email->id)
        ->assertJsonPath('data.0.config.addresses', ['ops@example.com'])
        ->assertJsonPath('data.0.monitors_count', 0)
        ->assertJsonPath('data.1.config.webhook_url', 'https://discord.com/…alue')
        ->assertJsonPath('data.1.monitors_count', 1)
        ->assertJsonMissingPath('data.0.config.webhook_url');
});

it('shows one channel', function (): void {
    $channel = NotificationChannel::factory()->forOrganization($this->organization)->create(['name' => 'Ops']);

    ($this->api)()->getJson("/api/v1/notification-channels/{$channel->id}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Ops')
        ->assertJsonPath('data.monitors_count', 0);

    ($this->api)()->getJson('/api/v1/notification-channels/'.NotificationChannel::factory()->create()->id)->assertNotFound();
});
