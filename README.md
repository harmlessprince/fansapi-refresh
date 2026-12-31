# FansAPI Profile Refresh — Keeping Creator Profiles Fresh Without Trusting a Finished Job

A queue of jobs refreshes creator profiles from an upstream, and a profile only changes when
the answer is valid and newer than what's stored.

This shows three things: a production bug reproduced first and fixed second, with failing
tests to prove it; a queue that keeps moving when one account gets rate limited, with before
and after numbers from the same workload; and a live fetch of a real profile from
onlyfans.com, with an honest account of what that call needs and what I verified.

The upstream is faked on purpose for the cases that have to be repeatable (the new JSON format, a 429,
a 500, an older revision arriving late). The live call is real, but it needs time-bound headers copied
from a browser, and I did not build code that reproduces the site's request signing. The longer reasoning
is in [`docs/design.md`](docs/design.md) and the exact rules are in [`docs/rules.md`](docs/rules.md).
[`AI.md`](AI.md) lists the AI tools I used, what I checked, and what I haven't verified.

## Table of Contents

- [Setup](#setup)
- [Running tests](#running-tests)
- [How it works](#how-it-works)
  - [The refresh flow](#the-refresh-flow)
  - [The failure I reproduced](#the-failure-i-reproduced)
  - [What the fix does](#what-the-fix-does)
  - [Memory](#memory)
  - [The live profile](#the-live-profile)
- [Before and after](#before-and-after)
- [Production plan](#production-plan)
- [Scaling to 50 million jobs a day](#scaling-to-50-million-jobs-a-day)
- [Remaining limits, and what I deliberately did not build](#remaining-limits-and-what-i-deliberately-did-not-build)
- [After the review](#after-the-review)
- [What I Would Do With Two More Weeks](#what-i-would-do-with-two-more-weeks)
- [Time spent](#time-spent)

---

## Setup

Needs PHP 8.3+ with the `redis` and `pcntl` extensions, Composer, and MySQL 8 and Redis.
There's no frontend build: nothing here uses npm, and `composer.lock` is the only lockfile.

```bash
docker compose up -d
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate:fresh --seed
```

`docker compose up -d` starts MySQL 8.4 (`127.0.0.1:33060`) and Redis (`127.0.0.1:63790`) with the two
databases the project uses; wait until `docker compose ps` shows MySQL healthy, then continue. The defaults
in `.env.example` match, so there's nothing to edit, and the seed creates the brief's test profile,
`madison420ivy`, at 120,000 likes and revision 10. The compose file is for local development only (public
password, `127.0.0.1` only) and I checked its syntax but didn't run it, since MySQL and Redis already run
elsewhere for me. To use your own, create the two databases (`fansapi_refresh`, `fansapi_refresh_testing`)
and edit `DB_*` and `REDIS_*` in `.env`.

### Try it

```bash
php artisan horizon                                   # 3 workers on the "refresh" queue
PHP_CLI_SERVER_WORKERS=8 php artisan serve            # the app and the fake upstream, 127.0.0.1:8000
php artisan workload:run --handler=legacy             # the broken handler
php artisan workload:run --handler=fixed              # the fixed one
php artisan refresh:report --since="10 minutes ago"   # the numbers; add --profile=ID to follow one profile
```

- **`/profiles`** (`http://127.0.0.1:8000/profiles`): a basic read-only page of what's stored, with a search
  box (Laravel Scout, database driver). `/profiles/madison420ivy` returns one profile as JSON. No login:
  nothing can be changed through it.
- **`/horizon`**: the Horizon dashboard (open without a login only because `APP_ENV=local`).
- `workload:run` takes `--a-jobs`, `--b-jobs` and `--a-limited-for` (defaults 50, 10 and 30 seconds, as in
  [Before and after](#before-and-after)).

## Running tests

```bash
php artisan test
```

171 tests, 504 assertions, all passing (output in [`docs/after.txt`](docs/after.txt)). They use real MySQL
and Redis, not mocks: the `fansapi_refresh_testing` database and Redis database 7, with a Redis key prefix
per test so the suite can run twice in a row. With your own MySQL, the user in `.env` must be allowed on
that database, or put your settings in `.env.testing`.

---

## How it works

Four tables: `accounts` (the logins a fetch goes through, each owning a rate limit), `profiles` (one shared
row per creator, `username` unique), `account_profile` (which accounts track which profile) and
`refresh_attempts` (one row per try). `last_attempt_at`, `last_success_at` and `last_error` are kept apart on
purpose, and `likes` is `NULL` until a valid number arrives, which isn't the same as `0`. The brief never
defines "account"; this is my reading, and the reasoning is in [`docs/design.md`](docs/design.md).

### The refresh flow

```
profiles:schedule-refreshes   (every minute: picks due profiles, leases them, queues one job each)
  → AccountThrottle           (account paused after a 429? put the job back, no upstream call)
  → WithoutOverlapping        (another worker on this profile? wait 10 seconds)
      → UpstreamClient        (fetches from the fake upstream or from onlyfans.com)
          → ResponseParser    (a valid result, or InvalidResponse with a reason)
              → ProfileWriter (one conditional UPDATE, only if the revision is newer)
                  → a refresh_attempts row, and one log line
```

### The failure I reproduced

[`LegacyRefreshProfile`](app/Jobs/LegacyRefreshProfile.php) is the broken handler, kept only
for the reproduction: it reads `likes` from the top level, defaults a missing value to `0`, and
marks every response a success. `tests/Feature/ReproductionTest.php` states the right result,
and **8 of its 9 tests fail** against the legacy job ([`docs/before.txt`](docs/before.txt)),
saved in a commit of their own before any fix.

- **New format, revision 11** — it stored `0` instead of 121,000, and called it a success.
- **429 with no `Retry-After`, or a 500 with an empty body** — it stored `0`, moved
  `last_success_at` to now, and cleared the error.
- **Likes missing** — `0`, where the right answer is "invalid, change nothing."
- **Revision 10 arriving after revision 11** — it overwrote 121,000 with 120,000.
- **Old format, revision 10** — the one test that passes: the one case the handler was written for.

To watch it happen, run the same tests against the broken job:

```bash
REPRODUCE_WITH=legacy php artisan test --filter=Reproduction     # 8 of 9 fail
php artisan test --filter=Reproduction                           # against the fixed job: all pass
```

On the queue side the same handler has no isolation: one account's slow 429s hold every
worker, and the other account waits behind them.

### What the fix does

- **A finished job isn't a refreshed profile.** "Success" is only set by the save: one conditional
  `UPDATE ... WHERE revision IS NULL OR revision < ?`, so late, duplicate and replayed answers change
  nothing. Every attempt writes a `refresh_attempts` row with its outcome.
- **Bad answers are named.** One parser returns a valid result or an `InvalidResponse` with a reason
  (missing, negative, decimal or text likes; a missing revision; a body that isn't JSON; `likes` and
  `profile.likes` that disagree). An explicit `0` is valid.
- **Each failure has its own retry rule** (table in [`docs/rules.md`](docs/rules.md)): a 429 backs off
  randomly and pauses the account, a 500 or a timeout gets three tries, a 404 fails at once, an
  invalid body isn't retried.
- **One busy account can't take all the workers:** after a 429 its other jobs are put back without
  calling upstream, and each account is capped at 5 calls a second.
- **Scheduling:** up to 500 due profiles a minute, every 24 hours above 100,000 likes and every 72
  otherwise, never queued twice, and leased so one account's backlog can't starve another.
- **Logs:** one JSON line per attempt (account, profile, job, attempt, outcome), never headers or
  bodies; `refresh:report` prints the numbers, and
  [`docs/follow-one-profile.txt`](docs/follow-one-profile.txt) follows one profile from `rate_limited`
  to `saved`.

**How the timeouts relate.** HTTP **10 s** < job **30 s** < worker (Horizon) **60 s** <
`retry_after` **90 s**, and a test asserts 30, 60 and 90. The job timeout makes the worker kill
an attempt that runs too long. `retry_after` is how long Redis waits before it assumes a job was
lost and hands it to another worker; if it were shorter than a job's run time, a second worker
would take a job that's still running.

**Two workers on the same attempt.** After a crash or a slow attempt two workers can get the same
job. `WithoutOverlapping` per profile makes the second one wait, and the revision check in the
save makes a doubled write change nothing. `ShouldBeUnique` is different: it stops a second
*copy* being queued at all.

### Memory

The brief says "without burning too much RAM." A job carries only two ids, never a profile or a response;
the scheduler loads at most 500 rows (just `id` and account ids); a response is decoded once, reduced to a
few fields and dropped, never logged or stored whole; and Horizon restarts a worker that passes 128 MB.
Measured in one process: 200 refreshes added 0.77 MB (about 4 KB each, including `Http::fake` recording
every request), and the scheduler's query for 500 due profiles costs about 3.5 MB. I have not measured a
long-running worker under real load.

### The live profile

`UPSTREAM_DRIVER=live` fetches `onlyfans.com/api2/v2/users/{username}` directly; the fixtures (`fake`,
the default) stay for everything that has to be repeatable.

- **Likes is `favoritedCount`** (the page shows 618.9K; the field read 618,926, then 618,939, then
  618,999 across my checks). **There's no revision in the live data,** so the time the request started,
  in milliseconds, stands in for it. It isn't a real upstream version, and likes can change with no
  version change at all. The public profile fields are saved in the same conditional UPDATE as likes.
- **The call needs time-bound signed headers** that the site's own JavaScript computes; a plain request
  gets a 400. You copy them from your own browser: `pbpaste | php artisan live:headers`, then
  `php artisan profiles:fetch madison420ivy --live`.
  The step-by-step is in [`docs/live-profile.md`](docs/live-profile.md).

> **These headers expire within minutes.** If the live fetch answers 400 or 403 when you review this,
> the copied headers have most likely gone stale: copy a fresh request and run `live:headers` again.
> The command says so itself.

I ran it from PHP, end to end: HTTP 200, the profile saved, and a second fetch 24 seconds later saved
again with a higher revision ([`docs/live-fetch.txt`](docs/live-fetch.txt)). What I don't know is how long
the headers stay valid. I did not build code that generates them (see
[Remaining limits](#remaining-limits-and-what-i-deliberately-did-not-build)).

---

## Before and after

`workload:run`: account A has 50 profiles and gets slow 429s (a second each) for the first 30
seconds; account B has 10 profiles and always gets valid answers. One job per profile, 3 Horizon
workers, MySQL and Redis on a home server. I made A's 429s slow on purpose (`--a-delay-ms`, default
1000): with instant 429s nothing would ever hold a worker, and there would be no contention to fix.
The raw output is in [`docs/workload-legacy.txt`](docs/workload-legacy.txt) and
[`docs/workload-fixed.txt`](docs/workload-fixed.txt).

| Measure | Legacy | Fixed |
|---|---|---|
| Real successes, A / B | 0 / 0 | **50 / 10** |
| Successes the system claimed, A / B | 50 / 10 | 50 / 10 |
| Upstream calls, A / B | 50 / 10 | 53 / 10 |
| Calls per real success, A / B | n/a | 1.06 / 1 |
| Account B's 10 profiles all done at | 21.8 s | **7.5 s** |
| Account A's profiles done at | 21.2 s, with wrong data | 55.5 s, after the limit ended |
| Profiles with likes = 0 that shouldn't be | **60** | **0** |

- **B finishes while A is still limited, and A recovers when the limit clears:** all 50 of its profiles
  saved. A made 53 calls, not 50: the first three jobs started on the three workers at once, before any
  of them knew the account was limited, and the other 47 stepped aside without calling upstream.
- **The "oldest job" age needs care.** It's the time since a job was first pushed: 19.8 s for legacy and
  51 to 54 s for fixed. That looks worse, but A's jobs are deliberately waiting out the 30-second limit
  while legacy "finishes" them at once with wrong data. B's finish time, the real successes and the wiped
  profiles are the numbers that show the fix.
- **The replay after the write** (end of `docs/workload-fixed.txt`): the same answer for `wl-b-001` after
  its save leaves the row unchanged and the attempt is `stale_ignored`. That simulates a worker that saved
  and died before acknowledging. It doesn't prove anything about a process killed mid-query, or about
  Redis failing. Every job also pays network latency to the remote MySQL and Redis, so absolute times will
  differ on your machine; the comparison shouldn't.

---

## Production plan

**First 15 minutes**

- Look at Horizon: wait times per queue, failed jobs, whether the workers are busy or idle.
- Count profiles with `likes = 0` that had a value (`refresh:report`, "wiped profiles"): that says
  whether data is being damaged right now.
- Pause refreshes for the affected accounts so bad answers stop being written.
- Confirm the format change from a **raw** upstream response, not from our parsed data. Nothing was
  deployed on our side, so the cause is upstream.

**Rollout**

- Deploy the parser behind a config flag and turn it on for one account first.
- Watch `saved` against `invalid` and `rate_limited` in `refresh_attempts` and the log, and enable
  it for everyone only if they look healthy.

**Roll back** when invalid or failed attempts rise above the rate from before the change, or when
`likes = 0` shows up on profiles that had a value.

**Verify recovery:** Horizon wait times are back to normal and the oldest due profile has stopped
growing; attempts per success are close to 1 for each account; no wiped profiles; and a sample of
profiles matches what upstream returns now.

## Scaling to 50 million jobs a day

50,000,000 / 86,400 s is about **579 jobs a second on average**, which says nothing about peak load, and
a local run of 60 jobs is not proof this handles it. The full analysis (what I'd measure, the evidence,
the first changes) is in [`docs/scaling.md`](docs/scaling.md). In short:

- **I'd measure** peak arrivals, job duration and concurrency (579 a second at 0.5 s is about 290 jobs at
  once), retry amplification, Redis memory and operations, database writes (about 1,700 a second), and
  upstream limits per account.
- **The likely bottleneck is the scheduler,** by arithmetic: it queues at most 500 profiles a minute, about
  8 a second, against the 579 needed. Next come the per-attempt writes on one database.
- **The first change:** claim due profiles in chunks, in a short transaction with `FOR UPDATE SKIP LOCKED`
  plus the 20-minute lease, so several schedulers can run side by side. I haven't built or tested it.

---

## Remaining limits, and what I deliberately did not build

**What remains broken:** nothing I know of in the code, apart from the first point below. What's limited:

- **The live call isn't unattended.** It needs fresh headers copied from a browser, and I don't know how
  long they stay valid. I did not build code that generates the site's signed headers: the signing values
  change with every site build, so code I wrote today would probably stop working soon after I submit, and
  the only way to check it is against the live site itself. I'd rather hand over a documented fallback
  than code that quietly breaks. The header source is behind an interface, so a signer can be added, and
  I'm happy to build one if you want it.
- **The pause is a fixed 20 to 40 seconds,** not tuned to the real limit, and **an account's first burst
  isn't protected:** with N workers, up to N calls hit the limit before the pause is known (the 53 calls
  for 50 jobs).
- **The scheduler queues at most 500 profiles a minute** (see the scaling section).
- **The replay shows safe re-execution only,** not a real crash or a Redis failure.
- **Two accounts that track the same username share one row;** nothing yet decides who may add one. An
  "account" is my reading of the brief: the login a fetch goes through.
- **The compose file is checked for syntax only,** not started.
- **No auth, and nothing beyond a basic read-only page:** the brief says the UI can be very basic and a
  dashboard isn't required, and there's nothing to change through it.

## After the review

The version I submitted was reviewed and not taken further. The reviewer gave me specific feedback, and I agreed
with all four points. Three are fixed in this version (tests included); the fourth is still open.

- **Live requests depend on copied browser headers, which expire.** Still true, and still the biggest limit
  (see above). Nothing here signs requests or renews headers on its own.
- **No check that the profile belonged to the creator.** The parser used to read likes and nothing else, so a
  redirect or a mixed-up response would have been saved onto the wrong row. Now the live answer's `username`
  must be there and match (case aside), and once the `id` is stored the `id` must match too. Otherwise the
  answer is refused as `wrong profile` and nothing is saved.
- **Missing fields could erase existing data.** The save wrote every profile field, and a field the answer
  left out went in as `NULL`. Now only the fields the answer has are written. A field sent as `null` is still
  stored, because that is a real answer (an empty website).
- **Corrupted records couldn't be repaired.** A row with a higher revision than the upstream's answer ignored
  every correct answer as stale. `php artisan profiles:repair {username}` fetches the profile, runs the same
  checks as a normal refresh (valid answer, right creator), and then overwrites the row, revision included.
  It writes an attempt with the outcome `repaired`.

What the repair command doesn't do: it doesn't find damaged rows for you, and it doesn't lock against a refresh
running at the same moment.

---

## What I Would Do With Two More Weeks

1. Fix the scheduler's 500-a-minute ceiling first (the `SKIP LOCKED` claim step plus the lease), then load
   test the database writes instead of reasoning about them.
2. Run the replay against a real crash: kill a worker mid-query, and kill Redis.
3. Read the rate limit from the upstream's own answers and share the pause across workers before a call
   goes out, so a burst doesn't waste its first calls.
4. Write one attempt row at the end, sampling the successful ones, so the database isn't the first thing to
   give.
5. Add a rule for who may add a profile, and alerts on Horizon's wait time and on profiles whose last
   attempt failed.

## Time spent

About 5 to 6 hours in total, including setup, the reproduction, the fix, the queue and the workload,
the live profile, and this write-up.
