> Delete this file once every section below is done (or moved elsewhere) and reviewed. Mark finished sections [done]; don't remove them.

# Public-ready release: reliability, alerts, signups and polish

## Context

- **Goal**: make TV Tracker dependable enough for people we don't know. Alerts arrive once and at a sensible hour, dates match the user's day, signups are protected, data is backed up, and a few daily annoyances are gone.
- **Done when**:
  - Each user gets at most one alert email a day, in their morning, and a missed day is caught up.
  - Air dates, watch dates, stats and the calendar follow the user's own time zone.
  - New accounts must confirm their email. Signups are rate limited and can be closed from `.env`.
  - A nightly backup exists in two places and a restore has been tested.
  - History is fully browsable, watched dates can be edited, and the dashboard is in a useful order.
  - CI passes and the release has run for a week without duplicate alerts.
- **Out of scope**: importing history, a fuller export, hours-watched stats, CAPTCHA, invite codes, a user-chosen alert hour, social features, an admin area, and a privacy policy or terms page. Consider that last one before advertising the site.
- **Today**: Laravel 13 on PHP 8.5, Blade, Alpine and Tailwind in `src/`. MariaDB in production, in-memory SQLite in tests. Docker Compose runs `app`, `scheduler`, `queue`, `nginx` and `db`. A `v*` tag on `main` deploys through `.github/workflows/ci.yml` and `script/deploy.sh`. The latest tag is `v1.0.7`.
- **Problems found**:
  - `CheckNewEpisodes` and `CheckMovieReleases` only look at today, so a missed run or failed send is never caught up. The comment in `DedupedNotifier` says it is retried.
  - Each episode is its own email and push, and email can't be turned off.
  - Everything uses the UTC day, so Denver evenings count as tomorrow.
  - Registration has no rate limit or off switch, and emails are never verified.
  - The repo has no database backup.
  - No view shows the attribution notice that TMDB asks for.

**Decisions**

| Choice | Why | Rejected |
|---|---|---|
| Open to the public | The user's direction | Family only, single user |
| One big release, built as separate commits | The user's choice; separate commits keep faults traceable | Several small releases |
| Backups go live first, on their own | They are the safety net for the big release and don't change the app | Shipping them inside it |
| Unconfirmed accounts can't use the app | Stops fake accounts and mail to wrong addresses | Letting them in without email |
| Rate limits, trap field and an off switch | No outside service | Turnstile, invite codes |
| Alerts at 8am in each user's time zone | A fair time for everyone | Fixed 6am Denver, a chosen hour |
| One email a day, one push per title | Quiet, and a push can still open its show | One of each per title, one of each per day |
| Dashboard: recently watched shows first | Puts what you're in the middle of on top | Newest episode first, a sort menu |
| Backups kept on the server and on another homelab machine | Free and survives a dead server | Server only, cloud storage |

**Assumptions**
- Missed alerts are caught up for 3 days. Older ones are dropped.
- Email and push are both on by default.
- Existing users are set to `America/Denver`. New users get their browser's time zone. Everyone can change it on the profile page.
- Unconfirmed accounts that track nothing are deleted after 7 days.
- Not checked: the live server, open GitHub issues, the mail provider's daily limit, and how pages look in a browser.

**Risks to guard against**

| Risk | Guard |
|---|---|
| Signup mail fails | Check sending domain and limits before release (step 9), a resend button, and a command to confirm a user by hand (step 5) |
| Alerts repeat or arrive in a flood | A once-a-day claim per user, the 3-day limit, a dry-run option and tests (step 4) |
| The release is too big to debug or undo | One commit per step, migrations that only add, a backup before each deploy, and a week of watching (steps 1 and 9) |

**Rules for every step**
- Work on one release branch, with one commit per step. The user makes the commits.
- Migrations only add columns or fill them in. Code from `v1.0.7` must still run on the new database, because CI's rollback doesn't undo migrations.
- Run `docker compose exec app php artisan test` and `docker compose exec app composer lint` after each step.

## 1. Add nightly backups and a tested restore

> Scripts are written and tested locally. Left: the user steps below, then the check on the second machine. Once those are done, mark this section [done].

