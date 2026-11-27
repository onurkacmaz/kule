<?php

namespace Features\Monitoring\Shared\Alerting;

use Features\Monitoring\Shared\Alerting\Drivers\ChannelDriver;
use Features\Monitoring\Shared\Alerting\Drivers\DiscordDriver;
use Features\Monitoring\Shared\Alerting\Drivers\EmailDriver;
use Features\Monitoring\Shared\Alerting\Drivers\GoogleChatDriver;
use Features\Monitoring\Shared\Alerting\Drivers\OpsgenieDriver;
use Features\Monitoring\Shared\Alerting\Drivers\PagerDutyDriver;
use Features\Monitoring\Shared\Alerting\Drivers\PushDriver;
use Features\Monitoring\Shared\Alerting\Drivers\SlackDriver;
use Features\Monitoring\Shared\Alerting\Drivers\TeamsDriver;
use Features\Monitoring\Shared\Alerting\Drivers\TelegramDriver;
use Features\Monitoring\Shared\Alerting\Drivers\TwilioSmsDriver;
use Features\Monitoring\Shared\Alerting\Drivers\TwilioVoiceDriver;
use Features\Monitoring\Shared\Enums\NotificationChannelType;

/**
 * The driver of each channel type.
 */
class ChannelDrivers
{
    public function for(NotificationChannelType $type): ChannelDriver
    {
        return app(match ($type) {
            NotificationChannelType::EMAIL => EmailDriver::class,
            NotificationChannelType::SLACK => SlackDriver::class,
            NotificationChannelType::DISCORD => DiscordDriver::class,
            NotificationChannelType::TEAMS => TeamsDriver::class,
            NotificationChannelType::GOOGLE_CHAT => GoogleChatDriver::class,
            NotificationChannelType::TELEGRAM => TelegramDriver::class,
            NotificationChannelType::PAGERDUTY => PagerDutyDriver::class,
            NotificationChannelType::OPSGENIE => OpsgenieDriver::class,
            NotificationChannelType::SMS => TwilioSmsDriver::class,
            NotificationChannelType::VOICE => TwilioVoiceDriver::class,
            NotificationChannelType::PUSH => PushDriver::class,
        });
    }
}
