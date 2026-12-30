<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Profiles\ProfileWriter;
use App\Upstream\Exceptions\InvalidResponse;
use App\Upstream\ResponseParser;
use App\Upstream\UpstreamClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class RefreshProfile implements ShouldQueue
{
    use Queueable;

    // wait this long before the scheduler tries a profile again after a failure that won't fix itself
    private const INVALID_COOL_DOWN_MINUTES = 60;

    private const NOT_FOUND_COOL_DOWN_MINUTES = 1440;

    // $accountId is the account whose login this refresh goes through
    public function __construct(public int $profileId, public int $accountId) {}

    public function handle(UpstreamClient $client, ResponseParser $parser, ProfileWriter $writer): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $account = Account::findOrFail($this->accountId);
        $attempt = RefreshAttempt::start($profile, $account, $this->jobUuid(), $this->attempts());

        $response = $client->fetch($profile, $account);

        if ($response->status() === 429) {
            $attempt->finish('rate_limited', 429);
            $writer->saveFailure($profile, 'rate limited');
            return;
        }

        if ($response->serverError()) {
            $attempt->finish('server_error', $response->status());
            $writer->saveFailure($profile, "upstream {$response->status()}");
            return;
        }

        if (in_array($response->status(), [404, 410], true)) {
            $attempt->finish('not_found', $response->status());
            $writer->saveFailure($profile, 'not found', self::NOT_FOUND_COOL_DOWN_MINUTES);
            return;
        }

        if (! $response->successful()) {
            $attempt->finish('invalid', $response->status(), "upstream {$response->status()}");
            $writer->saveFailure($profile, "upstream {$response->status()}", self::INVALID_COOL_DOWN_MINUTES);
            return;
        }

        try {
            $parsed = $parser->parse($response->json());
        } catch (InvalidResponse $e) {
            $attempt->finish('invalid', $response->status(), $e->getMessage());
            $writer->saveFailure($profile, $e->getMessage(), self::INVALID_COOL_DOWN_MINUTES);
            return;
        }

        $saved = $writer->saveValid($profile, $parsed);

        $attempt->finish($saved ? 'saved' : 'stale_ignored', $response->status(), revisionSeen: $parsed->revision);
    }

    // a job run with dispatchSync has no queue job, so it gets a fresh id
    private function jobUuid(): string
    {
        return $this->job?->uuid() ?? (string) Str::uuid();
    }
}
