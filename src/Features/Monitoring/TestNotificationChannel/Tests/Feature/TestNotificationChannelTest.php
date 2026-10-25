<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
    $this->channel = NotificationChannel::factory()->forOrganization($this->organization)->create([
        'config' => ['webhook_url' => 'https://hooks.slack.com/services/T1/B1/secret'],
    ]);
});

it('sends a test alert right away', function (): void {
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);

    ($this->api)()->postJson("/api/v1/notification-channels/{$this->channel->id}/test")
        ->assertOk()
        ->assertJsonPath('message', 'Test notification sent')
        ->assertJsonPath('data.last_delivery.status', 'success')
        ->assertJsonPath('data.last_delivery.error', null);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://hooks.slack.com/services/T1/B1/secret'
        && str_contains($request['text'], 'Test notification from'));
});

it('says why a test could not be delivered', function (): void {
    Http::fake(['hooks.slack.com/*' => Http::response('no_service', 404)]);

    ($this->api)()->postJson("/api/v1/notification-channels/{$this->channel->id}/test")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The test notification could not be delivered: HTTP 404: no_service');

    expect($this->channel->fresh())
        ->last_delivery_status->toBe('failed')
        ->last_delivery_error->toBe('HTTP 404: no_service');
});

it('keeps credentials out of connection errors', function (): void {
    $telegram = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::TELEGRAM, ['bot_token' => '123456:'.str_repeat('S', 35), 'chat_id' => '42'])
        ->create();
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for https://api.telegram.org/bot123456:'.str_repeat('S', 35).'/sendMessage'));

    $response = ($this->api)()->postJson("/api/v1/notification-channels/{$telegram->id}/test")->assertUnprocessable();

    expect($response->json('message'))->not->toContain(str_repeat('S', 35))
        ->toContain('https://api.telegram.org/…');
});

it('answers in the language of the request', function (): void {
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);

    ($this->api)()->withHeader('Accept-Language', 'tr')
        ->postJson("/api/v1/notification-channels/{$this->channel->id}/test")
        ->assertOk()
        ->assertJsonPath('message', 'Test bildirimi gönderildi');
});

it('requires the alerting.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->postJson("/api/v1/notification-channels/{$this->channel->id}/test")
        ->assertForbidden();
});
