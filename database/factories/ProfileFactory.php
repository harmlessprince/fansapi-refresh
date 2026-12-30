<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'username' => fake()->unique()->userName(),
            'likes' => 120000,
            'revision' => 10,
            'last_success_at' => now()->subDay(),
        ];
    }
}
