#!/usr/bin/env bash
# Uploads a built release to the host and puts it live.
#
#   runner-deploy.sh PLAN_FILE RELEASE_DIRECTORY
#
# PLAN_FILE is the output of "active-drupal release:plan". RELEASE_DIRECTORY
# holds the built project (composer install done, files to leave out removed).
#
# Environment:
#   DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY, DEPLOY_SSH_KNOWN_HOSTS   required
#   DEPLOY_SSH_PORT                          default 22
#   ACTIVE24_API_KEY, ACTIVE24_API_SECRET    needed when a database has to be created (provision: active24)
#   ACTIVE24_HOSTING_ID                      only when the account has several hostings
#   PREVIEW_AUTH                             optional "user:password" for environments that are not production
#   EXPECTED_ENVIRONMENT                     the environment this run may deploy to (required)
#   EXPECTED_COMMIT                          optional: the commit this run may deploy

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

plan_file="${1:-}"
release_local="${2:-}"
if [ -z "$plan_file" ] || [ -z "$release_local" ]; then
  die "Usage: runner-deploy.sh PLAN_FILE RELEASE_DIRECTORY"
fi
need jq rsync ssh
plan_load "$plan_file"
[ -n "$PLAN_RELEASE" ] || die "The plan names no release."
# The plan was written where the project's dependencies run. Which environment this run may
# touch is decided by whoever started it, not by the plan.
[ -n "${EXPECTED_ENVIRONMENT:-}" ] || die "EXPECTED_ENVIRONMENT is not set: name the environment this run may deploy to."
[ "$PLAN_ENV" = "$EXPECTED_ENVIRONMENT" ] \
  || die "The built release is planned for another environment than the one this run was started for."
if [[ "$EXPECTED_ENVIRONMENT" =~ ^pr-[0-9]+$ ]]; then
  [ "$PLAN_TYPE" = preview ] || die "A preview must not be planned as another type of environment."
elif [ "$PLAN_TYPE" = preview ]; then
  die "Unexpected environment type in the plan."
fi
if [ -n "${EXPECTED_COMMIT:-}" ] && [ "$PLAN_COMMIT" != "$EXPECTED_COMMIT" ]; then
  die "The built release is not made from the commit this run was started for."
fi
if [ ! -f "$release_local/vendor/bin/active-drupal" ] || [ ! -f "$release_local/active-drupal.yml" ]; then
  die "$release_local is not a built project (vendor/bin/active-drupal or active-drupal.yml is missing)."
fi
ssh_setup

UPLOADED=0
cli=("$PLAN_PHP" "$PLAN_RELEASE_DIR/vendor/bin/active-drupal")

# A release that did not go live is not left behind.
remove_failed_release() {
  [ "$UPLOADED" = 1 ] || return 0
  # shellcheck disable=SC2016 # The script runs on the host.
  remote_script 'set -eu
env_dir="$1"; release="$2"
if [ "$(readlink "$env_dir/current" 2>/dev/null || true)" != "releases/$release" ]; then
  rm -rf -- "$env_dir/releases/$release"
fi' "$PLAN_ENV_DIR" "$PLAN_RELEASE" </dev/null || warn "Could not remove the unused release from the host."
}

on_exit() {
  if [ "$1" != 0 ]; then
    remove_failed_release
  fi
}

step "Uploading release $PLAN_RELEASE for \"$PLAN_ENV\""
link_dest=()
while IFS= read -r path; do
  assert_match "$path" '^(\.\./){2,3}([a-z][a-z0-9-]*/)?current$' "link directory in the plan"
  link_dest+=("--link-dest=$path")
done < <(jq -r '.link_dest[]?' "$plan_file")
chmod -R u+rwX,go+rX,go-w "$release_local"
# Files that did not change are hard links to the copies in releases already on the host:
# they cost neither upload time nor disk space. --checksum compares content, so a file is
# uploaded anew only when it really differs, and keeps the time it first arrived.
UPLOADED=1
rsync --recursive --links --perms --checksum --delete --mkpath --compress \
  --rsh="ssh ${SSH_OPTIONS[*]}" "${link_dest[@]}" \
  "$release_local/" "$SSH_TARGET:$PLAN_RELEASE_DIR/"

