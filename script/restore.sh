#!/usr/bin/env bash
# Restore a dump made by script/backup.sh. Run from the repo root:
#
#   bash script/restore.sh backups/tv-tracker-<time>.sql.gz
#
# That REPLACES the live database, after asking. To test a dump without touching
# the live data, restore it into a new scratch database instead:
#
#   bash script/restore.sh --into restore_test backups/tv-tracker-<time>.sql.gz
set -euo pipefail

usage() {
  echo "Usage: bash script/restore.sh [--into <database>] <file.sql.gz>" >&2
  exit 2
}

# Run the client in the db container as root; the app's user can't create
# databases. The password is expanded inside the container and never leaves it.
db_client() {
  # shellcheck disable=SC2016
  docker compose exec -T db sh -c \
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot "$@"' sh "$@"
}

main() {
  local root_dir file="" into="" scratch=""
  root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

  while (($#)); do
    case "$1" in
      --into)
        (($# >= 2)) || usage
        scratch=1
        into="$2"
        shift 2
        ;;
      -*) usage ;;
      *)
        [[ -z "$file" ]] || usage
        file="$1"
        shift
        ;;
    esac
  done
  [[ -n "$file" ]] || usage

  if [[ ! -f "$file" ]]; then
    echo "ERROR: no such file: $file" >&2
    exit 1
  fi
  file="$(realpath -- "$file")"
  cd "$root_dir"

  # --- 1. Check the file -----------------------------------------------------
  # All of this comes before anything is dropped.
  if ! gzip -t "$file" || ! gzip -dc "$file" | tail -n 1 | grep '^-- Dump completed' >/dev/null; then
    echo "ERROR: $file is damaged or incomplete" >&2
    exit 1
  fi
  # A dump that picks its own database would ignore --into and could write to
  # the live one. backup.sh never makes these. (grep -c reads to the end, so
  # gzip isn't cut off, which pipefail would report as a failure.)
  if gzip -dc "$file" | grep -ciE '^(USE|CREATE DATABASE|DROP DATABASE)[[:space:]]' >/dev/null; then
    echo "ERROR: $file names its own database; only dumps from script/backup.sh are supported" >&2
    exit 1
  fi

  # --- 2. Pick the target ----------------------------------------------------
  local live target exists
  # shellcheck disable=SC2016
  live="$(docker compose exec -T db sh -c 'printf %s "$MYSQL_DATABASE"' </dev/null)"
  if [[ -z "$live" ]]; then
    echo "ERROR: could not read the live database name from the db container" >&2
    exit 1
  fi

  if [[ -n "$scratch" ]]; then
    if [[ ! "$into" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then
      echo "ERROR: the --into name may only hold letters, digits and underscores (64 at most)" >&2
      exit 1
    fi
    if [[ "${into,,}" == "${live,,}" ]]; then
      echo "ERROR: $into is the live database; --into is only for scratch databases" >&2
      exit 1
    fi
    # Never replace something that is already there: it may not be scratch.
    exists="$(db_client -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE LOWER(schema_name) = LOWER('$into')" </dev/null)"
    if [[ "$exists" != 0 ]]; then
      echo "ERROR: database $into already exists; drop it first or pick another name" >&2
      exit 1
    fi
    target="$into"
  else
    target="$live"
    echo "This REPLACES the live database '$live' with $file."
    echo "Everything saved since that dump is lost. Stop the app first (see README)."
    local answer=""
    read -r -p "Type the database name to continue: " answer || true
    if [[ "$answer" != "$live" ]]; then
      echo "Cancelled, nothing was changed." >&2
      exit 1
    fi
  fi

  # --- 3. Restore ------------------------------------------------------------
  # Same lock as backup.sh, so no backup is taken of a half-restored database.
  (umask 077 && mkdir -p backups)
  exec 9<backups
  if ! flock -w 600 9; then
    echo "ERROR: another backup or restore is still running" >&2
    exit 1
  fi

  # Start from an empty database: the dump only replaces the tables it holds, so
  # tables from newer migrations would stay behind and break the next migrate.
  # The app user's rights are kept, since MariaDB stores them separately.
  echo "[restore] loading into $target"
  if [[ -z "$scratch" ]]; then
    db_client -e "DROP DATABASE IF EXISTS \`$target\`" </dev/null
  fi
  db_client -e "CREATE DATABASE \`$target\`" </dev/null
  if ! gzip -dc "$file" | db_client "$target"; then
    echo "ERROR: the restore failed, $target is incomplete" >&2
    exit 1
  fi
  echo "[restore] done"
}

main "$@"
