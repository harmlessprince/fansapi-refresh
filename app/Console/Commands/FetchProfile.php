<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Upstream\HeaderProvider;
use Illuminate\Console\Command;

class FetchProfile extends Command
{
    protected $signature = 'profiles:fetch {username=madison420ivy} {--account=live : Account the fetch goes through} {--live : Use onlyfans.com instead of the fake upstream}';

    protected $description = 'Fetch one profile now (no queue) and show what was stored';

    public function handle(): int
    {
        if ($this->option('live')) {
            config(['services.upstream.driver' => 'live']);
        }

        $account = Account::firstOrCreate(['name' => $this->option('account')]);
        $profile = Profile::firstOrCreate(['username' => $this->argument('username')]);
        $account->profiles()->syncWithoutDetaching([$profile->id]);

        $this->line('Fetching from: '.(config('services.upstream.driver') === 'live' ? config('services.upstream.live_url') : config('services.upstream.url')));

        RefreshProfile::dispatchSync($profile->id, $account->id);

        $profile->refresh();
        $attempt = $profile->attempts()->latest('id')->first();

        $this->table(['field', 'value'], collect([
            'outcome' => $attempt?->outcome,
            'http status' => $attempt?->http_status,
            'error' => $profile->last_error,
            'name' => $profile->display_name,
            'likes' => $profile->likes,
            'revision' => $profile->revision,
            'verified' => $profile->is_verified === null ? null : ($profile->is_verified ? 'yes' : 'no'),
            'joined' => $profile->joined_at?->toDateString(),
            'posts / photos / videos' => "{$profile->posts_count} / {$profile->photos_count} / {$profile->videos_count}",
            'next refresh' => $profile->next_refresh_at,
        ])->map(fn ($value, $field) => [$field, $value ?? '-'])->values()->all());

        $this->explainLiveFailure($attempt?->http_status, app(HeaderProvider::class)->headers($profile));

        return $attempt?->outcome === 'saved' || $attempt?->outcome === 'stale_ignored' ? self::SUCCESS : self::FAILURE;
    }

    // The live call needs time-bound headers copied from a browser. When they are missing or too old the
    // site answers 400, 401 or 403, which looks like a bug in our code unless we say what it means.
    private function explainLiveFailure(?int $status, array $headers): void
    {
        if (config('services.upstream.driver') !== 'live') {
            return;
        }

        if (empty($headers)) {
            $this->warn('UPSTREAM_LIVE_HEADERS is empty. Copy the request from your browser as cURL and run: pbpaste | php artisan live:headers (see .env.example).');
        } elseif (in_array($status, [400, 401, 403], true)) {
            $this->warn("onlyfans.com answered {$status}. The copied headers (sign, time, cookies) expire within minutes, so they have probably gone stale. Copy fresh ones from your browser and try again.");
        }
    }
}
