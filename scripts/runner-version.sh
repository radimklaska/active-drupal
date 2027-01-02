#!/usr/bin/env bash
# Tells a live release which version runner-release.sh gave it, so that the site can show it.
#
#   runner-version.sh PLAN_FILE
#
# Environment:
#   VERSION                 the version, such as v1.4.2
#   EXPECTED_ENVIRONMENT    the environment this run may touch
#   DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY, DEPLOY_SSH_KNOWN_HOSTS, DEPLOY_SSH_PORT

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

plan_file="${1:-}"
[ -n "$plan_file" ] || die "Usage: runner-version.sh PLAN_FILE"
need jq ssh
plan_load "$plan_file"
[ -n "$PLAN_RELEASE" ] || die "The plan names no release."
[ "$PLAN_ENV" = "${EXPECTED_ENVIRONMENT:-}" ] \
  || die "The built release is planned for another environment than the one this run was started for."
assert_match "${VERSION:-}" '^v[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}$' "version"
ssh_setup

# The host runs the toolkit from the project's composer.lock, which can be older than this script.
commands="$(remote_cli list --raw </dev/null)" || die "The host did not answer."
if ! grep -q '^release:version ' <<< "$commands"; then
  log "The active-drupal in this project's composer.lock cannot tell the site its version yet. Update it to get that."
  exit 0
fi
step "Telling \"$PLAN_ENV\" that $PLAN_RELEASE is $VERSION"
remote_cli release:version "$PLAN_ENV" "$PLAN_RELEASE" "$VERSION" </dev/null
