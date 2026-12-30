<?php

namespace App\Console\Commands;

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\RateLimitState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

class RunWorkload extends Command
{
    protected $signature = 'workload:run
        {--a-jobs=50 : Profiles (and jobs) for the account that gets rate limited}
        {--b-jobs=10 : Profiles (and jobs) for the account that always gets valid answers}
        {--a-limited-for=30 : Seconds account A gets 429s, counted from the start}
        {--a-delay-ms=1000 : How slowly the limited upstream answers account A}
        {--handler=fixed : legacy or fixed}
        {--timeout=180 : Give up waiting after this many seconds}';

    protected $description = 'Run the same two-account workload against the legacy or the fixed handler';

    // fake upstream answers with this fixture: likes 121000, revision 11
    private const GOOD_LIKES = 121000;

    private const GOOD_REVISION = 11;

    public function handle(): int
    {
        $handler = $this->option('handler');
        $aJobs = (int) $this->option('a-jobs');
        $bJobs = (int) $this->option('b-jobs');
        $limitedFor = (int) $this->option('a-limited-for');
        $timeout = (int) $this->option('timeout');

        if (! in_array($handler, ['legacy', 'fixed'], true)) {
            $this->error('--handler must be legacy or fixed');
            return self::FAILURE;
        }
        if (! app()->environment('local')) {
            $this->error('This command rewrites profile data. It only runs in the local environment.');
            return self::FAILURE;
        }
        if (! $this->preflight()) {
            return self::FAILURE;
        }

        [$a, $b] = $this->resetData($aJobs, $bJobs);

        // the fake upstream: A gets slow 429s for a while, B always gets the new format
        Cache::put('fake-upstream:fixture', 'new_format');
        Cache::put("fake-upstream:limited-until:{$a->name}", now()->addSeconds($limitedFor)->timestamp, 600);
        Cache::put("fake-upstream:limited-delay-ms:{$a->name}", (int) $this->option('a-delay-ms'), 600);

        $this->info("Running the {$handler} handler: {$aJobs} jobs for {$a->name} (rate limited for {$limitedFor}s), {$bJobs} for {$b->name}.");

        $runStarted = now()->startOfSecond();
        $startedAt = microtime(true);

        // account A bursts in first, then B
        foreach ([[$a, $aJobs], [$b, $bJobs]] as [$account, $count]) {
            foreach ($this->profileIds($account) as $profileId) {
                $job = $handler === 'legacy'
                    ? new LegacyRefreshProfile($profileId, $account->id)
                    : new RefreshProfile($profileId, $account->id);

                dispatch($job)->onQueue('refresh');
            }
        }

        $finished = ['a' => null, 'b' => null];
        $oldestReady = 0.0;
        $oldestAny = 0.0;

        while (microtime(true) - $startedAt < $timeout) {
            usleep(500_000);
            $elapsed = round(microtime(true) - $startedAt, 1);

            foreach (['a' => [$a, $aJobs], 'b' => [$b, $bJobs]] as $key => [$account, $count]) {
                if ($finished[$key] === null && $this->claimedSuccesses($account, $runStarted) >= $count) {
                    $finished[$key] = $elapsed;
                }
            }

            [$ready, $any] = $this->oldestJobAges();
            $oldestReady = max($oldestReady, $ready);
            $oldestAny = max($oldestAny, $any);

            if ($this->queueSize() === 0) {
                break;
            }
        }

        $total = round(microtime(true) - $startedAt, 1);
        $this->report($handler, $a, $b, $aJobs, $bJobs, $runStarted, $finished, $oldestReady, $oldestAny, $total);

        if ($handler === 'fixed') {
            $this->replayOneJob($b);
        }

        return self::SUCCESS;
    }

    // Horizon and the fake upstream must be running, or the jobs would just sit in the queue
    private function preflight(): bool
    {
        if (count(app(MasterSupervisorRepository::class)->all()) === 0) {
            $this->error('Horizon is not running. Start it with: php artisan horizon');
            return false;
        }

        try {
            Http::baseUrl(config('services.upstream.url'))->connectTimeout(3)->timeout(5)
                ->withHeaders(['X-Account' => 'preflight'])->get('/profiles/preflight');
        } catch (\Throwable $e) {
            $this->error('The fake upstream is not answering at '.config('services.upstream.url').'. Start it with: PHP_CLI_SERVER_WORKERS=8 php artisan serve');
            return false;
        }

        return true;
    }

    // removes the data of an earlier workload run and creates fresh profiles
    private function resetData(int $aJobs, int $bJobs): array
    {
        $old = Profile::where('username', 'like', 'wl-%')->pluck('id');
        RefreshAttempt::whereIn('profile_id', $old)->delete();
        DB::table('account_profile')->whereIn('profile_id', $old)->delete();
        Profile::whereIn('id', $old)->delete();

        $a = Account::firstOrCreate(['name' => 'workload-a']);
        $b = Account::firstOrCreate(['name' => 'workload-b']);

        foreach ([[$a, $aJobs, 'a'], [$b, $bJobs, 'b']] as [$account, $count, $letter]) {
            RateLimitState::clear($account->id);
            Cache::forget("fake-upstream:calls:{$account->name}");

            foreach (range(1, $count) as $n) {
                $profile = Profile::create([
                    'username' => sprintf('wl-%s-%03d', $letter, $n),
                    'likes' => 120000,
                    'revision' => 10,
                    'last_success_at' => now()->subDay(),
                ]);
                $account->profiles()->attach($profile);
            }
        }

        return [$a, $b];
    }

