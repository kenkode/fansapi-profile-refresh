<?php

namespace Database\Factories;

use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    public function definition(): array
    {
        return [
            'username' => $this->faker->unique()->userName(),
            'account' => 'default',
            'likes' => 120000,
            'revision' => 10,
            'last_synced_at' => now()->subHour(),
            'last_attempted_at' => now()->subHour(),
            'last_outcome' => 'updated',
        ];
    }

    /** The profile from the brief: madison420ivy at 120,000 likes, revision 10. */
    public function madison(): static
    {
        return $this->state(fn () => [
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);
    }
}
