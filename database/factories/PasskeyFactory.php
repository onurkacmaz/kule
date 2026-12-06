<?php

namespace Database\Factories;

use App\Models\User;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Passkey>
 */
class PasskeyFactory extends Factory
{
    protected $model = Passkey::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'credential_id' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'public_key' => rtrim(strtr(base64_encode(random_bytes(77)), '+/', '-_'), '='),
            'sign_count' => 0,
            'transports' => ['internal'],
            'aaguid' => null,
            'name' => fake()->randomElement(['MacBook', 'iPhone', 'YubiKey']),
            'last_used_at' => null,
        ];
    }
}
