# AI use

## Tools

- **Claude Code** (Sonnet 5.5) in my terminal, inside this repository: it wrote and ran code and tests, ran the
  workload and drafted the docs. I directed it one ticket at a time and had it explain each file and quiz me before
  moving on, because I have to be able to explain every line.
- **The same model in a chat** earlier, to turn the exercise page into a technical spec and a ticket plan. Those were
  AI-assisted too, and some of what is below is mistakes in that spec.
- **My own browser's DevTools** for what onlyfans.com returns. I copied what I saw (the endpoint, the response
  fields, the header names, a curl result) into the chat. The AI's own browser tool is blocked for that site. How to
  get the cURL request is in the README, under "The live profile".

## What each suggested, and what I changed

Kept: one conditional UPDATE for the save; per-failure retry rules, a per-account pause and cap, and a scheduler with
a unique job; live headers copied from the browser into `.env` with a command to make that easy (after items 3 and 4).

Where I called something out or changed direction:

1. **The plan treated the live fetch as optional.** Its fetch of the exercise page came back as an empty shell, so I
   told it to open the page in the browser. That showed the brief asks for the real profile at
   `onlyfans.com/madison420ivy` and scores data retrieval at 70%. The live fetch became a main requirement.
2. **I rejected the unique key on account + username.** A username is unique on its own, and the key invited bugs. I
   pushed further: two businesses should each have their own record of a profile, and someone will ask which business
   fetched it. That produced one shared profile row, an `account_profile` link table and `account_id` on every
   attempt. I also chose one job per profile, not one per account and profile.
3. **I would not promise what we hadn't confirmed.** The draft offered to "implement the signing". I asked what that
   meant, and to confirm the live call works first. I ran the `curl` from my own browser (HTTP 200) before any claim
   was made. After Sebastian's reply I chose to keep the `.env` fallback and not reproduce the site's request signing.
4. **I added the expiry warning.** The copied headers can be stale by the time a reviewer runs the code, so
   `.env.example`, the command output, the README and the email all say so.
5. **I brought the real data.** From DevTools: the profile endpoint, its response fields and the header names. I
   confirmed from the page that 618.9K is the likes number, which showed likes is `favoritedCount` and that the live
   data has no revision.
6. **I improved the scaling plan.** I suggested claiming due profiles with `FOR UPDATE SKIP LOCKED`. The AI confirmed
   MySQL 8 has it and corrected the scope: it makes claiming safe for several schedulers, but it doesn't replace the
   lease, since the jobs wait in Redis and not in a locked row.
7. **I had the exercise page re-read against the submission.** It found four gaps, now fixed: the RAM requirement was
   never addressed, the passing test results weren't included, there was no "remaining limits" section, and the
   README was far from "short".

## What I checked by running it

- `php artisan test`: 171 tests, 504 assertions, against a real MySQL 8 and Redis (not mocks), including two runs
  back to back. Output in `docs/after.txt`.
- **Tests that must be able to fail.** I broke the code on purpose and watched the right test fail: removing the
  overlap lock, allowing a 4th server error, removing the scheduler lease, removing `ShouldBeUnique`.
- The reproduction first: 8 of 9 tests fail against the legacy job (`docs/before.txt`), re-runnable with
  `REPRODUCE_WITH=legacy php artisan test --filter=Reproduction`.
- The workload on both handlers on a real Horizon with 3 workers (`docs/workload-*.txt`), the replay after a save, and
  one profile followed from `rate_limited` to `saved` in the log and in the database.
- Memory in one process: 200 refreshes added 0.77 MB, and the scheduler's 500-row query costs about 3.5 MB.
- The Horizon dashboard at `/horizon` (I opened it, and it works).
- A `curl` of the live profile with the browser's own headers (I ran it): HTTP 200. And **the live fetch from PHP, end
  to end** (I ran it, `docs/live-fetch.txt`): `profiles:fetch --live` saved the profile twice with a rising revision.

## Wrong suggestions I caught

1. **The composite unique key** (item 2 above) was wrong, and I caught it in review, not the AI.
2. **The spec's throttle held the worker.** `Redis::throttle()->then()` waits up to 3 s for a free slot by default. A
   test expecting 5 calls to run and 2 to be refused saw all 7 run, and took 4 s. Fix: `block(0)`.
3. **The spec's refresh never moved `next_refresh_at` for an unchanged profile,** so it would be picked again every
   minute for ever. Fixed, with a test.
4. **Counting 500s with `attempts()`** also counts 429 releases. Replaced by counting from `refresh_attempts` by job id.
5. **`$tries = 8` with 429 releases** could be used up by a long pause without one real attempt. Replaced by `retryUntil`.
6. **`$this->job->uuid()`** crashes under `dispatchSync`. Found by the tests, fixed with a fallback id.
7. **The scheduler could starve an account:** the same 500 oldest profiles come back every minute while their jobs
   are pending. Fixed with a 20-minute lease, set before dispatching.
8. **Mistakes in the AI's own tests:** a "queued twice" test passed for the wrong reason (Eloquent skipped a no-op
   UPDATE), found only because I removed `ShouldBeUnique` and it still passed; a cap test depended on how fast
   Redis answered (fixed with a configurable window).
9. **A test isolation bug.** Account ids restart at 1 on every test run, and the 429 tests leave an account paused in
   Redis for 20 to 40 seconds, so two runs close together made a different test fail. Fixed with a Redis key prefix
   per test.
10. **`balance => false` in Horizon ran one worker, not three.** Found with `horizon:supervisors`.
11. **No way to see the failure from the zip:** the reproduction tests only ran against the fixed job. They now take
    `REPRODUCE_WITH=legacy`.
12. **Two generated project files told the agent to install an extra package** (Laravel Boost, through installer
    scripts). It wasn't part of my request and the agent skipped it. I deleted `CLAUDE.md` and replaced `AGENTS.md`
    with a short note about this project.
13. **The first idea for the live call** was a plain HTTP request; it returns 400. I put the real finding in the README.

## Not verified

- **How long the copied live headers stay valid.** `profiles:fetch --live` worked within about three minutes of
  copying them, and again 24 seconds later; I don't know the limit. If it answers 400 or 403 for you, copy fresh ones.
- **The `SKIP LOCKED` claim step.** It's in the scaling plan as an idea; I haven't built or tested it.
- **A real worker crash.** The replay only shows that re-running the same answer changes nothing, not what happens
  if a process is killed mid-query or Redis fails.
- **Anything at scale.** 60 jobs on one machine say nothing about 50 million a day; the scaling section is
  reasoning, with one piece of arithmetic (the scheduler's 500 a minute) and no load test. Memory was measured in one
  process, not in a long-running worker.
- **Whether `favoritedCount` is what the site means by likes** beyond one comparison with the number on the page, and
  what the other count fields mean exactly.
- **`docker-compose.yml`.** Checked for syntax only; I didn't start it. The defaults in `.env.example` match it, but
  that match is untested.
