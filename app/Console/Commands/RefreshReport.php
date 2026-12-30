<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Upstream\QueueStats;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RefreshReport extends Command
{
    protected $signature = 'refresh:report
        {--since=10 minutes ago : Only count attempts started after this time}
        {--profile= : Show every attempt of one profile id instead}';

    protected $description = 'Print successful refreshes, attempts per success, the oldest waiting job and a check of the stored data';

    public function handle(): int
    {
        if ($this->option('profile')) {
            return $this->profileTimeline((int) $this->option('profile'));
        }

        $since = Carbon::parse($this->option('since'));
        $this->info('Refresh report: attempts started since '.$since->toDateTimeString());

        $this->perAccount($since);
        $this->waitingJobs();
        $this->storedData();

        return self::SUCCESS;
    }

    // 1. successful refreshes and attempts per success, per account
    private function perAccount(Carbon $since): void
    {
        $rows = DB::table('refresh_attempts as a')
            ->join('accounts', 'accounts.id', '=', 'a.account_id')
            ->where('a.started_at', '>=', $since)
            ->groupBy('accounts.id', 'accounts.name')
            ->orderBy('accounts.id')
            ->selectRaw("accounts.name, SUM(a.outcome = 'saved') as saved, COUNT(*) as attempts")
            ->get();

        $this->newLine();
        $this->line('Successful refreshes and attempts per success');
        $this->table(['account', 'successful refreshes', 'attempts', 'attempts per success'], $rows->map(fn ($row) => [
            $row->name,
            (int) $row->saved,
            $row->attempts,
            $row->saved > 0 ? number_format($row->attempts / $row->saved, 2) : 'n/a',
        ])->all());

        $outcomes = DB::table('refresh_attempts as a')
            ->join('accounts', 'accounts.id', '=', 'a.account_id')
            ->where('a.started_at', '>=', $since)
            ->groupBy('accounts.id', 'accounts.name', 'a.outcome')
            ->orderBy('accounts.id')->orderBy('a.outcome')
            ->selectRaw('accounts.name, a.outcome, COUNT(*) as attempts')
            ->get();

        $this->line('Attempts by outcome');
        $this->table(['account', 'outcome', 'attempts'], $outcomes->map(fn ($row) => [$row->name, $row->outcome ?? 'unfinished', $row->attempts])->all());
    }

    // 2. how long things have been waiting
    private function waitingJobs(): void
    {
        $oldestDue = Profile::where('next_refresh_at', '<=', now())->min('next_refresh_at');
        [, $oldestQueued] = (new QueueStats)->oldestJobAges();

        $this->newLine();
        $this->line('Oldest waiting');
        $this->table(['what', 'age'], [
            ['oldest profile that is due and not yet refreshed', $oldestDue ? (int) round(Carbon::parse($oldestDue)->diffInSeconds(now(), true)).' s' : 'none due'],
            ['oldest job in the queue (counted from its first push)', round($oldestQueued, 1).' s'],
        ]);
    }

    // 3. the stored data: a failed refresh must not have changed it
    private function storedData(): void
    {
        $this->newLine();
        $this->line('Stored data');
        $this->table(['check', 'count', 'expected'], [
            ['profiles with likes = 0 and a revision (wiped?)', Profile::where('likes', 0)->whereNotNull('revision')->count(), '0, unless upstream really said 0'],
            ['profiles whose last attempt failed (last_error set)', Profile::whereNotNull('last_error')->count(), 'low, and falling after a recovery'],
            ['profiles in total', Profile::count(), ''],
        ]);
    }

    // one profile from failure to recovery, from the attempts table
    private function profileTimeline(int $profileId): int
    {
        $profile = Profile::find($profileId);

        if (! $profile) {
            $this->error("No profile with id {$profileId}.");
            return self::FAILURE;
        }

        $this->info("Attempts for {$profile->username} (profile {$profile->id})");
        $this->table(['started', 'job', 'attempt', 'account', 'outcome', 'http', 'revision seen', 'error'], DB::table('refresh_attempts as a')
            ->join('accounts', 'accounts.id', '=', 'a.account_id')
            ->where('a.profile_id', $profileId)
            ->orderBy('a.id')
            ->get(['a.started_at', 'a.job_uuid', 'a.attempt', 'accounts.name', 'a.outcome', 'a.http_status', 'a.revision_seen', 'a.error'])
            ->map(fn ($row) => [$row->started_at, substr($row->job_uuid, 0, 8), $row->attempt, $row->name, $row->outcome ?? 'unfinished', $row->http_status ?? '-', $row->revision_seen ?? '-', $row->error ?? '-'])
            ->all());

        return self::SUCCESS;
    }
}
