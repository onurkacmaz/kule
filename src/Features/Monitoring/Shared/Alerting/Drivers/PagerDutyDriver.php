<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Enums\AlertKind;
use Illuminate\Support\Str;

/**
 * PagerDuty Events API v2: problems trigger an incident, recoveries resolve
 * it (same dedup key). A test triggers and resolves at once.
 */
class PagerDutyDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public const string URL = 'https://events.pagerduty.com/v2/enqueue';

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $routingKey = (string) $channel->config['routing_key'];

        if ($message->isResolution()) {
            $this->enqueue(['routing_key' => $routingKey, 'event_action' => 'resolve', 'dedup_key' => $message->dedupKey]);

            return;
        }

        $this->enqueue(array_filter([
            'routing_key' => $routingKey,
            'event_action' => 'trigger',
            'dedup_key' => $message->dedupKey,
            'payload' => [
                'summary' => Str::limit($message->title.': '.$message->summary, 1000),
                'source' => (string) config('app.name'),
                'severity' => $message->severity(),
                'timestamp' => now()->toIso8601String(),
                'custom_details' => $message->facts,
            ],
            'links' => $message->link ? [['href' => $message->link, 'text' => $message->linkLabel]] : null,
        ]));

        if ($message->kind === AlertKind::TEST) {
            $this->enqueue(['routing_key' => $routingKey, 'event_action' => 'resolve', 'dedup_key' => $message->dedupKey]);
        }
    }

    private function enqueue(array $event): void
    {
        $this->request(self::URL, fn ($http) => $http->post(self::URL, $event));
    }
}