- **Why**: there is no backup, and later steps change the database.
- **Who**: Claude writes the scripts. The user sets up the server.
- **Depends on**: nothing. Deploy this before the rest.
- **Where**: new `script/backup.sh` and `script/restore.sh`; `script/deploy.sh`, `.env.example`, `.gitignore`, `README.md`.
- **Proposed approach**:
  - `backup.sh` runs `mariadb-dump --single-transaction` inside the `db` container, using the password already in that container. It writes a compressed, timestamped file to `backups/`, readable only by its owner.
  - Write to a temporary name, check it with `gzip -t`, then rename. A failed dump must never look like a good one.
  - Delete local dumps older than 14 days, but only after a new one succeeds.
  - Copy to `BACKUP_REMOTE` with `rsync` over SSH when it is set. Exit with an error if the copy fails.
  - Call `BACKUP_PING_URL` on success when it is set, so an outside monitor can notice silence.
  - `restore.sh <file>` asks for confirmation. A `--into <database>` option restores to a scratch database for testing.
  - `deploy.sh` runs a local backup before `docker compose up` when `db` is running, and stops the deploy if that fails.
  - Change the ignore rule from `backups/*.sql` to `backups/`.
- **User steps** (Claude must not attempt this):
  1. Create an SSH key on the server that can write to one folder on the second machine.
  2. Set `BACKUP_REMOTE` in the server's `.env`.
  3. Add a nightly cron entry that runs `bash script/backup.sh` from the repo root.
- **Door**: two-way.
- **Undo**: revert the commit and remove the cron entry.
- **Risks / open questions**: dumps hold emails and password hashes, so both folders must be private. Both copies are in one house.
- **Suggested scope**: database only. `.env` is not included, so the user should keep a copy in a password manager.
- **Verify**: restore the newest dump with `--into` a scratch database and compare row counts for `users`, `user_shows` and `watch_status`. Confirm the file is also on the second machine.

## [done] 2. Follow each user's time zone

- **Why**: air dates and watch dates land on the wrong day in the evening. This is the riskiest code change, so it goes first.
- **Who**: Claude.
- **Depends on**: step 1 being live.
- **Where**:
  - New `src/app/Support/UserClock.php`, a middleware registered in `src/bootstrap/app.php`, and a migration
  - `Models/User.php`, `Models/Episode.php`, `CalendarController`, `HistoryController`, `StatsService`, `WatchCount`
  - `components/countdown.blade.php`, `history/index.blade.php`, the profile form and `ProfileUpdateRequest`, the register form and its controller
- **Proposed approach**:
  - Add a nullable `users.timezone`. Fill existing rows with `America/Denver`. Fall back to `config('app.schedule_timezone')` when empty.
  - `UserClock` is bound as scoped and gives `today()`, `now()`, `toLocal($utc)` and `for($user, $callback)`. The callback form must restore the previous user even after an exception.
  - `today()` returns the user's calendar date at UTC midnight, because `air_date` and `release_date` are plain dates stored that way.
  - The middleware sets the clock from the signed-in user. Commands and queued jobs must use `for()`.
  - Replace the `today()`, `isToday()` and `now()` calls that mean "the user's day" in the files above. Leave cache lifetimes and sync timing on UTC.
  - `UserShow::refreshFinishedStatus()` must run on its owner's clock.
  - Keep storing timestamps in UTC. Convert only for display, export and day grouping.
  - In `StatsService`, group days in PHP from a streamed list of timestamps. SQLite and MariaDB don't share a time zone function.
  - Fill a hidden field on the register form from `Intl.DateTimeFormat().resolvedOptions().timeZone`. Validate with `timezone:all_with_bc`, and ignore a bad value at signup instead of blocking it.
- **Door**: two-way. The column is new and stored times don't change.
- **Undo**: revert the commit. The unused column does no harm.
- **Risks / open questions**: streaks and yearly counts may shift slightly for existing users. That is the correction, so mention it in the release notes.
- **Suggested scope**: no per-show network time zones; TMDB only gives a date.
- **Verify**: with time frozen at 02:00 UTC, test that for a Denver user an episode dated tomorrow locally is upcoming, the calendar highlights the local day, and history and streaks use the local date. Repeat for a zone ahead of UTC, such as `Pacific/Auckland`.

