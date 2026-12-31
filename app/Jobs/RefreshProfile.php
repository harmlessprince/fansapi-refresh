<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Profiles\ProfileWriter;
use App\Upstream\Exceptions\InvalidResponse;
use App\Upstream\Exceptions\ProfileNotFound;
use App\Upstream\Exceptions\UpstreamUnavailable;
use App\Jobs\Middleware\AccountThrottle;
use App\Upstream\RateLimitState;
use App\Upstream\ResponseParser;
use App\Upstream\UpstreamClient;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RefreshProfile implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    // How the timeouts fit together: HTTP 10s < job 30s < worker (Horizon) 60s < retry_after 90s.
    // retry_after must stay above the worker timeout, or Redis hands a running job to a second worker.
    public int $timeout = 30;       // seconds one attempt may run

    public int $maxExceptions = 3;  // unexpected crashes before giving up

    public int $uniqueFor = 1200;   // no second copy is queued while this one lives (longer than retryUntil)

    private const MAX_SERVER_ERRORS = 3;          // 500s and timeouts allowed before we give up

    private const RETRY_FOR_MINUTES = 15;         // how long a job may keep being released

    private const GIVE_UP_COOL_DOWN_MINUTES = 15; // wait before the scheduler tries a profile whose retries ran out

    private const INVALID_COOL_DOWN_MINUTES = 60;

    private const NOT_FOUND_COOL_DOWN_MINUTES = 1440;

    private ?string $generatedUuid = null;

    // $accountId is the account whose login this refresh goes through
    public function __construct(public int $profileId, public int $accountId) {}

    // One refresh per profile at a time. Releases for a rate limit count as attempts, so we limit
    // the time (retryUntil) instead of the number of tries.
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::RETRY_FOR_MINUTES);
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function middleware(): array
    {
        return [
            // First, because it is cheap: a limited account's jobs step aside before taking any lock.
            new AccountThrottle($this->accountId),

            // Two workers can get the same job (for example after a slow attempt). The second one
            // waits 10s and tries again instead of running the same refresh at the same time.
            (new WithoutOverlapping("profile:{$this->profileId}"))->releaseAfter(10)->expireAfter(60),
        ];
    }

    public function handle(UpstreamClient $client, ResponseParser $parser, ProfileWriter $writer): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $account = Account::findOrFail($this->accountId);
        $attempt = RefreshAttempt::start($profile, $account, $this->jobUuid(), $this->attempts());

        // the live source has no revision, so the time the request starts is used (see ResponseParser)
        $clockRevision = config('services.upstream.driver') === 'live' ? (int) floor(microtime(true) * 1000) : null;

        try {
            $response = $client->fetch($profile, $account);
        } catch (ConnectionException $e) {
            $attempt->finish('timeout', error: $e->getMessage());
            $this->retryOrGiveUp($profile, $writer, 'timeout');
            return;
        }

        if ($response->status() === 429) {
            $attempt->finish('rate_limited', 429);
            $writer->saveFailure($profile, 'rate limited');
            $pausedFor = RateLimitState::markLimited($this->accountId);   // pauses the whole account, not just this job
            Log::channel('refresh')->warning('refresh.account_paused', [
                'account_id' => $this->accountId,
                'profile_id' => $this->profileId,
                'job_uuid' => $this->jobUuid(),
                'paused_for_s' => $pausedFor,
            ]);
            $this->release($this->jitteredDelay());
            return;
        }

        if ($response->serverError()) {
            $attempt->finish('server_error', $response->status());
            $this->retryOrGiveUp($profile, $writer, "upstream {$response->status()}");
            return;
        }

        if (in_array($response->status(), [404, 410], true)) {
            $attempt->finish('not_found', $response->status());
            $writer->saveFailure($profile, 'not found', self::NOT_FOUND_COOL_DOWN_MINUTES);
            $this->fail(new ProfileNotFound($profile->username));
            return;
        }

        if (! $response->successful()) {
            $attempt->finish('invalid', $response->status(), "upstream {$response->status()}");
            $writer->saveFailure($profile, "upstream {$response->status()}", self::INVALID_COOL_DOWN_MINUTES);
            return;
        }

        try {
            $parsed = $parser->parse($response->json(), $clockRevision, $profile->username, $profile->onlyfans_id);
        } catch (InvalidResponse $e) {
            // it will not fix itself, so no retry; the reason is kept for investigation
            $attempt->finish('invalid', $response->status(), $e->getMessage());
            $writer->saveFailure($profile, $e->getMessage(), self::INVALID_COOL_DOWN_MINUTES);
            return;
        }

        $saved = $writer->saveValid($profile, $parsed);

        $attempt->finish($saved ? 'saved' : 'stale_ignored', $response->status(), revisionSeen: $parsed->revision);
    }

    // 500s and timeouts: retry a few times, then stop and let the profile rest before it is picked again
    private function retryOrGiveUp(Profile $profile, ProfileWriter $writer, string $error): void
    {
        // counted from the attempts table, because releases for a 429 also raise attempts()
        $failures = RefreshAttempt::where('job_uuid', $this->jobUuid())
            ->whereIn('outcome', ['server_error', 'timeout'])
            ->count();

        if ($failures >= self::MAX_SERVER_ERRORS) {
            $writer->saveFailure($profile, $error, self::GIVE_UP_COOL_DOWN_MINUTES);
            $this->fail(new UpstreamUnavailable);
            return;
        }

        $writer->saveFailure($profile, $error);
        $this->release($this->jitteredDelay());
    }

    // 5, 10, 20, 40 ... seconds, capped at 300, then a random time between half and the full value
    // so retries from many jobs do not all arrive at the same moment
    private function jitteredDelay(): int
    {
        $base = min(300, 5 * 2 ** min($this->attempts() - 1, 6));

        return random_int((int) ($base / 2), $base);
    }

    // a job run with dispatchSync has no queue job, so it gets an id of its own (kept for every run)
    private function jobUuid(): string
    {
        return $this->job?->uuid() ?? ($this->generatedUuid ??= (string) Str::uuid());
    }
}
