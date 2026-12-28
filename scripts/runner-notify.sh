#!/usr/bin/env bash
# Tells Slack and Discord how a workflow run went.
#
#   runner-notify.sh RUN_ID [ATTEMPT]   reports on a finished run of this repository
#   runner-notify.sh test               sends a test message to every channel
#
# There are two channels. The priority one gets what a person has to look at: a
# run that failed, and a pull request of the updates that waits for somebody.
# It also gets the news about production: a deploy or a rollback there. The normal
# one gets everything else that went well: other deploys and merged updates. A
# run with none of these sends nothing, so an uneventful day is a quiet one.
#
# Everything is read from the API of GitHub after the run, so the workflows that
# do the work know nothing about this and cannot fail because of it.
#
# Environment:
#   SLACK_WEBHOOK, DISCORD_WEBHOOK                     the normal channel
#   SLACK_WEBHOOK_PRIORITY, DISCORD_WEBHOOK_PRIORITY   the priority channel; without it
#                                                      its messages go to the normal one
#   GH_TOKEN, GITHUB_REPOSITORY

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

run_id="${1:-}"
attempt="${2:-1}"
need jq curl
[ -n "${GITHUB_REPOSITORY:-}" ] || die "GITHUB_REPOSITORY is not set."
project="${GITHUB_REPOSITORY#*/}"

if [ -z "${SLACK_WEBHOOK:-}${SLACK_WEBHOOK_PRIORITY:-}${DISCORD_WEBHOOK:-}${DISCORD_WEBHOOK_PRIORITY:-}" ]; then
  message="No webhook of Slack or Discord is set, so nobody is notified."
  [ "$run_id" != test ] || die "$message Add at least one to the repository secrets."
  log "$message"
  exit 0
fi
ensure_work_dir

# A message is {icon, title, url, lines: [{text, url}]}. Titles of commits and
# pull requests and the output of jobs end up in it, so each service gets them
# without their special characters, and nobody can be mentioned.
# shellcheck disable=SC2016 # $limit and the others are variables of jq.
RENDER='
  def flat($limit): gsub("[[:space:][:cntrl:]─]+"; " ") | ltrimstr(" ") | rtrimstr(" ") | if length > $limit then .[:$limit] + "…" else . end;
  def slack: gsub("&"; "&amp;") | gsub("<"; "&lt;") | gsub(">"; "&gt;");
  def discord: gsub("(?<c>[\\\\*_~`|<>\\[\\]()#])"; "\\\(.c)");
  def slack_link: (.text | flat(300) | slack) as $text | if .url then "<\(.url)|\($text)>" else $text end;
  # Discord shows a link as plain text when its text holds an address.
  def discord_link: (.text | flat(300) | discord) as $text
    | if .url == null then $text
      elif .text == .url then "<\(.url)>"
      elif .text | contains("://") then "\($text) <\(.url)>"
      else "[\($text)](<\(.url)>)" end;
  def slack_text: ["\(.icon) *\({text: .title, url} | slack_link)*", (.lines[] | "• " + slack_link)] | join("\n");
  def discord_text: ["\(.icon) **\({text: .title, url} | discord_link)**", (.lines[] | "- " + discord_link)] | join("\n");
  # Discord refuses more than 2000 characters.
  def fit(f): until((f | length) <= 1900 or .lines == []; .lines |= .[:-1]) | f;
  if $service == "slack" then {text: fit(slack_text), unfurl_links: false, unfurl_media: false}
  else {content: fit(discord_text), allowed_mentions: {parse: []}, flags: 4} end'

