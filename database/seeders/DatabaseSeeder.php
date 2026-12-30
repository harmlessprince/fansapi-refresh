<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $account = Account::create(['name' => 'account-a']);

        // last valid data for the profile in the brief
        $profile = Profile::create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'last_success_at' => now()->subDay(),
        ]);

        $account->profiles()->attach($profile);
    }
}
