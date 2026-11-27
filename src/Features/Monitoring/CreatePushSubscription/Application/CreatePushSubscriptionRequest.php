<?php

namespace Features\Monitoring\CreatePushSubscription\Application;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Infrastructure\Security\Rules\SafeUrl;

class CreatePushSubscriptionRequest extends FormRequest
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
        return [
            'endpoint' => [
                'required',
                'string',
                'max:2048',
                'url:https',
                new SafeUrl,
            ],
            'keys' => [
                'sometimes',
                'array',
            ],
            'keys.p256dh' => [
                'required',
                'string',
                'max:255',
            ],
            'keys.auth' => [
                'required',
                'string',
                'max:255',
            ],
        ];
    }
}
