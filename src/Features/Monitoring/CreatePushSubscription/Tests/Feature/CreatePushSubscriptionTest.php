<?php

use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);

    config([
        'monitoring.webpush.public_key' => 'BHEPhd6-sNHs_lDo_Q4rpYfs_RhhsLk6579vPyY1hDfqT-Sj4CoSzRMklwmo0B_K0XDfi_g0_hckHecYZLIhgG8',
        'monitoring.webpush.private_key' => 'agf03ZLtAe2tvUCDdgxsK-hawbtWCaMu904Bv4GRJDg',
        'monitoring.webpush.subject' => 'mailto:alerts@kule.watch',
    ]);
});

const PUSH_ENDPOINT = 'https://fcm.googleapis.com/fcm/send/0:APA91bKulePushEndpointForTesting';

function pushKeys(): array
{
    return ['p256dh' => 'B'.str_repeat('a', 43), 'auth' => 'c2VydmVyMTIzNDU2Nzg5'];
}

it('stores a push subscription for the current user', function (): void {
    $response = ($this->api)()->postJson('/api/v1/push-subscriptions', [
        'endpoint' => PUSH_ENDPOINT,
        'keys' => pushKeys(),
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.user_id', $this->owner->id);

    /** @var PushSubscription $subscription */
    $subscription = PushSubscription::query()->withoutOrganization()->sole();

    expect($subscription->user_id)->toBe($this->owner->id)
        ->and($subscription->organization_id)->toBe($this->organization->id)
        ->and($subscription->endpoint)->toBe(PUSH_ENDPOINT)
        ->and($subscription->p256dh)->toBe('B'.str_repeat('a', 43))
        ->and($subscription->auth)->toBe('c2VydmVyMTIzNDU2Nzg5');
});

it('does not duplicate a subscription that already exists', function (): void {
    $payload = ['endpoint' => PUSH_ENDPOINT, 'keys' => pushKeys()];

    ($this->api)()->postJson('/api/v1/push-subscriptions', $payload)->assertCreated();
    ($this->api)()->postJson('/api/v1/push-subscriptions', $payload)->assertOk();

    expect(PushSubscription::query()->withoutOrganization()->count())->toBe(1);
});

it('refuses a subscription without the push keys', function (): void {
    ($this->api)()->postJson('/api/v1/push-subscriptions', ['endpoint' => PUSH_ENDPOINT])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['keys.p256dh', 'keys.auth']);
});

it('reports push as disabled while the web push keys are missing', function (): void {
    config([
        'monitoring.webpush.public_key' => null,
        'monitoring.webpush.private_key' => null,
    ]);

    ($this->api)()->getJson('/api/v1/push/config')
        ->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.public_key', null);
});
