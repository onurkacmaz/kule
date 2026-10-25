<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\AlertMessage;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;

interface ChannelDriver
{
    /**
     * @throws ChannelDeliveryFailed
     */
    public function send(NotificationChannel $channel, AlertMessage $message): void;
}
