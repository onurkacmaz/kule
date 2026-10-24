<?php

namespace Features\Monitoring\CreateNotificationChannel\Application;

use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Support\NotificationChannelRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CreateNotificationChannelRequest extends FormRequest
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
        return NotificationChannelRules::rules(
            creating: true,
            type: NotificationChannelType::tryFrom((string) $this->input('type')),
        );
    }
}
