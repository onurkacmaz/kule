<?php

namespace Features\Monitoring\Shared\Alerting;

use Carbon\CarbonInterval;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Support\AcknowledgementLink;

/**
 * Writes an alert in the given language.
 */
class AlertPresenter
{
    public function present(Alert $alert, string $locale): AlertMessage
    {
        $t = fn (string $key, array $replace = []) => __($key, $replace, $locale);
        $monitor = $alert->monitorName ?? '';
        $details = $alert->details;

        [$title, $summary] = match ($alert->kind) {
            AlertKind::MONITOR_DOWN => [$t('[Down] :monitor', ['monitor' => $monitor]), $t(':monitor is down.', ['monitor' => $monitor])],
            AlertKind::MONITOR_UP => [$t('[Up] :monitor', ['monitor' => $monitor]), $t(':monitor is back up.', ['monitor' => $monitor])],
            AlertKind::MONITOR_DEGRADED => [$t('[Slow] :monitor', ['monitor' => $monitor]), $t(':monitor is responding slowly.', ['monitor' => $monitor])],
            AlertKind::MONITOR_PERFORMANCE_RESTORED => [$t('[Normal] :monitor', ['monitor' => $monitor]), $t(':monitor responds normally again.', ['monitor' => $monitor])],
            AlertKind::CERTIFICATE_EXPIRING => [
                $t('[Certificate] :monitor', ['monitor' => $monitor]),
                trans_choice('{0} The TLS certificate of :monitor has expired.|{1} The TLS certificate of :monitor expires in 1 day.|[2,*] The TLS certificate of :monitor expires in :days days.', max(0, (int) ($details['days_left'] ?? 0)), ['monitor' => $monitor, 'days' => (int) ($details['days_left'] ?? 0)], $locale),
            ],
            AlertKind::DOMAIN_EXPIRING => [
                $t('[Domain] :monitor', ['monitor' => $monitor]),
                trans_choice('{0} The domain :domain has expired.|{1} The domain :domain expires in 1 day.|[2,*] The domain :domain expires in :days days.', max(0, (int) ($details['days_left'] ?? 0)), ['domain' => (string) ($details['domain'] ?? ''), 'days' => (int) ($details['days_left'] ?? 0)], $locale),
            ],
            AlertKind::INCIDENT_ESCALATED => [
                $t('[Escalated] :monitor', ['monitor' => $monitor]),
                $t('The incident on :monitor has not been acknowledged for :duration.', ['monitor' => $monitor, 'duration' => $this->duration((int) ($details['unacknowledged_seconds'] ?? 0), $locale)]),
            ],
            AlertKind::MONITOR_FLAPPING => [
                $t('[Flapping] :monitor', ['monitor' => $monitor]),
                $t(':monitor keeps going down and up. Its alerts are paused until it holds a state for :minutes minutes.', ['monitor' => $monitor, 'minutes' => (int) ($details['window_minutes'] ?? 30)]),
            ],
            AlertKind::MONITOR_STABLE => [
                $t('[Stable] :monitor', ['monitor' => $monitor]),
                $t(':monitor stopped flapping and is up.', ['monitor' => $monitor]),
            ],
            AlertKind::MONITOR_SLOWDOWN => [
                $t('[Slower than usual] :monitor', ['monitor' => $monitor]),
                $t(':monitor took :recent ms on average over the last hour, against :baseline ms over the previous 7 days.', ['monitor' => $monitor, 'recent' => (int) ($details['recent_ms'] ?? 0), 'baseline' => (int) ($details['baseline_ms'] ?? 0)]),
            ],
            AlertKind::TEST => [$t('Test notification from :app', ['app' => config('app.name')]), $t('Your channel works: this is a test alert.')],
        };

        return new AlertMessage(
            kind: $alert->kind,
            title: $title,
            summary: $summary,
            facts: $this->facts($alert, $locale),
            link: $this->link($alert),
            linkLabel: $alert->incidentId ? $t('View incident') : $t('View monitor'),
            dedupKey: $alert->dedupKey(),
            locale: $locale,
            acknowledgeLink: $alert->incidentId !== null && in_array($alert->kind, [AlertKind::MONITOR_DOWN, AlertKind::INCIDENT_ESCALATED], true)
                ? AcknowledgementLink::url($alert->incidentId)
                : null,
            acknowledgeLabel: $t('Acknowledge'),
        );
    }

