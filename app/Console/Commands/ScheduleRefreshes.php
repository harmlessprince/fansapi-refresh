<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Upstream\AccountPicker;
use Illuminate\Console\Command;

class ScheduleRefreshes extends Command
{
    protected $signature = 'profiles:schedule-refreshes {--limit=500 : How many due profiles to queue per run}';

    // Queued profiles are pushed this far ahead, so the next run reaches the profiles behind them.
    // A successful save replaces it with the real 24 or 72 hours. Matches the job's uniqueFor.
    private const LEASE_MINUTES = 20;

    protected $description = 'Queue a refresh for every profile that is due';

    public function handle(AccountPicker $picker): int
    {
        // never-refreshed profiles first, then the one that has waited longest
        $due = Profile::query()
            ->where(fn ($q) => $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()))
            ->whereHas('accounts')   // a refresh goes through an account, so a profile with none is skipped
            ->with('accounts:id')
            ->orderByRaw('next_refresh_at IS NULL DESC')
            ->orderBy('next_refresh_at')
            ->limit((int) $this->option('limit'))
            ->get(['id']);

        // Done before dispatching: a fast worker could otherwise save its real next_refresh_at first
        // and the lease would overwrite it. Without a lease, jobs that are still pending keep their
        // old date, the same oldest profiles come back every minute, and the ones behind them
        // (maybe another account's) never get a turn.
        Profile::whereIn('id', $due->modelKeys())->update(['next_refresh_at' => now()->addMinutes(self::LEASE_MINUTES)]);

        foreach ($due as $profile) {
            // ShouldBeUnique on the job skips a profile that already has a refresh waiting or running
            RefreshProfile::dispatch($profile->id, $picker->pick($profile))->onQueue('refresh');
        }

        $this->info("Checked {$due->count()} due profiles.");

        return self::SUCCESS;
    }
}
