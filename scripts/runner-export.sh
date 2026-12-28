#!/usr/bin/env bash
# Fetches a database for tests on a runner: the one of a development
# environment or, for production, the sanitized copy that the host keeps.
#
#   runner-export.sh PLAN_FILE TARGET_FILE
#
# Writes nothing, without an error, when the environment does not exist yet or
# runs a version of the toolkit that cannot export, or when there is no copy.
#
# Environment: DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY, DEPLOY_SSH_KNOWN_HOSTS, DEPLOY_SSH_PORT.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

target="${2:-}"
if [ -z "${1:-}" ] || [ -z "$target" ]; then
  die "Usage: runner-export.sh PLAN_FILE TARGET_FILE"
fi
need jq ssh gzip
plan_load "$1"
[ "$PLAN_TYPE" != preview ] || die "The database of a preview is not exported."
ssh_setup

if [ "$PLAN_TYPE" = production ]; then
  # Never the database itself: only the file that "sync" has sanitized.
  copy="$PLAN_ROOT/shared/sanitized/latest.sql.gz"
  if ! remote test -f "$copy" </dev/null; then
    warn "There is no sanitized copy of production yet. A deploy of the development site makes one."
    exit 0
  fi
  step "Fetching the sanitized copy of production"
  (umask 077 && remote cat "$copy" </dev/null > "$target") || { rm -f -- "$target"; die "The sanitized copy could not be fetched."; }
  gzip --test "$target" || { rm -f -- "$target"; die "The sanitized copy is damaged."; }
  log "$(du -h "$target" | cut -f1) received."
  exit 0
fi

# The release that is live in the environment brings the command.
release="$PLAN_ENV_DIR/current"
# shellcheck disable=SC2016 # The script runs on the host.
ready="$(remote_script 'set -eu
if [ -f "$1/vendor/radimklaska/active-drupal/src/Command/DatabaseExportCommand.php" ]; then echo yes; else echo no; fi' "$release")"
if [ "$ready" != yes ]; then
  warn "The database of \"$PLAN_ENV\" cannot be fetched yet: deploy there once with a current version of active-drupal."
  exit 0
fi
step "Fetching the database of \"$PLAN_ENV\""
(umask 077 && remote "$PLAN_PHP" "$release/vendor/bin/active-drupal" database:export "$PLAN_ENV" </dev/null > "$target") \
  || { rm -f -- "$target"; die "The database of \"$PLAN_ENV\" could not be exported."; }
gzip --test "$target" || { rm -f -- "$target"; die "The exported database is damaged."; }
log "$(du -h "$target" | cut -f1) received."
