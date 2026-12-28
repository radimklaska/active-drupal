#!/usr/bin/env bash
# Takes pictures of the pages in "visual.paths", or compares the pages with
# pictures taken earlier.
#
#   runner-visual.sh prepare                      install Playwright and its browser
#   runner-visual.sh take PLAN_FILE PICTURES      store pictures in the directory PICTURES
#   runner-visual.sh compare PLAN_FILE PICTURES   compare with the pictures in PICTURES
#
# PLAN_FILE is the output of "active-drupal release:plan".
#
# A difference is not an error of this script. "compare" sets the output
# "result": same, different, or nothing (when there was nothing to compare
# with), and the directory of the report as "report". The workflow decides what
# follows from that.
#
# Environment:
#   VISUAL_OUTPUT   directory for the report (required for take and compare)
#   VISUAL_URL      address of the site, when it is not the one in the plan
#   PREVIEW_AUTH    optional "user:password" of environments that are not production

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

mode="${1:-}"
need jq node npm
cd "$HERE/../visual"

if [ "$mode" = prepare ]; then
  npm ci --ignore-scripts --no-audit --no-fund
  npx playwright install --with-deps --only-shell chromium
  exit 0
fi

if [ -z "${2:-}" ] || [ -z "${3:-}" ]; then
  die "Usage: runner-visual.sh prepare | take PLAN_FILE PICTURES | compare PLAN_FILE PICTURES"
fi
require_env VISUAL_OUTPUT
plan_load "$2"
export VISUAL_PLAN="$2" VISUAL_PICTURES="$3" VISUAL_OUTPUT
case "$mode" in
  take)
    options=(--update-snapshots=all)
    step "Taking pictures of ${VISUAL_URL:-$PLAN_URL}"
    rm -rf -- "$VISUAL_PICTURES"
    mkdir -p "$VISUAL_PICTURES"
    ;;
  compare)
    options=(--update-snapshots=none)
    step "Comparing ${VISUAL_URL:-$PLAN_URL} with the earlier pictures"
    ;;
  *) die "Unknown mode \"$mode\"." ;;
esac
rm -rf -- "$VISUAL_OUTPUT"
mkdir -p "$VISUAL_OUTPUT"

status=0
npx playwright test "${options[@]}" || status=$?
results="$VISUAL_OUTPUT/result.json"
# Without results, or with an error outside of a test, Playwright itself did not work.
if ! jq -e '(.stats | type) == "object" and (.errors | length) == 0' "$results" >/dev/null 2>&1; then
  die "The pictures could not be taken."
fi
same="$(jq '.stats.expected + .stats.flaky' "$results")"
different="$(jq '.stats.unexpected' "$results")"
skipped="$(jq '.stats.skipped' "$results")"

if [ "$mode" = take ]; then
  [ "$status" = 0 ] || die "The pictures could not be taken."
  log "$same pictures taken, $skipped left out because the page did not answer with 200 or was not complete."
  output pictures "$same"
  exit 0
fi

result=same
if [ "$different" -gt 0 ]; then
  result=different
elif [ "$same" -eq 0 ]; then
  result=nothing
fi
output result "$result"
output report "$VISUAL_OUTPUT/report"
summary "### Visual comparison of \`${VISUAL_LABEL:-$PLAN_ENV}\`"
summary ""
summary "$same pages look the same, $different look different, $skipped had no earlier picture. Each page counts twice: desktop and phone."
if [ "$result" = different ]; then
  summary ""
  jq -r '.. | objects | select(has("specs")) | .specs[] | .title as $title | .tests[] | select(.status == "unexpected") | "- `\($title | rtrimstr(" looks the same") | gsub("[`\\n]"; ""))` (\(.projectName))"' "$results" \
    | while IFS= read -r line; do summary "$line"; done
  warn "$different pages look different. The pictures are in the report attached to this run."
elif [ "$result" = nothing ]; then
  warn "No page could be compared: there are no earlier pictures."
fi
