<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

const CREATE_CHANNEL_SLACK_URL = 'https://hooks.slack.com/services/T0001/B0001/abcdefghijklmnopqrstuvwx';

it('creates a slack channel and never shows its webhook url again', function (): void {
    $response = ($this->api)()->postJson('/api/v1/notification-channels', [
        'name' => 'Ops',
        'type' => 'slack',
        'config' => ['webhook_url' => CREATE_CHANNEL_SLACK_URL],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Ops')
        ->assertJsonPath('data.type', 'slack')
        ->assertJsonPath('data.config.webhook_url', 'https://hooks.slack.com/…uvwx')
        ->assertJsonPath('data.is_default', true)
        ->assertJsonPath('data.is_enabled', true)
        ->assertJsonPath('data.events', null)
        ->assertJsonPath('data.last_delivery', null)
        ->assertJsonPath('data.created_by', $this->owner->id);

    $channel = NotificationChannel::query()->withoutOrganization()->sole();

    expect($channel->organization_id)->toBe($this->organization->id)
        ->and($channel->config)->toBe(['webhook_url' => CREATE_CHANNEL_SLACK_URL])
        // Stored encrypted.
        ->and(DB::table('notification_channels')->value('config'))->not->toContain('hooks.slack.com');
});

it('validates the configuration of each type', function (string $type, array $config, array $errors): void {
    ($this->api)()->postJson('/api/v1/notification-channels', ['name' => 'Channel', 'type' => $type, 'config' => $config])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errors);
})->with([
    'slack on another host' => ['slack', ['webhook_url' => 'https://example.com/services/x'], ['config.webhook_url']],
    'slack over http' => ['slack', ['webhook_url' => 'http://hooks.slack.com/services/x'], ['config.webhook_url']],
    'discord without url' => ['discord', [], ['config.webhook_url']],
    'teams elsewhere' => ['teams', ['webhook_url' => 'https://evil.example.com/webhook.office.com'], ['config.webhook_url']],
    'telegram' => ['telegram', ['bot_token' => 'nope', 'chat_id' => 'chat'], ['config.bot_token', 'config.chat_id']],
    'e-mail' => ['email', ['addresses' => ['not-an-email']], ['config.addresses.0']],
    'e-mail without addresses' => ['email', ['addresses' => []], ['config.addresses']],
    'push user that is not a uuid' => ['push', ['user_ids' => ['not-a-uuid']], ['config.user_ids.0']],
    'push user from outside the organization' => ['push', ['user_ids' => ['00000000-0000-0000-0000-000000000000']], ['config.user_ids']],
]);

it('validates the channel', function (): void {
    ($this->api)()->postJson('/api/v1/notification-channels', ['type' => 'carrier-pigeon', 'events' => ['monitor.exploded']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'type', 'config', 'events.0']);
});

it('subscribes channels to some alerts only', function (): void {
    ($this->api)()->postJson('/api/v1/notification-channels', [
        'name' => 'On call',
        'type' => 'email',
        'config' => ['addresses' => ['oncall@example.com', 'ops@example.com']],
        'events' => ['monitor.down', 'monitor.up'],
        'is_default' => false,
    ])->assertCreated()
        ->assertJsonPath('data.config.addresses', ['oncall@example.com', 'ops@example.com'])
        ->assertJsonPath('data.events', ['monitor.down', 'monitor.up'])
        ->assertJsonPath('data.is_default', false);
});

it('keeps incident tools and sms for paid plans', function (): void {
    $pagerDuty = ['name' => 'PagerDuty', 'type' => 'pagerduty', 'config' => ['routing_key' => str_repeat('a1', 16)]];

    ($this->api)()->postJson('/api/v1/notification-channels', $pagerDuty)
        ->assertStatus(402)
        ->assertJsonPath('upgrade_required', true);

    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'pro-monthly');

    ($this->api)()->postJson('/api/v1/notification-channels', $pagerDuty)
        ->assertCreated()
        ->assertJsonPath('data.config.routing_key', '••••a1a1');

    ($this->api)()->postJson('/api/v1/notification-channels', [
        'name' => 'SMS',
        'type' => 'sms',
        'config' => ['account_sid' => 'AC'.str_repeat('0', 32), 'auth_token' => str_repeat('b', 32), 'from' => '+15005550006', 'to' => ['+905551112233']],
    ])->assertCreated()
        ->assertJsonPath('data.config.account_sid', 'AC'.str_repeat('0', 32))
        ->assertJsonPath('data.config.auth_token', '••••bbbb')
        ->assertJsonPath('data.config.to', ['+905551112233']);

    $voice = ['account_sid' => 'AC'.str_repeat('0', 32), 'auth_token' => str_repeat('c', 32), 'from' => '+15005550006', 'to' => ['+905551112233']];

    ($this->api)()->postJson('/api/v1/notification-channels', ['name' => 'Call', 'type' => 'voice', 'config' => $voice])
        ->assertCreated()
        ->assertJsonPath('data.config.auth_token', '••••cccc');

    // Calls need a phone number to call from.
    ($this->api)()->postJson('/api/v1/notification-channels', ['name' => 'Call', 'type' => 'voice', 'config' => [...$voice, 'from' => 'Kule']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['config.from']);
});

it('creates a push channel for the chosen people', function (): void {
    $member = MonitoringFixtures::member($this->organization);

    ($this->api)()->postJson('/api/v1/notification-channels', [
        'name' => 'Phone alerts',
        'type' => 'push',
        'config' => ['user_ids' => [$member->id]],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'push')
        ->assertJsonPath('data.config.user_ids', [$member->id]);

    // Without a choice, the channel follows whoever manages incidents.
    ($this->api)()->postJson('/api/v1/notification-channels', [
        'name' => 'Everyone on call',
        'type' => 'push',
        'config' => [],
    ])->assertCreated()
        ->assertJsonPath('data.config', []);
});

it('stops at the plan channel limit', function (): void {
    NotificationChannel::factory()->count(3)->forOrganization($this->organization)->create();

    ($this->api)()->postJson('/api/v1/notification-channels', ['name' => 'Fourth', 'type' => 'slack', 'config' => ['webhook_url' => CREATE_CHANNEL_SLACK_URL]])
        ->assertStatus(429)
        ->assertJsonPath('resource', 'notification_channels')
        ->assertJsonPath('limit', 3);
});

it('requires the alerting.manage permission', function (): void {
    $payload = ['name' => 'Ops', 'type' => 'slack', 'config' => ['webhook_url' => CREATE_CHANNEL_SLACK_URL]];

    ($this->api)(MonitoringFixtures::member($this->organization))->postJson('/api/v1/notification-channels', $payload)
        ->assertForbidden()
        ->assertJsonPath('permission', MonitoringPermissions::MANAGE_ALERTING);

    $operator = MonitoringFixtures::member($this->organization, 'alerting', [MonitoringPermissions::MANAGE_ALERTING]);

    ($this->api)($operator)->postJson('/api/v1/notification-channels', $payload)->assertCreated();
});
