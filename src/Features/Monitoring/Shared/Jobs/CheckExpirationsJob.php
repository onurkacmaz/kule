<?php

namespace Features\Monitoring\Shared\Jobs;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Support\Expirations\CertificateInspector;
use Features\Monitoring\Shared\Support\Expirations\DomainExpiryLookup;
use Features\Monitoring\Shared\Support\Expirations\ExpiryThresholds;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Webhooks\Shared\Support\WebhookDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reads when the TLS certificate and the domain registration of an HTTPS
 * monitor expire, and alerts as the date gets close.
 */
class CheckExpirationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * The registered domain the registry answered for, e.g. example.co.uk
     * for status.shop.example.co.uk.
     */
    private ?string $registeredDomain = null;

    public function __construct(public string $monitorId) {}

    public function handle(CertificateInspector $inspector, DomainExpiryLookup $lookup, AlertDispatcher $alerts, WebhookDispatcher $webhooks): void
    {
        /** @var Monitor|null $monitor */
        $monitor = Monitor::query()->withoutOrganization()->find($this->monitorId);
        $organization = $monitor ? Organization::query()->find($monitor->organization_id) : null;

        if (! $monitor || ! $organization || $monitor->is_paused || ! $monitor->isHttps()) {
            return;
        }

        $preferences = new OrganizationPreferences($organization);
        $host = (string) parse_url((string) $monitor->url, PHP_URL_HOST);
        $port = (int) (parse_url((string) $monitor->url, PHP_URL_PORT) ?: 443);

        if ($monitor->certificate_alert_days !== null) {
            $this->checkCertificate($monitor, $inspector, $host, $port);
        }

        if ($monitor->domain_alert_days !== null && ! filter_var($host, FILTER_VALIDATE_IP)) {
            $this->checkDomain($monitor, $lookup, $host);
        }

        $monitor->saveQuietly();

        foreach ($this->dueAlerts($monitor, $preferences) as [$alert, $event, $payload]) {
            $alerts->dispatchToTeamAndChannels($alert);
            $webhooks->dispatch($monitor->organization_id, $event, $payload);
        }
    }

    private function checkCertificate(Monitor $monitor, CertificateInspector $inspector, string $host, int $port): void
    {
        // Checked every hour for new monitors, every six hours after that.
        if ($monitor->certificate_checked_at?->gt(now()->subHours(6)->addMinute())) {
            return;
        }

        $monitor->certificate_checked_at = now();

        try {
            $certificate = $inspector->inspect($host, $port, $monitor->timeout_seconds);
        } catch (RuntimeException $exception) {
            $monitor->certificate_error = Str::limit($exception->getMessage(), 495);

            return;
        }

        // A renewed certificate starts its alerts over.
        if ($monitor->certificate_expires_at?->timestamp !== $certificate['expires_at']->timestamp) {
            $monitor->certificate_alerted_days = null;
        }

        $monitor->certificate_expires_at = $certificate['expires_at'];
        $monitor->certificate_issuer = $certificate['issuer'] === null ? null : Str::limit($certificate['issuer'], 250);
        $monitor->certificate_error = null;
    }

    private function checkDomain(Monitor $monitor, DomainExpiryLookup $lookup, string $host): void
    {
        // Registrations change rarely: once a day is enough.
        if ($monitor->domain_checked_at?->gt(now()->subHours(20))) {
            return;
        }

        $monitor->domain_checked_at = now();

        try {
            $domain = $lookup->lookup($host);
        } catch (RuntimeException $exception) {
            $monitor->domain_error = Str::limit($exception->getMessage(), 495);

            return;
        }

        if ($monitor->domain_expires_at?->timestamp !== $domain['expires_at']->timestamp) {
            $monitor->domain_alerted_days = null;
        }

        $this->registeredDomain = $domain['domain'];
        $monitor->domain_expires_at = $domain['expires_at'];
        $monitor->domain_registrar = $domain['registrar'] === null ? null : Str::limit($domain['registrar'], 250);
        $monitor->domain_error = null;
    }

    /**
     * @return list<array{0: Alert, 1: string, 2: array}>
     */
    private function dueAlerts(Monitor $monitor, OrganizationPreferences $preferences): array
    {
        $due = [];
        $host = (string) parse_url((string) $monitor->url, PHP_URL_HOST);

        foreach (['certificate', 'domain'] as $what) {
            $alertDays = $monitor->{"{$what}_alert_days"};
            $expiresAt = $monitor->{"{$what}_expires_at"};

            if ($alertDays === null || $expiresAt === null) {
                continue;
            }

            $daysLeft = self::daysLeft(CarbonImmutable::instance($expiresAt));
            $bucket = ExpiryThresholds::bucket($alertDays, $daysLeft);

            if (! ExpiryThresholds::shouldAlert($bucket, $monitor->{"{$what}_alerted_days"})) {
                continue;
            }

            $monitor->forceFill(["{$what}_alerted_days" => $bucket])->saveQuietly();

            $details = $what === 'certificate'
                ? ['days_left' => $daysLeft, 'expires_at' => $preferences->formatDateTime($expiresAt), 'issuer' => $monitor->certificate_issuer]
                : ['days_left' => $daysLeft, 'expires_at' => $preferences->formatDateTime($expiresAt), 'registrar' => $monitor->domain_registrar, 'domain' => $this->registeredDomain ?? $host];

            $due[] = [
                Alert::forMonitor(
                    $what === 'certificate' ? AlertKind::CERTIFICATE_EXPIRING : AlertKind::DOMAIN_EXPIRING,
                    $monitor,
                    null,
                    $preferences->formatDateTime(now()),
                    $details,
                    "{$what}:{$monitor->id}:{$expiresAt->toDateString()}",
                ),
                "{$what}.expiring",
                [
                    'monitor' => ['id' => $monitor->id, 'name' => $monitor->name, 'url' => $monitor->url],
                    $what => [
                        'expires_at' => $expiresAt->toIso8601String(),
                        'days_left' => $daysLeft,
                        $what === 'certificate' ? 'issuer' : 'registrar' => $what === 'certificate' ? $monitor->certificate_issuer : $monitor->domain_registrar,
                    ],
                ],
            ];
        }

        return $due;
    }

    /**
     * Whole days left, rounded down; negative once expired.
     */
    public static function daysLeft(CarbonImmutable $expiresAt): int
    {
        return (int) floor(now()->startOfSecond()->diffInSeconds($expiresAt->startOfSecond(), false) / 86400);
    }
}