failed=0
post() {
  local service="$1" webhook="$2" message="$3" where="$4"
  [ -n "$webhook" ] || return 0
  if ! [[ "$webhook" =~ ^https://[A-Za-z0-9._/?=\&%:-]+$ ]]; then
    warn "The webhook of $service for the $where channel is not an https address."
    failed=1
    return 0
  fi
  jq -c --arg service "$service" "$RENDER" <<< "$message" > "$WORK_DIR/payload.json"
  # The address is the secret, so it goes in through standard input.
  if printf 'url = "%s"\n' "$webhook" | curl --config - --silent --show-error --fail --output /dev/null --proto '=https' \
    --max-time 30 --retry 3 --header 'Content-Type: application/json' --data-binary "@$WORK_DIR/payload.json"; then
    log "Sent to $service, $where channel."
  else
    warn "$service did not take the message for the $where channel. Is the webhook still there?"
    failed=1
  fi
}

send() {
  local where="$1" message="$2"
  if [ "$where" = priority ]; then
    post slack "${SLACK_WEBHOOK_PRIORITY:-${SLACK_WEBHOOK:-}}" "$message" priority
    post discord "${DISCORD_WEBHOOK_PRIORITY:-${DISCORD_WEBHOOK:-}}" "$message" priority
  else
    post slack "${SLACK_WEBHOOK:-}" "$message" normal
    post discord "${DISCORD_WEBHOOK:-}" "$message" normal
  fi
}

finish() {
  [ "$failed" = 0 ] || die "Not every message was sent."
  exit 0
}

if [ "$run_id" = test ]; then
  for where in priority normal; do
    send "$where" "$(jq -cn --arg project "$project" --arg where "$where" --arg url "https://github.com/$GITHUB_REPOSITORY" \
      '{icon: (if $where == "priority" then "🔴" else "🟢" end), title: "\($project): test message", url: $url,
        lines: [{text: "This is where messages for the \($where) channel arrive."}]}')"
  done
  finish
fi

need gh
assert_match "$run_id" '^[0-9]+$' "run id"
assert_match "$attempt" '^[0-9]+$' "attempt"
api="repos/$GITHUB_REPOSITORY"

run="$(gh api "$api/actions/runs/$run_id/attempts/$attempt")"
# A pull request from a fork brings workflows of its own, which could claim anything.
if [ "$(jq -r '.head_repository.full_name // ""' <<< "$run")" != "$GITHUB_REPOSITORY" ]; then
  log "The run belongs to a fork."
  exit 0
fi
# Without the jobs that were taken over from an earlier attempt: those were reported then.
jobs="$(gh api "$api/actions/runs/$run_id/attempts/$attempt/jobs?per_page=100" \
  | jq -c --argjson run "$run" '[.jobs[] | select((.started_at // "") >= $run.run_started_at)]')"

# What the run was about. The title of a merged pull request is in the body of its merge commit.
change="$(jq -c '
  ((.head_commit.message // "") | split("\n") | map(select(. != ""))) as $lines
  | if .event == "push" then
      (($lines[0] // "") | capture("^Merge pull request #(?<number>[0-9]+) ") // null) as $merge
      | [{text: (if $merge and $lines[1] then "\($lines[1]) (#\($merge.number))" else $lines[0] // "" end), url: "\(.repository.html_url)/commit/\(.head_sha)"}]
    elif .event == "pull_request" then [{text: .display_title}]
    else [] end | map(select(.text != ""))' <<< "$run")"

# The pull requests the updates opened or merged meanwhile.
pulls='[]'
if jq -e 'any(.[]; .name | test("(^| / )(Security and minor updates|Security fixes only|Major updates|Merge what is live into development)( / |$)"))' <<< "$jobs" >/dev/null; then
  pulls="$(gh api "$api/pulls?state=all&sort=updated&direction=desc&per_page=50" | jq -c --argjson run "$run" '
    [.[] | select(.user.login == "github-actions[bot]" and (.head.ref | startswith("active-drupal/")))
      | {text: "\(.title) (#\(.number))", url: .html_url,
         merged: ((.merged_at // "") | . >= $run.run_started_at and . <= $run.updated_at),
         waiting: (.state == "open" and .created_at >= $run.run_started_at and .created_at <= $run.updated_at)}]')"
fi

# --- The priority channel ---

conclusion="$(jq -r '.conclusion // ""' <<< "$run")"
outcome=""
case "$conclusion" in
  failure | timed_out | startup_failure) outcome="failed" ;;
  # A run that waited for its turn and was replaced by a newer one never started a step.
  # What stopped half way was cancelled by a person or ran out of time.
  cancelled) if jq -e 'any(.[]; .conclusion == "cancelled" and (.steps | length) > 0)' <<< "$jobs" >/dev/null; then outcome="was cancelled or ran out of time"; fi ;;
esac

lines='[]'
if [ -n "$outcome" ]; then
  while IFS= read -r job; do
    [ -n "$job" ] || continue
    # The errors the job reported say more than its name.
    reasons="$(gh api "$api/check-runs/$(jq -r .id <<< "$job")/annotations?per_page=50" 2>/dev/null \
      | jq -c '[.[] | select(.annotation_level == "failure" and (.message | test("^Process completed with exit code") | not)) | {text: .message}] | .[:3]' 2>/dev/null || printf '[]')"
    lines="$(jq -c --argjson job "$job" --argjson reasons "${reasons:-[]}" '. + [{text: $job.name, url: $job.html_url}] + $reasons' <<< "$lines")"
  done < <(jq -c '[.[] | select(.conclusion == "failure" or .conclusion == "timed_out" or (.conclusion == "cancelled" and (.steps | length) > 0))] | .[:3][]' <<< "$jobs")
fi
priority="$(jq -c --arg project "$project" --arg outcome "$outcome" --argjson lines "$lines" --argjson change "$change" --argjson pulls "$pulls" '
  [$pulls[] | select(.waiting) | {text: "Waiting for you: \(.text)", url}] as $waiting
  | if $outcome != "" then {icon: "🔴", title: "\($project): \(.name) \($outcome)", url: .html_url, lines: ($change + $lines + $waiting)}
    elif $waiting != [] then {icon: "🟠", title: "\($project): \(.name) needs you", url: .html_url, lines: $waiting}
    else empty end' <<< "$run")"

# --- What went well: production in the priority channel, the rest in the normal one ---

sites='[]'
while IFS=$'\t' read -r what name; do
  [ -n "$name" ] || continue
  site=""
  # Without a record, the name that "init" gives to production has to do.
  production=false
  [ "$name" != prod ] || production=true
  # Recorded by runner-record.sh, when the project lets it.
  if record="$(gh api "$api/deployments?environment=$name&per_page=1" --jq '.[0] // empty | "\(.id) \(.production_environment == true)"' 2>/dev/null)" && [ -n "$record" ]; then
    id="${record% *}"
    production="${record#* }"
    site="$(gh api "$api/deployments/$id/statuses?per_page=1" --jq '.[0].environment_url // empty' 2>/dev/null || true)"
  fi
  [[ "$site" =~ ^https://[A-Za-z0-9.-]+/?$ ]] || site=""
  sites="$(jq -c --arg what "$what" --arg name "$name" --arg site "$site" --argjson production "$production" \
    '. + [{what: $what, name: $name, site: $site, production: $production}]' <<< "$sites")"
done < <(jq -r '.[] | select(.conclusion == "success") | .name
  | (capture("(^| / )Deploy to (?<name>[a-z][a-z0-9-]*)$") | "deployed\t\(.name)"),
    (capture("(^| / )rollback(-with-database)? \\((?<name>[a-z][a-z0-9-]*)\\)$") | "rolled back\t\(.name)")' <<< "$jobs")

good_news() {
  jq -c --argjson production "$1" --arg project "$project" --argjson sites "$sites" --argjson change "$change" --argjson pulls "$pulls" '
  [$pulls[] | select(.merged) | {text: "Merged: \(.text)", url}] as $merged
  | [$sites[] | select(.production == $production)] as $mine
  | [$mine | group_by(.what)[] | "\(.[0].what) \(map(.name) | join(", "))"] as $did
  # Merged updates are told along with the sites they went to, or on their own when they went to none.
  | if $did == [] and ($merged == [] or $production or $sites != []) then empty
    else {icon: "🟢", title: "\($project): \($did + (if $did == [] then ["updates merged"] else [] end) | join(", "))", url: .html_url,
      lines: ($change + $merged + [$mine[] | select(.site != "") | {text: .site, url: .site}])} end' <<< "$run"
}
live="$(good_news true)"
normal="$(good_news false)"

if [ -z "$priority$live$normal" ]; then
  log "Nothing to report."
  exit 0
fi
[ -z "$priority" ] || send priority "$priority"
[ -z "$live" ] || send priority "$live"
[ -z "$normal" ] || send normal "$normal"
finish
