<?php

namespace Features\Monitoring\Shared\Support;

use Closure;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Illuminate\Validation\Rule;
use Infrastructure\Security\Rules\SafeUrl;

final class NotificationChannelRules
{
    /**
     * Validation rules shared by the create and update requests. On update,
     * the configuration can be partial: the handler merges it with the stored
     * one and validates the result with configRules().
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating, ?NotificationChannelType $type): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $rules = [
            'name' => [$required, 'string', 'max:255'],
            'config' => [$required, 'array'],
            'events' => ['sometimes', 'nullable', 'array'],
            'events.*' => ['required', 'string', 'distinct', Rule::in(AlertKind::subscribable())],
            'is_default' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
            // Null turns them off.
            'quiet_hours' => ['sometimes', 'nullable', 'array:start,end,timezone'],
            'quiet_hours.start' => ['required_with:quiet_hours', 'date_format:H:i'],
            'quiet_hours.end' => ['required_with:quiet_hours', 'date_format:H:i', 'different:quiet_hours.start'],
            'quiet_hours.timezone' => ['sometimes', 'timezone:all'],
        ];

        if ($creating) {
            $rules['type'] = ['required', Rule::enum(NotificationChannelType::class)];
        }

        if ($type === NotificationChannelType::PUSH) {
            // A push channel works with no configuration at all: it then
            // follows the people who manage incidents.
            $rules['config'] = ['sometimes', 'array'];
        }

        if ($type !== null) {
            foreach (self::configRules($type) as $key => $keyRules) {
                $rules["config.{$key}"] = $creating ? $keyRules : ['sometimes', ...array_filter($keyRules, fn ($rule) => $rule !== 'required')];
            }
        }

        return $rules;
    }

    /**
     * Rules of a complete configuration of the type.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function configRules(NotificationChannelType $type): array
    {
        return match ($type) {
            NotificationChannelType::EMAIL => [
                'addresses' => ['required', 'array', 'min:1', 'max:10'],
                'addresses.*' => ['required', 'string', 'email:rfc', 'max:255', 'distinct:ignore_case'],
            ],
            NotificationChannelType::SLACK,
            NotificationChannelType::DISCORD,
            NotificationChannelType::TEAMS,
            NotificationChannelType::GOOGLE_CHAT => [
                'webhook_url' => ['required', 'string', 'url:https', 'max:2048', self::webhookHost($type), new SafeUrl],
            ],
            NotificationChannelType::TELEGRAM => [
                'bot_token' => ['required', 'string', 'max:100', 'regex:/^\d{5,}:[A-Za-z0-9_-]{30,}$/'],
                'chat_id' => ['required', 'string', 'max:100', 'regex:/^(-?\d+|@[A-Za-z0-9_]{5,})$/'],
            ],
            NotificationChannelType::PAGERDUTY => [
                'routing_key' => ['required', 'string', 'regex:/^[A-Za-z0-9]{32}$/'],
            ],
            NotificationChannelType::OPSGENIE => [
                'api_key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]{20,}$/'],
                'region' => ['required', 'string', Rule::in(['us', 'eu'])],
            ],
            NotificationChannelType::SMS => [
                'account_sid' => ['required', 'string', 'regex:/^AC[0-9a-fA-F]{32}$/'],
                'auth_token' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9]{16,}$/'],
                // A phone number or an alphanumeric sender ID.
                'from' => ['required', 'string', 'regex:/^(\+[1-9]\d{6,14}|[A-Za-z0-9 ]{1,11})$/'],
                'to' => ['required', 'array', 'min:1', 'max:5'],
                'to.*' => ['required', 'string', 'distinct', 'regex:/^\+[1-9]\d{6,14}$/'],
            ],
            NotificationChannelType::VOICE => [
                'account_sid' => ['required', 'string', 'regex:/^AC[0-9a-fA-F]{32}$/'],
                'auth_token' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9]{16,}$/'],
                // Calls need a Twilio phone number; sender IDs only work for SMS.
                'from' => ['required', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
                'to' => ['required', 'array', 'min:1', 'max:5'],
                'to.*' => ['required', 'string', 'distinct', 'regex:/^\+[1-9]\d{6,14}$/'],
            ],
            // Whose devices the alerts reach. Empty follows the people who manage incidents.
            NotificationChannelType::PUSH => [
                'user_ids' => ['sometimes', 'array', 'max:20'],
                'user_ids.*' => ['required', 'uuid'],
            ],
        };
    }

    /**
     * Webhook URLs must point to the service of the channel type.
     */
    private static function webhookHost(NotificationChannelType $type): Closure
    {
        $allowed = (array) config("monitoring.channel_hosts.{$type->value}", []);

        return function (string $attribute, mixed $value, Closure $fail) use ($allowed): void {
            $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));

            foreach ($allowed as $pattern) {
                $pattern = strtolower($pattern);

                if ($host === $pattern || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)))) {
                    return;
                }
            }

            $fail(__('The webhook URL must point to :hosts.', ['hosts' => implode(', ', $allowed)]));
        };
    }
}
