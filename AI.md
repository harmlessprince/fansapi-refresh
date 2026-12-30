# AI use

## Tools

- **Claude Code** (the Sonnet 5.5 model) in my terminal, working inside this repository: wrote and ran code and tests,
  ran the workload, and drafted the README. I directed it one ticket at a time, and had it explain each file and quiz me
  before moving on, because I have to be able to explain every line.
- **The same model in a chat** earlier, to turn the exercise page into a technical spec and a ticket plan. Those
  documents were AI-assisted too, and some of what is below is mistakes in that spec.
- **My own browser's DevTools** for everything about onlyfans.com. Early on the AI made two plain requests of its own
  (the public page and the API, both without headers: a JavaScript shell and a 400). Then its browser tool refused the
  site, and it made no more. From then on I copied what I saw (the endpoint, the response fields, the header names, a
  curl result) into the chat.

## What each suggested, and what I changed

| Suggested by | Suggestion | What happened |
|---|---|---|
| AI (spec) | Unique key on account + username, `account_id` on the profile | **I rejected it** (see below) and moved to a unique username plus a link table |
| AI | One conditional UPDATE for the save | Kept; tested with out-of-order and replayed answers |
| AI | Retry rules per kind of failure, per-account pause and cap, scheduler with a unique job | Kept, with the fixes below |
| AI | Header values copied from the browser, in `.env`, and a command to make that easy | Kept. I decided no code reproduces the site's request signing |

## What I checked by running it

- `php artisan test`: 144 tests, 414 assertions, run against a real MySQL 8 and Redis (not mocks), several times in a row.
- **Tests that must be able to fail.** For the important ones I broke the code on purpose and watched the right test
  fail: removing the overlap lock, allowing a 4th server error, removing the scheduler lease, removing `ShouldBeUnique`.
- The reproduction first: 8 of 9 tests fail against the legacy job, output saved in `docs/before.txt` and committed
  before any fix.
- The workload on both handlers on a real Horizon with 3 workers (`docs/workload-*.txt`), the replay after a save, and
  one profile followed from `rate_limited` to `saved` in the log and in the database.
- A `curl` of the live profile using the browser's own headers (I ran it): HTTP 200, and the likes value moved
  between two fetches.
- **The live fetch from PHP, end to end** (I ran it, `docs/live-fetch.txt`): after `live:headers`, `profiles:fetch --live`
  answered 200 and saved the profile twice, with a rising revision.

## Wrong suggestions I caught

1. **The composite unique key was wrong, and I caught it in review, not the AI.** With account + username unique, two
   accounts could each hold their own row for the same creator and the two copies could drift (one at 120,000, one at
   121,000). I asked whether the account should be tied to the profile at all. We moved to one shared row per username
   and a link table, with the account recorded on each attempt.
2. **The spec's throttle held the worker.** `Redis::throttle()->then()` waits up to 3 s for a free slot by default.
   A test expecting 5 calls to run and 2 to be refused saw all 7 run, and the test took 4 s. Fix: `block(0)`.
3. **The spec's refresh never moved `next_refresh_at` for an unchanged profile.** An answer with the same revision
   only logged `stale_ignored`, so the profile would be picked again every minute for ever. Fixed, with a test.
4. **Counting 500s with `attempts()`** would count 429 releases too (two pauses and one 500 would look like three
   failures). Replaced by counting from `refresh_attempts` by job id.
5. **`$tries = 8` with 429 releases** could be used up by a long pause without one real attempt. Replaced by `retryUntil`.
6. **`$this->job->uuid()`** crashes under `dispatchSync` (there is no queue job). Found by the tests, fixed with a
   fallback id.
7. **The scheduler could starve an account.** The same 500 oldest due profiles come back every minute while their jobs
   are pending, so profiles behind them never get a turn. Fixed with a 20-minute lease, set before dispatching.
8. **Mistakes in the AI's own tests:** one "queued twice" test passed for the wrong reason (Eloquent skipped a no-op
   UPDATE, so the lease stayed in place), found only because I removed `ShouldBeUnique` and it still passed; one cap
   test depended on how fast Redis answered, and failed on a slower link (fixed with a configurable window).
9. **`balance => false` in Horizon ran one worker, not three.** Found by looking at `horizon:supervisors`.
10. **A generated project file told the agent to install an extra package** (Laravel Boost) before doing anything
    else. It was not part of my request; the agent skipped it and I deleted the file.
11. **The first idea for the live call** was a plain HTTP request; it returns 400. I put the real finding in the README
    instead of hiding it.

## Not verified

- **How long the copied live headers stay valid.** They are time-bound. `profiles:fetch --live` worked within about
  three minutes of copying them, and again 24 seconds later; I do not know the limit. If the call answers 400 or 403
  for you, copy fresh ones.
- **A real worker crash.** The replay after a save only shows that re-running the same answer changes nothing. It does
  not show what happens if a process is killed mid-query or Redis fails.
- **Anything at scale.** 60 jobs on one machine say nothing about 50 million a day; the scaling section is reasoning, with
  one piece of arithmetic (the scheduler's 500 a minute) and no measurement.
- **The Horizon dashboard** was not opened in a browser.
- **Whether `favoritedCount` is what the site means by likes** beyond one comparison with the number on the page
  (618.9K), and what the other count fields mean exactly.
- **`docker-compose.yml`.** Checked for syntax only (`docker compose config`); I did not start it, because MySQL and
  Redis already run elsewhere for me. The defaults in `.env.example` match it, but that match is untested.
- **A fresh install from the zip** on a machine that is not mine.
