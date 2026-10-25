<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;

/**
 * Slack incoming webhooks: a coloured attachment with the facts as fields.
 */
class SlackDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $url = (string) $channel->config['webhook_url'];

        $title = $message->link
            ? '*<'.$message->link.'|'.$this->escape($message->title).'>*'
            : '*'.$this->escape($message->title).'*';

        $blocks = [
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $title."\n".$this->escape($message->summary)]],
        ];

        $fields = [];
        foreach (array_slice($message->facts, 0, 10, true) as $label => $value) {
            $fields[] = ['type' => 'mrkdwn', 'text' => '*'.$this->escape($label).'*'."\n".$this->escape($value)];
        }

        if ($fields !== []) {
            $blocks[] = ['type' => 'section', 'fields' => $fields];
        }

        if ($message->acknowledgeLink) {
            $blocks[] = ['type' => 'actions', 'elements' => [[
                'type' => 'button',
                'style' => 'primary',
                'text' => ['type' => 'plain_text', 'text' => $message->acknowledgeLabel],
                'url' => $message->acknowledgeLink,
            ]]];
        }

        $this->request($url, fn ($http) => $http->post($url, [
            'text' => $message->title.': '.$message->summary,
            'attachments' => [['color' => $message->color(), 'blocks' => $blocks]],
        ]));
    }

    private function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
