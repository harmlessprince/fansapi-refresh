# FansAPI profile refresh

A small Laravel 13 service that keeps creator profiles up to date through queued jobs (Redis + Horizon). It saves a
new likes count only when the answer is valid and newer than what is stored, and it keeps one busy account from
holding up the others.

The exercise: reproduce a production failure (the upstream changed its JSON, and started answering 429 and 500),
fix it, and show before and after numbers. Everything below points to a test, a log or a number I measured.
`AI.md` lists the AI tools used, what was checked and what was not.

- **144 tests, 414 assertions** (`php artisan test`).
- **Fixtures** drive the repeatable cases (429, 500, out-of-order revision). The **live profile** from onlyfans.com is
  a second source, described in [section 6](#6-the-live-profile-what-is-verified-and-what-is-not).

## 1. Setup

Needs PHP 8.3+ (with the `redis` and `pcntl` extensions), Composer, and **MySQL 8 and Redis**. `docker-compose.yml`
starts both, with the two databases the project needs (`fansapi_refresh` and `fansapi_refresh_testing`). It is for
local development only (the password is public, and both services listen on 127.0.0.1). *I could not run the compose
file on my own machine, where MySQL and Redis already run elsewhere, so it is checked for syntax only, not started.*
If you use your own MySQL and Redis, create those two databases and edit the `DB_*` and `REDIS_*` lines in `.env`.

```bash
docker compose up -d                   # MySQL on 127.0.0.1:33060, Redis on 127.0.0.1:63790 (skip if you use your own)
composer install
cp .env.example .env && php artisan key:generate     # the defaults in .env.example match docker-compose.yml
php artisan migrate:fresh --seed       # accounts, profiles, link table, attempts; seeds Madison at 120,000 / revision 10
php artisan test                       # uses fansapi_refresh_testing and Redis database 7
```

Run the workload (three terminals):

```bash
php artisan horizon                                   # 3 workers on the "refresh" queue
PHP_CLI_SERVER_WORKERS=8 php artisan serve            # the fake upstream, at 127.0.0.1:8000/fake-upstream
php artisan workload:run --a-jobs=50 --b-jobs=10 --a-limited-for=30 --handler=legacy
php artisan workload:run --a-jobs=50 --b-jobs=10 --a-limited-for=30 --handler=fixed
php artisan refresh:report --since="10 minutes ago"   # the numbers; add --profile=ID to follow one profile
```

The tests use the database named in `phpunit.xml` (`fansapi_refresh_testing`) and Redis database 7. With your own MySQL,
the user in `.env` must be allowed on that database, or put your own settings in `.env.testing`.

## 2. The failure

`app/Jobs/LegacyRefreshProfile.php` is the broken handler, kept only for the reproduction. It reads `likes` from the
top level, defaults a missing value to `0`, and marks every response a success.
`tests/Feature/ReproductionTest.php` states the correct result; **8 of its 9 tests fail** against the legacy job
(`docs/before.txt`, committed on its own as "Reproduce upstream format bug").

| Upstream answer | What the legacy job did | Correct result |
|---|---|---|
| old format, revision 10 | 120,000, success | 120,000, success (the one passing test) |
| new format, revision 11 | **0**, success | 121,000, success |
| 429, no Retry-After | **0**, success | keep 120,000, retry later |
| 500, empty body | **0**, success, error cleared | keep 120,000, record the error, retry |
| likes missing | **0** | invalid, nothing changes |
| revision 10 arriving after 11 | **overwrote 121,000 with 120,000** | keep 121,000 |

On the queue side the same handler gives no isolation: account A's slow 429s hold every worker, and account B waits
behind them (section 4).

A completed job is not proof of a refresh. That is why every attempt has its own row (`refresh_attempts`) with an
outcome, and why "success" is only ever set by the save.

## 3. The fix

**Parser** (`app/Upstream/ResponseParser.php`) is the only class that reads the raw JSON. It returns a valid result or
throws `InvalidResponse` with a reason. `tests/Unit/ResponseParserTest.php` covers every row:

| Input | Result |
|---|---|
| `likes` at the top level or in `profile.likes`, a whole number >= 0, and an integer `revision` | valid |
| `likes: 0` sent explicitly | valid |
| likes missing (or `null`) | `likes missing` |
| negative, decimal, `true`, or text, including `"120000"` | `likes not a non-negative integer` |
| revision missing or not an integer | `revision missing` |
| empty or not JSON | `body not JSON` |
| `likes` and `profile.likes` both present and different | `conflicting likes` (we do not guess which is right) |

**Safe save** (`app/Profiles/ProfileWriter.php`) is one conditional UPDATE, so late, duplicate and replayed answers
change nothing:

```sql
UPDATE profiles SET likes = ?, revision = ?, last_success_at = ?, last_attempt_at = ?, last_error = NULL,
       next_refresh_at = ?, ...
WHERE id = ? AND (revision IS NULL OR revision < ?)
```

A failure only sets `last_attempt_at` and `last_error`; it never touches `likes`, `revision` or `last_success_at`.
Last attempt, last success and the error are three separate things. A repeated or older answer still moves
`next_refresh_at` forward, otherwise an unchanged profile would be picked again every minute.

**Retries** (`app/Jobs/RefreshProfile.php`, tests in `RefreshRetriesTest.php`):

| Upstream result | Action |
|---|---|
| 200, newer revision | save, `saved` |
| 200, same or older revision | `stale_ignored`, no retry |
| 200, invalid body | record the reason, `invalid`, no retry, the profile rests for an hour |
| 429, no Retry-After | `rate_limited`, put back after a random, growing delay (5, 10, 20, 40 ... capped at 300 s), pause the account |
| 500 or timeout | put back with the same backoff; after 3, `fail(UpstreamUnavailable)` and the profile rests 15 minutes |
| 404 or 410 | `not_found`, fail at once, the profile rests 24 hours |

Rate-limit retries are limited by **time** (`retryUntil`, 15 minutes), not by count, because releases for a pause count
as attempts. The limit of 3 for 500s and timeouts is counted from `refresh_attempts` by job id, for the same reason.

**Account pause and cap** (`RateLimitState`, `AccountThrottle`, tests in `AccountFairnessTest.php`): a 429 pauses the
whole account in Redis for a random 20 to 40 s. The account's other jobs are put back **without calling upstream**, so
workers stay free. Each account is also capped at 5 upstream calls per second (`block(0)`: Laravel's default would
wait up to 3 s for a slot and hold the worker).

**Accounts and profiles.** A profile is one shared row per username (`username` is unique), so everyone sees the same
likes. An *account* is the login a fetch goes through and owns the rate limit. `account_profile` records which
accounts track which profiles, and `refresh_attempts.account_id` records which account fetched. A refresh uses a linked
account that is not limited, or the one free soonest. One job per profile serves all its accounts.

**Scheduler** (`profiles:schedule-refreshes`, every minute, `SchedulingTest.php`): queues up to 500 due profiles.
More than 100,000 likes refresh every 24 hours, everyone else (exactly 100,000 too) every 72. `ShouldBeUnique` stops a
second copy while one is waiting or running. A queued profile is also leased 20 minutes ahead, so the next run reaches
the profiles behind it and one account's backlog cannot keep another account out of the queue.

## 4. Before and after

`workload:run`: account A has 50 profiles and gets slow 429s (1 s each) for the first 30 s; account B has 10 profiles
and always gets valid answers. One job per profile, 3 Horizon workers, MySQL and Redis on a home server.
Output is in `docs/workload-legacy.txt` and `docs/workload-fixed.txt`.

| Measure | Legacy | Fixed |
|---|---|---|
| Real successes, A / B | 0 / 0 | **50 / 10** |
| Successes the system claimed (`last_success_at` set), A / B | 50 / 10 | 50 / 10 |
| Upstream calls, A / B | 50 / 10 | 53 / 10 |
| Calls per real success, A / B | n/a | 1.06 / 1 |
| Account B's 10 profiles all done at | 21.8 s | **7.5 s** |
| Account A's profiles done at | 21.2 s (with wrong data) | 55.5 s (after the limit ended) |
| Profiles with likes = 0 that should not be | **60** | **0** |

- **Account B finishes while A is still limited, and A recovers when the limit clears** (all 50 saved).
- A made 53 calls, not 50, because the first 3 jobs started on 3 workers at once, before any of them knew the account
  was limited. The other 47 stepped aside without calling upstream.
- **Read the "oldest job" age with care.** It is the time since a job was first pushed. It was 19.8 s for legacy and
  51 to 54 s for fixed, because A's jobs deliberately wait out the 30 s limit while legacy "finishes" them at once with
  wrong data. B's finish time, the real successes and the wiped profiles are the numbers that show the fix.
- **Replay after the write** (end of `docs/workload-fixed.txt`): the same answer for `wl-b-001` after its save leaves
  the row unchanged and the attempt is `stale_ignored`. This simulates a worker that saved and died before
  acknowledging. It does **not** prove behaviour if the process is killed in the middle of a query, or if Redis fails.
- **Follow one profile** (`docs/follow-one-profile.txt`): `wl-a-001` goes from `rate_limited`, through the account being
  paused and the job stepping aside, to `saved`, shown once from the database and once from the log alone.
- `attempt` counts every release, including steps aside, so that profile's first real call after the pause shows
  attempt 4. Upstream calls per account are in the report.

Logs are one JSON line per attempt on the `refresh` channel (`storage/logs/refresh-*.log`): account, profile, job,
attempt, outcome, HTTP status, revision seen, a short reason and the duration. A test checks that headers, cookies and
upstream bodies never reach the file. `php artisan refresh:report` prints successful refreshes and attempts per
success per account, the oldest waiting job, and a check of the stored data (`docs/report-after.txt`).

## 5. Timeouts

HTTP **10 s** < job **30 s** < worker (Horizon) **60 s** < `retry_after` **90 s**. `RefreshRetriesTest` asserts 30, 60
and 90.

- The HTTP timeout is well under the job timeout, so a slow upstream fails the attempt cleanly.
- The job timeout makes the worker kill an attempt that runs too long. The worker timeout is at least that.
- `retry_after` is how long Redis waits before it assumes a job was lost and gives it to another worker. If it were
  shorter than a job's run time, a second worker would take a job that is still running.
- Two workers can still get the same job after a crash or a slow attempt. Two protections cover that:
  `WithoutOverlapping` per profile (the second worker waits 10 s) and the revision check in the save (a doubled write
  changes nothing). `ShouldBeUnique` is a different protection: it stops a second *copy* being queued.

## 6. The live profile: what is verified and what is not

`UPSTREAM_DRIVER=live` fetches `onlyfans.com/api2/v2/users/{username}` directly, as the exercise asks. The fixtures
(`UPSTREAM_DRIVER=fake`, the default) are what make 429, 500 and out-of-order revisions repeatable.

- **Likes** is `favoritedCount` (618.9K on the page; it moved from 618,926 to 618,939 within minutes).
- **There is no revision in the live data.** The time the request started, in milliseconds, stands in for it. A later
  request always gets a higher number, so an older answer arriving late is still ignored. It is not a real upstream
  version, and likes can change without any version change.
- **Public profile fields stored** in the same conditional UPDATE as likes: id, name, verified, join date, location,
  website, avatar, header, and the post, photo, video and media counts (not the long "about" text). Hidden fields come
  back `null`, which is fine. At about 618,900 likes this profile refreshes every 24 hours.
- **The live call needs time-bound signed headers** (`app-token`, cookies, `sign`, `time`, `x-bc`, `x-hash`,
  `x-of-rev`) that the site's JavaScript computes. A plain request gets a 400.

```bash
# in your browser: open onlyfans.com/madison420ivy logged out, DevTools > Network > the api2/v2/users/... request >
# Copy > Copy as cURL (bash). Then:
pbpaste | php artisan live:headers                    # writes UPSTREAM_LIVE_HEADERS into .env (shows names, never values)
php artisan profiles:fetch madison420ivy --live       # fetch now, no queue, and print what was stored
```

> **These headers expire within minutes.** If the live fetch answers 400 or 403 when you review this, the copied
> headers have most likely gone stale: copy a fresh request and run `live:headers` again. The command says so too.

**Verified:**
- **The live call from PHP, end to end.** After `live:headers`, `profiles:fetch madison420ivy --live` returned HTTP 200 and
  saved the profile (Madison Ivy, 618,999 likes, 186 posts / 723 photos / 210 videos, next refresh 24 hours ahead). A
  second fetch 24 seconds later saved again with a higher revision (`docs/live-fetch.txt`). Likes was 618,926, then
  618,939, then 618,999 across my checks, so the value really moves.
- The parser and the client against a fixture captured from the real response (`onlyfans_profile.json`), the
  header-handling command, and a `curl` with the browser's own headers (HTTP 200).
- Before the headers were saved, the same command answered 400 and left the stored profile unchanged.

**Not verified:** how long the copied headers stay valid. They worked within about three minutes of copying, and a
second time 24 seconds later. After that I do not know.
**Not built, on purpose:** generating the signed headers myself. That means reproducing a third party's request
signing (anti-automation), which breaks with every site build and which I would not ship without the site owner's
say-so. The header source is a `HeaderProvider` interface (`.env` by default), so a signer can be added without
touching the client.

## 7. Remaining limits, and time spent

- The live call is not unattended: it needs fresh headers (section 6).
- The first burst of an account's jobs is not protected: with N workers, up to N calls hit the limit before the pause
  is known (53 calls for 50 jobs).
- The pause is a fixed 20 to 40 s, not tuned to the real limit.
- The scheduler queues at most 500 profiles per minute (section 9).
- The replay shows safe re-execution only, not a real crash or a Redis failure.
- The Horizon dashboard was not inspected visually; I used the CLI, Redis keys and the report.
- Tests need MySQL and Redis. The workload ran on a remote MySQL and Redis, so each job pays network latency; absolute
  times will differ locally, the comparison should not.
- Two accounts that track the same username share one profile row; there is no rule yet for who may add a profile.
- Laravel Scout (database driver) is installed because the brief lists it, but no model is searchable: search was not
  required, so I did not build any.
- An "account" is my reading of the brief: the login a fetch goes through. The brief does not define it.

**Time spent:** TODO(Taofeeq): fill in the real hours per part (setup, reproduction, fix, queue and workload, live
profile, logs and report, write-up).

## 8. Production plan

**First 15 minutes**
- Check Horizon: wait times per queue, failed jobs, and whether workers are busy or idle.
- Count profiles with `likes = 0` that had a value (`php artisan refresh:report`, "wiped profiles"); that tells you
  whether data is being damaged now.
- Pause refreshes for the affected accounts (stop the scheduler entry or pause the queue) so bad answers stop being
  written.
- Confirm the format change from a **raw** upstream response, not from our parsed data.

**Rollout**
- Deploy the parser behind a config flag; enable it for one account first.
- Watch `saved` against `invalid` and `rate_limited` in `refresh_attempts` and the `refresh` log; enable it for all
  accounts only if they look healthy.

**Roll back when** invalid or failed attempts rise above the rate from before the change, or `likes = 0` appears on
profiles that had a value.

**Verify recovery**
- Horizon wait times are back to normal and the oldest due profile is no longer growing.
- Attempts per success are close to 1 for each account.
- No wiped profiles, and a sample of profiles matches what upstream returns now.

## 9. Scaling to 50 million jobs a day

50,000,000 / 86,400 s is about **579 jobs a second on average**. That says nothing about peak load or required
capacity; a local run (60 jobs) is not proof this handles it.

**What I would measure next**
- **Peak arrivals:** jobs per minute at the busiest minute, and the biggest burst per account.
- **Job duration:** p50 and p95 of an attempt. By Little's law, concurrent jobs = arrival rate x duration (579/s at
  0.5 s is about 290 at once), which sizes the workers.
