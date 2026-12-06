<?php

namespace Database\Factories;

use App\Models\User;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialIdentity>
 */
class SocialIdentityFactory extends Factory
{
    protected $model = SocialIdentity::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'google',
            'provider_user_id' => (string) fake()->unique()->numberBetween(100000, 999999999),
            'email' => fake()->unique()->safeEmail(),
        ];
    }
}