    private function profileIds(Account $account)
    {
        return $account->profiles()->where('username', 'like', 'wl-%')->orderBy('profiles.id')->pluck('profiles.id');
    }

    // profiles whose last_success_at moved during this run: what the system believes it refreshed
    private function claimedSuccesses(Account $account, $runStarted): int
    {
        return $account->profiles()->where('username', 'like', 'wl-%')->where('last_success_at', '>=', $runStarted)->count();
    }

    // profiles that really hold the new upstream value
    private function realSuccesses(Account $account): int
    {
        return $account->profiles()->where('username', 'like', 'wl-%')
            ->where('likes', self::GOOD_LIKES)->where('revision', self::GOOD_REVISION)->count();
    }

    // jobs waiting, delayed or being worked on
    private function queueSize(): int
    {
        return (int) Redis::llen('queues:refresh') + (int) Redis::zcard('queues:refresh:delayed') + (int) Redis::zcard('queues:refresh:reserved');
    }

    // age in seconds of the oldest job that could run now, and of the oldest including delayed ones
    private function oldestJobAges(): array
    {
        $now = microtime(true);
        $age = fn (array $payloads) => collect($payloads)
            ->map(fn ($raw) => $now - (float) (json_decode($raw, true)['pushedAt'] ?? $now))
            ->max() ?? 0.0;

        $ready = $age(Redis::lrange('queues:refresh', 0, -1));
        $delayed = $age(Redis::zrange('queues:refresh:delayed', 0, -1));

        return [$ready, max($ready, $delayed)];
    }

    private function report(string $handler, Account $a, Account $b, int $aJobs, int $bJobs, $runStarted, array $finished, float $oldestReady, float $oldestAny, float $total): void
    {
        $rows = [];
        foreach ([[$a, $aJobs, 'a'], [$b, $bJobs, 'b']] as [$account, $count, $key]) {
            $real = $this->realSuccesses($account);
            $calls = (int) Cache::get("fake-upstream:calls:{$account->name}", 0);

            $rows[] = [
                $account->name,
                $count,
                $this->claimedSuccesses($account, $runStarted),
                $real,
                $calls,
                $real > 0 ? round($calls / $real, 2) : 'n/a',
                $finished[$key] === null ? 'not finished' : $finished[$key].' s',
            ];
        }

        $this->newLine();
        $this->table(['account', 'jobs', 'claimed success', 'real success', 'upstream calls', 'calls per real success', 'all claimed done at'], $rows);

        $wiped = Profile::where('likes', 0)->whereNotNull('revision')->count();
        $this->line("Peak age of the oldest job that could run: ".round($oldestReady, 1).' s');
        $this->line("Peak age of the oldest job including delayed ones: ".round($oldestAny, 1).' s');
        $this->line("Profiles with likes = 0 that should not be: {$wiped}");
        $this->line("Run took: {$total} s (handler: {$handler})");

        if ($handler === 'fixed') {
            $this->newLine();
            $this->line('Attempts by outcome (refresh_attempts):');
            $this->table(['account', 'outcome', 'attempts'], DB::table('refresh_attempts')
                ->join('accounts', 'accounts.id', '=', 'refresh_attempts.account_id')
                ->where('refresh_attempts.started_at', '>=', $runStarted)
                ->groupBy('accounts.name', 'refresh_attempts.outcome')
                ->orderBy('accounts.name')->orderBy('refresh_attempts.outcome')
                ->get(['accounts.name', 'refresh_attempts.outcome', DB::raw('count(*) as attempts')])
                ->map(fn ($row) => (array) $row)->all());
        }
    }

    // calls handle() again for a profile that was already saved: what a redelivery after a crash would do
    private function replayOneJob(Account $account): void
    {
        $profile = $account->profiles()->where('likes', self::GOOD_LIKES)->where('revision', self::GOOD_REVISION)->first();

        if (! $profile) {
            $this->warn('Nothing to replay: no profile of '.$account->name.' was saved.');
            return;
        }

        $before = $profile->only(['likes', 'revision', 'last_success_at']);
        $before['last_success_at'] = (string) $profile->last_success_at;

        app()->call([new RefreshProfile($profile->id, $account->id), 'handle']);

        $after = $profile->fresh()->only(['likes', 'revision', 'last_success_at']);
        $after['last_success_at'] = (string) $profile->fresh()->last_success_at;
        $outcome = RefreshAttempt::where('profile_id', $profile->id)->latest('id')->value('outcome');

        $this->newLine();
        $this->line("Replay of {$profile->username} after its save (same answer, same revision):");
        $this->line('  before: '.json_encode($before));
        $this->line('  after:  '.json_encode($after));
        $this->line("  latest attempt outcome: {$outcome}");
        $this->line('  row unchanged: '.($before === $after ? 'yes' : 'NO'));
    }
}
