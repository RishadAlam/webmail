#!/bin/bash
# Cron runs this each minute. It does nothing until deploy.ready is in the site directory.
set -Eeuo pipefail
# Apache serves public/ as another user on most cPanel hosts, so extracted files must stay readable.
umask 022

# Extracts release.zip in parts of a few seconds each. On shared hosts, a watchdog
# can stop a PHP process that runs long. A stopped part runs again from its saved position.
extract_release() {
  local status stops=0
  while :; do
    status=0
    "$PHP_BIN" -- release.zip "$APP_DIR" release.progress "${EXTRACT_SECONDS:-4}" <<'PHP' || status=$?
<?php
[, $zipFile, $target, $progressFile, $seconds] = $argv;
$zip = new ZipArchive();
if ($zip->open($zipFile) !== true) {
    fwrite(STDERR, "Cannot open {$zipFile}\n");
    exit(1);
}
$index = is_file($progressFile) ? (int) file_get_contents($progressFile) : 0;
$stopAt = microtime(true) + (float) $seconds;
for (; $index < $zip->numFiles; $index++) {
    if (microtime(true) > $stopAt) {
        file_put_contents($progressFile, (string) $index);
        exit(3);
    }
    $name = (string) $zip->getNameIndex($index);
    if (! $zip->extractTo($target, $name)) {
        fwrite(STDERR, "Cannot extract {$name}\n");
        exit(1);
    }
}
@unlink($progressFile);
PHP
    case "$status" in
      0) return 0 ;;
      3) stops=0 ;;
      129|137|143) stops=$((stops + 1)); [ "$stops" -lt 5 ] || return "$status" ;;
      *) return "$status" ;;
    esac
  done
}

# An extract does not delete the files that the new release removed. A stale migration
# would still run and a stale class would still autoload, so delete each file under the
# pruned paths that release.manifest does not list. Keep PRUNE_PATHS the same as in build-zip.sh.
prune_release() {
  local file
  local paths=(app config database/migrations docs public/build resources/views routes)
  [ -s release.manifest ] || { echo "No release.manifest: nothing pruned"; return 0; }
  { find "${paths[@]}" -type f 2>/dev/null || true; } | LC_ALL=C sort \
    | LC_ALL=C comm -23 - release.manifest \
    | while IFS= read -r file; do
        rm -f -- "$file"
        echo "pruned $file"
      done
  find "${paths[@]}" -mindepth 1 -type d -empty -delete 2>/dev/null || true
}

# A failed deploy leaves deploy.failed, so cron does not run the same deploy again each minute.
# The site stays in maintenance mode: new code on a half-migrated database must not serve mail.
on_failure() {
  mv -f "$APP_DIR/deploy.running" "$APP_DIR/deploy.failed" 2>/dev/null || true
  if [ "$IN_MAINTENANCE" = 1 ]; then
    echo "$(date -u +%FT%TZ) failed ${TAG:-?}; the site stays in maintenance mode"
  else
    echo "$(date -u +%FT%TZ) failed ${TAG:-?}; the site was not changed"
  fi
}

# Between deploys, the same cron sends due scheduled messages and vacation replies.
# It is skipped while a deploy runs, after a failed deploy, and in maintenance mode.
# The command makes no provider call unless something is due.
send_due() {
  [ -f artisan ] && [ ! -f deploy.running ] && [ ! -f deploy.failed ] && [ ! -f storage/framework/down ] || return 0
  exec 8>"$APP_DIR/send-due.lock"
  flock -n 8 || return 0
  "$PHP_BIN" artisan webmail:send-due --no-interaction || echo "$(date -u +%FT%TZ) send-due failed; see storage/logs"
}

