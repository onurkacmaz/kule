<?php

namespace Features\Monitoring\Shared\Tests\Support;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Features\Acl\Shared\Support\SystemRoles;
use Features\Monitoring\Infrastructure\Seeders\MonitoringSeeder;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;

/**
 * Test fixtures for the monitoring modules.
 */
final class MonitoringFixtures
{
    /**
     * Seed the plan catalogue (with the monitoring limits) and the monitoring
     * permissions.
     */
    public static function seedCatalogue(): void
    {
        (new PlanSeeder)->run();
        (new MonitoringSeeder)->run();
    }

    /**
     * An organization subscribed to the given plan, and its owner.
     *
     * @return array{0: User, 1: Organization}
     */
    public static function organization(string $plan = 'free'): array
    {
        self::seedCatalogue();

        $owner = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $owner->id]);
        $organization->addUser($owner, SystemRoles::ensure(SystemRoles::OWNER)->id);

        self::subscribe($organization, $plan);

        return [$owner, $organization];
    }

    public static function subscribe(Organization $organization, string $plan): void
    {
        Subscription::factory()->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::query()->where('slug', $plan)->value('id'),
            'stripe_status' => 'active',
        ]);
    }

    /**
     * A member of the organization holding a system role ("admin", "member"),
     * or a custom role granted the given permissions.
     *
     * @param  list<string>  $permissions
     */
    public static function member(Organization $organization, string $role = SystemRoles::MEMBER, array $permissions = []): User
    {
        $user = User::factory()->create();

        if ($permissions === []) {
            $organization->addUser($user, SystemRoles::ensure($role)->id);

            return $user;
        }

        $customRole = Role::factory()->create([
            'organization_id' => $organization->id,
            'slug' => $role,
            'name' => ucfirst($role),
        ]);

        $customRole->permissions()->attach(
            Permission::query()->withoutOrganization()->whereIn('slug', $permissions)->pluck('id')
        );

        $organization->addUser($user, $customRole->id);

        return $user;
    }
}
