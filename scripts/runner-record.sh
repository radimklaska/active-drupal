#!/usr/bin/env bash
# Records in GitHub what is live, so that the Deployments page of the
# repository is an overview of the active environments.
#
#   runner-record.sh
#
# LIVE says what the host has, as written by output_live():
#
#   {"complete": false, "environments": [{"name": "dev", "type": "development",
#     "url": "https://dev.example.com", "release": "20260102-030405-0123abc"}]}
#
# An environment with a release gets a deployment of the commit the release was
# built from, unless its newest one says so already. One without a release is no
# longer active. With "complete", neither is any environment that is not listed.
# Only deployments made by this script are touched.
#
# It needs no access to the host. Without permission to write deployments it
# says how to grant it and ends well: the deploy itself has worked.
#
# Environment: LIVE, GH_TOKEN, GITHUB_REPOSITORY; RUN_URL (optional).

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

need jq gh
[ -n "${GITHUB_REPOSITORY:-}" ] || die "GITHUB_REPOSITORY is not set."
printf '%s' "${LIVE:-}" | jq -e '(.complete | type) == "boolean" and (.environments | type) == "array"' >/dev/null 2>&1 \
  || die "LIVE does not say which environments are live."
ensure_work_dir

# Calls the API and prints the answer. A refusal ends the script without an error.
api() {
  local status=0
  gh api "$@" 2>"$WORK_DIR/error" || status=$?
  if [ "$status" != 0 ]; then
    cat "$WORK_DIR/error" >&2
    if grep -q 'HTTP 403' "$WORK_DIR/error"; then return 43; fi
    return 1
  fi
}

no_permission() {
  local text="The Deployments page was not updated: the calling job does not grant \"deployments: write\"."
  log "$text"
  if [ -n "${GITHUB_ACTIONS:-}" ]; then printf '::notice::%s\n' "$text"; fi
  exit 0
}

# Prints the ids and releases of the deployments this script made, newest first.
recorded() {
  local answer
  answer="$(api --method GET "repos/$GITHUB_REPOSITORY/deployments" -f environment="$1" -f per_page=10)" || return $?
  printf '%s' "$answer" | jq -r '.[] | (.payload | if type == "string" then (fromjson? // {}) else . end) as $payload
    | select($payload.tool? == "active-drupal") | "\(.id)\t\($payload.release)"'
}

state_of() {
  api "repos/$GITHUB_REPOSITORY/deployments/$1/statuses?per_page=1" --jq '.[0].state // "none"'
}

set_state() {
  local id="$1"
  shift
  api "repos/$GITHUB_REPOSITORY/deployments/$id/statuses" "$@" ${RUN_URL:+-f log_url="$RUN_URL"} >/dev/null
}

# The commit to show. Previews are built from the merge commit GitHub makes for
# a pull request; the pull request itself knows only the commit that was pushed.
commit_of() {
  api "repos/$GITHUB_REPOSITORY/commits/${1##*-}" \
    --jq 'if (.parents | length) == 2 and (.commit.message | test("^Merge [0-9a-f]{40} into [0-9a-f]{40}$")) then .parents[1].sha else .sha end'
}

# Marks the recorded deployments of an environment inactive, except KEEP.
# GitHub does this by itself only for environments that are not production.
retire() {
  local env="$1" keep="${2:-}" list id release state
  list="$(recorded "$env")" || return $?
  while IFS=$'\t' read -r id release; do
    [ -n "$id" ] && [ "$id" != "$keep" ] || continue
    state="$(state_of "$id")" || return $?
    # Whatever is older was retired when this one was.
    [ "$state" != inactive ] || break
    set_state "$id" -f state=inactive || return $?
    log "No longer active: \"$env\", release $release."
  done <<< "$list"
}

record() {
  local env="$1" type="$2" url="$3" release="$4" list id="" newest="" state commit body
  list="$(recorded "$env")" || return $?
  IFS=$'\t' read -r id newest <<< "$list" || true
  if [ -n "$id" ] && [ "$newest" = "$release" ]; then
    state="$(state_of "$id")" || return $?
    if [ "$state" = success ]; then
      log "Recorded already: \"$env\", release $release."
      retire "$env" "$id"
      return
    fi
  fi
  commit="$(commit_of "$release")" || return $?
  assert_match "$commit" '^[0-9a-f]{40}$' "commit from GitHub"
  body="$(jq -cn --arg commit "$commit" --arg env "$env" --arg type "$type" --arg release "$release" '{
    ref: $commit, environment: $env, description: "Release \($release)",
    payload: {tool: "active-drupal", release: $release},
    auto_merge: false, required_contexts: [],
    production_environment: ($type == "production"), transient_environment: ($type == "preview")}')"
  id="$(printf '%s' "$body" | api "repos/$GITHUB_REPOSITORY/deployments" --input - --jq .id)" || return $?
  assert_match "$id" '^[0-9]+$' "answer from GitHub"
  set_state "$id" -f state=success -f environment_url="$url" -f description="Release $release" || return $?
  log "Recorded: \"$env\", release $release, commit $commit."
  retire "$env" "$id"
}

# Runs one of the above; a failure is remembered, so that the other environments still get their turn.
failed=0
attempt() {
  local status=0
  "$@" || status=$?
  [ "$status" != 43 ] || no_permission
  [ "$status" = 0 ] || failed=1
}

name_pattern='^[a-z][a-z0-9]*(-[a-z0-9]+)*$'
listed=" "
while IFS=$'\t' read -r name type url release; do
  [ -n "$name" ] || continue
  assert_match "$name" "$name_pattern" "environment name"
  listed+="$name "
  if [ "$release" = null ]; then
    attempt retire "$name"
    continue
  fi
  assert_match "$type" '^(production|development|preview)$' "environment type"
  assert_match "$url" '^https://[a-z0-9.-]+$' "address"
  assert_match "$release" '^[0-9]{8}-[0-9]{6}-[0-9a-f]{7,40}$' "release id"
  attempt record "$name" "$type" "$url" "$release"
done < <(printf '%s' "$LIVE" | jq -r '.environments[] | [.name, .type // "null", .url // "null", .release // "null"] | @tsv')

if [ "$(printf '%s' "$LIVE" | jq -r .complete)" = true ]; then
  status=0
  known="$(api --method GET "repos/$GITHUB_REPOSITORY/deployments" -f per_page=100 --jq '.[].environment')" || status=$?
  [ "$status" != 43 ] || no_permission
  [ "$status" = 0 ] || failed=1
  while IFS= read -r name; do
    [[ "$name" =~ $name_pattern ]] && [[ "$listed" != *" $name "* ]] || continue
    attempt retire "$name"
  done < <(printf '%s\n' "$known" | sort -u)
fi

[ "$failed" = 0 ] || die "The Deployments page is not up to date. The next watchdog run tries again."
