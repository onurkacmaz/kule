<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Illuminate\Validation\ValidationException;

/**
 * Checks that referenced users, channels and schedules belong to the
 * organization.
 */
final class TeamMembers
{
    /**
     * @param  list<string>  $userIds
     *
     * @throws ValidationException
     */
    public static function ensureMembers(Organization $organization, array $userIds, string $field): void
    {
        $members = $organization->users()->pluck('users.id')->push($organization->owner_id)->filter()->all();
        $unknown = array_values(array_diff($userIds, $members));

        if ($unknown !== []) {
            throw ValidationException::withMessages([$field => __('These people are not members of the organization: :users.', ['users' => implode(', ', $unknown)])]);
        }
    }

    /**
     * @param  class-string  $model
     * @param  list<string>  $ids
     *
     * @throws ValidationException
     */
    public static function ensureOwned(string $model, string $organizationId, array $ids, string $field): void
    {
        if ($ids === []) {
            return;
        }

        $known = $model::query()->forOrganization($organizationId)->whereIn('id', $ids)->pluck('id')->all();
        $unknown = array_values(array_diff($ids, $known));

        if ($unknown !== []) {
            throw ValidationException::withMessages([$field => __('Unknown items: :ids.', ['ids' => implode(', ', $unknown)])]);
        }
    }
}
