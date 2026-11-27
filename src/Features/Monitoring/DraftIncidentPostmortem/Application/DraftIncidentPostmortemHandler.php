<?php

namespace Features\Monitoring\DraftIncidentPostmortem\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Shared\Support\Ai\IncidentDraft;
use Features\Monitoring\Shared\Support\Ai\IncidentSummarizer;
use Features\Monitoring\Shared\Support\Ai\QuotaExceededException;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Support\Facades\Cache;

class DraftIncidentPostmortemHandler
{
    public function __construct(private readonly IncidentSummarizer $summarizer) {}

    public function __invoke(DraftIncidentPostmortem $command): IncidentDraft
    {
        $organization = $command->organization;
        $limits = new MonitoringLimits($organization);

        if (! $limits->hasFeature(MonitoringLimits::FEATURE_AI_INCIDENT_SUMMARY)) {
            throw new \InvalidArgumentException('AI incident summary is not included in your plan.');
        }

        $limit = (int) config('monitoring.ai.daily_limit', 20);
        $key = 'monitoring:ai-incident-drafts:'.$organization->id.':'.now()->toDateString();
        $ttl = now()->endOfDay();

        if (! Cache::has($key)) {
            Cache::put($key, 0, $ttl);
        }

        $count = (int) Cache::increment($key);

        if ($count > $limit) {
            Cache::decrement($key);

            throw new QuotaExceededException('You have reached the daily limit for AI drafts.');
        }

        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($organization->id)
            ->with(['monitor', 'updates.author', 'acknowledger'])
            ->findOrFail($command->incidentId);

        $locale = (new OrganizationPreferences($organization))->locale();

        return $this->summarizer->draft($incident, $locale);
    }
}
