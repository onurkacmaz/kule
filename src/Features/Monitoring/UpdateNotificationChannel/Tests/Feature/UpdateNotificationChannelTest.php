<?php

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
    $this->channel = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::TELEGRAM, ['bot_token' => '123456:'.str_repeat('A', 35), 'chat_id' => '-1001234'])
        ->create(['name' => 'Telegram']);
});

it('keeps the credentials an update leaves out', function (): void {
    ($this->api)()->putJson("/api/v1/notification-channels/{$this->channel->id}", [
        'name' => 'Ops group',
        'config' => ['chat_id' => '@kule_ops'],
        'events' => ['monitor.down'],
        'is_default' => false,
    ])->assertOk()
        ->assertJsonPath('data.name', 'Ops group')
        ->assertJsonPath('data.config', ['bot_token' => '••••AAAA', 'chat_id' => '@kule_ops'])
        ->assertJsonPath('data.events', ['monitor.down'])
        ->assertJsonPath('data.is_default', false);

    expect($this->channel->fresh()->config)->toBe(['bot_token' => '123456:'.str_repeat('A', 35), 'chat_id' => '@kule_ops']);
});

it('validates the merged configuration', function (): void {
    ($this->api)()->putJson("/api/v1/notification-channels/{$this->channel->id}", ['config' => ['chat_id' => 'not a chat']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['config.chat_id']);
});

it('ignores configuration keys of other types', function (): void {
    ($this->api)()->putJson("/api/v1/notification-channels/{$this->channel->id}", ['type' => 'slack', 'config' => ['webhook_url' => 'https://hooks.slack.com/x']])
        ->assertOk()
        ->assertJsonPath('data.type', 'telegram');

    expect($this->channel->fresh()->config)->not->toHaveKey('webhook_url');
});

it('cannot turn a channel the plan turned off back on without the plan', function (): void {
    $pagerDuty = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::PAGERDUTY, ['routing_key' => str_repeat('c', 32)])
        ->create(['is_enabled' => false]);
    $pagerDuty->forceFill(['disabled_reason' => NotificationChannel::DISABLED_BY_PLAN])->save();

    ($this->api)()->putJson("/api/v1/notification-channels/{$pagerDuty->id}", ['is_enabled' => true])
        ->assertStatus(402);

    ($this->api)()->putJson("/api/v1/notification-channels/{$this->channel->id}", ['is_enabled' => false])
        ->assertOk()
        ->assertJsonPath('data.is_enabled', false)
        ->assertJsonPath('data.disabled_reason', null);
});

it('cannot update channels of other organizations', function (): void {
    $foreign = NotificationChannel::factory()->create();

    ($this->api)()->putJson("/api/v1/notification-channels/{$foreign->id}", ['name' => 'Mine'])->assertNotFound();
});

it('requires the alerting.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->putJson("/api/v1/notification-channels/{$this->channel->id}", ['name' => 'Nope'])
        ->assertForbidden();
});
