<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;

/**
 * Telegram bots: a message to a chat, group or channel the bot is in.
 */
class TelegramDriver implements ChannelDriver
{
    use SendsHttpRequests;

    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        $url = 'https://api.telegram.org/bot'.$channel->config['bot_token'].'/sendMessage';

        $lines = ['<b>'.$this->escape($message->title).'</b>', $this->escape($message->summary), ''];
        foreach ($message->facts as $label => $value) {
            $lines[] = '<b>'.$this->escape($label).':</b> '.$this->escape($value);
        }
        if ($message->link) {
            $lines[] = '<a href="'.$this->escape($message->link).'">'.$this->escape($message->linkLabel).'</a>';
        }

        $this->request($url, fn ($http) => $http->post($url, array_filter([
            'chat_id' => $channel->config['chat_id'],
            'text' => implode("\n", $lines),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $message->acknowledgeLink
                ? ['inline_keyboard' => [[['text' => $message->acknowledgeLabel, 'url' => $message->acknowledgeLink]]]]
                : null,
        ], fn ($value) => $value !== null)));
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
