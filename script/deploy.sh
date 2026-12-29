#!/usr/bin/env bash
# Pull the latest main into this checkout and bring the running stack up to
# date. Run from the repo root on the server:
#
#   bash script/deploy.sh
#
# To deploy an exact tag or commit instead of the tip of main (this is what the
# CI deploy job does, via /usr/local/bin/deploy-app on the server):
#
#   DEPLOY_REF=v1.2.0 bash script/deploy.sh
#
# That leaves the checkout on a detached HEAD, which is expected.
#
# The per-step work (composer, migrate, assets, caches) lives in
# docker/php/app-bootstrap.sh, which the app entrypoint runs on every start —
# so this script only has to make sure it runs once against the new code.
#
# Everything is inside main() so bash parses the whole file up front: the
# `git merge` below can rewrite this very script mid-run, and bash otherwise
# reads scripts lazily line by line.
set -euo pipefail

# Two deploys at once would race on git, compose and the bootstrap. A second
# invocation waits for the lock for up to 10 minutes, then gives up.
exec 9>"${TMPDIR:-/tmp}/tv-tracker-deploy.lock"
if ! flock -w 600 9; then
  echo "ERROR: another deploy is still running" >&2
  exit 1
fi

main() {
  local root_dir branch
  root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  branch="${DEPLOY_BRANCH:-main}"
  cd "$root_dir"

  # --- 1. Back up and pull ---------------------------------------------------
  # Refuse to deploy over hand-edits to tracked files; a merge would either
  # fail halfway or silently keep a stale hotfix. Untracked files (.env,
  # db_data, node_modules, public/build) are fine.
  if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    echo "ERROR: tracked files were edited on this server — commit or discard them first:" >&2
    git status --short --untracked-files=no >&2
    exit 1
  fi

  # Dump the database while the old code is still in place: src/ is mounted into
  # the containers, so stopping after the pull would leave new code running on
  # the old tables. Local only, so a deploy doesn't depend on the backup host.
  # On a first deploy there is no db yet and nothing to save.
  local db
  db="$(docker compose ps -q --status running db)"
  if [[ -n "$db" ]]; then
    if ! bash script/backup.sh --local; then
      echo "ERROR: the backup failed, so nothing was deployed" >&2
      exit 1
    fi
  else
    echo "[deploy] db is not running, skipping the backup"
  fi

  local old new ref
  ref="${DEPLOY_REF:-}"
  old="$(git rev-parse HEAD)"
  if [[ -n "$ref" ]]; then
    git fetch --quiet --force --tags origin
    git checkout --quiet --detach "$ref"
  else
    git fetch --quiet origin "$branch"
    git merge --ff-only --quiet "origin/$branch"
  fi
  new="$(git rev-parse HEAD)"
  echo "[deploy] ${old:0:7} -> ${new:0:7}"

  # Footer version comes from the nearest v* tag, not a hand-kept .env value.
  # Exported shell vars beat .env in compose interpolation, and a changed value
  # makes compose recreate the PHP containers (which re-caches config).
  local version
  version="$(git describe --tags --match 'v*' --abbrev=0 2>/dev/null || true)"
  if [[ -n "$version" ]]; then
    export APP_VERSION="${version#v}"
    echo "[deploy] APP_VERSION=$APP_VERSION"
  fi

  # default.conf is bind-mounted, so the merge just changed the live file —
  # check it before anything else moves, rather than finding out at the reload
  # in step 3 with the app already updated.
  if [[ -n "$(docker compose ps -q --status running nginx)" ]]; then
    docker compose exec -T nginx nginx -t -q
  fi

  # --- 2. Containers ---------------------------------------------------------
  # Compose decides what needs rebuilding/recreating (Dockerfile, compose file,
  # .env changes) from its build cache, and --wait blocks on app's healthcheck,
  # i.e. until the entrypoint's app-bootstrap has finished. Buildx's default
  # attestations are timestamped, so leaving them on mints a new image ID on
  # every fully-cached build and compose would recreate the PHP containers on
  # every deploy.
  local before after
  before="$(docker compose ps -q app)"
  echo "[deploy] docker compose up --build"
  BUILDX_NO_DEFAULT_ATTESTATIONS=1 docker compose up -d --build --remove-orphans --wait
  after="$(docker compose ps -q app)"

  # --- 3. App ----------------------------------------------------------------
  # A recreated container already ran app-bootstrap (and its workers are
  # fresh); otherwise run it now and tell the long-lived queue workers to pick
  # up the new code.
  if [[ "$before" == "$after" ]]; then
    docker compose exec -T app sh -c 'app-bootstrap && php artisan queue:restart'
  fi
  # default.conf is bind-mounted, so compose never sees edits to it.
  docker compose exec -T nginx nginx -s reload

  # --- 4. Smoke test ---------------------------------------------------------
  # Hit Laravel's built-in /up health route through nginx.
  local url hostport
  hostport="$(docker compose port nginx 80)"
  url="http://localhost:${hostport##*:}/up"
  if curl -fsS -o /dev/null --max-time 15 "$url"; then
    echo "[deploy] /up OK — deployed ${new:0:7}"
  else
    echo "ERROR: health check $url failed" >&2
    docker compose logs --tail 50 app >&2
    echo "To roll back:  DEPLOY_REF=${old} bash script/deploy.sh" >&2
    exit 1
  fi
}

main "$@"
exit