## [done] 3. Add alert settings

- **Why**: email can't be turned off today.
- **Who**: Claude.
- **Depends on**: step 2.
- **Where**: a migration, `Models/User.php`, `ProfileController`, `routes/web.php`, `profile/partials/update-notifications-form.blade.php`.
- **Proposed approach**:
  - Add `email_alerts_enabled` and `push_alerts_enabled` to `users`, both true by default. Copy the pattern used by `recommendations_enabled`.
  - Show both under a "Notifications" heading, next to the existing button that turns push on for one device. Make clear which is per account and which is per device.
  - Mention movies as well as episodes in the text.
  - Add a signed unsubscribe link to alert emails that works without signing in. Opening it shows a confirm button, so mail scanners can't unsubscribe people. Also send the one-click `List-Unsubscribe` headers, whose POST route needs a CSRF exception.
- **Door**: two-way.
- **Undo**: revert the commit.
- **Risks / open questions**: none.
- **Suggested scope**: no per-show mute. Pausing a show already does that.
- **Verify**: tests for saving each setting, the signed link working, and a tampered link being refused.

## [done] 4. Rebuild alerts: morning, grouped, with catch-up

- **Why**: alerts can be lost, arrive in floods, and go out at one fixed time.
- **Who**: Claude.
- **Depends on**: steps 2 and 3.
- **Where**:
  - `Console/Commands/CheckNewEpisodes.php`, `CheckMovieReleases.php`, new `SendAlerts.php`, and the schedule in `src/bootstrap/app.php`
  - `Notifications/`, `Support/DedupedNotifier.php`, `Listeners/RecordNotificationSent.php`, `TracksNotificationSubject`
- **Proposed approach**:
  - The two daily commands keep refreshing TMDB data but stop sending.
  - New `app:send-alerts` runs hourly. It picks users whose local time is 8am or later and whose new `users.last_alerted_on` date is before their local today.
  - Claim each user with one conditional update of `last_alerted_on` before queueing. This stops hourly repeats while mail is slow or failing.
  - Collect episodes from active shows and movies on the watchlist, dated within the last 3 local days. Skip anything watched, already in `notifications_sent`, or dated before the user started tracking it.
  - Run `refreshFinishedStatus()` for shows with an episode in that window.
  - Send one `DailyAlertEmail` listing everything, and one push per show or movie. A single episode names itself; several say "10 new episodes".
  - Push links open that show or movie, not the dashboard.
  - Change the interface from `subject()` to `subjects()`, and have the listener record every item. Keep the current rule that delivery on any channel counts as sent.
  - Skip unconfirmed users. If both channels are off, send nothing.
  - Say "out today" or "aired yesterday" based on the date, not "just aired".
  - Add `--dry-run`, which prints what would be sent and changes nothing, not even the claim.
  - Correct the outdated comments in `DedupedNotifier` and the README's job list.
  - Keep the old notification classes for this release, so jobs queued before the deploy still run.
- **Door**: one-way, because sent messages can't be recalled.
  - **Hits**: every user with alerts on.
  - **Worst case**: duplicates or a burst of old alerts, seen as a jump in `notifications_sent` or in the mail provider's log.
  - **Way back**: stop the `scheduler` container, then roll back.
  - **Make it safer**: run `--dry-run` on production data before the scheduler starts sending (step 9).
- **Undo**: revert the commit. Messages already sent stay sent.
- **Risks / open questions**: a send that fails is tried again the next morning, not within the hour. That is deliberate.
- **Suggested scope**: no chosen hour and no weekly digest.
- **Verify**: tests for two time zones, a 10-episode drop giving one email and one push, two runs in one day, a missed day, the 3-day cutoff, a newly tracked old show, watched items, each channel off, and a dry run leaving no trace.

## [done] 5. Protect signups and the public pages