- **Retry amplification:** attempts per success, per account (1.06 for A in the workload).
- **Redis:** memory and operations per second. Horizon keeps every completed job's payload for an hour, so the default
  would hold about 2 million entries (579 x 3,600).
- **Database:** writes per second. Each job writes an attempt row (insert, then update) and the profile row: about
  1,700 writes a second at 579 jobs a second, plus the scheduler's lease update.
- **Upstream limits and the largest accounts:** at 5 calls per second per account, 579 a second needs at least 116
  accounts working in parallel, and the share of the biggest accounts shows whether a few of them cap the total.

**Likely bottleneck, and why.** Two limits show up before anything else:
1. **The scheduler.** It queues at most 500 profiles a minute, which is about 8 a second against 579 needed. At 50
   million profiles on a 24-hour cycle about 35,000 become due every minute. This is arithmetic, not a measurement,
   and it is the first thing to fix.
2. **The per-attempt writes on one database.** The attempt row and the profile UPDATE are the heaviest recurring work
   per job.

**Evidence to collect:** the scheduler's due backlog per minute and the oldest due profile's age; MySQL row-lock waits
and slow queries on `refresh_attempts` and `profiles` (and the replication lag if there are replicas); Horizon wait
times per queue; Redis `INFO` (memory, ops per second).

**First changes**
1. Let the scheduler fill the queue in chunks until the backlog is gone, and use an index-friendly ordering.
2. Write one attempt row at the end instead of an insert plus an update, or sample the attempt rows for successful
   refreshes, and move the hot counters to Redis.
3. Shorten Horizon's job retention.
4. Then partition the queues by account group, so one group cannot starve another, and add workers per group.
