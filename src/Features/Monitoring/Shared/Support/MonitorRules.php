<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Validation\Rule;
use Infrastructure\Security\Rules\IpOrCidr;
use Infrastructure\Security\Rules\SafeUrl;

final class MonitorRules
{
    public const array METHODS = ['GET', 'HEAD', 'POST'];

    /**
     * Validation rules shared by the create and update requests.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating, ?MonitorType $type, int $minIntervalSeconds): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $isHeartbeat = $type === MonitorType::HEARTBEAT;

        $rules = [
            'name' => [$required, 'string', 'max:255'],
            'expected_status' => ['sometimes', 'nullable', 'integer', 'between:100,599'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'timeout_seconds' => ['sometimes', 'integer', 'between:1,30'],
            'interval_seconds' => ['sometimes', 'integer', 'min:'.$minIntervalSeconds, 'max:86400'],
            'failure_threshold' => ['sometimes', 'integer', 'between:1,10'],
            'heartbeat_grace_seconds' => ['sometimes', 'integer', 'between:0,86400'],
            'allowed_ips' => ['sometimes', 'nullable', 'array', 'max:20'],
            'allowed_ips.*' => ['required', 'string', 'distinct', new IpOrCidr],
            // Empty or null: the organization's default channels.
            'notification_channel_ids' => ['sometimes', 'nullable', 'array', 'max:25'],
            'notification_channel_ids.*' => ['required', 'uuid', 'distinct'],
        ];

        if ($creating) {
            $rules['type'] = ['sometimes', Rule::enum(MonitorType::class)];
        }

        // Heartbeat monitors have no URL to request.
        if (! $isHeartbeat) {
            $rules['url'] = [$required, 'string', 'url:http,https', 'max:2048', new SafeUrl];
            $rules['method'] = ['sometimes', Rule::in(self::METHODS)];
            // Null turns the expiration checks off.
            $rules['degraded_threshold_ms'] = ['sometimes', 'nullable', 'integer', 'between:50,60000'];
            $rules['certificate_alert_days'] = ['sometimes', 'nullable', 'integer', 'between:1,90'];
            $rules['domain_alert_days'] = ['sometimes', 'nullable', 'integer', 'between:1,120'];
        }

        return $rules;
    }

    /**
     * The shortest interval the organization's plan allows. Requests are also
     * resolved without a tenant (e.g. by the API documentation generator).
     */
    public static function minIntervalSeconds(?Organization $organization): int
    {
        return $organization
            ? (new MonitoringLimits($organization))->minIntervalSeconds()
            : (int) config('monitoring.defaults.min_interval_seconds', 300);
    }

    /**
     * @return array<string, string>
     */
    public static function messages(int $minIntervalSeconds): array
    {
        return [
            'interval_seconds.min' => __('Your plan allows checks every :seconds seconds at most.', ['seconds' => $minIntervalSeconds]),
        ];
    }
}
