<?php

namespace Features\Monitoring\DraftIncidentPostmortem\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Shared\Support\Ai\AiUnavailable;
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

        // A missing or foreign incident must not use up the daily quota.
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($organization->id)
            ->with(['monitor', 'updates.author', 'acknowledger'])
            ->findOrFail($command->incidentId);

        $limit = (int) config('monitoring.ai.daily_limit', 20);
        $key = 'monitoring:ai-incident-drafts:'.$organization->id.':'.now()->toDateString();

        Cache::add($key, 0, now()->endOfDay());

        if ((int) Cache::increment($key) > $limit) {
            Cache::decrement($key);

            throw new QuotaExceededException('You have reached the daily limit for AI drafts.');
        }

        $locale = (new OrganizationPreferences($organization))->locale();

        try {
            return $this->summarizer->draft($incident, $locale);
        } catch (AiUnavailable $exception) {
            // The provider failed, so the draft does not count against the day.
            Cache::decrement($key);

            throw $exception;
        }
    }
}
