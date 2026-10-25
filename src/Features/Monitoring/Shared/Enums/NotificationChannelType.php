<?php

namespace Features\Monitoring\Shared\Enums;

/**
 * Where a notification channel delivers alerts.
 */
enum NotificationChannelType: string
{
    case EMAIL = 'email';
    case SLACK = 'slack';
    case DISCORD = 'discord';
    case TEAMS = 'teams';
    case GOOGLE_CHAT = 'google_chat';
    case TELEGRAM = 'telegram';
    case PAGERDUTY = 'pagerduty';
    case OPSGENIE = 'opsgenie';
    case SMS = 'sms';

    /**
     * Incident management tools and SMS are part of the paid plans.
     */
    public function isAdvanced(): bool
    {
        return in_array($this, [self::PAGERDUTY, self::OPSGENIE, self::SMS], true);
    }

    /**
     * Configuration keys that are credentials: never shown back in full, and
     * kept when an update leaves them out.
     *
     * @return list<string>
     */
    public function secretKeys(): array
    {
        return match ($this) {
            self::SLACK, self::DISCORD, self::TEAMS, self::GOOGLE_CHAT => ['webhook_url'],
            self::TELEGRAM => ['bot_token'],
            self::PAGERDUTY => ['routing_key'],
            self::OPSGENIE => ['api_key'],
            self::SMS => ['auth_token'],
            self::EMAIL => [],
        };
    }
}
