<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Agent>
 */
class AgentFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'full_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            // The sender details an agent must have on file before creating an open house.
            'brokerage_name' => 'Test Realty Brokerage',
            'brokerage_address' => '1 Test St, Welland, ON L3C 1A1',
            'phone' => '(905) 555-0100',
            'password_hash' => static::$password ??= 'password',
            'approved_at' => now(),
        ];
    }

    public function admin(): static
    {
        return $this->state(fn () => ['is_admin' => true]);
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['suspended_at' => now()]);
    }

    public function unapproved(): static
    {
        return $this->state(fn () => ['approved_at' => null]);
    }
}
