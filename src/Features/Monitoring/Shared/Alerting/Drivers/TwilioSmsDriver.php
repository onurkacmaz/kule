<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Illuminate\Support\Str;

/**
 * SMS through the organization's own Twilio account, one message per number.
 */
class TwilioSmsDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $config = $channel->config;
        $url = 'https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode((string) $config['account_sid']).'/Messages.json';
        $body = Str::limit($message->title.': '.$message->summary.($message->link ? ' '.$message->link : ''), 320);

        $failures = [];

        foreach ((array) $config['to'] as $number) {
            try {
                $this->request($url, fn ($http) => $http
                    ->withBasicAuth((string) $config['account_sid'], (string) $config['auth_token'])
                    ->asForm()
                    ->post($url, ['From' => $config['from'], 'To' => $number, 'Body' => $body]));
            } catch (ChannelDeliveryFailed $exception) {
                $failures[] = "{$number}: {$exception->getMessage()}";
            }
        }

        if ($failures !== []) {
            throw new ChannelDeliveryFailed(implode('; ', $failures));
        }
    }
}
