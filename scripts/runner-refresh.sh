#!/usr/bin/env bash
# Loads a fresh sanitized copy of production into a development environment,
# before something new is deployed there.
#
#   runner-refresh.sh PLAN_FILE
#
# Does nothing while production or the environment is not set up yet.
#
# Environment: EXPECTED_ENVIRONMENT, DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY,
# DEPLOY_SSH_KNOWN_HOSTS, DEPLOY_SSH_PORT.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

[ -n "${1:-}" ] || die "Usage: runner-refresh.sh PLAN_FILE"
need jq ssh
plan_load "$1"
# As in runner-deploy.sh: the caller decides which environment is touched, not the plan.
[ -n "${EXPECTED_ENVIRONMENT:-}" ] || die "EXPECTED_ENVIRONMENT is not set: name the environment this run may refresh."
[ "$PLAN_ENV" = "$EXPECTED_ENVIRONMENT" ] || die "The plan is for another environment than the one this run was started for."
[ "$PLAN_TYPE" = development ] || die "Only development environments are refreshed from production."
[ -n "$PLAN_PRODUCTION" ] || die "The project has no production environment to copy from."
ssh_setup

# shellcheck disable=SC2016 # The script runs on the host.
ready="$(remote_script 'set -eu
if [ -x "$1/bin/active-drupal" ] && [ -e "$1/envs/$2/current" ] && [ -e "$1/envs/$3/current" ] && [ -f "$1/envs/scratch/env.php" ]; then
  echo yes
else
  echo no
fi' "$PLAN_ROOT" "$PLAN_ENV" "$PLAN_PRODUCTION")"
if [ "$ready" != yes ]; then
  log "Nothing to refresh yet: production, \"$PLAN_ENV\" or the scratch database is not set up."
  exit 0
fi
step "Loading a fresh sanitized copy of production into \"$PLAN_ENV\""
remote_cli sync "$PLAN_ENV" --fresh --yes </dev/null
