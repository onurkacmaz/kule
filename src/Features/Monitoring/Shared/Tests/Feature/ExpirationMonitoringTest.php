<?php

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Jobs\CheckExpirationsJob;
use Features\Monitoring\Shared\Notifications\MonitorAlertNotification;
use Features\Monitoring\Shared\Support\Expirations\CertificateInspector;
use Features\Monitoring\Shared\Support\Expirations\ExpiryThresholds;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Webhooks\Infrastructure\Eloquent\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Shop', 'url' => 'https://shop.example.com/health']);
    $this->certificate = CarbonImmutable::now()->addDays(40);
    $this->app->instance(CertificateInspector::class, new class($this) extends CertificateInspector
    {
        public function __construct(private $test) {}

        public function inspect(string $host, int $port = 443, int $timeout = 10): array
        {
            $this->test->inspected[] = "{$host}:{$port}";

            return ['expires_at' => $this->test->certificate, 'issuer' => "Let's Encrypt"];
        }
    });
    $this->inspected = [];
});

it('alerts when the certificate gets close to expiring, once per threshold', function (): void {
    Notification::fake();
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();

    dispatch_sync(new CheckExpirationsJob($this->monitor->id));

    expect($this->monitor->fresh())
        ->certificate_expires_at->timestamp->toBe($this->certificate->timestamp)
        ->certificate_issuer->toBe("Let's Encrypt")
        ->certificate_alerted_days->toBeNull();
    Notification::assertNothingSent();

    $run = function (int $daysLater): void {
        $this->travelTo(CarbonImmutable::now()->addDays($daysLater));
        dispatch_sync(new CheckExpirationsJob($this->monitor->id));
    };

    $run(27); // 13 days left: within 14
    $run(1);  // 12 days left: same threshold, no new alert
    $run(6);  // 6 days left: the 7-day threshold

    Notification::assertSentToTimes($this->owner, MonitorAlertNotification::class, 2);
    Notification::assertSentTo($this->owner, MonitorAlertNotification::class, function (MonitorAlertNotification $notification, array $channels, $notifiable) {
        $mail = $notification->toMail($notifiable);

        return $notification->alert->details['days_left'] === 13
            && $mail->subject === '[Certificate] Shop'
            && $mail->introLines[0] === 'The TLS certificate of Shop expires in 13 days.'
            && in_array("Issuer: Let's Encrypt", $mail->introLines, true);
    });
    expect(Queue::pushed(DeliverAlertJob::class))->toHaveCount(2)
        ->and($this->monitor->fresh()->certificate_alerted_days)->toBe(7);
});

it('starts over when the certificate is renewed', function (): void {
    Notification::fake();
    $this->travelTo(CarbonImmutable::now()->addDays(35));
    dispatch_sync(new CheckExpirationsJob($this->monitor->id));
    expect($this->monitor->fresh()->certificate_alerted_days)->toBe(7);

    $this->certificate = CarbonImmutable::now()->addDays(90);
    $this->travel(7)->hours();
    dispatch_sync(new CheckExpirationsJob($this->monitor->id));

    expect($this->monitor->fresh()->certificate_alerted_days)->toBeNull();
    Notification::assertSentToTimes($this->owner, MonitorAlertNotification::class, 1);
});

it('sends the expiring webhook', function (): void {
    Http::fake(['hooks.example.com/*' => Http::response()]);
    Webhook::factory()->forOrganization($this->organization)->withEvents(['certificate.*'])->create(['url' => 'https://hooks.example.com/x']);
    $this->certificate = CarbonImmutable::now()->addDays(2);

    dispatch_sync(new CheckExpirationsJob($this->monitor->id));

    Http::assertSent(fn (Request $request) => $request['event'] === 'certificate.expiring'
        && $request['data']['certificate']['days_left'] === 2);
});

