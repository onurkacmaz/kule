<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Enums\AlertKind;
use Illuminate\Support\Str;

/**
 * Opsgenie Alert API: problems create an alert (aliased by the dedup key),
 * recoveries close it. A test creates and closes one.
 */
class OpsgenieDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $base = ($channel->config['region'] ?? 'us') === 'eu' ? 'https://api.eu.opsgenie.com' : 'https://api.opsgenie.com';
        $headers = ['Authorization' => 'GenieKey '.$channel->config['api_key']];

        if (! $message->isResolution()) {
            $url = "{$base}/v2/alerts";
            $this->request($url, fn ($http) => $http->withHeaders($headers)->post($url, [
                'message' => Str::limit($message->title, 125),
                'alias' => Str::limit($message->dedupKey, 500, ''),
                'description' => Str::limit($message->plainText(), 14000),
                'priority' => match ($message->severity()) {
                    'critical' => 'P1',
                    'warning' => 'P3',
                    default => 'P5',
                },
                'source' => (string) config('app.name'),
                'details' => $message->facts,
            ]));
        }

        if ($message->isResolution() || $message->kind === AlertKind::TEST) {
            $url = "{$base}/v2/alerts/".rawurlencode(Str::limit($message->dedupKey, 500, '')).'/close?identifierType=alias';
            $this->request($url, fn ($http) => $http->withHeaders($headers)->post($url, [
                'source' => (string) config('app.name'),
                'note' => $message->summary,
            ]));
        }
    }
}
