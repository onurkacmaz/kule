<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Enums\AlertKind;

/**
 * Phone calls through the organization's own Twilio account: the alert's
 * summary is read out twice. Only outages, escalations and tests ring a phone; warnings
 * and recoveries do not wake anyone.
 */
class TwilioVoiceDriver implements ChannelDriver
{
    use SendsHttpRequests;

    /**
     * Twilio language and voice of each application locale.
     */
    private const array VOICES = [
        'tr' => ['tr-TR', 'Polly.Filiz'],
        'en' => ['en-US', 'Polly.Joanna'],
    ];

    public static function rings(AlertMessage $message): bool
    {
        return $message->severity() === 'critical' || $message->kind === AlertKind::TEST;
    }

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        if (! self::rings($message)) {
            return;
        }

        $config = $channel->config;
        $url = 'https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode((string) $config['account_sid']).'/Calls.json';
        $twiml = $this->twiml($message);

        $failures = [];

        foreach ((array) $config['to'] as $number) {
            try {
                $this->request($url, fn ($http) => $http
                    ->withBasicAuth((string) $config['account_sid'], (string) $config['auth_token'])
                    ->asForm()
                    ->post($url, ['From' => $config['from'], 'To' => $number, 'Twiml' => $twiml]));
            } catch (ChannelDeliveryFailed $exception) {
                $failures[] = "{$number}: {$exception->getMessage()}";
            }
        }

        if ($failures !== []) {
            throw new ChannelDeliveryFailed(implode('; ', $failures));
        }
    }

    private function twiml(AlertMessage $message): string
    {
        [$language, $voice] = self::VOICES[$message->locale] ?? self::VOICES['en'];
        // The summary only: URLs and timestamps do not read out well.
        $say = sprintf('<Say language="%s" voice="%s">%s</Say>', $language, $voice, htmlspecialchars($message->summary, ENT_XML1 | ENT_QUOTES, 'UTF-8'));

        return '<?xml version="1.0" encoding="UTF-8"?><Response>'.$say.'<Pause length="1"/>'.$say.'</Response>';
    }
}