- **Why**: anyone, including bots, can create accounts without limits.
- **Who**: Claude.
- **Depends on**: step 2, which also edits the register form.
- **Where**: `Models/User.php`, `routes/auth.php`, `routes/web.php`, `RegisteredUserController`, `ProfileController`, `AppServiceProvider`, new verify-email controllers and view, `welcome.blade.php`, `layouts/app.blade.php`, `docker-compose.yml`, `.env.example`.
- **Proposed approach**:
  - Use Laravel's `MustVerifyEmail`, with a "check your email" page that has resend and log out buttons. Queue the message.
  - A migration sets `email_verified_at` for all existing accounts.
  - Put the `verified` middleware on the signed-in routes. Leave profile, account deletion and log out open, so someone can fix a mistyped address.
  - Changing the email on the profile clears `email_verified_at` and sends a new message.
  - `REGISTRATION_ENABLED` (default true) closes signups. Hide the links and show a plain "signups are closed" page. Add it to the shared environment block in `docker-compose.yml`, or the containers won't see it.
  - Limit signups to 5 an hour per address, and add limits to password reset, resend, `POST /search`, catalog pages and searches using `?q=`.
  - Add a hidden trap field. If it is filled in, act as though signup worked but create nothing.
  - Add `app:verify-user {email}` for rescuing someone by hand.
  - Delete accounts daily that are unconfirmed, older than 7 days and track nothing. The "track nothing" rule protects real users who only changed their email.
  - Add TMDB's required attribution notice and link to the footer and the welcome page. Take the wording from TMDB's current terms.
- **Door**: one-way for the account cleanup and the access change; the rest is two-way.
  - **Hits**: all new users, and any existing user the migration misses.
  - **Worst case**: people are locked out, seen as visits stuck on the confirm page.
  - **Way back**: `app:verify-user`, or remove the middleware. Deleted accounts come back only from a backup.
  - **Make it safer**: the cleanup only touches empty accounts, and the migration runs before the middleware is live.
- **Undo**: revert the commit.
- **Risks / open questions**: per-address limits need the visitor's real IP. `TRUSTED_PROXIES` must be right, or all visitors share one limit. With `*`, a visitor who reaches port 8085 directly can fake their address.
- **Suggested scope**: no CAPTCHA. Revisit if bots get through.
- **Verify**: tests for the blocked dashboard, the confirm link, the email change, closed signups, each limit, the trap field, and cleanup sparing an unconfirmed account that tracks something.

## [done] 6. Order the dashboard by recent watching

- **Why**: episodes appear in no deliberate order.
- **Who**: Claude.
- **Depends on**: step 2.
- **Where**: `UpNextController` and `UpNextControllerTest`.
- **Proposed approach**:
  - Get the latest `watched_at` per show for the user in one grouped query, the way `withBacklog()` counts episodes.
  - Sort shows with a watch by that time, newest first. Then list unstarted shows by the air date of the episode shown, newest first. Break ties by title.
- **Door**: two-way.
- **Undo**: revert the commit.
- **Risks / open questions**: marking an old season watched moves that show to the top. That is acceptable.
- **Suggested scope**: the Episodes shelf only.
- **Verify**: a test with a recent show, an older show and two unstarted shows. Confirm that adding shows doesn't add queries.

## [done] 7. Browse all history

- **Why**: the page stops at 200 entries.
- **Who**: Claude.
- **Depends on**: step 2.
- **Where**: `HistoryController`, `history/index.blade.php`, `HistoryControllerTest`.
- **Proposed approach**:
  - Reuse the `UNION ALL` in `exportQuery()`. Add row ids to both halves and use `simplePaginate(50)`.
  - Sort by `watched_at`, then type, then id, so entries never repeat or vanish between pages.
  - Load the models for just that page in two queries to build the existing action buttons.
  - Group entries under local date headings.
  - Remove `LIMIT` and the "latest 200" message.
- **Door**: two-way.
- **Undo**: revert the commit.
- **Risks / open questions**: removing the only entry on the last page should lead to the previous page, not an empty one.
- **Suggested scope**: no search or filters.
- **Verify**: a test with 120 entries sharing timestamps, checking that every one appears exactly once across the pages.

