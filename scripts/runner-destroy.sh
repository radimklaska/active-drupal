#!/usr/bin/env bash
# Removes an environment from the host: its address, releases, files and
# settings. Its database is emptied and kept for the next environment.
#
#   runner-destroy.sh PLAN_FILE
#
# Environment: DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY, DEPLOY_SSH_KNOWN_HOSTS, DEPLOY_SSH_PORT.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

plan_file="${1:-}"
[ -n "$plan_file" ] || die "Usage: runner-destroy.sh PLAN_FILE"
need jq ssh
plan_load "$plan_file"
[ "$PLAN_TYPE" != production ] || die "The production environment is not destroyed by a workflow. Do it by hand on the host if you mean it."
ssh_setup

gone() {
  output live "$(jq -cn --arg name "$PLAN_ENV" '{complete: false, environments: [{name: $name, release: null}]}')"
}

if ! remote test -x "$PLAN_WRAPPER" </dev/null; then
  log "Nothing is deployed on the host yet; nothing to remove."
  gone
  exit 0
fi
step "Removing environment \"$PLAN_ENV\""
remote_cli env:destroy "$PLAN_ENV" --yes </dev/null
gone
summary "Environment \`$PLAN_ENV\` was removed."
