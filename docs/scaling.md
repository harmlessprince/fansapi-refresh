# Scaling to 50 million jobs a day

50,000,000 / 86,400 s is about **579 jobs a second on average**. That says nothing about peak load
or the capacity needed, and a local run of 60 jobs is not proof this handles it.

**What I'd measure next**

- **Peak arrivals:** jobs per minute at the busiest minute, and the biggest burst per account.
- **Job duration** (p50 and p95) and **concurrency.** By Little's law, concurrent jobs = arrival rate
  × duration, so 579 a second at 0.5 s is about 290 jobs at once. That sizes the workers.
- **Retry amplification:** attempts per success, per account (1.06 for account A in the workload).
- **Redis:** memory and operations per second. Horizon keeps completed jobs for an hour, which at
  this rate is about two million entries.
- **The database:** each job is an attempt insert, an attempt update and a profile update, so about
  1,700 writes a second.
- **Upstream limits and the biggest accounts:** at 5 calls a second per account, 579 a second needs at
  least 116 accounts working in parallel.

**The likely bottleneck.** Two limits show up before anything else.

1. **The scheduler.** It queues at most 500 profiles a minute, about 8 a second, against the 579
   needed. On a 24-hour cycle roughly 35,000 profiles come due every minute. This is arithmetic, not
   a measurement, and it's the first thing to fix.
2. **The per-attempt writes on one database.** The attempt row and the profile UPDATE are the heaviest
   recurring work per job.

**The evidence I'd collect:** the scheduler's due backlog per minute and the age of the oldest due
profile; MySQL row-lock waits and slow queries on `refresh_attempts` and `profiles`; Horizon wait
times per queue; Redis `INFO` for memory and operations.

**The first changes.** Let the scheduler claim due profiles in chunks until the backlog is gone, and
let more than one scheduler run. The claim is a short transaction: select up to N due profiles with
`FOR UPDATE SKIP LOCKED`, write the 20-minute lease on them, commit, then queue the jobs. MySQL 8 has
`SKIP LOCKED` as well as Postgres, so the choice of database doesn't change. It doesn't replace the
lease (a lock only lasts for the transaction, and the jobs wait in Redis, not in a locked row), but it
lets several schedulers take different batches without waiting for each other. I haven't built or
tested this. After that: write one attempt row at the end instead of an insert and an update, or
sample the rows for successful refreshes, and move the hot counters to Redis; shorten Horizon's job
retention; then partition the queues by account group so one group can't starve another.
