<?php

namespace Features\Monitoring\UpdateNotificationChannel\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Support\NotificationChannelRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Infrastructure\Tenant\TenantContext;

class UpdateNotificationChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        // The type of a channel cannot change; it decides the configuration.
        $organizationId = TenantContext::getOrganizationId();
        $channelId = $this->route('notificationChannel');

        $channel = $organizationId && is_string($channelId)
            ? NotificationChannel::query()->forOrganization($organizationId)->find($channelId)
            : null;

        return NotificationChannelRules::rules(creating: false, type: $channel?->type);
    }
}