## [done] 8. Edit watched dates

- **Why**: marking something late records the wrong day, which skews history, streaks and yearly counts.
- **Who**: Claude.
- **Depends on**: steps 2 and 7.
- **Where**: `WatchStatusController`, `MovieController`, `UserShow`, `routes/web.php`, `history/index.blade.php`.
- **Proposed approach**:
  - Add an "Edit date" control to each history entry, using a native date input that works without JavaScript.
  - Add one `PATCH` route for `movie_watches` and one for an episode's watch. Reuse `MovieWatchPolicy` and `trackedOrFail()` for permission.
  - Refuse dates after the user's today. Save a changed date as noon local time, and leave the time alone when the date is unchanged.
  - For movies, call `UserMovie::syncWatchedAt()` in the same transaction, but only when the movie is currently finished. Otherwise a movie put back on the watchlist would wrongly return to Finished.
- **Door**: two-way in code. A changed date replaces the old one.
- **Undo**: revert the commit. Edited dates stay as edited.
- **Risks / open questions**: `destroyWatch()` always calls `syncWatchedAt()`, so it may already have that watchlist problem. Test it, and fix it here if so.
- **Suggested scope**: one entry at a time. No bulk dating of a season.
- **Verify**: tests for a normal edit, a future date, another user's entry, a rewatched movie, and a movie back on the watchlist.

## 9. Release and watch

> Progress (2026-12-28): item 1 is done except `/espi-review`. Item 3 is done. The migrations also ran on a local MariaDB database. Still to do: `/espi-review`, item 2 (needs a production dump from the user) and the user's items 4 to 7. Take a backup by hand before the first deploy, because that deploy still runs the old `deploy.sh`. `--dry-run` only lists users who are due, so run it after 8am their time. TMDB's logo, which their terms ask for, was added next to the notice.

- **Why**: everything ships at once, so the release needs its own checks.
- **Who**: both, as marked.
- **Depends on**: steps 1 to 8.
- **Where**: the release branch, the server and `README.md`.
- **Proposed approach**:
  1. Claude: run the tests, the lint check and `/espi-review`. Update the README.
  2. Claude: restore a copy of production data into a local database, run the new migrations on MariaDB, then run `app:send-alerts --dry-run`. Keep `MAIL_MAILER=log` so nothing can be sent. Delete the copy afterwards.
  3. Claude: check the changed pages in a browser at phone and desktop widths, in light and dark.
  4. User, Claude must not attempt this: in the mail provider's dashboard, confirm the sending domain passes SPF, DKIM and DMARC. Check that the daily limit covers expected signups plus one alert per user.
  5. User, Claude must not attempt this: set `REGISTRATION_ENABLED=false` and check `TRUSTED_PROXIES` in the server's `.env`. Merge without the `deploy` label, then push a `v1.1.0` tag.
  6. User, Claude must not attempt this: soon after the deploy, before the next hourly run if possible, run `docker compose stop scheduler`. Then run `docker compose exec app php artisan app:send-alerts --dry-run`. If the list looks right, run `docker compose start scheduler`.
  7. User, Claude must not attempt this: set `REGISTRATION_ENABLED=true`, run `docker compose up -d`, and sign up with a new address at an outside provider such as Gmail.
- **Door**: one-way, for the reasons in steps 4 and 5.
  - **Hits**: every user.
  - **Worst case**: wrong alerts or people locked out.
  - **Way back**: CI rolls the code back if the health check fails. The pre-deploy backup covers the data.
  - **Make it safer**: signups stay closed and the dry run is checked first.
- **Undo**: deploy `v1.0.7` again. The added columns can stay. Restore the backup only if data is damaged, because that loses anything recorded since.
- **Risks / open questions**: an hourly run could start before the scheduler is stopped. Deploying just after the hour leaves the most room.
- **Suggested scope**: no new features at this point.
- **Verify**: the test signup's email arrives in the inbox and its link works. For 7 days, check `docker compose exec app php artisan queue:failed`, confirm nobody gets more than one alert email a day, and confirm a new backup exists in both places.
