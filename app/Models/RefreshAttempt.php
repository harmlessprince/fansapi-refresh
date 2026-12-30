<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;

class RefreshAttempt extends Model
{
    use HasFactory;

    // the table only has started_at and finished_at, no created_at or updated_at
    public $timestamps = false;

    // kept on the object only (not in the table) so finish() can log the duration and the username
    public ?float $startedAtMicro = null;

    public ?string $profileUsername = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    // called when a job begins an attempt; finish() fills in how it went
    public static function start(Profile $profile, Account $account, string $jobUuid, int $attempt): self
    {
        $record = self::create([
            'profile_id' => $profile->id,
            'account_id' => $account->id,
            'job_uuid' => $jobUuid,
            'attempt' => $attempt,
            'started_at' => now(),
        ]);

        $record->startedAtMicro = microtime(true);
        $record->profileUsername = $profile->username;

        return $record;
    }

    public function finish(string $outcome, ?int $httpStatus = null, ?string $error = null, ?int $revisionSeen = null): void
    {
        $this->update([
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'error' => $error === null ? null : mb_substr($error, 0, 255),
            'revision_seen' => $revisionSeen,
            'finished_at' => now(),
        ]);

        // One line per attempt: follow an account, profile, job and attempt through a failure and recovery.
        // Only ids, the outcome and a short reason: never headers, cookies or the upstream body.
        Log::channel('refresh')->info('refresh.attempt', [
            'account_id' => $this->account_id,
            'profile_id' => $this->profile_id,
            'username' => $this->profileUsername,
            'job_uuid' => $this->job_uuid,
            'attempt' => $this->attempt,
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'revision_seen' => $revisionSeen,
            'error' => $this->error,
            'duration_ms' => $this->startedAtMicro === null ? null : (int) round((microtime(true) - $this->startedAtMicro) * 1000),
        ]);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
