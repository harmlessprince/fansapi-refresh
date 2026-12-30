# Design notes

The longer explanations behind the README, in the order a refresh meets them. The exact rules (what counts as a
valid answer, what each result does, the timeouts) are in [`rules.md`](rules.md) as tables; this is the reasoning.

## The data model

Four tables. `accounts` are the logins a fetch goes through, and each one owns a rate
limit. `profiles` holds one shared row per creator, with `username` unique, so everyone
sees the same likes. `account_profile` records which accounts track which profile.
`refresh_attempts` holds one row per try: which account, which job, the outcome, the HTTP
status, the revision seen.

I first had `account_id` on the profile with a unique key on account plus username. That
lets two accounts hold two copies of the same creator, and the copies can drift — one at
120,000, one at 121,000. One shared row can't drift, and the link table still answers "which
business tracks this profile" and "which one actually fetched it, and when." The brief
never defines "account"; this is my reading of it.

On the profile, three things are kept apart on purpose: `last_attempt_at` (we tried),
`last_success_at` (a valid answer was saved) and `last_error` (why the last try failed).
`likes` is `NULL` when we've never had a valid number, which is not the same as `0`.

## A finished job isn't a refreshed profile

"Success" is only ever set by the save. A job that ends without an exception proves
nothing, so every attempt writes a `refresh_attempts` row with its outcome — `saved`,
`stale_ignored`, `invalid`, `rate_limited`, `server_error`, `timeout`, `not_found` — and
the profile's `last_success_at` only moves when the writer actually saved something.

The save is a single conditional `UPDATE ... WHERE id = ? AND (revision IS NULL OR
revision < ?)`. If it changes no row, the answer was late or a repeat, and nothing is
overwritten. Checking the revision in PHP first and updating after would leave a gap for
another worker to slip into, and the older answer would win. A failure only sets
`last_attempt_at` and `last_error`; it never touches `likes`, `revision` or
`last_success_at`.

An older or repeated answer still moves `next_refresh_at` forward. Otherwise a profile
that hasn't changed upstream would be picked up again every minute for ever.

## Retries and timeouts

Each kind of failure gets its own rule ([`docs/rules.md`](rules.md) has the full
table):

- **429** — put the job back after a random, growing delay, and pause the whole account.
  Retries are limited by time (15 minutes), not by count, because every release counts as
  an attempt and a long pause would use the count up without a single real try.
- **500 or a timeout** — retried with the same backoff, three times at most, then the job
  fails and the profile rests for 15 minutes so the scheduler doesn't hammer a server
  that's already down.
- **404 or 410** — fails at once; retrying won't help.
- **An invalid body** — recorded with the reason, not retried, because it won't fix itself.

The timeouts are nested: HTTP **10 s** < job **30 s** < worker (Horizon) **60 s** <
`retry_after` **90 s**, and a test asserts 30, 60 and 90. The job timeout makes the worker
kill an attempt that runs too long. `retry_after` is how long Redis waits before it assumes
a job was lost and hands it to another worker — if it were shorter than a job's run time,
a second worker would take a job that's still running.

Two workers can still end up with the same job, after a crash or a slow attempt. Two
things cover that: `WithoutOverlapping` per profile, so the second worker waits, and the
revision check in the save, so a doubled write changes nothing. `ShouldBeUnique` is a
different protection: it stops a second *copy* of the job being queued at all.

## One busy account

When an account gets a 429, `RateLimitState` marks it paused in Redis for a random 20 to
40 seconds. Every other job for that account is put back **without calling upstream**, so
the workers stay free for other accounts. On top of that, each account is capped at 5
upstream calls per second.

One detail that matters here: `Redis::throttle()` waits up to three seconds for a free
slot by default, which would hold the very worker we're trying to free. The middleware
uses `block(0)`, so it gives up immediately and puts the job back.

A profile can have several accounts, so a refresh goes through one that isn't limited, or
the one that will be free soonest. It's one job per profile either way; the data is
shared.

## Scheduling

`profiles:schedule-refreshes` runs every minute and queues up to 500 due profiles. More
than 100,000 likes refresh every 24 hours; everyone else, exactly 100,000 included,
every 72. `ShouldBeUnique` stops a second copy while one is waiting or running.

The scheduler also leases each profile it queues, pushing `next_refresh_at` 20 minutes
ahead. Without that, the same 500 oldest profiles come back every minute while their jobs
are still pending, and the profiles behind them never get a turn — so one account's
backlog could keep another account's profiles out of the queue entirely.

## Logs and the report

Every attempt writes one JSON line on its own `refresh` channel
(`storage/logs/refresh-*.log`): account, profile, username, job, attempt, outcome, HTTP
status, revision seen, a short reason, and the duration. Two more lines make a pause
visible: `refresh.account_paused` and `refresh.stepped_aside`. A test checks that headers,
cookies and upstream bodies never reach the file.

`attempt` is the queue's counter, so every release counts, including a step aside. A
profile that waited out a pause shows attempt 4 for its first real call. The number of
upstream calls per account is in the report instead.

`php artisan refresh:report` prints the three things the brief asks for: successful
refreshes and attempts per success per account, the oldest waiting job, and a check of the
stored data (wiped profiles, profiles whose last attempt failed). The report compares
times with the application's clock, not MySQL's `NOW()`, because the database server can
sit in a different timezone from the one Laravel wrote the timestamps in.

[`docs/follow-one-profile.txt`](follow-one-profile.txt) follows `wl-a-001` from
`rate_limited` to `saved`, once from the database and once from the log alone.
