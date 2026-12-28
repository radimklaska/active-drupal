#!/usr/bin/env bash
# Fetches the database of a development environment, for tests on a runner.
#
#   runner-export.sh PLAN_FILE TARGET_FILE
#
# Writes nothing, without an error, when the environment does not exist yet or
# runs a version of the toolkit that cannot export.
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
[ "$PLAN_TYPE" = development ] || die "Only the database of a development environment is exported."
ssh_setup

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