# Once a day the same cron writes a database backup to storage/app/private/backups.
# The stamp is set before the run, so a failing backup is retried the next day, not every minute.
daily_backup() {
  [ -f artisan ] && [ ! -f deploy.running ] && [ ! -f deploy.failed ] || return 0
  local stamp=storage/app/private/backups/.last-run
  [ -z "$(find "$stamp" -mmin -1440 2>/dev/null)" ] || return 0
  exec 7>"$APP_DIR/backup.lock"
  flock -n 7 || return 0
  mkdir -p storage/app/private/backups
  chmod 700 storage/app/private/backups
  touch "$stamp"
  "$PHP_BIN" artisan webmail:backup --no-interaction >>storage/logs/backup.log 2>&1 \
    || echo "$(date -u +%FT%TZ) backup failed; see storage/logs/backup.log"
}

# All of the work is in main(): the release zip replaces this file while it runs,
# and bash reads a function completely before it starts it.
main() {
  APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  PHP_BIN="${PHP:-/opt/cpanel/ea-php84/root/usr/bin/php}"
  IN_MAINTENANCE=0
  TAG=

  cd "$APP_DIR"
  if [ ! -f deploy.ready ]; then
    send_due
    daily_backup
    return 0
  fi
  # Some hosts send SIGHUP to long cron processes. The PHP processes inherit this setting.
  trap '' HUP
  exec 9>"$APP_DIR/deploy.lock"
  flock -n 9 || return 0
  # Wait for a running send-due pass or backup to finish, so files are never replaced under it.
  # If either is still running, deploy.ready stays and the next minute tries again.
  exec 8>"$APP_DIR/send-due.lock"
  flock -w 110 8 || return 0
  exec 7>"$APP_DIR/backup.lock"
  flock -w 110 7 || return 0

  TAG="$(tr -cd 'A-Za-z0-9._-' < deploy.ready)"
  mv -f deploy.ready deploy.running
  trap on_failure ERR
  rm -f deploy.failed
  [ ! -f deploy.log ] || chmod 600 deploy.log
  echo "$(date -u +%FT%TZ) deploy ${TAG:-?}"

  [ -f .env ] || { echo ".env is missing in $APP_DIR"; false; }
  chmod 600 .env
  mkdir -p storage/app/public storage/app/private storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

  if [ -f release.zip ]; then
    # On the first deploy there is no working app yet, so a failed "down" does not stop the deploy.
    if [ -f artisan ]; then
      "$PHP_BIN" artisan down --retry=60 || true
      IN_MAINTENANCE=1
    fi
    extract_release
    IN_MAINTENANCE=1
    rm -f release.zip release.progress
    prune_release
  fi

  # The cached package, config and route files can name classes that the new release removed.
  rm -f bootstrap/cache/*.php
  "$PHP_BIN" artisan view:clear --no-interaction
  # OAuth signing keys for the MCP server live in storage/, which releases never replace.
  [ -f storage/oauth-private.key ] || "$PHP_BIN" artisan passport:keys --no-interaction
  # An interrupted first run can leave a truncated key that the check above would accept.
  "$PHP_BIN" -r '$k = @openssl_pkey_get_private((string) @file_get_contents("storage/oauth-private.key")); $p = @openssl_pkey_get_public((string) @file_get_contents("storage/oauth-public.key")); exit($k !== false && $p !== false && openssl_pkey_get_details($k)["key"] === openssl_pkey_get_details($p)["key"] ? 0 : 1);' \
    || { echo "OAuth keys in storage/ are missing or do not match. Delete storage/oauth-*.key and upload deploy.ready again."; false; }
  "$PHP_BIN" artisan webmail:check-production --no-interaction
  # The plan goes to deploy.log before it runs. On an empty database, status has no table to read.
  "$PHP_BIN" artisan migrate:status --no-interaction || echo "migrate:status: no migration table yet"
  "$PHP_BIN" artisan migrate --pretend --force --no-interaction
  "$PHP_BIN" artisan migrate --force --no-interaction
  "$PHP_BIN" artisan config:cache --no-interaction
  "$PHP_BIN" artisan route:cache --no-interaction
  "$PHP_BIN" artisan view:cache --no-interaction
  "$PHP_BIN" artisan up --no-interaction
  IN_MAINTENANCE=0

  rm -f deploy.running
  echo "$(date -u +%FT%TZ) live ${TAG:-?}"
}

main "$@"; exit
