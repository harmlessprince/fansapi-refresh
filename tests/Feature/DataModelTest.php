<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_madison_with_120000_likes_at_revision_10(): void
    {
        $this->seed();

        $profile = Profile::where('username', 'madison420ivy')->firstOrFail();

        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertSame('account-a', $profile->accounts->first()->name);
    }

    public function test_same_username_twice_is_refused(): void
    {
        Profile::create(['username' => 'madison420ivy']);

        $this->expectException(UniqueConstraintViolationException::class);

        Profile::create(['username' => 'madison420ivy']);
    }

    public function test_two_accounts_can_track_the_same_profile(): void
    {
        $a = Account::factory()->create();
        $b = Account::factory()->create();

        $profile = Profile::firstOrCreate(['username' => 'madison420ivy']);
        $a->profiles()->syncWithoutDetaching([$profile->id]);

        // account B asks for the same username: same row, one more link
        $same = Profile::firstOrCreate(['username' => 'madison420ivy']);
        $b->profiles()->syncWithoutDetaching([$same->id]);

        $this->assertSame(1, Profile::count());
        $this->assertSame([$a->id, $b->id], $profile->accounts()->orderBy('accounts.id')->pluck('accounts.id')->all());
    }

    public function test_an_account_cannot_link_the_same_profile_twice(): void
    {
        $account = Account::factory()->create();
        $profile = Profile::factory()->create();
        $account->profiles()->attach($profile);

        $this->expectException(UniqueConstraintViolationException::class);

        $account->profiles()->attach($profile);
    }
}
