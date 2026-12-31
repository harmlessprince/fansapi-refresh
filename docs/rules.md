# Rules

The exact rules the refresh follows, in one place. The README explains why; this is what.
Each rule has a test that fails if the rule is broken — the file is named next to it.

## What counts as a valid answer

`App\Upstream\ResponseParser` is the only class that reads the raw JSON. It returns a
`ProfileResponse` (likes, revision, and for the live format the public profile fields) or
throws `InvalidResponse` with the reason. Checked in this order:

| Input | Result |
| ----- | ------ |
| Body is empty, not JSON, or not an object | `body not JSON` |
| `likes` missing at the top level and in `profile.likes`, or `null` | `likes missing` |
| `likes` and `profile.likes` both present and different | `conflicting likes` |
| likes is negative, a decimal, `true`, or text — including `"120000"` | `likes not a non-negative integer` |
| `revision` missing, or not an integer | `revision missing` |
| likes a whole number ≥ 0 and an integer revision | valid |

An explicit `likes: 0` is valid, and a missing one is not. Likes is read from the top level
(the old format) or from `profile.likes` (the new one). We don't pick when the two
disagree: a wrong number stored silently is the bug we're fixing.

onlyfans.com's own format (`favoritedCount`, no revision) goes through the same checks,
with the request's start time in milliseconds standing in for the revision. It also checks the
answer is about the creator we asked for: `username` must be present and match (case aside), and
once `onlyfans_id` is stored, `id` must match; otherwise `wrong profile`. Tests:
`tests/Unit/ResponseParserTest.php`.

## When an answer is saved

`App\Profiles\ProfileWriter::saveValid` writes with one conditional UPDATE:

```sql
UPDATE profiles
SET likes = ?, revision = ?, last_success_at = ?, last_attempt_at = ?, last_error = NULL,
    next_refresh_at = ?   -- and the public profile fields, for the live format
WHERE id = ? AND (revision IS NULL OR revision < ?)
```

Only fields the answer contains are written: a missing field leaves the stored value alone.
`profiles:repair {username}` is the one path that skips the revision check (same answer checks,
then `ProfileWriter::repair`, outcome `repaired`).

If it changes no row, the answer was late or a repeat: the attempt is `stale_ignored`, the
stored data stays, and `next_refresh_at` still moves forward so the profile isn't picked up
again at once. A failure only sets `last_attempt_at` and `last_error`.

Tests: `tests/Feature/RefreshProfileTest.php` — a new format, a failed request, an invalid
answer, an older revision arriving last, a replay after the write, a duplicate create.

## What each result does

`App\Jobs\RefreshProfile`, one `refresh_attempts` row per try. Tests:
`tests/Feature/RefreshRetriesTest.php`.

| Upstream result | Outcome | Retry? | The profile afterwards |
| --------------- | ------- | ------ | ---------------------- |
| 200, valid, newer revision | `saved` | no | updated; next refresh in 24 or 72 hours |
| 200, valid, same or older revision | `stale_ignored` | no | unchanged; next refresh moved forward |
| 200, invalid body | `invalid` | no | unchanged; `last_error` set; rests 1 hour |
| 429, no `Retry-After` | `rate_limited` | yes, put back after 5, 10, 20, 40 … up to 300 seconds (random between half and the full value), for up to 15 minutes | unchanged; the whole account is paused for 20 to 40 seconds |
| 500 | `server_error` | yes, same delay, 3 tries in all | unchanged; after the third the job fails and the profile rests 15 minutes |
| connection or read timeout | `timeout` | as for 500 | as for 500 |
| 404 or 410 | `not_found` | no, fails at once | unchanged; rests 24 hours |
| any other non-2xx (for example 400 or 403) | `invalid` | no | unchanged; rests 1 hour |

The limit of 3 for 500s and timeouts is counted from `refresh_attempts` by job id, not from
the queue's attempt counter, because a release for a 429 also raises that counter.

## When an account is paused or capped

`App\Upstream\RateLimitState` and `App\Jobs\Middleware\AccountThrottle`. Tests:
`tests/Feature/AccountFairnessTest.php`.

| Situation | What happens |
| --------- | ------------ |
| A job gets a 429 | The account is marked paused in Redis for a random 20 to 40 seconds |
| A job starts for a paused account | It is put back for the time left plus 0 to 5 seconds, with no upstream call and no attempt row |
| An account makes more than 5 upstream calls in a second | The job is put back for 1 to 3 seconds; it doesn't wait for a free slot |
| A profile has several accounts | The refresh uses one that isn't paused, else the one that will be free soonest, else the lowest id |

## When a profile is due

`profiles:schedule-refreshes`, every minute. Tests: `tests/Feature/SchedulingTest.php`.

| Likes (last valid) | Refresh every |
| ------------------ | ------------- |
| more than 100,000 | 24 hours |
| exactly 100,000 | 72 hours |
| less than 100,000, or none yet | 72 hours |

A profile is due when `next_refresh_at` is empty or in the past, and some account tracks
it. Up to 500 are queued per run, never-refreshed first and then the oldest. A queued
profile is leased 20 minutes ahead, and the job is `ShouldBeUnique`, so a profile that
already has a job waiting or running isn't queued twice.

## How the timeouts fit together

| Setting | Where | Value | Rule |
| ------- | ----- | ----- | ---- |
| HTTP timeout | `UpstreamClient` | 10 s (connect 3 s) | well under the job timeout |
| Job timeout | `RefreshProfile::$timeout` | 30 s | the worker kills an attempt that runs longer |
| Worker timeout | Horizon supervisor | 60 s | at least the job timeout |
| `retry_after` | `config/queue.php`, redis | 90 s | longer than the worker timeout |

If `retry_after` were shorter than a job's run time, Redis would give the same job to a
second worker while the first is still running it. Test: `test_the_timeouts_fit_together`
in `RefreshRetriesTest`.