it('records why the certificate could not be read', function (): void {
    $this->app->instance(CertificateInspector::class, new class extends CertificateInspector
    {
        public function inspect(string $host, int $port = 443, int $timeout = 10): array
        {
            throw new RuntimeException('TLS connection failed: refused');
        }
    });

    dispatch_sync(new CheckExpirationsJob($this->monitor->id));

    expect($this->monitor->fresh())->certificate_error->toBe('TLS connection failed: refused')
        ->certificate_checked_at->not->toBeNull();
});

it('looks up the domain registration through rdap', function (): void {
    Notification::fake();
    $this->monitor->forceFill(['url' => 'https://status.shop.example.co.uk', 'domain_alert_days' => 30, 'certificate_alert_days' => null])->save();
    Http::fake([
        'rdap.org/domain/status.shop.example.co.uk' => Http::response(null, 404),
        'rdap.org/domain/shop.example.co.uk' => Http::response(null, 404),
        'rdap.org/domain/example.co.uk' => Http::response([
            'events' => [['eventAction' => 'registration', 'eventDate' => '2010-01-01T00:00:00Z'], ['eventAction' => 'expiration', 'eventDate' => now()->addDays(20)->toIso8601String()]],
            'entities' => [['roles' => ['registrar'], 'vcardArray' => ['vcard', [['version', [], 'text', '4.0'], ['fn', [], 'text', 'Example Registrar Ltd']]]]],
        ]),
    ]);

    dispatch_sync(new CheckExpirationsJob($this->monitor->id));

    expect($this->monitor->fresh())
        ->domain_registrar->toBe('Example Registrar Ltd')
        ->domain_alerted_days->toBe(30)
        ->and($this->inspected)->toBe([]);
    Notification::assertSentTo($this->owner, MonitorAlertNotification::class, fn ($notification, $channels, $notifiable) => $notification->toMail($notifiable)->introLines[0] === 'The domain example.co.uk expires in 20 days.');
});

it('dispatches the checks of https monitors only', function (): void {
    Queue::fake();
    Monitor::factory()->forOrganization($this->organization)->create(['url' => 'http://plain.example.com']);
    Monitor::factory()->forOrganization($this->organization)->create(['url' => 'https://off.example.com', 'certificate_alert_days' => null]);
    Monitor::factory()->forOrganization($this->organization)->heartbeat()->create();
    Monitor::factory()->forOrganization($this->organization)->paused()->create(['url' => 'https://paused.example.com']);

    Artisan::call('monitors:check-expirations');

    Queue::assertPushed(CheckExpirationsJob::class, 1);
    Queue::assertPushed(CheckExpirationsJob::class, fn ($job) => $job->monitorId === $this->monitor->id);
});

it('shows the expirations and lets them be configured', function (): void {
    dispatch_sync(new CheckExpirationsJob($this->monitor->id));
    $api = $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);

    $api->getJson("/api/v1/monitors/{$this->monitor->id}")
        ->assertJsonPath('data.certificate.days_left', 40)
        ->assertJsonPath('data.certificate.issuer', "Let's Encrypt")
        ->assertJsonPath('data.certificate.alert_days', 14)
        ->assertJsonPath('data.domain.alert_days', null);

    $api->putJson("/api/v1/monitors/{$this->monitor->id}", ['certificate_alert_days' => 30, 'domain_alert_days' => 60])
        ->assertOk()
        ->assertJsonPath('data.certificate.alert_days', 30)
        ->assertJsonPath('data.domain.alert_days', 60);

    // Another URL means another certificate.
    $api->putJson("/api/v1/monitors/{$this->monitor->id}", ['url' => 'https://other.example.com'])
        ->assertJsonPath('data.certificate.expires_at', null);
});

it('computes the alert thresholds', function (int $alertDays, int $daysLeft, ?int $bucket): void {
    expect(ExpiryThresholds::bucket($alertDays, $daysLeft))->toBe($bucket);
})->with([
    [14, 20, null],
    [14, 14, 14],
    [14, 8, 14],
    [14, 7, 7],
    [14, 2, 3],
    [14, 1, 1],
    [14, 0, 0],
    [14, -3, 0],
    [5, 5, 5],
    [5, 4, 5],
]);
