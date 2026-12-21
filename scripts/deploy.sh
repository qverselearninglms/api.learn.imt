#!/usr/bin/env bash

# This box runs cPanel/WHM with cpanel_php_fpm - the account's default CLI
# `php` on PATH is NOT necessarily the same version as this vhost's
# configured PHP-FPM (they drift independently; confirmed via `uapi
# LangPHP.php_get_vhost_versions` on 2026-08-20 that they currently do
# differ: CLI default was 8.1.34 while this vhost's FPM was explicitly
# pinned to ea-php83). A 2026-08-19 incident shipped a vendor/ built for a
# newer PHP than the CLI default resolved to; deploy.sh deleted and
# re-extracted the whole app directory before any version check ran, so
# there was no automatic rollback once the mismatch surfaced. To not repeat
# that: resolve the ACTUAL configured PHP binary for this vhost via `uapi`
# below, and verify it meets composer.json's minimum BEFORE touching
# anything on disk.

set -euo pipefail

APP_DIR="${1:-}"
ARCHIVE_PATH="${2:-}"
ENV_FILE_PATH="${3:-}"
SYNC_ENV="${4:-true}" # deploy.yml passes "true" for every push and for manual runs with sync_env ticked (its default) - see its workflow_dispatch input
MIN_PHP_VERSION_ID="${MIN_PHP_VERSION_ID:-80200}" # keep in sync with composer.json's config.platform.php

if [ -z "$APP_DIR" ] || [ -z "$ARCHIVE_PATH" ] || [ -z "$ENV_FILE_PATH" ]; then
  echo "Usage: deploy.sh <app_dir> <archive_path> <env_file_path> [sync_env]"
  exit 1
fi

if [ ! -f "$ENV_FILE_PATH" ]; then
  echo "Env file not found at $ENV_FILE_PATH"
  exit 1
fi

# Before anything on the box is touched: if this deploy is going to replace
# the live .env, the replacement must be a real one. deploy.yml always appends
# FRONTEND_URL etc., so an unset/empty APP_ENV_FILE secret still produces a
# non-empty file - but one with no APP_KEY or DB settings, which would take
# the whole API down. Refuse instead of overwriting a working .env with it.
if [ "$SYNC_ENV" = "true" ] || [ ! -f "$APP_DIR/.env" ]; then
  for required_key in APP_KEY DB_DATABASE DB_USERNAME; do
    if ! grep -qE "^${required_key}=.+" "$ENV_FILE_PATH"; then
      echo "Refusing to deploy: the packaged .env has no value for $required_key (is the APP_ENV_FILE secret set?). The live .env was not changed."
      exit 1
    fi
  done
fi

VHOST_NAME="$(basename "$APP_DIR")"

# Ask cPanel itself which PHP-FPM version is configured for this vhost,
# rather than assuming the CLI `php` on PATH matches it. Falls back to the
# CLI default only if `uapi` genuinely isn't available (e.g. a non-cPanel
# host), so this still works outside this specific VPS.
PHP_BIN="$(php -r '
$vhost = $argv[1];
$json = @shell_exec("uapi --output=json LangPHP php_get_vhost_versions 2>/dev/null");
$data = $json ? json_decode($json, true) : null;
foreach (($data["result"]["data"] ?? []) as $row) {
    if (($row["vhost"] ?? null) === $vhost && !empty($row["version"])) {
        $candidate = "/opt/cpanel/" . $row["version"] . "/root/usr/bin/php";
        if (is_executable($candidate)) {
            echo $candidate;
        }
        break;
    }
}
' "$VHOST_NAME" 2>/dev/null || true)"

if [ -z "$PHP_BIN" ]; then
  echo "Could not resolve this vhost's configured PHP-FPM binary via uapi (vhost lookup: $VHOST_NAME) - falling back to CLI default 'php'."
  PHP_BIN="php"
fi

ACTUAL_PHP_VERSION_ID="$("$PHP_BIN" -r 'echo PHP_VERSION_ID;' 2>/dev/null || echo 0)"
if [ "$ACTUAL_PHP_VERSION_ID" -lt "$MIN_PHP_VERSION_ID" ]; then
  echo "Refusing to deploy: resolved PHP binary '$PHP_BIN' reports PHP_VERSION_ID=$ACTUAL_PHP_VERSION_ID, below the required $MIN_PHP_VERSION_ID."
  echo "This check runs before anything on disk is touched, specifically so a version mismatch can't leave the app half-deployed again."
  echo "Fix the mismatch (check cPanel MultiPHP Manager for $VHOST_NAME, or this account's CLI PHP default) and re-run."
  exit 1
fi
echo "Deploying with PHP binary: $PHP_BIN (PHP_VERSION_ID=$ACTUAL_PHP_VERSION_ID)"

USE_SUDO=0
if command -v sudo >/dev/null 2>&1 && sudo -n true >/dev/null 2>&1; then
  USE_SUDO=1
fi

run_fs() {
  if [ "$USE_SUDO" -eq 1 ]; then
    sudo "$@"
  else
    "$@"
  fi
}

if [ -d "$APP_DIR" ]; then
  if [ ! -w "$APP_DIR" ]; then
    if [ "$USE_SUDO" -eq 0 ]; then
      echo "Deployment path exists but is not writable: $APP_DIR"
      echo "Use an SSH user that owns this directory, or change DEPLOY_PATH in .github/workflows/deploy.yml."
      echo "Or configure passwordless sudo for this SSH user."
      exit 1
    fi
  fi
