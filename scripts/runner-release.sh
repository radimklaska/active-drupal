#!/usr/bin/env bash
# Gives what went live in production a version: a tag and a release on GitHub.
#
#   runner-release.sh
#
# VERSIONED says what is live, as written by runner-deploy.sh:
#
#   {"commit": "<40 digits>", "release": "20260102-030405-0123abc",
#    "url": "https://example.com", "major": 1,
#    "changes": {"updates": true, "configuration": false}}
#
# The version is vMAJOR.MINOR.PATCH and follows the highest one there is:
#
# - MAJOR is set by a person, "releases.major" in active-drupal.yml.
# - MINOR goes up when the deploy ran update hooks or changed configuration, so
#   that taking it back involves the database. Also when "changes" is null: unknown.
# - PATCH goes up for all other releases, those of code only.
#
# A commit that is part of the highest version already gets no new one. A tag
# somebody put on the commit by hand is kept, and gets a release if it has none.
#
# Without permission to write contents it says how to grant it and ends well.
#
# Environment: VERSIONED, GH_TOKEN, GITHUB_REPOSITORY.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

need jq gh
[ -n "${GITHUB_REPOSITORY:-}" ] || die "GITHUB_REPOSITORY is not set."
value() { printf '%s' "${VERSIONED:-}" | jq -r "$1" 2>/dev/null || true; }
commit="$(value .commit)"
release="$(value .release)"
url="$(value .url)"
major="$(value .major)"
changes="$(value 'if .changes == null then "unknown"
  else [(if .changes.updates then "updates" else empty end), (if .changes.configuration then "configuration" else empty end)] | join("+") end')"
assert_match "$commit" '^[0-9a-f]{40}$' "commit"
assert_match "$release" '^[0-9]{8}-[0-9]{6}-[0-9a-f]{7,40}$' "release id"
assert_match "$url" '^https://[a-z0-9.-]+$' "address"
assert_match "$major" '^(0|[1-9][0-9]{0,5})$' "major version"
assert_match "$changes" '^(unknown|updates|configuration|updates\+configuration|)$' "changes"
ensure_work_dir
api="repos/$GITHUB_REPOSITORY"

# Calls the API. When it refuses: 43 for a missing permission, 44 when there is no such thing, 45
# when the request does not fit what is there, and 1 for everything else.
api() {
  local status=0
  gh api "$@" 2>"$WORK_DIR/error" || status=$?
  [ "$status" != 0 ] || return 0
  if grep -q 'HTTP 403' "$WORK_DIR/error"; then return 43; fi
  if grep -q 'HTTP 404' "$WORK_DIR/error"; then return 44; fi
  if grep -q 'HTTP 422' "$WORK_DIR/error"; then return 45; fi
  return 1
}

give_up() {
  cat "$WORK_DIR/error" >&2
  if [ "$1" = 43 ]; then
    local text="The release got no version: the job that calls this workflow does not grant \"contents: write\"."
    log "$text"
    if [ -n "${GITHUB_ACTIONS:-}" ]; then printf '::notice::%s\n' "$text"; fi
    exit 0
  fi
  die "Release $release is live, but it got no version. Run the failed job again."
}

# All versions, the highest first.
versions() {
  local page answer
  for page in $(seq 1 50); do
    answer="$(api "$api/tags?per_page=100&page=$page" --jq '.[].name')" || return $?
    [ -n "$answer" ] || break
    printf '%s\n' "$answer"
  done | { grep -E '^v(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})$' || true; } | sort --version-sort --reverse
}

next_version() {
  local latest="$1" x y z
  IFS=. read -r x y z <<< "${latest#v}"
  if [ -z "$latest" ] || [ "$major" -gt "$x" ]; then
    printf 'v%s.0.0' "$major"
  elif [ -n "$changes" ]; then
    printf 'v%s.%s.0' "$x" "$((y + 1))"
  else
    printf 'v%s.%s.%s' "$x" "$y" "$((z + 1))"
  fi
}

tag=""
previous=""
# Another deploy may take the same version in the meantime.
for _ in 1 2 3; do
  status=0
  list="$(versions)" || status=$?
  [ "$status" = 0 ] || give_up "$status"
  latest="$(head -n 1 <<< "$list")"
  if [ -n "$latest" ]; then
    # How the commit relates to the highest version.
    relation="$(api "$api/compare/$latest...$commit?per_page=1" --jq .status)" || give_up $?
    if [ "$relation" = behind ]; then
      log "The commit is part of $latest already."
      exit 0
    elif [ "$relation" = identical ]; then
      tag="$latest"
      previous="$(sed -n 2p <<< "$list")"
      break
    fi
  fi
  candidate="$(next_version "$latest")"
  status=0
  api "$api/git/refs" -f ref="refs/tags/$candidate" -f sha="$commit" >/dev/null || status=$?
  if [ "$status" = 0 ]; then
    tag="$candidate"
    previous="$latest"
    break
  fi
  # 422: somebody has just made this tag. Look again.
  [ "$status" = 45 ] || give_up "$status"
  sleep "${RETRY_SECONDS:-5}"
done
[ -n "$tag" ] || give_up 1
# For runner-version.sh, which tells the site.
output version "$tag"

status=0
page="$(api "$api/releases/tags/$tag" --jq .html_url)" || status=$?
if [ "$status" = 0 ]; then
  log "$tag has its release already: $page"
  exit 0
fi
[ "$status" = 44 ] || give_up "$status"

case "$changes" in
  updates) what="This deploy ran database updates." ;;
  configuration) what="This deploy changed configuration, which Drupal keeps in the database." ;;
  updates+configuration) what="This deploy ran database updates and changed configuration, which Drupal keeps in the database." ;;
  unknown) what="It is not known whether this deploy changed the database, so expect that it did." ;;
  *) what="" ;;
esac
if [ -n "$what" ]; then
  revert="**Reverting involves the database.** $what The operation \`rollback-with-database\` restores the snapshot from right before the deploy; what was written to the database since then is lost."
else
  revert="**Easy to revert:** code only. The deploy ran no database updates and changed no configuration, so the operation \`rollback\` is enough."
fi

notes="$(api "$api/releases/generate-notes" -f tag_name="$tag" ${previous:+-f previous_tag_name="$previous"} --jq .body)" || give_up $?
page="$(jq -n --arg tag "$tag" --arg body "Live on $url as release \`$release\`.

$revert

$notes" '{tag_name: $tag, name: $tag, body: $body[:120000], make_latest: "true"}' \
  | api "$api/releases" --input - --jq .html_url)" || give_up $?
log "Tagged as $tag: $page"
summary "### Version [$tag]($page)"
summary ""
summary "$revert"
