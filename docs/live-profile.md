# The live profile

How the real onlyfans.com profile is fetched, what it needs, and how to run it yourself.

`UPSTREAM_DRIVER=live` fetches `onlyfans.com/api2/v2/users/{username}` directly; the fixtures
(`fake`, the default) stay for everything that has to be repeatable.

- **Likes is `favoritedCount`.** The page shows 618.9K and the field read 618,926, then 618,939,
  then 618,999 across my checks, so it really moves.
- **There's no revision in the live data.** The time the request started, in milliseconds, stands
  in for it: a later request always gets a higher number, so an older answer arriving late is still
  ignored. It isn't a real upstream version, and likes can change with no version change at all.
- **The public profile fields** (id, name, verified, join date, location, website, avatar, header,
  and the post, photo, video and media counts) are written in the same conditional UPDATE as likes.
  I left out the long "about" text.
- **The call needs time-bound signed headers** (`app-token`, cookies, `sign`, `time`, `x-bc`,
  `x-hash`, `x-of-rev`) that the site's own JavaScript computes. A plain request gets a 400.

To run it you need the profile request from your own browser, copied as cURL. Step by step
(Chrome; Edge is the same):

1. Open a **private window**, so you're logged out, and go to `https://onlyfans.com/madison420ivy`.
2. Open DevTools: right-click the page and choose **Inspect**, or press `F12` (Windows, Linux) or
   `Cmd + Option + I` (Mac).
3. Click the **Network** tab, then the **Fetch/XHR** filter.
4. Reload the page (`F5`, or `Cmd + R`) so the requests are recorded.
5. Find the request whose URL ends in `/api2/v2/users/madison420ivy`: the name column shows
   `madison420ivy` and the status is `200`. Not the ones that end in `/posts` or anything else.
6. Right-click it, then **Copy** → **Copy as cURL (bash)**. Choose "bash", not "cmd" or "PowerShell".
7. In the project folder, turn it into the setting:

   ```bash
   pbpaste | php artisan live:headers                 # Mac: reads the clipboard
   php artisan live:headers --file=curl.txt           # anywhere: paste the copied text into curl.txt first
   ```

   It saves the headers in `.env` and prints their names, never their values. `curl.txt` is
   git-ignored; delete it once you've run the command.
8. Fetch the profile **right away**, within a minute or two:

   ```bash
   php artisan profiles:fetch madison420ivy --live    # fetch now, no queue, show what was stored
   ```

The copied text contains your cookies and the signature, so paste it nowhere except into that
command. (Firefox: right-click → **Copy Value** → **Copy as cURL**. Safari: **Develop** → **Show
Web Inspector** → **Network**, then right-click → **Copy as cURL**. I only used Chrome, so those
menu names may differ a little.)

> **These headers expire within minutes.** If the live fetch answers 400 or 403 when you review
> this, the copied headers have most likely gone stale: copy a fresh request and run
> `live:headers` again. The command says so itself.

I ran this from PHP, end to end: HTTP 200, the profile saved, and a second fetch 24 seconds later
saved again with a higher revision ([`live-fetch.txt`](live-fetch.txt)). Before the headers
were set, the same command answered 400 and left the stored profile untouched. What I don't know is
how long the headers stay valid: they worked within about three minutes of copying, and a second
time 24 seconds later. The header source sits behind a `HeaderProvider` interface (`.env` by
default), so a signer could be added without touching the client.
