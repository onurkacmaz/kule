<?php

use Features\Monitoring\Shared\Support\WebPushClient;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Tests\TestCase;

uses(TestCase::class);

// These tests build the real sender: everywhere else it is swapped out through
// its container binding, which once hid a crash on the very first real send.

beforeEach(function (): void {
    // A pair made for this run: no key material is kept in the repository.
    $vapid = VAPID::createVapidKeys();

    config([
        'monitoring.webpush.public_key' => $vapid['publicKey'],
        'monitoring.webpush.private_key' => $vapid['privateKey'],
        'monitoring.webpush.subject' => 'mailto:alerts@kule.watch',
    ]);
});

it('builds the real sender from the configured key pair', function (): void {
    expect(WebPushClient::enabled())->toBeTrue()
        ->and(WebPushClient::make())->toBeInstanceOf(WebPush::class);
});

it('encrypts and signs a message for a browser-shaped subscription', function (): void {
    $base64Url = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

    // What a browser hands over: an uncompressed P-256 point and 16 random auth bytes.
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $point = openssl_pkey_get_details($key)['ec'];
    $public = "\x04".str_pad($point['x'], 32, "\0", STR_PAD_LEFT).str_pad($point['y'], 32, "\0", STR_PAD_LEFT);

    $sender = WebPushClient::make();
    // Nothing listens on the discard port: the report fails on the connection,
    // after the message was encrypted and signed.
    $sender->queueNotification(
        new Subscription('https://127.0.0.1:9/push', $base64Url($public), $base64Url(random_bytes(16)), 'aes128gcm'),
        '{"title":"Checkout is down."}',
    );

    $reports = iterator_to_array($sender->flush());

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->isSuccess())->toBeFalse()
        ->and($reports[0]->getReason())->toContain('cURL error');
});

it('is off and still builds a sender without keys', function (): void {
    config(['monitoring.webpush.public_key' => null, 'monitoring.webpush.private_key' => null]);

    expect(WebPushClient::enabled())->toBeFalse()
        ->and(WebPushClient::make())->toBeInstanceOf(WebPush::class);
});

it('is off for a key that is not a valid pair', function (): void {
    config(['monitoring.webpush.public_key' => 'not-a-key']);

    expect(WebPushClient::enabled())->toBeFalse();
});