    /**
     * @return array<string, string>
     */
    private function facts(Alert $alert, string $locale): array
    {
        $t = fn (string $key, array $replace = []) => __($key, $replace, $locale);
        $details = $alert->details;
        $facts = [];

        if ($alert->target !== null && $alert->kind !== AlertKind::TEST) {
            $facts[$t('Target')] = $alert->target;
        }

        switch ($alert->kind) {
            case AlertKind::MONITOR_DOWN:
                $facts[$t('Cause')] = (string) ($details['cause'] ?? $t('Unknown'));
                $facts[$t('Started at')] = $alert->occurredAt;
                break;
            case AlertKind::MONITOR_UP:
                $facts[$t('Recovered at')] = $alert->occurredAt;
                if (isset($details['downtime_seconds'])) {
                    $facts[$t('Downtime')] = $this->duration((int) $details['downtime_seconds'], $locale);
                }
                break;
            case AlertKind::MONITOR_DEGRADED:
            case AlertKind::MONITOR_PERFORMANCE_RESTORED:
                if (isset($details['response_time_ms'])) {
                    $facts[$t('Response time')] = $t(':ms ms', ['ms' => $details['response_time_ms']]);
                }
                if (isset($details['threshold_ms'])) {
                    $facts[$t('Threshold')] = $t(':ms ms', ['ms' => $details['threshold_ms']]);
                }
                $facts[$t('Time')] = $alert->occurredAt;
                break;
            case AlertKind::CERTIFICATE_EXPIRING:
            case AlertKind::DOMAIN_EXPIRING:
                if (isset($details['expires_at'])) {
                    $facts[$t('Expires at')] = (string) $details['expires_at'];
                }
                if (! empty($details['issuer'])) {
                    $facts[$t('Issuer')] = (string) $details['issuer'];
                }
                if (! empty($details['registrar'])) {
                    $facts[$t('Registrar')] = (string) $details['registrar'];
                }
                break;
            case AlertKind::INCIDENT_ESCALATED:
                if (isset($details['cause'])) {
                    $facts[$t('Cause')] = (string) $details['cause'];
                }
                if (isset($details['level'])) {
                    $facts[$t('Escalation step')] = (string) $details['level'];
                }
                $facts[$t('Started at')] = $alert->occurredAt;
                break;
            case AlertKind::MONITOR_FLAPPING:
                if (isset($details['incidents'])) {
                    $facts[$t('Outages')] = $t(':count in :minutes minutes', ['count' => (int) $details['incidents'], 'minutes' => (int) ($details['window_minutes'] ?? 30)]);
                }
                $facts[$t('Time')] = $alert->occurredAt;
                break;
            case AlertKind::MONITOR_STABLE:
            case AlertKind::MONITOR_SLOWDOWN:
            case AlertKind::TEST:
                $facts[$t('Time')] = $alert->occurredAt;
                break;
        }

        return $facts;
    }

    private function link(Alert $alert): ?string
    {
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        return match (true) {
            $alert->incidentId !== null => "{$base}/incidents/{$alert->incidentId}",
            $alert->monitorId !== null => "{$base}/monitors/{$alert->monitorId}",
            default => null,
        };
    }

    private function duration(int $seconds, string $locale): string
    {
        if ($seconds < 1) {
            return CarbonInterval::seconds(0)->locale($locale)->forHumans();
        }

        return CarbonInterval::seconds($seconds)->cascade()->locale($locale)->forHumans(['parts' => 2, 'join' => true]);
    }
}