step "Checking the environment on the host"
preflight="$(remote "${cli[@]}" env:preflight "$PLAN_ENV" </dev/null)"
printf '%s' "$preflight" | jq -e 'type == "object" and (.allowed | type) == "boolean"' >/dev/null 2>&1 \
  || die "The host answered the preflight in an unexpected form."
if [ "$(printf '%s' "$preflight" | jq -r '.allowed')" != true ]; then
  die "$(printf '%s' "$preflight" | jq -r '.reason | tostring' | tr -cd 'A-Za-z0-9 .,:;()"_-' | head -c 300)"
fi
if [ "$(printf '%s' "$preflight" | jq -r '.exists')" = true ]; then
  log "Environment \"$PLAN_ENV\" exists."
else
  log "Environment \"$PLAN_ENV\" is new."
fi

while IFS= read -r database; do
  [ -n "$database" ] || continue
  assert_match "$database" "^${PLAN_DB_PREFIX}_[a-z0-9_]{1,40}\$" "database name from the host"
  if [ "$PLAN_PROVISION" != active24 ]; then
    die "Database $database is needed. Create it at your provider, then register it on the host: active-drupal database:register (see the documentation)."
  fi
  step "Creating database $database"
  require_env ACTIVE24_API_KEY ACTIVE24_API_SECRET
  # The credentials go from the provider script straight to the host and are never shown.
  if ! credentials="$(ACTIVE24_DOMAIN="$PLAN_DOMAIN" ACTIVE24_DB_TYPE="$PLAN_DB_TYPE" "$HERE/active24-db.sh" create "$database" "active-drupal: $PLAN_PROJECT")"; then
    die "Database $database could not be created. If it exists at the provider already, set a new password for it in the hosting panel and register it on the host with \"active-drupal database:register\"."
  fi
  registered=0
  for attempt in 1 2 3; do
    if printf '%s' "$credentials" | remote "${cli[@]}" database:register; then
      registered=1
      break
    fi
    warn "Could not store the credentials on the host (attempt $attempt)."
    sleep 10
  done
  unset credentials
  [ "$registered" = 1 ] || die "Database $database was created, but its credentials could not be stored on the host. Set a new password for it in the hosting panel and register it with \"active-drupal database:register\"."
done < <(printf '%s' "$preflight" | jq -r '.database // empty, .scratch_database // empty')

settings='{}'
if [ "$PLAN_PROTECT" = true ] && [ -n "${PREVIEW_AUTH:-}" ]; then
  [[ "$PREVIEW_AUTH" =~ ^[A-Za-z0-9._-]{1,64}:[^[:cntrl:]]{12,200}$ ]] \
    || die "PREVIEW_AUTH must look like user:password, with a password of at least 12 characters."
  settings="$(jq -cn '{protect: {user: (env.PREVIEW_AUTH | split(":")[0]), password: (env.PREVIEW_AUTH | split(":")[1:] | join(":"))}}')"
fi

step "Deploying on the host"
if ! printf '%s' "$settings" | remote "${cli[@]}" deploy "$PLAN_ENV" "$PLAN_RELEASE" --stdin; then
  die "The deploy of $PLAN_RELEASE to \"$PLAN_ENV\" failed. See the output above; the previous release, if there was one, is live."
fi
unset settings

output url "$PLAN_URL"
output release "$PLAN_RELEASE"
output environment "$PLAN_ENV"
summary "### Deployed to \`$PLAN_ENV\`"
summary ""
summary "| | |"
summary "|---|---|"
summary "| Address | $PLAN_URL |"
summary "| Release | \`$PLAN_RELEASE\` |"
summary "| Commit | \`$PLAN_COMMIT\` |"
log ""
log "Release $PLAN_RELEASE is live on $PLAN_URL"
