#!/usr/bin/env bash
# Checks the health of every environment from outside and tidies up previews.
#
#   runner-watchdog.sh PLAN_FILE
#
# It fails, so that the scheduler notifies somebody, when
#   - production does not answer with HTTP 200, or is closed for maintenance
#   - an environment that must be protected answers without asking for credentials
#   - the newest production backup is older than backup.max_age_hours
#   - the TLS certificate of production expires within 14 days
#   - an environment that follows a branch does not serve what is on that branch
#   - such a branch can be deleted or rewritten, or production's can be pushed to without a pull request
# and it removes preview environments whose pull request is closed or that
# were not deployed to for previews.ttl_days.
#
# Environment:
#   DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY, DEPLOY_SSH_KNOWN_HOSTS, DEPLOY_SSH_PORT
#   GH_TOKEN, GITHUB_REPOSITORY   optional: to ask whether a pull request is still open

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

plan_file="${1:-}"
[ -n "$plan_file" ] || die "Usage: runner-watchdog.sh PLAN_FILE"
need jq ssh curl
plan_load "$plan_file"
ssh_setup

if ! remote test -x "$PLAN_WRAPPER" </dev/null; then
  log "Nothing is deployed on the host yet."
  exit 0
fi

problems=0
removed='[]'
problem() {
  problems=$((problems + 1))
  printf 'PROBLEM: %s\n' "$*"
  if [ -n "${GITHUB_ACTIONS:-}" ]; then printf '::error::%s\n' "$*"; fi
  summary "- :x: $*"
}
ok() {
  printf 'ok: %s\n' "$*"
  summary "- :white_check_mark: $*"
}

http_status() {
  curl --silent --show-error --output /dev/null --write-out '%{http_code}' --max-time 45 --location --max-redirs 3 \
    --proto '=https' --header 'Cache-Control: no-cache' "$1" 2>/dev/null || printf '000'
}

status="$(remote_cli status --json </dev/null)"
printf '%s' "$status" | jq -e '.environments | type == "array"' >/dev/null 2>&1 || die "The host answered in an unexpected form."
now="$(date -u +%s)"
summary "### Watchdog: $PLAN_PROJECT"
summary ""

while IFS=$'\t' read -r name type url protected maintenance release backup_at activity; do
  assert_match "$name" '^[a-z][a-z0-9]*(-[a-z0-9]+)*$' "environment name from the host"
  [ "$type" != scratch ] || continue

  if [ "$type" = preview ]; then
    reason=""
    number="${name#pr-}"
    if [[ "$number" =~ ^[0-9]+$ ]] && [ -n "${GH_TOKEN:-}" ] && [ -n "${GITHUB_REPOSITORY:-}" ] && command -v gh >/dev/null 2>&1; then
      state="$(gh api "repos/$GITHUB_REPOSITORY/pulls/$number" --jq .state 2>/dev/null || printf 'unknown')"
      [ "$state" != closed ] || reason="pull request #$number is closed"
    fi
    if [ -z "$reason" ] && [ "$PLAN_PREVIEWS_TTL" -gt 0 ] && [ "$activity" != null ] && [ -n "$activity" ]; then
      last="$(date -u -d "$activity" +%s 2>/dev/null || printf '%s' "$now")"
      if [ $((now - last)) -gt $((PLAN_PREVIEWS_TTL * 86400)) ]; then
        reason="no deploy for more than $PLAN_PREVIEWS_TTL days"
      fi
    fi
    if [ -n "$reason" ]; then
      log "Removing preview \"$name\": $reason."
      if remote_cli env:destroy "$name" --yes </dev/null; then
        removed="$(jq -c --arg name "$name" '. + [$name]' <<< "$removed")"
        summary "- :wastebasket: preview \`$name\` removed ($reason)"
      else
        problem "preview \"$name\" could not be removed"
      fi
      continue
    fi
  fi

  if [ "$release" = null ] || [ -z "$url" ] || [ "$url" = null ]; then
    continue
  fi
  assert_match "$url" '^https://[a-z0-9.-]+$' "address from the host"
  code="$(http_status "$url/")"
  if [ "$maintenance" = true ]; then
    problem "\"$name\" is closed for maintenance ($url answers $code)"
  elif [ "$protected" = true ]; then
    if [ "$code" = 401 ]; then ok "\"$name\" asks for credentials ($url)"; else problem "\"$name\" must ask for credentials, but $url answers $code"; fi
  else
    if [ "$code" = 200 ]; then ok "\"$name\" answers ($url)"; else problem "\"$name\": $url answers $code"; fi
  fi

  branch="$(jq -r --arg name "$name" '.branches[$name]? // empty' "$plan_file")"
  if [ -n "$branch" ] && [ -n "${GH_TOKEN:-}" ] && [ -n "${GITHUB_REPOSITORY:-}" ] && command -v gh >/dev/null 2>&1; then
    commit="${release##*-}"
    assert_match "$commit" '^[0-9a-f]{7,40}$' "commit of the release from the host"
    # A branch that is ahead without a changed file is the same site, for example after a merge.
    difference="$(gh api "repos/$GITHUB_REPOSITORY/compare/$commit...$branch" --jq '"\(.status) \(.files | length)"' 2>/dev/null || printf 'unknown')"
    case "$difference" in
      "identical "* | "ahead 0") ok "\"$name\" serves what is on \"$branch\" ($commit)" ;;
      unknown) warn "Could not compare \"$name\" ($commit) with the branch \"$branch\"." ;;
      *) problem "\"$name\" serves commit $commit, which is not what is on \"$branch\". A deploy failed or is still running, or somebody rolled back. Deploy the branch again, or revert on the branch what was rolled back" ;;
    esac
  fi

  if [ "$type" = production ]; then
    host="${url#https://}"
    expires="$(curl --silent --output /dev/null --max-time 30 --write-out '%{certs}' "$url/" 2>/dev/null | sed -n 's/^Expire date:[[:space:]]*//p' | head -n 1 || true)"
    if [ -n "$expires" ] && expiry="$(date -u -d "$expires" +%s 2>/dev/null)"; then
      days=$(((expiry - now) / 86400))
      if [ "$days" -lt 14 ]; then problem "the certificate of $host expires in $days days"; else ok "certificate of $host is valid for $days more days"; fi
    else
      warn "Could not read the certificate of $host."
    fi
    if [ "$PLAN_BACKUP_ENABLED" = true ]; then
      if [ "$backup_at" = null ] || [ -z "$backup_at" ]; then
        problem "production has no backup yet"
      else
        taken="$(date -u -d "$backup_at" +%s 2>/dev/null || printf '0')"
        hours=$(((now - taken) / 3600))
        if [ "$hours" -gt "$PLAN_BACKUP_MAX_AGE" ]; then problem "the newest production backup is $hours hours old"; else ok "newest production backup is $hours hours old"; fi
      fi
    fi
  fi
