<?php

namespace Features\Monitoring\Shared\Enums;

/**
 * What an alert is about. Notification channels can subscribe to a subset.
 */
enum AlertKind: string
{
    case MONITOR_DOWN = 'monitor.down';
    case MONITOR_UP = 'monitor.up';
    case MONITOR_DEGRADED = 'monitor.degraded';
    case MONITOR_PERFORMANCE_RESTORED = 'monitor.performance_restored';
    case CERTIFICATE_EXPIRING = 'certificate.expiring';
    case DOMAIN_EXPIRING = 'domain.expiring';
    case INCIDENT_ESCALATED = 'incident.escalated';
    case TEST = 'test';

    /**
     * The kinds a channel can subscribe to (tests are always delivered).
     *
     * @return list<string>
     */
    public static function subscribable(): array
    {
        return array_values(array_map(
            fn (self $kind) => $kind->value,
            array_filter(self::cases(), fn (self $kind) => $kind !== self::TEST),
        ));
    }

    public function severity(): string
    {
        return match ($this) {
            self::MONITOR_DOWN, self::INCIDENT_ESCALATED => 'critical',
            self::MONITOR_DEGRADED, self::CERTIFICATE_EXPIRING, self::DOMAIN_EXPIRING => 'warning',
            self::MONITOR_UP, self::MONITOR_PERFORMANCE_RESTORED => 'success',
            self::TEST => 'info',
        };
    }

    /**
     * Whether the alert closes a problem an earlier alert opened, so incident
     * tools (PagerDuty, Opsgenie) can resolve it.
     */
    /**
     * Alerts a maintenance window silences.
     */
    public function isAboutAvailability(): bool
    {
        return in_array($this, [self::MONITOR_DOWN, self::MONITOR_UP, self::MONITOR_DEGRADED, self::MONITOR_PERFORMANCE_RESTORED, self::INCIDENT_ESCALATED], true);
    }

    public function isResolution(): bool
    {
        return in_array($this, [self::MONITOR_UP, self::MONITOR_PERFORMANCE_RESTORED], true);
    }
}
