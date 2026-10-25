<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Illuminate\Support\Str;

/**
 * Discord webhooks: an embed in the severity's colour.
 */
class DiscordDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $url = (string) $channel->config['webhook_url'];

        $fields = [];
        foreach (array_slice($message->facts, 0, 25, true) as $label => $value) {
            $fields[] = ['name' => Str::limit($label, 250), 'value' => Str::limit($value === '' ? '-' : $value, 1000), 'inline' => true];
        }

        $this->request($url, fn ($http) => $http->post($url, [
            'username' => config('app.name'),
            'embeds' => [array_filter([
                'title' => Str::limit($message->title, 250),
                'description' => Str::limit($message->summary, 3500).($message->acknowledgeLink ? "\n\n[{$message->acknowledgeLabel}]({$message->acknowledgeLink})" : ''),
                'url' => $message->link,
                'color' => hexdec(ltrim($message->color(), '#')),
                'fields' => $fields,
                'timestamp' => now()->toIso8601String(),
            ], fn ($value) => $value !== null)],
            // Never ping @everyone or roles from monitored content.
            'allowed_mentions' => ['parse' => []],
        ]));
    }
}
