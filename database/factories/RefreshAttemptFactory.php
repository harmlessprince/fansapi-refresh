<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class RefreshAttemptFactory extends Factory
{
    public function definition(): array
    {
        return [
            'profile_id' => Profile::factory(),
            'account_id' => Account::factory(),
            'job_uuid' => (string) Str::uuid(),
            'attempt' => 1,
            'started_at' => now(),
        ];
    }
}