done < <(printf '%s' "$status" | jq -r '.environments[] | [.name, .type, (.url // "null"), (.protected | tostring), (.maintenance | tostring), (.release // "null"), (.last_backup_at // "null"), (.last_activity // "null")] | @tsv')

if [ -n "${GH_TOKEN:-}" ] && [ -n "${GITHUB_REPOSITORY:-}" ] && command -v gh >/dev/null 2>&1; then
  while IFS=$'\t' read -r name branch; do
    needed='["deletion","non_fast_forward"]'
    if [ "$name" = "$PLAN_PRODUCTION" ]; then needed='["deletion","non_fast_forward","pull_request"]'; fi
    # Shows the rules of rulesets. The older branch protection rules only say that they exist.
    missing="$(gh api "repos/$GITHUB_REPOSITORY/rules/branches/$branch" 2>/dev/null \
      | jq -r --argjson needed "$needed" '$needed - [.[].type] | join(", ")' 2>/dev/null || printf 'unknown')"
    if [ "$missing" = unknown ]; then
      warn "Could not read the protection of the branch \"$branch\"."
    elif [ -z "$missing" ]; then
      ok "the branch \"$branch\" is protected"
    elif [ "$(gh api "repos/$GITHUB_REPOSITORY/branches/$branch" --jq .protection.enabled 2>/dev/null || true)" = true ]; then
      ok "the branch \"$branch\" has a branch protection rule"
    else
      problem "the branch \"$branch\" is not fully protected on GitHub (missing: $missing). Run \"vendor/bin/active-drupal init\" again where the gh tool is signed in as an administrator of the repository"
    fi
  done < <(jq -r '(.branches // {}) | to_entries[] | [.key, .value] | @tsv' "$plan_file")
fi

limit="$(printf '%s' "$status" | jq -r '.disk.limit_mb // empty')"
used="$(printf '%s' "$status" | jq -r '.disk.account_kb // empty')"
if [[ "$limit" =~ ^[0-9]+$ ]] && [[ "$used" =~ ^[0-9]+$ ]] && [ "$limit" -gt 0 ]; then
  percent=$((used * 100 / (limit * 1024)))
  if [ "$percent" -ge 90 ]; then problem "the hosting account uses $percent % of its disk space"; else ok "disk use is at $percent %"; fi
fi

# shellcheck disable=SC2016 # $removed and $name are variables of jq.
output_live "$status" true '.name as $name | select($removed | index($name) == null)' --argjson removed "$removed"

if [ "$problems" -gt 0 ]; then
  die "$problems problem(s) found."
fi
log "Everything is fine."
