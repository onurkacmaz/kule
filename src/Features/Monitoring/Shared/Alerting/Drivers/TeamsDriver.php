<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;

/**
 * Microsoft Teams workflow webhooks: an Adaptive Card.
 */
class TeamsDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $url = (string) $channel->config['webhook_url'];

        $facts = [];
        foreach ($message->facts as $label => $value) {
            $facts[] = ['title' => $label, 'value' => $value];
        }

        $card = [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type' => 'AdaptiveCard',
            'version' => '1.4',
            'body' => array_values(array_filter([
                ['type' => 'TextBlock', 'size' => 'Medium', 'weight' => 'Bolder', 'wrap' => true, 'text' => $message->title, 'color' => $this->color($message)],
                ['type' => 'TextBlock', 'wrap' => true, 'text' => $message->summary],
                $facts !== [] ? ['type' => 'FactSet', 'facts' => $facts] : null,
            ])),
            'actions' => array_values(array_filter([
                $message->acknowledgeLink ? ['type' => 'Action.OpenUrl', 'title' => $message->acknowledgeLabel, 'url' => $message->acknowledgeLink] : null,
                $message->link ? ['type' => 'Action.OpenUrl', 'title' => $message->linkLabel, 'url' => $message->link] : null,
            ])),
        ];

        $this->request($url, fn ($http) => $http->post($url, [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => $card,
            ]],
        ]));
    }

    private function color(AlertMessage $message): string
    {
        return match ($message->severity()) {
            'critical' => 'Attention',
            'warning' => 'Warning',
            'success' => 'Good',
            default => 'Accent',
        };
    }
}
