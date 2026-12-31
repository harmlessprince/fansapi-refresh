<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Profiles\ProfileWriter;
use App\Upstream\AccountPicker;
use App\Upstream\Exceptions\InvalidResponse;
use App\Upstream\ResponseParser;
use App\Upstream\UpstreamClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

class RepairProfile extends Command
{
    protected $signature = 'profiles:repair {username} {--live : Use onlyfans.com instead of the fake upstream}';

    protected $description = 'Fetch one profile and overwrite the stored row, even when its revision is higher than the answer';

    public function handle(UpstreamClient $client, ResponseParser $parser, ProfileWriter $writer, AccountPicker $picker): int
    {
        if ($this->option('live')) {
            config(['services.upstream.driver' => 'live']);
        }

        $profile = Profile::with('accounts')->where('username', $this->argument('username'))->first();

        if ($profile === null) {
            $this->error("No profile with the username {$this->argument('username')}.");
            return self::FAILURE;
        }
        if ($profile->accounts->isEmpty()) {
            $this->error('No account tracks this profile, so there is no login to fetch it with.');
            return self::FAILURE;
        }

        $account = $profile->accounts->firstWhere('id', $picker->pick($profile));
        $attempt = RefreshAttempt::start($profile, $account, (string) Str::uuid(), 1);
        $clockRevision = config('services.upstream.driver') === 'live' ? (int) floor(microtime(true) * 1000) : null;

        try {
            $response = $client->fetch($profile, $account);
        } catch (ConnectionException $e) {
            $attempt->finish('timeout', error: $e->getMessage());
            $this->error('The upstream did not answer. Nothing was changed.');
            return self::FAILURE;
        }

        if (! $response->successful()) {
            $attempt->finish('invalid', $response->status(), "upstream {$response->status()}");
            $this->error("The upstream answered {$response->status()}. Nothing was changed.");
            return self::FAILURE;
        }

        try {
            // the same checks as a normal refresh: a repair must not write a bad answer, or one about someone else
            $parsed = $parser->parse($response->json(), $clockRevision, $profile->username, $profile->onlyfans_id);
        } catch (InvalidResponse $e) {
            $attempt->finish('invalid', $response->status(), $e->getMessage());
            $this->error("The answer was refused ({$e->getMessage()}). Nothing was changed.");
            return self::FAILURE;
        }

        $writer->repair($profile, $parsed);
        $attempt->finish('repaired', $response->status(), revisionSeen: $parsed->revision);

        $this->info("Repaired {$profile->username}: likes {$parsed->likes}, revision {$parsed->revision}.");

        return self::SUCCESS;
    }
}
