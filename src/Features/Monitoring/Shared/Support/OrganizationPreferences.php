<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use App\Models\OrganizationSetting;
use Carbon\CarbonInterface;

/**
 * Reads the boilerplate's per-organization settings (timezone, formats,
 * notification preferences and feature flags) with their defaults.
 */
final class OrganizationPreferences
{
    private readonly array $settings;

    public function __construct(Organization $organization)
    {
        $setting = $organization->setting()->first();

        $this->settings = [
            ...OrganizationSetting::defaultAttributes(),
            ...array_filter($setting?->only([
                'timezone', 'locale', 'date_format', 'time_format', 'currency', 'notification_preferences', 'feature_flags',
            ]) ?? [], fn ($value) => $value !== null),
        ];
    }

    public function timezone(): string
    {
        return (string) $this->settings['timezone'];
    }

    /**
     * The language of alerts that are not addressed to one person, such as
     * chat messages.
     */
    public function locale(): string
    {
        return (string) $this->settings['locale'];
    }

    public function formatDateTime(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone($this->timezone())
            ->format($this->settings['date_format'].' '.$this->settings['time_format'].' T');
    }

    /**
     * E-mail notifications are on unless the organization turned them off.
     */
    public function wantsEmail(): bool
    {
        return (bool) data_get($this->settings, 'notification_preferences.email', true);
    }

    public function featureEnabled(string $flag): bool
    {
        return (bool) data_get($this->settings, "feature_flags.{$flag}", false);
    }
}
