<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Notifications\ChannelAlertMail;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * E-mail addresses outside the team, e.g. a shared operations inbox.
 */
class EmailDriver implements ChannelDriver
{
    public function send(NotificationChannel $channel, AlertMessage $message): void
    {
        try {
            foreach ((array) $channel->config['addresses'] as $address) {
                Notification::route('mail', $address)->notifyNow(new ChannelAlertMail($message));
            }
        } catch (Throwable $exception) {
            throw new ChannelDeliveryFailed('The e-mail could not be sent: '.$exception->getMessage(), previous: $exception);
        }
    }
}
