<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;

/**
 * Google Chat space webhooks: a formatted text message.
 */
class GoogleChatDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $url = (string) $channel->config['webhook_url'];

        $lines = ['*'.$message->title.'*', $message->summary, ''];
        foreach ($message->facts as $label => $value) {
            $lines[] = "*{$label}:* {$value}";
        }
        if ($message->acknowledgeLink) {
            $lines[] = '<'.$message->acknowledgeLink.'|'.$message->acknowledgeLabel.'>';
        }
        if ($message->link) {
            $lines[] = '<'.$message->link.'|'.$message->linkLabel.'>';
        }

        $this->request($url, fn ($http) => $http->post($url, ['text' => implode("\n", $lines)]));
    }
}
