<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Factories;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PushSubscription>
 */
class PushSubscriptionFactory extends Factory
{
    protected $model = PushSubscription::class;

    public function definition(): array
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/0:'.str_repeat('a', 20);

        return [
            'user_id' => User::factory(),
            'organization_id' => Organization::factory(),
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'p256dh' => 'B'.str_repeat('a', 43),
            'auth' => 'c2VydmVyMTIzNDU2Nzg5',
            'user_agent' => fake()->userAgent(),
            'last_used_at' => null,
        ];
    }

    public function forUser(User $user, Organization $organization): static
    {
        return $this->state(fn () => [
            'user_id' => $user->id,
            'organization_id' => $organization->id,
        ]);
    }
}
