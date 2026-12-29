# TV Tracker

Self-hostable replacement for TV Time. Track what you're watching, get notified when a new episode airs or a movie is released.

- Track shows and movies, sourced from TMDB, with IMDb links, cast and trailers
- "Dashboard" of what to watch next, a calendar of upcoming air dates/releases, and a combined watch history
- Mark episodes/movies watched individually, a season, or a whole run of episodes at once
- Personal ratings and notes, plus rewatch tracking for movies
- Recommendations based on what you track (can be switched off per user)
- Viewing stats and a CSV export
- Email + web push notifications when a tracked show airs a new episode or a movie is released
- Installable as a PWA

## Local setup

```bash
cp .env.example .env
# fill in TMDB_API_KEY (free — see .env.example for the link)

# generate an app key and paste it into .env as APP_KEY=
docker compose run --rm app php artisan key:generate --show

docker compose build
docker compose up -d
```

The `app` container's entrypoint runs `app-bootstrap` on every start —
`composer install`, `migrate`, the front-end build, and (when
`APP_ENV=production`) `optimize`. No other manual steps needed. To rebuild just
the assets after editing views/CSS/JS:

```bash
docker exec tv-tracker-app npm run build
```

The app is served on <http://localhost:8085>.

## Tests and formatting

```bash
docker compose exec app php artisan test
docker compose exec app composer lint     # pint --test
docker compose exec app composer format   # pint
```

The suite blocks real HTTP (`Http::preventStrayRequests()`), so a test that
forgets to fake TMDB fails instead of calling it.

## Web push (optional)

`php artisan webpush:vapid` writes to `src/.env`, which doesn't exist in this
setup. Generate a keypair in tinker instead and paste the values into the root
`.env` (`VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, plus a `VAPID_SUBJECT` that is a
`mailto:` or `https:` URL):

```bash
docker compose exec app php artisan tinker
>>> Minishlink\WebPush\VAPID::createVapidKeys()
```

Without a public key the push toggle on the profile page is hidden.

## Background jobs

The stack runs two extra containers next to `app`:

- `scheduler` (`schedule:work`) fires the jobs below. Unless noted, they run
  at **06:00 America/Denver** (the app timezone stays UTC):
  - `app:check-new-episodes` refreshes tracked shows.
    Ended or canceled shows already synced after their last episode are only rechecked monthly.
  - `app:check-movie-releases` refreshes tracked movies.
    Movies more than 30 days from release are only refreshed weekly.
  - `app:send-alerts` runs hourly and alerts each user once a day, from 8am in
    their own time zone: one email listing everything new, and one push per show
    or movie. It covers today and the two days before, so a missed or failed
    alert is made up for the next morning. `--dry-run` lists what would be sent
    right now without sending or changing anything.
  - `app:prune-unverified-users` runs at 05:00 and deletes accounts that never
    confirmed their email and track nothing, once they are 7 days old.
  - `app:send-heartbeat` emails `HEARTBEAT_EMAIL` a link, weekly (Mondays) or
    monthly (the 1st) per `HEARTBEAT_FREQUENCY`, so the mail account isn't
    deactivated for inactivity. Off when `HEARTBEAT_EMAIL` is blank.
- `queue` (`queue:work`) delivers the mail and push notifications.

## Deploying

On the server, from the repo root:

```bash
bash script/deploy.sh
```

Pulls the `main` branch (override with `DEPLOY_BRANCH=other-branch`), brings the
stack up to date, restarts the queue workers and checks `/up` — see the header
of `script/deploy.sh`. Only one deploy runs at a time, and a failed health
check prints the command to roll back to the previous commit.

## Signups

New accounts must confirm their email before they can use the app, so outgoing
mail and the `queue` container have to work. Set `REGISTRATION_ENABLED=false` in
`.env` and run `docker compose up -d` to stop new signups. If a confirmation
email never arrives, confirm the account by hand:

```bash
docker compose exec app php artisan app:verify-user someone@example.com
```

## Backups

```bash
bash script/backup.sh
```

Writes a compressed dump of the database to `backups/` and deletes local dumps
older than 14 days. `script/deploy.sh` also takes a local dump before it changes
anything, and stops if that fails.

Dumps hold users' emails and password hashes, so treat every copy as private.
Only the database is covered: **`.env` is not in the backup**, so keep a copy of
it somewhere safe yourself (a password manager, for example).

To set up nightly backups on the server:

1. As the user that will run cron, make an SSH key without a passphrase
   (`ssh-keygen -t ed25519`) and add it to the backup host with
   `ssh-copy-id backup@nas.example.com`. Connect once by hand to accept the host key.
   Both machines need `rsync`.
2. Set `BACKUP_REMOTE=backup@nas.example.com:tv-tracker` in `.env`. The script
   never deletes anything there, so clean up old copies on that host.
3. Optionally set `BACKUP_PING_URL` to a check URL from a monitor such as
   healthchecks.io, which then warns you when backups stop arriving.
4. Run `bash script/backup.sh` once and check that the file arrived, then add it
   with `crontab -e` (use the real path to the checkout):

```cron
30 3 * * * cd /path/to/tv-tracking && bash script/backup.sh >> backups/backup.log 2>&1
```

Test a dump now and then by restoring it into a scratch database, which leaves
the live one alone. Look around, then drop it:

```bash
bash script/restore.sh --into restore_test backups/tv-tracker-<time>.sql.gz
docker compose exec db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb -uroot restore_test'
docker compose exec db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb -uroot -e "DROP DATABASE restore_test"'
```

To restore for real, stop everything that writes to the database first. This
replaces all current data and asks before it starts:

```bash
docker compose stop app scheduler queue
bash script/restore.sh backups/tv-tracker-<time>.sql.gz
docker compose up -d
```