else
  APP_PARENT_DIR="$(dirname "$APP_DIR")"
  if [ ! -d "$APP_PARENT_DIR" ]; then
    echo "Parent directory does not exist: $APP_PARENT_DIR"
    echo "Change DEPLOY_PATH in .github/workflows/deploy.yml to an existing writable path."
    exit 1
  fi

  if [ ! -w "$APP_PARENT_DIR" ]; then
    if [ "$USE_SUDO" -eq 0 ]; then
      echo "Cannot create deployment directory. Parent is not writable: $APP_PARENT_DIR"
      echo "Change DEPLOY_PATH in .github/workflows/deploy.yml to a writable path."
      echo "Or configure passwordless sudo for this SSH user."
      exit 1
    fi
  fi

  run_fs mkdir -p "$APP_DIR"
fi

run_fs mkdir -p "$APP_DIR/storage/framework/cache"
run_fs mkdir -p "$APP_DIR/storage/framework/sessions"
run_fs mkdir -p "$APP_DIR/storage/framework/views"
run_fs mkdir -p "$APP_DIR/storage/logs"
run_fs mkdir -p "$APP_DIR/bootstrap/cache"

cd "$APP_DIR"

run_fs find "$APP_DIR" -mindepth 1 -maxdepth 1 \
  ! -name '.env' \
  ! -name 'storage' \
  ! -name 'bootstrap' \
  ! -name '.well-known' \
  -exec rm -rf {} +

if [ "$SYNC_ENV" = "true" ] || [ ! -f "$APP_DIR/.env" ]; then
  echo "Syncing .env from the deploy package (sync_env=true, or no .env exists yet on this box)."
  run_fs cp "$ENV_FILE_PATH" "$APP_DIR/.env"
else
  echo "Leaving the live .env untouched (manual run with sync_env unticked)."
fi

run_fs tar -xzf "$ARCHIVE_PATH" -C "$APP_DIR"
run_fs rm -f "$ARCHIVE_PATH" "$ENV_FILE_PATH"

if [ "$USE_SUDO" -eq 1 ]; then
  APP_OWNER="$(id -un)"
  APP_GROUP="$(id -gn)"
  sudo chown -R "$APP_OWNER:$APP_GROUP" "$APP_DIR"
fi

run_fs chmod -R ug+rw "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"

"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache || true
"$PHP_BIN" artisan view:cache
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan db:seed --class=RoleSeeder --force
# Roles exist only now (migrate ran first): give any built-in role with no
# permissions its defaults, so admins never land on empty pages (2026-11-12).
"$PHP_BIN" artisan permissions:repair

# Laravel scheduler (2026-10-13): payments:reconcile-pending (every 5 min -
# compares open payments with the gateway and corrects only those that
# differ), the gateway health check and every other scheduled job only run
# if `schedule:run` fires every minute. Nothing installed that cron before,
# so a payment whose webhook never came stayed PENDING forever. Installed
# idempotently as the deploy user's crontab entry: this app's previous entry
# (found by its tag) is replaced, never duplicated, so a PHP version change
# also updates it. A failure only warns - it never fails the deploy.
CRON_TAG="# odlesut-scheduler:$APP_DIR"
CRON_LINE="* * * * * cd $APP_DIR && $PHP_BIN artisan schedule:run >> /dev/null 2>&1 $CRON_TAG"
if command -v crontab >/dev/null 2>&1; then
  if { crontab -l 2>/dev/null | grep -vF "$CRON_TAG" || true; echo "$CRON_LINE"; } | crontab -; then
    echo "Scheduler cron ensured: $CRON_LINE"
  else
    echo "WARNING: could not install the scheduler cron - add it in cPanel > Cron Jobs: $CRON_LINE"
  fi
else
  echo "WARNING: crontab not available - add this in cPanel > Cron Jobs: $CRON_LINE"
fi

# Database queue runner (AI foundation, 2026-12-07). cPanel does not expose a
# guaranteed system-level Supervisor service to this deploy user, so a
# single-instance cron worker drains pending jobs and exits when idle. Long
# AI jobs can run up to 900 seconds; jobs.retry_after is longer to avoid
# reserving a still-running job twice.
QUEUE_TAG="# imt-queue-worker:$APP_DIR"
QUEUE_LINE="* * * * * cd $APP_DIR && flock -n $APP_DIR/storage/framework/queue-worker.lock sh -c '$PHP_BIN artisan ai:queue-heartbeat && exec $PHP_BIN artisan queue:work database --queue=ai,default --timeout=900 --tries=3 --sleep=3 --max-time=55 --stop-when-empty' >> $APP_DIR/storage/logs/queue-worker.log 2>&1 $QUEUE_TAG"
if command -v crontab >/dev/null 2>&1; then
  if { crontab -l 2>/dev/null | grep -vF "$QUEUE_TAG" || true; echo "$QUEUE_LINE"; } | crontab -; then
    echo "Database queue worker cron ensured: $QUEUE_LINE"
  else
    echo "WARNING: could not install the database queue worker cron - add it in cPanel > Cron Jobs: $QUEUE_LINE"
  fi
else
  echo "WARNING: crontab not available - add this in cPanel > Cron Jobs: $QUEUE_LINE"
fi
