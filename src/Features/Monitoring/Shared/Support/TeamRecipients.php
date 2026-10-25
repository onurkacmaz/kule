<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The people e-mailed about alerts: the owner, admins and members allowed to
 * manage incidents.
 */
final class TeamRecipients
{
    /**
     * @return Collection<int, User>
     */
    public static function for(Organization $organization): Collection
    {
        return $organization->users()->get()
            ->push($organization->owner)
            ->filter()
            ->unique('id')
            ->filter(fn (User $user) => $organization->userHasPermission($user, MonitoringPermissions::MANAGE_INCIDENTS))
            ->values();
    }
}
