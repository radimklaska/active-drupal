#!/usr/bin/env bash
# Brings what is live into the development branch, so that the next release
# does not take a hotfix or an update back.
#
#   runner-merge-back.sh LIVE_BRANCH DEVELOPMENT_BRANCH
#
# Runs in a full clone that may push to "origin". When the two branches cannot
# be merged without a decision, it opens a pull request instead. That comes from
# a branch of its own: resolving conflicts in a pull request adds commits to the
# branch it comes from, and what is added to the live branch goes live.
#
# Environment: GH_TOKEN for the pull request.
# Output "commit": the new commit to deploy; empty when no file changed.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

BRANCH_FOR_CONFLICTS='active-drupal/live-into-development'

live="${1:-}"
development="${2:-}"
if [ -z "$live" ] || [ -z "$development" ]; then die "Usage: runner-merge-back.sh LIVE_BRANCH DEVELOPMENT_BRANCH"; fi
need git
assert_match "$live" '^[A-Za-z0-9][A-Za-z0-9._/-]*$' "live branch"
assert_match "$development" '^[A-Za-z0-9][A-Za-z0-9._/-]*$' "development branch"

fetch() {
  git fetch --quiet --no-tags origin "+refs/heads/$live:refs/remotes/origin/$live" "+refs/heads/$development:refs/remotes/origin/$development" \
    || die "The branches \"$live\" and \"$development\" could not be fetched. active-drupal.yml names both, so both have to exist."
}

git config user.name 'github-actions[bot]'
git config user.email '41898282+github-actions[bot]@users.noreply.github.com'

# Somebody may push to the development branch in the meantime.
for _ in 1 2 3; do
  fetch
  before="$(git rev-parse "origin/$development")"
  if git merge-base --is-ancestor "origin/$live" "origin/$development"; then
    log "\"$development\" has everything that is on \"$live\"."
    exit 0
  fi
  git checkout --quiet --detach "$before"
  # Moves the branch forward without a commit when it has nothing of its own, as after a release.
  if ! git merge --quiet --no-edit --message "Merge $live into $development" "origin/$live"; then
    git merge --abort
    break
  fi
  commit="$(git rev-parse HEAD)"
  if git push --quiet origin "$commit:refs/heads/$development"; then
    log "Merged \"$live\" into \"$development\"."
    summary "Merged \`$live\` into \`$development\`."
    if [ -n "${GITHUB_OUTPUT:-}" ] && ! git diff --quiet "$before" "$commit"; then
      printf 'commit=%s\n' "$commit" >> "$GITHUB_OUTPUT"
    fi
    exit 0
  fi
done

need gh
message="\"$live\" could not be merged into \"$development\" automatically."
number="$(gh pr list --head "$BRANCH_FOR_CONFLICTS" --base "$development" --state open --json number --jq '.[0].number // empty')"
if [ -z "$number" ]; then
  git push --quiet --force origin "origin/$live:refs/heads/$BRANCH_FOR_CONFLICTS"
  gh pr create --head "$BRANCH_FOR_CONFLICTS" --base "$development" --title "Merge $live into $development" --body \
"\`$live\` has changes that \`$development\` lacks, such as a hotfix or an automatic update, and they could not be merged automatically. Solve the conflicts here and merge this with a merge commit, before \`$development\` is merged into \`$live\` again.

For \`composer.lock\`: take the version of \`$development\`, then run the same \`composer update\` for the packages in question."
  message+=" A pull request is open for it."
else
  message+=" Pull request $number is open for it."
fi
if [ -n "${GITHUB_ACTIONS:-}" ]; then printf '::warning::%s\n' "$message"; fi
log "$message"
summary "$message"
