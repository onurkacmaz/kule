<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDelivery;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Support\AcknowledgementLink;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\SubscriptionInterface;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // A pair made for this run: no key material is kept in the repository.
    $vapid = VAPID::createVapidKeys();

    config([
        'monitoring.webpush.public_key' => $vapid['publicKey'],
        'monitoring.webpush.private_key' => $vapid['privateKey'],
        'monitoring.webpush.subject' => 'mailto:alerts@kule.watch',
    ]);

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Checkout', 'url' => 'https://shop.example.com/health']);
    $this->incident = Incident::factory()->forMonitor($this->monitor)->create(['cause' => 'Unexpected HTTP status 503.']);
    $this->down = Alert::forMonitor(AlertKind::MONITOR_DOWN, $this->monitor, $this->incident, '2026-10-25 09:00:00 UTC', ['cause' => 'Unexpected HTTP status 503.']);
    $this->channel = fn (array $config = []) => NotificationChannel::factory()->forOrganization($this->organization)->ofType(NotificationChannelType::PUSH, $config)->create();
    $this->deliver = fn (NotificationChannel $channel, Alert $alert) => app(AlertDelivery::class)->deliver($channel, $alert);

    // The Web Push sender is swapped out through its container binding, so
    // nothing leaves the test.
    $this->webPush = new FakeWebPush;
    $this->app->bind(WebPush::class, fn () => $this->webPush);
});

it('notifies every device of the chosen people once', function (): void {
    $phone = PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $tablet = PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $bystander = MonitoringFixtures::member($this->organization);
    PushSubscription::factory()->forUser($bystander, $this->organization)->create();

    $channel = ($this->channel)(['user_ids' => [$this->owner->id]]);
    ($this->deliver)($channel, $this->down);

    $endpoints = array_map(fn (array $queued) => $queued[0]->getEndpoint(), $this->webPush->queued);

    expect($this->webPush->queued)->toHaveCount(2)
        ->and($endpoints)->toEqualCanonicalizing([$phone->endpoint, $tablet->endpoint])
        ->and(json_decode($this->webPush->queued[0][1], true))->toBe([
            'title' => 'Checkout is down.',
            'body' => 'Unexpected HTTP status 503.',
            'url' => rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/incidents/'.$this->incident->id,
            'acknowledge_url' => AcknowledgementLink::url($this->incident->id),
            'acknowledge_label' => 'Acknowledge',
            'tag' => 'incident:'.$this->incident->id,
        ]);

    expect(PushSubscription::query()->withoutOrganization()->whereKey($phone->id)->value('last_used_at'))->not->toBeNull();
});

it('addresses the people who manage incidents when none was chosen', function (): void {
    PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $bystander = MonitoringFixtures::member($this->organization);
    $bystanderPhone = PushSubscription::factory()->forUser($bystander, $this->organization)->create();

    ($this->deliver)(($this->channel)(), $this->down);

    $endpoints = array_map(fn (array $queued) => $queued[0]->getEndpoint(), $this->webPush->queued);

    expect($this->webPush->queued)->toHaveCount(1)
        ->and($endpoints)->not->toContain($bystanderPhone->endpoint);
});

it('stops notifying a member who was removed from the organization', function (): void {
    $member = MonitoringFixtures::member($this->organization);
    PushSubscription::factory()->forUser($member, $this->organization)->create();
    $channel = ($this->channel)(['user_ids' => [$member->id]]);

    ($this->deliver)($channel, $this->down);
    expect($this->webPush->queued)->toHaveCount(1);

    $this->organization->removeUser($member);

    ($this->deliver)($channel->fresh(), $this->down);
    expect($this->webPush->queued)->toHaveCount(1);
});

it('removes a gone subscription without failing the channel', function (): void {
    $phone = PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $this->webPush->willFail($phone->endpoint, 410);
    $channel = ($this->channel)();

    ($this->deliver)($channel, $this->down);

    expect(PushSubscription::query()->withoutOrganization()->whereKey($phone->id)->exists())->toBeFalse()
        ->and(PushSubscription::query()->withoutOrganization()->count())->toBe(1)
        ->and($channel->fresh()->last_delivery_status)->toBe('success');
});

it('fails the delivery only when every device failed', function (): void {
    $phone = PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $tablet = PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $this->webPush->willFail($phone->endpoint, 500);

    $channel = ($this->channel)();
    ($this->deliver)($channel, $this->down);

    expect($channel->fresh()->last_delivery_status)->toBe('success');

    $this->webPush->willFail($tablet->endpoint, 500);

    expect(fn () => ($this->deliver)($channel->fresh(), $this->down))->toThrow(ChannelDeliveryFailed::class);
});

it('keeps the payload under three kilobytes', function (): void {
    PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $huge = Alert::forMonitor(AlertKind::MONITOR_DOWN, $this->monitor, $this->incident, '2026-10-25 09:00:00 UTC', [
        'cause' => 'Timeout: '.str_repeat('the response never arrived. ', 400),
    ]);

    ($this->deliver)(($this->channel)(), $huge);

    $payload = (string) $this->webPush->queued[0][1];

    expect(strlen($payload))->toBeLessThan(3072)
        ->and(json_decode($payload, true)['title'])->toBe('Checkout is down.');
});

it('holds back everything but critical alerts in quiet hours', function (): void {
    $this->travelTo(now()->setTime(12, 0));
    PushSubscription::factory()->forUser($this->owner, $this->organization)->create();
    $channel = ($this->channel)();
    $channel->update(['quiet_hours' => ['start' => '00:00', 'end' => '23:59', 'timezone' => 'UTC']]);

    $degraded = Alert::forMonitor(AlertKind::MONITOR_DEGRADED, $this->monitor, null, '2026-10-25 09:00:00 UTC', ['response_time_ms' => 900, 'threshold_ms' => 500]);

    app(AlertDispatcher::class)->send($degraded, [$channel->fresh()]);
    expect($this->webPush->queued)->toBeEmpty();

    app(AlertDispatcher::class)->send($this->down, [$channel->fresh()]);
    expect($this->webPush->queued)->toHaveCount(1);
});

/**
 * The Web Push sender of the tests: records what was queued and answers
 * with the configured status instead of talking to a push service.
 */
final class FakeWebPush extends WebPush
{
    /** @var list<array{0: SubscriptionInterface, 1: string|null}> */
    public array $queued = [];

    /** @var array<string, MessageSentReport> */
    public array $reports = [];

    /** How many queued notifications flush() has already answered. */
    private int $flushed = 0;

    public function __construct() {}

    public function queueNotification(SubscriptionInterface $subscription, ?string $payload = null, array $options = [], array $auth = []): void
    {
        $this->queued[] = [$subscription, $payload];
    }

    public function flush(?int $batchSize = null): Generator
    {
        for (; $this->flushed < count($this->queued); $this->flushed++) {
            $endpoint = $this->queued[$this->flushed][0]->getEndpoint();

            yield $this->reports[$endpoint] ?? $this->report($endpoint);
        }
    }

    /**
     * Make the next send to the endpoint answer with this status.
     */
    public function willFail(string $endpoint, int $status): void
    {
        $this->reports[$endpoint] = $this->report($endpoint, $status);
    }

    private function report(string $endpoint, int $status = 200): MessageSentReport
    {
        return new MessageSentReport(
            new Request('POST', $endpoint),
            new Response($status),
            $status < 400,
            $status < 400 ? 'OK' : "HTTP {$status}",
        );
    }
}
