<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Shared\Enums\IncidentUpdateStatus;
use Illuminate\Validation\Rule;

/**
 * Validation of the incident updates, shared by posting and editing them.
 */
final class IncidentUpdateRules
{
    public const int MESSAGE_MAX_LENGTH = 5000;

    public static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'status' => [$required, Rule::enum(IncidentUpdateStatus::class)],
            'message' => [$required, 'string', 'max:'.self::MESSAGE_MAX_LENGTH],
        ];
    }
}
