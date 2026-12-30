# FansAPI Profile Refresh — Keeping Creator Profiles Fresh Without Trusting a Finished Job

A queue of jobs refreshes creator profiles from an upstream, and a profile only changes when
the answer is valid and newer than what's stored.

This shows three things: a production bug reproduced first and fixed second, with the
failing tests committed before the fix; a queue that keeps moving when one account gets
rate limited, with before and after numbers from the same workload; and a live fetch of a
real profile from onlyfans.com, with an honest account of what that call needs and what I
actually verified.

The upstream is faked on purpose for the cases that have to be repeatable — the new JSON
format, a 429, a 500, an older revision arriving late. A real upstream can't be asked to
fail on demand. The live call is real, but it needs time-bound headers copied from a
browser, and I deliberately did not build code that reproduces the site's request signing.
Both are explained below. [`AI.md`](AI.md) lists the AI tools I used, what I checked, and
what I haven't verified.

## Table of Contents

- [Setup](#setup)
- [Running tests](#running-tests)
- [How it works](#how-it-works)
  - [The data model](#the-data-model)
  - [The refresh flow](#the-refresh-flow)
  - [The failure I reproduced](#the-failure-i-reproduced)
  - [A finished job isn't a refreshed profile](#a-finished-job-isnt-a-refreshed-profile)
  - [Retries and timeouts](#retries-and-timeouts)
  - [One busy account](#one-busy-account)
  - [Scheduling](#scheduling)
  - [Logs and the report](#logs-and-the-report)
  - [The live profile](#the-live-profile)
- [Before and after](#before-and-after)
- [Production plan](#production-plan)
- [Scaling to 50 million jobs a day](#scaling-to-50-million-jobs-a-day)
- [What I Deliberately Did Not Build, and Why](#what-i-deliberately-did-not-build-and-why)
- [What I Would Do With Two More Weeks](#what-i-would-do-with-two-more-weeks)
- [Time spent](#time-spent)

---

## Setup

### Dependencies

- PHP 8.3+ with the `redis` and `pcntl` extensions, and Composer
- MySQL 8 and Redis — [Docker](https://docs.docker.com/desktop/) is the easy way to get both

### Docker (recommended)

```bash
docker compose up -d
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate:fresh --seed
```

`docker compose up -d` brings up MySQL 8.4 on `127.0.0.1:33060` and Redis on
`127.0.0.1:63790`, and creates the two databases the project uses: `fansapi_refresh` and
`fansapi_refresh_testing`. On the first start MySQL needs a few seconds, so wait until
`docker compose ps` shows it as healthy before `migrate:fresh`. The defaults in `.env.example`
already match, so there's nothing to edit. The seed creates one account and the test profile from the brief,
`madison420ivy`, at 120,000 likes and revision 10.

This compose file is for local development only: the password is public, so both
services listen on `127.0.0.1`. I didn't start it on my own machine (MySQL and Redis
already run elsewhere for me), so it's checked for syntax, not run.

### Without Docker

Point the `DB_*` and `REDIS_*` lines in `.env` at your own MySQL 8 and Redis, and create
the two databases above. Everything else is the same.

### Try it

The workload needs three terminals:

```bash
php artisan horizon                                   # 3 workers on the "refresh" queue
PHP_CLI_SERVER_WORKERS=8 php artisan serve            # the fake upstream, 127.0.0.1:8000
php artisan workload:run --handler=legacy             # the broken handler
php artisan workload:run --handler=fixed              # the fixed one
php artisan refresh:report --since="10 minutes ago"   # the numbers
```

The Horizon dashboard is at `http://127.0.0.1:8000/horizon` while the app is served and Horizon is running:
the workers, the jobs as they complete, and the wait times. (It's open without a login only because
`APP_ENV=local`; Horizon's gate in `HorizonServiceProvider` decides who may see it anywhere else.)

To look at what's stored, open `http://127.0.0.1:8000/profiles` (the same `php artisan serve` as the
fake upstream): a basic read-only page with every profile's likes, revision, last success, last error
and next refresh. One profile as JSON: `/profiles/madison420ivy`. There's no login, because there's
nothing to change through it.

`workload:run` takes `--a-jobs`, `--b-jobs` and `--a-limited-for`; the defaults are the
50, 10 and 30 seconds used in [Before and after](#before-and-after). `refresh:report
--profile=ID` follows one profile from its first failure to recovery.

## Running tests

```bash
php artisan test
```

150 tests, 440 assertions. They run against real MySQL and Redis, not mocks, using the
`fansapi_refresh_testing` database and Redis database 7, so they never touch the data from
the workload. Each test gets its own Redis key prefix, so you can run the suite twice in a row. If you use your own MySQL, the user in `.env` must be allowed on that
database, or put your own settings in `.env.testing`.

---

## How it works

### The data model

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

The parser is the only class that reads the raw JSON, and the writer is the only class
that changes `likes`, `revision` and `last_success_at`. The rules for both are in
[`docs/rules.md`](docs/rules.md).

### The failure I reproduced

[`LegacyRefreshProfile`](app/Jobs/LegacyRefreshProfile.php) is the broken handler, kept
only for the reproduction. It reads `likes` from the top level, defaults a missing value
to `0`, and marks every response a success. `tests/Feature/ReproductionTest.php` states
what the right result is, and **8 of its 9 tests fail** against the legacy job
([`docs/before.txt`](docs/before.txt)), in a commit of their own before any fix (`1f237f3`, "Reproduce
upstream format bug"; the zip has no git history, so the commits are listed in
[`docs/history.txt`](docs/history.txt)).

To watch it happen yourself, run the same tests against the broken job:

```bash
REPRODUCE_WITH=legacy php artisan test --filter=Reproduction     # 8 of 9 fail
php artisan test --filter=Reproduction                           # against the fixed job: all pass
```

- **New format, revision 11** — it stored `0` instead of 121,000, and called it a success.
- **429 with no `Retry-After`, or a 500 with an empty body** — it stored `0`, moved
  `last_success_at` to now, and cleared the error.
- **Likes missing** — `0`, where the right answer is "invalid, change nothing."
- **Revision 10 arriving after revision 11** — it overwrote 121,000 with 120,000.
- **Old format, revision 10** — the one test that passes, because that's the one case the
  handler was written for.

On the queue side, the same handler has no isolation: one account's slow 429s hold every
worker, and the other account waits behind them.

### A finished job isn't a refreshed profile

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

### Retries and timeouts

Each kind of failure gets its own rule ([`docs/rules.md`](docs/rules.md) has the full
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

### One busy account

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

### Scheduling

`profiles:schedule-refreshes` runs every minute and queues up to 500 due profiles. More
than 100,000 likes refresh every 24 hours; everyone else, exactly 100,000 included,
every 72. `ShouldBeUnique` stops a second copy while one is waiting or running.

The scheduler also leases each profile it queues, pushing `next_refresh_at` 20 minutes
ahead. Without that, the same 500 oldest profiles come back every minute while their jobs
are still pending, and the profiles behind them never get a turn — so one account's
backlog could keep another account's profiles out of the queue entirely.

### Logs and the report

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

[`docs/follow-one-profile.txt`](docs/follow-one-profile.txt) follows `wl-a-001` from
`rate_limited` to `saved`, once from the database and once from the log alone.

### The live profile

`UPSTREAM_DRIVER=live` fetches `onlyfans.com/api2/v2/users/{username}` directly. The
fixtures (`fake`, the default) stay for everything that has to be repeatable.

- **Likes is `favoritedCount`.** The page shows 618.9K and the field was 618,926, then
  618,939, then 618,999 across my checks, so it really moves.
- **There's no revision in the live data.** The time the request started, in milliseconds,
  stands in for it. A later request always gets a higher number, so an older answer
  arriving late is still ignored. It isn't a real upstream version, and likes can change
  with no version change at all.
- **The public profile fields** — id, name, verified, join date, location, website, avatar,
  header, and the post, photo, video and media counts — are written in the same conditional
  UPDATE as likes, so a stale answer changes none of them. I left out the long "about"
  text. At about 618,900 likes this profile refreshes every 24 hours.
- **The call needs time-bound signed headers** (`app-token`, cookies, `sign`, `time`,
  `x-bc`, `x-hash`, `x-of-rev`) that the site's own JavaScript computes. A plain request
  gets a 400.

To run it you need the profile request from your own browser, copied as a cURL command. Step by
step (Chrome; Edge is the same):

1. Open a **private window**, so you're logged out, and go to `https://onlyfans.com/madison420ivy`.
2. Open DevTools: right-click the page and choose **Inspect**, or press `F12` (Windows, Linux) or
   `Cmd + Option + I` (Mac).
3. Click the **Network** tab, then the **Fetch/XHR** filter.
4. Reload the page (`F5`, or `Cmd + R`) so the requests are recorded.
5. In the list, find the request whose URL ends in `/api2/v2/users/madison420ivy` — the name column
   shows `madison420ivy`, and the status is `200`. Not the ones that end in `/posts` or anything else.
6. Right-click that request, then **Copy** → **Copy as cURL (bash)**. Choose "bash", not "cmd" or "PowerShell",
   because the command reads the bash format.
7. In the project folder, turn it into the setting:

   ```bash
   pbpaste | php artisan live:headers                 # Mac: reads the clipboard
   php artisan live:headers --file=curl.txt           # anywhere: paste the copied text into curl.txt first
   ```

   It saves the headers in `.env` and prints their names, never their values. `curl.txt` is git-ignored;
   delete it once you've run the command.
8. Fetch the profile **right away**, within a minute or two:

   ```bash
   php artisan profiles:fetch madison420ivy --live    # fetch now, no queue, show what was stored
   ```

The copied text contains your cookies and the signature, so paste it nowhere except into that command.
In Firefox the menu is right-click → **Copy Value** → **Copy as cURL**, and in Safari it is **Develop** →
**Show Web Inspector** → **Network**, then right-click → **Copy as cURL**; I only used Chrome, so those
menu names may differ a little.

> **These headers expire within minutes.** If the live fetch answers 400 or 403 when you
> review this, the copied headers have most likely gone stale — copy a fresh request and
> run `live:headers` again. The command says so itself.

I ran this from PHP, end to end: HTTP 200, the profile saved, and a second fetch 24
seconds later saved again with a higher revision ([`docs/live-fetch.txt`](docs/live-fetch.txt)).
Before the headers were set, the same command answered 400 and left the stored profile
untouched. What I don't know is how long the headers stay valid: they worked within about
three minutes of copying, and a second time 24 seconds later.

The header source sits behind a `HeaderProvider` interface (`.env` by default), so a
signer could be added by binding another provider, without touching the client.

---

## Before and after

`workload:run`: account A has 50 profiles and gets slow 429s (a second each) for the first
30 seconds; account B has 10 profiles and always gets valid answers. One job per profile,
3 Horizon workers, MySQL and Redis on a home server. I made A's 429s slow on purpose
(`--a-delay-ms`, default 1000): with instant 429s nothing would ever hold a worker, and there
would be no contention to fix. The raw output is in
[`docs/workload-legacy.txt`](docs/workload-legacy.txt) and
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

- **B finishes while A is still limited, and A recovers when the limit clears** — all 50
  of its profiles saved.
- **A made 53 calls, not 50.** The first three jobs started on the three workers at once,
  before any of them knew the account was limited. The other 47 stepped aside without
  calling upstream.
- **The "oldest job" age needs care.** It's the time since a job was first pushed: 19.8 s
  for legacy and 51 to 54 s for fixed. That looks worse, but A's jobs are deliberately
  waiting out the 30-second limit, while legacy "finishes" them at once with wrong data.
  B's finish time, the real successes and the wiped profiles are the numbers that show the
  fix.
- **The replay after the write** (the end of `docs/workload-fixed.txt`): the same answer
  for `wl-b-001` after its save leaves the row unchanged and the attempt is
  `stale_ignored`. That simulates a worker that saved and died before acknowledging. It
  doesn't prove anything about a process killed in the middle of a query, or about Redis
  itself failing.
- Every job pays network latency to the remote MySQL and Redis, so absolute times will be
  different on your machine. The comparison shouldn't be.

---

## Production plan

**First 15 minutes**

- Look at Horizon: wait times per queue, failed jobs, whether the workers are busy or
  idle.
- Count profiles with `likes = 0` that had a value (`refresh:report`, "wiped profiles").
  That says whether data is being damaged right now.
- Pause refreshes for the affected accounts so bad answers stop being written.
- Confirm the format change from a **raw** upstream response, not from our parsed data.

**Rollout**

- Deploy the parser behind a config flag and turn it on for one account first.
- Watch `saved` against `invalid` and `rate_limited` in `refresh_attempts` and the log,
  and only enable it for everyone if they look healthy.

**Roll back** when invalid or failed attempts rise above the rate from before the change,
or when `likes = 0` shows up on profiles that had a value.

**Verify recovery:** Horizon wait times are back to normal and the oldest due profile has
stopped growing; attempts per success are close to 1 for each account; no wiped profiles;
and a sample of profiles matches what upstream returns now.

## Scaling to 50 million jobs a day

50,000,000 / 86,400 s is about **579 jobs a second on average**. That says nothing about
peak load or the capacity needed, and a local run of 60 jobs is not proof this handles it.

**What I'd measure next**

- **Peak arrivals:** jobs per minute at the busiest minute, and the biggest burst per
  account.
- **Job duration** (p50 and p95) and **concurrency.** By Little's law, concurrent jobs =
  arrival rate × duration, so 579 a second at 0.5 s is about 290 jobs at once. That sizes
  the workers.
- **Retry amplification:** attempts per success, per account (1.06 for account A in the
  workload).
- **Redis:** memory and operations per second. Horizon keeps completed jobs for an hour,
  which at this rate is about two million entries.
- **The database:** each job is an attempt insert, an attempt update and a profile update,
  so about 1,700 writes a second.
- **Upstream limits and the biggest accounts:** at 5 calls a second per account, 579 a
  second needs at least 116 accounts working in parallel.

**The likely bottleneck.** Two limits show up before anything else.

1. **The scheduler.** It queues at most 500 profiles a minute, about 8 a second, against
   the 579 needed. On a 24-hour cycle roughly 35,000 profiles come due every minute. This
   is arithmetic, not a measurement, and it's the first thing to fix.
2. **The per-attempt writes on one database.** The attempt row and the profile UPDATE are
   the heaviest recurring work per job.

**The evidence I'd collect:** the scheduler's due backlog per minute and the age of the
oldest due profile; MySQL row-lock waits and slow queries on `refresh_attempts` and
`profiles`; Horizon wait times per queue; Redis `INFO` for memory and operations.

**The first changes.** Let the scheduler claim due profiles in chunks until the backlog is
gone, and let more than one scheduler run. The claim is a short transaction: select up to N
due profiles with `FOR UPDATE SKIP LOCKED`, write the 20-minute lease on them, commit, then
queue the jobs. MySQL 8 has `SKIP LOCKED` as well as Postgres, so the choice of database
doesn't change. It doesn't replace the lease — a lock only lasts for the transaction, and the
jobs wait in Redis, not in a locked row — but it lets several schedulers take different
batches without waiting for each other. I haven't built or tested this.

After that: write one attempt row at the end instead of an insert and an update, or sample
the rows for successful refreshes, and move the hot counters to Redis; shorten Horizon's job
retention; then partition the queues by account group so one group can't starve another.

---

## What I Deliberately Did Not Build, and Why

- **Generating the signed headers for the live call myself.** The signing values change with
  every site build, so code I wrote today would probably stop working soon after I submit,
  and the only way to check it is against the live site itself. I'd rather hand over a
  documented fallback that works whenever it's fed fresh headers than code that quietly
  breaks. The header source is behind an interface, so a signer can be added, and I'm happy
  to build one if you want it.
- **Tuning the pause to the real limit.** It's a fixed 20 to 40 seconds. A real upstream
  would tell us more, and I'd read it from there.
- **Protecting an account's first burst.** With N workers, up to N calls hit the limit
  before the pause is known — that's the 53 calls for 50 jobs. Closing that needs the
  pause to be shared before a call goes out, which isn't free.
- **Search.** Laravel Scout (database driver) is installed because the brief lists it, but
  no model is searchable, since search wasn't required.
- **A rule for who may add a profile.** Two accounts that track the same username share
  one row; nothing yet decides who is allowed to add one.
- **Auth, and anything beyond a basic read-only page.** The brief says the UI can be very
  basic and a dashboard isn't required, so `/profiles` is a plain table and a JSON view.
  There's no login because there's nothing to change through it.

## What I Would Do With Two More Weeks

1. Fix the scheduler's 500-a-minute ceiling first: claim due profiles in chunks, in a short
   transaction with `FOR UPDATE SKIP LOCKED` and the lease, so several schedulers can run
   side by side. Then measure the database writes under a real load test instead of
   reasoning about them.
2. Run the replay against a real crash: kill a worker mid-query and kill Redis, and see
   what's left, instead of only re-running a finished job.
3. Read the rate limit from the upstream's own answers, and share the pause across workers
   before a call goes out, so a burst doesn't waste its first calls.
4. Add a header provider that produces the live headers itself, if the site's owner is
   happy with it, and find out how long copied headers really last.
5. Write the attempt row once, at the end, and sample the successful ones, so the database
   isn't the first thing to give.
6. Add a rule for who may add a profile, and for two accounts claiming the same one.
7. Set alerts on Horizon's wait time and on the number of profiles whose last attempt failed.

## Time spent

About 5 to 6 hours in total, including setup, the reproduction, the fix, the queue and the
workload, the live profile, and this write-up.
