<?php

namespace Features\StatusPage\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\UptimeCalculator;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Support\Collection;

/**
 * Builds the public view of a status page. Only what visitors should see is
 * exposed: no URLs, error messages or internal identifiers of the checks.
 */
class PublicStatusPageBuilder
{
    public const int HISTORY_DAYS = 30;

    public const int INCIDENT_DAYS = 7;

    public function __construct(
        private readonly UptimeCalculator $calculator
    ) {}

    public function build(StatusPage $page): array
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($page->organization_id);
        $preferences = new OrganizationPreferences($organization);

        /** @var Collection<int, Monitor> $monitors */
        $monitors = $page->monitors()->withoutOrganization()->where('is_paused', false)->get();
        $limits = new MonitoringLimits($organization);
        $history = $this->calculator->dailyFor($monitors->pluck('id'), self::HISTORY_DAYS, $preferences->timezone());

        return [
            'title' => $page->title,
            'slug' => $page->slug,
            'description' => $page->description,
            // Where the page is served besides its slug, e.g. for its canonical address.
            'custom_domain' => $page->hasActiveCustomDomain() && $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_CUSTOM_DOMAIN) ? $page->custom_domain : null,
            'status' => $this->overallStatus($monitors),
            'branding' => $this->branding($page, $limits, $preferences),
            'timezone' => $preferences->timezone(),
            'monitors' => $monitors->map(fn (Monitor $monitor) => [
                'id' => $monitor->id,
                'name' => $monitor->name,
                'status' => $this->monitorStatus($monitor),
                'uptime_percentage' => $this->calculator->stats($monitor, now()->subDays(self::HISTORY_DAYS), now())['uptime_percentage'],
                'history' => array_map(
                    fn (array $day) => ['date' => $day['date'], 'uptime_percentage' => $day['uptime_percentage']],
                    $history[$monitor->id],
                ),
            ])->values()->all(),
            'incidents' => $this->incidents($monitors),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     */
    private function overallStatus(Collection $monitors): string
    {
        $known = $monitors->reject(fn (Monitor $monitor) => $monitor->status === MonitorStatus::PENDING);

        if ($known->isEmpty()) {
            return 'unknown';
        }

        $down = $known->filter(fn (Monitor $monitor) => $monitor->status === MonitorStatus::DOWN)->count();
        $degraded = $known->contains(fn (Monitor $monitor) => $monitor->status === MonitorStatus::DEGRADED);

        return match (true) {
            $down === 0 && $degraded => 'degraded_performance',
            $down === 0 => 'operational',
            $down === $known->count() => 'major_outage',
            default => 'partial_outage',
        };
    }

    private function monitorStatus(Monitor $monitor): string
    {
        return match ($monitor->status) {
            MonitorStatus::UP => 'operational',
            MonitorStatus::DEGRADED => 'degraded',
            MonitorStatus::DOWN => 'outage',
            MonitorStatus::PENDING => 'unknown',
        };
    }

    /**
     * Branding needs both the plan feature and the boilerplate's
     * "custom_branding" organization flag.
     */
    private function branding(StatusPage $page, MonitoringLimits $limits, OrganizationPreferences $preferences): ?array
    {
        if (! $preferences->featureEnabled('custom_branding')
            || ! $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_BRANDING)) {
            return null;
        }

        return [
            'logo_url' => $page->logo_url,
            'accent_color' => $page->accent_color,
        ];
    }

    /**
     * Open incidents and the ones resolved recently, with the updates posted
     * on them but without their cause.
     *
     * @param  Collection<int, Monitor>  $monitors
     */
    private function incidents(Collection $monitors): array
    {
        $names = $monitors->pluck('name', 'id');

        return Incident::query()
            ->withoutOrganization()
            ->whereIn('monitor_id', $names->keys())
            ->where(fn ($query) => $query->where('status', IncidentStatus::OPEN->value)
                ->orWhere('resolved_at', '>=', now()->subDays(self::INCIDENT_DAYS)))
            ->with(['updates' => fn ($query) => $query->withoutOrganization()])
            ->latest('started_at')
            ->limit(20)
            ->get()
            ->map(fn (Incident $incident) => [
                'title' => $incident->title,
                'monitor' => $names[$incident->monitor_id],
                'status' => $incident->status->value,
                'started_at' => $incident->started_at->toIso8601String(),
                'resolved_at' => $incident->resolved_at?->toIso8601String(),
                'duration_seconds' => $incident->durationInSeconds(),
                'updates' => $incident->updates->map(fn (IncidentUpdate $update) => [
                    'status' => $update->status->value,
                    'message' => $update->message,
                    'created_at' => $update->created_at->toIso8601String(),
                ])->values()->all(),
            ])->values()->all();
    }
}
