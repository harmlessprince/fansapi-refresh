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

### Suggested by the AI and kept

| Suggestion | What happened |
|---|---|
| One conditional UPDATE for the save, so late, duplicate and replayed answers change nothing | Kept; tested with out-of-order and replayed answers |
| Retry rules per kind of failure, a per-account pause and cap, a scheduler with a unique job | Kept, with the fixes in "Wrong suggestions I caught" below |
| Live headers copied from the browser into `.env`, with a command to make that easy | Kept, after I changed what it promised (items 5 to 7 below) |

### Where I called something out or changed direction

1. **The plan treated the live fetch as optional.** The AI's plan and spec were built around fixtures, and its
   fetch of the exercise page came back as an empty shell. I told it to open the page in the browser and read it
   properly. That showed the brief asks for the real profile at `onlyfans.com/madison420ivy` and scores data
   retrieval at 70%. The live fetch became a main requirement instead of a footnote.
2. **I rejected the unique key on account + username.** I said it was unnecessary and invited bugs, because a
   username is unique on its own. The AI then explained the first-account-wins problem, and I pushed further: two
   businesses should each have their own record of a profile, and tomorrow someone will ask which business fetched it.
   That produced one shared profile row, an `account_profile` link table, and `account_id` on every attempt. I also
   chose one job per profile, not one per account and profile, which I called too much.
3. **I corrected the infrastructure.** The AI created its own MySQL container on one homelab server. I said to use the
   homelab I already had, then pointed it at the machine that runs it, and told it not to start any container or use
   Redis on my laptop. It removed its container, used the existing MySQL and Redis, and followed my own
   per-project database script instead of giving the app a root login.
4. **I changed how the AI should work with me.** I asked for plain Laravel the way I write it, one ticket at a time,
   with questions so that I understand each part. When I noticed the AI had buried its corrections of my answers
   inside long messages, I told it so, and it moved them to their own section.
5. **I said the first email to Sebastian asked the wrong question.** It asked for the endpoint, but the docs are
   public and that's not a question for a technical person. We reworded it to ask what he expects, and about
   authentication.
6. **I would not promise what we hadn't confirmed.** The draft offered to "implement the signing". I asked what that
   meant and whether we could do it, then asked to confirm the live call works before telling Sebastian we would. I
   ran the `curl` from my own browser (HTTP 200) before the message made any claim. After Sebastian's reply I chose the
   AI's recommendation: keep the `.env` fallback, document it, and do not reproduce the site's request signing.
7. **I added the expiry warning.** I pointed out that the copied headers could be stale by the time a reviewer runs the
   code, and that the request would then fail. That is why `.env.example`, the `live:headers` and `profiles:fetch`
   output, the README and the email all say so.
8. **I brought the real data.** I opened DevTools and sent the profile endpoint, its response fields and the header
   names, and I confirmed from the page itself that 618.9K is the likes number. That showed likes is `favoritedCount`,
   that no revision exists in the live data, and that a plain request gets a 400.
9. **I checked the brief.** The AI's plan asked for time spent per part. I asked whether the exercise really requires
   that, and it only asks for the time spent, so the README gives one figure.
10. **I changed the README.** The AI's first README was heavy on tables. I pointed it at how I document my own projects
    and asked for that style, so the README now reads as prose and the rule tables moved to `docs/rules.md`.
11. **I improved the scaling plan.** I suggested claiming due profiles with `FOR UPDATE SKIP LOCKED`, as Postgres does.
    The AI confirmed MySQL 8 has it too, and corrected the scope: it makes claiming safe for several schedulers at once, but
    it does not replace the lease, since the jobs wait in Redis and not in a locked row. Both are now in the README.
12. **Small calls:** I asked for the Docker compose file for reviewers, kept `AGENTS.md`, told the AI to delete the
    generated `CLAUDE.md` and to leave my notes folder out of the zip, and said the notes folder is already ignored globally.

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
- **The `SKIP LOCKED` claim step.** It is in the README's scaling plan as an idea, and I have not built or tested it.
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
