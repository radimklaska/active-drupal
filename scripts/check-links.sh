#!/usr/bin/env bash
#
# Checks the links of the README and the wiki pages with lychee (https://lychee.cli.rs/).
# Arguments are passed on to it: "scripts/check-links.sh --offline" checks only the links
# between the pages.
#
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
pages="$(mktemp -d)"
trap 'rm -rf "$pages"' EXIT

# The wiki turns [[Getting started]] into a link to the page Getting-started, and shows its
# front page for a page that does not exist. So the links are checked against the files.
for page in wiki/*.md; do
  perl -pe 's{\[\[([^\]|]+)(?:\|([^\]]+))?\]\]}{ my ($text, $to) = ($1, $2 // $1); $to =~ s/ /-/g; $to =~ s/(#.*)?$/.md$1/r =~ s/^/[$text](/r . ")" }ge' \
    "$page" > "$pages/$(basename "$page")"
done

lychee --no-progress --include-fragments --max-retries 3 --timeout 30 \
  --remap "https://github.com/radimklaska/active-drupal/wiki/([^#]+) file://$pages/\$1.md" \
  "$@" README.md "$pages"/*.md
