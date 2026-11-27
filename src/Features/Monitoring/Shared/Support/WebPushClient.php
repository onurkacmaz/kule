<?php

namespace Features\Monitoring\Shared\Support;

use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

/**
 * The Web Push sender: the VAPID key pair the server was given, and whether
 * push is on at all (see the WEBPUSH_* environment keys; `php artisan
 * webpush:keys` generates the pair).
 */
class WebPushClient
{
    public static function enabled(): bool
    {
        return self::vapid() !== null;
    }

    /**
     * The VAPID configuration the server signs its push messages with, or null
     * when the key pair is missing or invalid.
     *
     * @return array{subject: string, publicKey: string, privateKey: string}|null
     */
    public static function vapid(): ?array
    {
        $publicKey = (string) config('monitoring.webpush.public_key');
        $privateKey = (string) config('monitoring.webpush.private_key');
        $subject = (string) config('monitoring.webpush.subject');

        if ($publicKey === '' || $privateKey === '' || $subject === '') {
            return null;
        }

        try {
            return VAPID::validate([
                'subject' => $subject,
                'publicKey' => $publicKey,
                'privateKey' => $privateKey,
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The sender, signing with the configured key pair.
     *
     * The library validates the VAPID keys itself and wants them as they were
     * given (URL-safe base64): `vapid()` returns them already decoded, so it
     * only decides whether push is on and the original values go on to the
     * library.
     */
    public static function make(): WebPush
    {
        if (self::vapid() === null) {
            return new WebPush;
        }

        return new WebPush([
            'VAPID' => [
                'subject' => (string) config('monitoring.webpush.subject'),
                'publicKey' => (string) config('monitoring.webpush.public_key'),
                'privateKey' => (string) config('monitoring.webpush.private_key'),
            ],
        ]);
    }
}
