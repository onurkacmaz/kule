<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Creates and updates notification channels.
 */
final class NotificationChannelEditor
{
    /**
     * @throws InvalidArgumentException when the plan does not include the type
     */
    public function create(Organization $organization, User $creator, NotificationChannelType $type, array $data): NotificationChannel
    {
        $this->ensurePlanAllows($organization, $type);
        $data = $this->withQuietHoursTimezone($organization, $data);

        $channel = new NotificationChannel([
            ...Arr::only($data, ['name', 'config', 'events', 'is_default', 'is_enabled', 'quiet_hours']),
            'organization_id' => $organization->id,
            'type' => $type,
            'created_by' => $creator->id,
        ]);
        $channel->save();

        return $channel->fresh();
    }

    /**
     * The configuration may be partial: what it leaves out (e.g. a webhook
     * URL that is only shown masked) is kept.
     *
     * @throws InvalidArgumentException|ValidationException
     */
    public function update(Organization $organization, NotificationChannel $channel, array $data): NotificationChannel
    {
        $data = $this->withQuietHoursTimezone($organization, $data);
        $channel->fill(Arr::only($data, ['name', 'events', 'is_default', 'is_enabled', 'quiet_hours']));

        if (array_key_exists('config', $data)) {
            $config = [...(array) $channel->config, ...(array) $data['config']];

            Validator::make(
                ['config' => $config],
                collect(NotificationChannelRules::configRules($channel->type))->mapWithKeys(fn ($rules, $key) => ["config.{$key}" => $rules])->all(),
            )->validate();

            $channel->config = Arr::only($config, array_keys(array_filter(
                NotificationChannelRules::configRules($channel->type),
                fn ($rules, $key) => ! str_contains($key, '.'),
                ARRAY_FILTER_USE_BOTH,
            )));
        }

        if ($channel->is_enabled && $channel->isDirty('is_enabled')) {
            $this->ensurePlanAllows($organization, $channel->type);
        }

        // A channel the team turns on or off is no longer one the plan turned off.
        if ($channel->isDirty('is_enabled')) {
            $channel->disabled_reason = null;
        }

        $channel->save();

        return $channel->fresh();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function ensurePlanAllows(Organization $organization, NotificationChannelType $type): void
    {
        if ($type->isAdvanced() && ! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_ADVANCED_ALERT_CHANNELS)) {
            throw new InvalidArgumentException('This channel type is not included in your plan.', 402);
        }
    }

    /**
     * Quiet hours without a time zone follow the organization's.
     */
    private function withQuietHoursTimezone(Organization $organization, array $data): array
    {
        if (! empty($data['quiet_hours']) && empty($data['quiet_hours']['timezone'])) {
            $data['quiet_hours']['timezone'] = (new OrganizationPreferences($organization))->timezone();
        }

        return $data;
    }
}
