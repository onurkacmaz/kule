<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDelivery;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// The other push tests swap the sender through its container binding. This one
// leaves it alone: the alert goes through the container, the driver and the real
// Web Push library, which once failed on its first real send ("Invalid data
// provided") without any test noticing.

it('delivers through the real sender: the message is encrypted and signed, then only the connection fails', function (): void {
    $vapid = VAPID::createVapidKeys();
    config([
        'monitoring.webpush.public_key' => $vapid['publicKey'],
        'monitoring.webpush.private_key' => $vapid['privateKey'],
        'monitoring.webpush.subject' => 'mailto:alerts@kule.watch',
    ]);

    $base64Url = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    // What a browser hands over: an uncompressed P-256 point and 16 random auth bytes.
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $point = openssl_pkey_get_details($key)['ec'];
    $public = "\x04".str_pad($point['x'], 32, "\0", STR_PAD_LEFT).str_pad($point['y'], 32, "\0", STR_PAD_LEFT);

    [$owner, $organization] = MonitoringFixtures::organization('pro-monthly');
    $endpoint = 'https://127.0.0.1:9/push/device';
    PushSubscription::factory()->forUser($owner, $organization)->create([
        'endpoint' => $endpoint,
        'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
        'p256dh' => $base64Url($public),
        'auth' => $base64Url(random_bytes(16)),
    ]);

    $monitor = Monitor::factory()->forOrganization($organization)->create(['name' => 'Checkout', 'url' => 'https://shop.example.com/health']);
    $incident = Incident::factory()->forMonitor($monitor)->create(['cause' => 'Unexpected HTTP status 503.']);
    $alert = Alert::forMonitor(AlertKind::MONITOR_DOWN, $monitor, $incident, '2026-10-25 09:00:00 UTC', ['cause' => 'Unexpected HTTP status 503.']);
    $channel = NotificationChannel::factory()->forOrganization($organization)->ofType(NotificationChannelType::PUSH, ['user_ids' => [$owner->id]])->create();

    try {
        app(AlertDelivery::class)->deliver($channel, $alert);
        $message = null;
    } catch (ChannelDeliveryFailed $exception) {
        $message = $exception->getMessage();
    }

    // Nothing listens on the discard port, so the one device fails on the connection:
    // a failure of encryption or signing would have said so (or thrown something else).
    expect($message)->not->toBeNull()
        ->toContain('127.0.0.1')
        ->toContain('cURL error')
        ->not->toContain('Invalid data');
});
