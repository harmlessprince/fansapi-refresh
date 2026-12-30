<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefreshAttempt extends Model
{
    use HasFactory;

    // the table only has started_at and finished_at, no created_at or updated_at
    public $timestamps = false;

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
        return self::create([
            'profile_id' => $profile->id,
            'account_id' => $account->id,
            'job_uuid' => $jobUuid,
            'attempt' => $attempt,
            'started_at' => now(),
        ]);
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
