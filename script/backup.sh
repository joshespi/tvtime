#!/usr/bin/env bash
# Dump the database to backups/ as a compressed, timestamped file, then copy it
# off this machine if BACKUP_REMOTE is set. Run from the repo root:
#
#   bash script/backup.sh
#
# To skip the remote copy and the ping (this is what script/deploy.sh does, so
# a deploy doesn't depend on another host or hide a broken nightly run):
#
#   bash script/backup.sh --local
#
# Restore with script/restore.sh. Settings (BACKUP_REMOTE, BACKUP_PING_URL) come
# from the root .env, because cron starts this with an almost empty environment.
set -euo pipefail

# Dumps hold emails and password hashes, so everything created here is readable
# by its owner only.
umask 077

KEEP_DAYS=14

# Global so the EXIT trap can still see it after main() is gone.
partial=""
trap '[[ -z "$partial" ]] || rm -f -- "$partial"' EXIT

# Print one value from .env. The file is parsed rather than sourced: values may
# hold spaces, $ or backticks that bash would act on. Handles quotes and
# trailing " # comments" like compose does; the last assignment wins.
env_value() {
  local key="$1" line value=""
  [[ -f .env ]] || return 0
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    if [[ "$line" =~ ^[[:space:]]*(export[[:space:]]+)?"$key"[[:space:]]*=[[:space:]]*(.*)$ ]]; then
      value="${BASH_REMATCH[2]}"
      if [[ "$value" =~ ^\"([^\"]*)\" || "$value" =~ ^\'([^\']*)\' ]]; then
        value="${BASH_REMATCH[1]}"
      else
        [[ "$value" != "#"* ]] || value=""
        value="${value%%[[:space:]]#*}"
        value="${value%"${value##*[![:space:]]}"}"
      fi
    fi
  done < .env
  printf '%s' "$value"
}

main() {
  local root_dir local_only=""
  root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  cd "$root_dir"

  case "${1:-}" in
    "") ;;
    --local) local_only=1 ;;
    *) echo "Usage: bash script/backup.sh [--local]" >&2; exit 2 ;;
  esac

  # --- 1. Lock ---------------------------------------------------------------
  # A nightly run and a deploy can overlap, and a dump taken halfway through a
  # restore would look fine but be incomplete. The lock is on the directory
  # itself, so there is no lock file for another user to trip over.
  mkdir -p backups
  exec 9<backups
  if ! flock -w 600 9; then
    echo "ERROR: another backup or restore is still running" >&2
    exit 1
  fi
  # Holding the lock means any partial file was left by a killed run.
  rm -f backups/*.partial

  # --- 2. Dump ---------------------------------------------------------------
  # Two quick runs in the same second must not overwrite each other.
  local file
  file="backups/tv-tracker-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
  while [[ -e "$file" ]]; do
    sleep 1
    file="backups/tv-tracker-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
  done
  partial="$file.partial"

  # The password stays inside the container: the variables in single quotes are
  # expanded there, not here. pipefail makes a failed dump fail the pipeline
  # even though gzip is happy with whatever it received.
  echo "[backup] dumping database"
  # shellcheck disable=SC2016
  if ! docker compose exec -T db sh -c \
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb-dump --single-transaction --quick -uroot "$MYSQL_DATABASE"' \
    </dev/null | gzip > "$partial"; then
    echo "ERROR: the database dump failed, no backup was written" >&2
    exit 1
  fi

  # mariadb-dump ends with this line only when it got through every table.
  if ! gzip -t "$partial" || ! gzip -dc "$partial" | tail -n 1 | grep '^-- Dump completed' >/dev/null; then
    echo "ERROR: the dump is damaged or incomplete, no backup was written" >&2
    exit 1
  fi
  mv -- "$partial" "$file"
  partial=""
  echo "[backup] wrote $file ($(du -h "$file" | cut -f1))"

  # --- 3. Prune --------------------------------------------------------------
  # Only reached with a good new dump, so a run of failures never eats the old
  # ones. Before the copy, so an unreachable remote can't fill this disk.
  find backups -maxdepth 1 -type f -name 'tv-tracker-*.sql.gz' \
    -mmin "+$((KEEP_DAYS * 24 * 60))" -print -delete | sed 's/^/[backup] deleted old /'

  # A slow upload shouldn't hold up a deploy that wants its own dump.
  exec 9<&-

  if [[ -n "$local_only" ]]; then
    return 0
  fi

  # --- 4. Remote copy --------------------------------------------------------
  local remote ping_url
  remote="$(env_value BACKUP_REMOTE)"
  ping_url="$(env_value BACKUP_PING_URL)"

  if [[ -n "$remote" ]]; then
    # Without "host:" rsync would copy to a local folder and report success.
    if [[ "$remote" != *:* || "$remote" == *://* ]]; then
      echo "ERROR: BACKUP_REMOTE must look like user@host:path; $file was not copied" >&2
      exit 1
    fi
    # The trailing slash makes rsync treat the path as a folder. Without it, a
    # missing folder would become a single file that every run overwrites.
    # "host:" alone means the home folder, where a slash would mean /.
    [[ "$remote" == *: ]] || remote="${remote%/}/"
    # BatchMode: fail instead of waiting for a password nobody will type.
    if ! rsync -a --timeout=300 -e "ssh -o BatchMode=yes -o ConnectTimeout=15" \
      -- "$file" "$remote" </dev/null; then
      echo "ERROR: copying to BACKUP_REMOTE failed; $file exists only on this machine" >&2
      exit 1
    fi
    echo "[backup] copied to BACKUP_REMOTE"
  else
    echo "[backup] BACKUP_REMOTE is not set, so this backup is only on this machine"
  fi

  # --- 5. Ping ---------------------------------------------------------------
  # A missed ping makes the monitor raise the alarm by itself, so it is only a
  # warning here: the backup is fine.
  if [[ -n "$ping_url" ]]; then
    curl -fsS -m 10 --retry 3 -o /dev/null -- "$ping_url" \
      || echo "WARNING: the backup worked but BACKUP_PING_URL could not be reached" >&2
  fi
}

main "$@"
