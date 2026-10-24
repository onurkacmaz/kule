<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Checkout', 'failure_threshold' => 1]);
    $this->recorder = app(MonitorStatusRecorder::class);
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

function queuedChannels(): array
{
    return Queue::pushed(DeliverAlertJob::class)->map(fn (DeliverAlertJob $job) => [$job->channelId, $job->alert->kind->value])->all();
}

it('sends alerts of monitors that picked no channel to the default channels', function (): void {
    Queue::fake([DeliverAlertJob::class]);
    $default = NotificationChannel::factory()->forOrganization($this->organization)->create();
    NotificationChannel::factory()->forOrganization($this->organization)->notDefault()->create();
    NotificationChannel::factory()->forOrganization($this->organization)->create(['is_enabled' => false]);
    NotificationChannel::factory()->create();

    $this->recorder->record($this->monitor, CheckResult::down('Unexpected HTTP status 503.'));
    $this->recorder->record($this->monitor, CheckResult::up(200));

    expect(queuedChannels())->toBe([[$default->id, 'monitor.down'], [$default->id, 'monitor.up']]);

    $alert = Queue::pushed(DeliverAlertJob::class)->first()->alert;
    expect($alert->monitorName)->toBe('Checkout')
        ->and($alert->target)->toBe($this->monitor->url)
        ->and($alert->details)->toBe(['cause' => 'Unexpected HTTP status 503.'])
        ->and($alert->dedupKey())->toStartWith('incident:');
});

it('sends alerts of monitors that picked channels to those channels only', function (): void {
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();
    $picked = NotificationChannel::factory()->forOrganization($this->organization)->notDefault()->create();
    $this->monitor->notificationChannels()->attach($picked);

    $this->recorder->record($this->monitor, CheckResult::down('Timeout'));

    expect(queuedChannels())->toBe([[$picked->id, 'monitor.down']]);
});

it('only sends the alerts a channel subscribed to', function (): void {
    Queue::fake([DeliverAlertJob::class]);
    $downOnly = NotificationChannel::factory()->forOrganization($this->organization)->create(['events' => ['monitor.down']]);

    $this->recorder->record($this->monitor, CheckResult::down('Timeout'));
    $this->recorder->record($this->monitor, CheckResult::up());

    expect(queuedChannels())->toBe([[$downOnly->id, 'monitor.down']])
        ->and($downOnly->accepts(AlertKind::TEST))->toBeTrue();
});

it('lets monitors pick their channels', function (): void {
    $channel = NotificationChannel::factory()->forOrganization($this->organization)->notDefault()->create();

    $response = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'API',
        'url' => 'https://api.example.com',
        'notification_channel_ids' => [$channel->id],
    ])->assertCreated()
        ->assertJsonPath('data.notification_channel_ids', [$channel->id]);

    $id = $response->json('data.id');

    ($this->api)()->getJson("/api/v1/monitors/{$id}")->assertJsonPath('data.notification_channel_ids', [$channel->id]);

    // Leaving the field out keeps the channels; null or [] goes back to the defaults.
    ($this->api)()->putJson("/api/v1/monitors/{$id}", ['name' => 'API v2'])->assertJsonPath('data.notification_channel_ids', [$channel->id]);
    ($this->api)()->putJson("/api/v1/monitors/{$id}", ['notification_channel_ids' => null])->assertJsonPath('data.notification_channel_ids', []);
});

it('refuses channels of other organizations', function (): void {
    $foreign = NotificationChannel::factory()->create();

    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'API',
        'url' => 'https://api.example.com',
        'notification_channel_ids' => [$foreign->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('notification_channel_ids');

    expect(Monitor::query()->withoutOrganization()->where('name', 'API')->exists())->toBeFalse();
});

it('turns off the channels a downgrade no longer includes, and back on after an upgrade', function (): void {
    $pagerDuty = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::PAGERDUTY, ['routing_key' => str_repeat('d', 32)])->create();
    $turnedOff = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::OPSGENIE, ['api_key' => str_repeat('e', 36), 'region' => 'eu'])->create(['is_enabled' => false]);
    $slack = NotificationChannel::factory()->forOrganization($this->organization)->create();

    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');
    event(new OrganizationSubscriptionChanged($this->organization, null));

    expect($pagerDuty->fresh())->is_enabled->toBeFalse()->disabled_reason->toBe('plan')
        ->and($turnedOff->fresh())->is_enabled->toBeFalse()->disabled_reason->toBeNull()
        ->and($slack->fresh()->is_enabled)->toBeTrue();

    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'pro-monthly');
    event(new OrganizationSubscriptionChanged($this->organization, null));

    expect($pagerDuty->fresh())->is_enabled->toBeTrue()->disabled_reason->toBeNull()
        ->and($turnedOff->fresh()->is_enabled)->toBeFalse();
});

it('forgets the channels of deleted organizations', function (): void {
    NotificationChannel::factory()->forOrganization($this->organization)->create();

    ($this->api)()->deleteJson("/api/v1/organizations/{$this->organization->id}")->assertSuccessful();

    expect(NotificationChannel::query()->withoutOrganization()->count())->toBe(0);
});

it('writes alerts in the organization language', function (): void {
    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'locale' => 'tr']);
    $channel = NotificationChannel::factory()->forOrganization($this->organization)
        ->ofType(NotificationChannelType::GOOGLE_CHAT, ['webhook_url' => 'https://chat.googleapis.com/v1/spaces/x/messages?key=k'])->create();
    Http::fake(['chat.googleapis.com/*' => Http::response('{}')]);

    $this->recorder->record($this->monitor, CheckResult::down('Timeout'));

    Http::assertSent(fn (Request $request) => str_contains($request['text'], '*[Çalışmıyor] Checkout*')
        && str_contains($request['text'], 'Checkout çalışmıyor.')
        && str_contains($request['text'], '*Neden:* Timeout'));
    expect($channel->fresh()->last_delivery_status)->toBe('success');
});
