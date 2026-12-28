#!/usr/bin/env bash
# Runs one maintenance operation on the host.
#
#   runner-operation.sh OPERATION PLAN_FILE [ARGUMENT]
#
# Operations:
#   status                    every environment: release, last deploy, last backup, disk use
#   databases                 the project's databases and who uses them
#   backup                    back up the database and files of the environment
#   backups                   list the backups of the environment
#   restore [BACKUP]          restore a backup ("latest" when omitted)          needs CONFIRM
#   sanitize                  make a fresh sanitized copy of production
#   sync [files]              load the sanitized copy into the environment      needs CONFIRM
#   rollback [RELEASE]        switch back to the previous (or the named) release
#   rollback-with-database    as rollback, and restore the pre-deploy snapshot  needs CONFIRM
#   cron                      run Drupal cron in the environment
#   maintenance-on / maintenance-off   close or reopen the environment
#
# Operations that replace data run only when the environment variable CONFIRM
# holds the name of the environment.
#
# Environment: DEPLOY_SSH_HOST, DEPLOY_SSH_USER, DEPLOY_SSH_KEY, DEPLOY_SSH_KNOWN_HOSTS, DEPLOY_SSH_PORT.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

operation="${1:-}"
plan_file="${2:-}"
argument="${3:-}"
if [ -z "$operation" ] || [ -z "$plan_file" ]; then
  die "Usage: runner-operation.sh OPERATION PLAN_FILE [ARGUMENT]"
fi
need jq ssh
plan_load "$plan_file"

confirmed() {
  [ "${CONFIRM:-}" = "$PLAN_ENV" ] || die "\"$operation\" replaces data of \"$PLAN_ENV\". To go ahead, type the name of the environment into the confirmation field."
}

case "$operation" in
  status)        command=(status) ;;
  databases)     command=(database:list) ;;
  backup)        command=(backup "$PLAN_ENV" --label=manual) ;;
  backups)       command=(backup:list "$PLAN_ENV") ;;
  restore)
    confirmed
    argument="${argument:-latest}"
    assert_match "$argument" '^(latest|[0-9]{8}-[0-9]{6}-[a-z][a-z0-9-]{0,23})$' "backup id"
    command=(restore "$PLAN_ENV" "--backup=$argument" --yes)
    ;;
  sanitize)      command=(sanitize) ;;
  sync)
    confirmed
    case "$argument" in
      "")    command=(sync "$PLAN_ENV" --yes) ;;
      files) command=(sync "$PLAN_ENV" --yes --files) ;;
      *)     die "The only argument \"sync\" takes is: files" ;;
    esac
    ;;
  rollback | rollback-with-database)
    command=(rollback "$PLAN_ENV")
    if [ -n "$argument" ]; then
      assert_match "$argument" '^[0-9]{8}-[0-9]{6}-[0-9a-f]{7,40}$' "release id"
      command+=("--to=$argument")
    fi
    if [ "$operation" = rollback-with-database ]; then
      confirmed
      command+=(--with-db)
    fi
    ;;
  cron)            command=(cron "$PLAN_ENV") ;;
  maintenance-on)  command=(maintenance "$PLAN_ENV" --on) ;;
  maintenance-off) command=(maintenance "$PLAN_ENV" --off) ;;
  *) die "Unknown operation \"$operation\". See the top of this script for the list." ;;
esac

ssh_setup
remote test -x "$PLAN_WRAPPER" </dev/null || die "Nothing is deployed on the host yet."
step "Running \"$operation\" for \"$PLAN_ENV\""
remote_cli "${command[@]}" </dev/null
summary "Operation \`$operation\` finished for \`$PLAN_ENV\`."
branch="$(jq -r '.branch // empty' "$plan_file")"
if [ -n "$branch" ] && [[ "$operation" = rollback* ]]; then
  # Git is the record of what is live, and the next deploy goes by it.
  warn "\"$PLAN_ENV\" does not serve what is on \"$branch\" any more. Revert there what you rolled back: the next deploy brings it back otherwise."
fi

case "$operation" in
  rollback | rollback-with-database)
    # The rollback is done; that the overview could not be told must not make it look failed.
    if status="$(remote_cli status --json </dev/null)"; then
      # shellcheck disable=SC2016 # $name is a variable of jq.
      output_live "$status" false 'select(.name == $name)' --arg name "$PLAN_ENV" || warn "The host answered in an unexpected form."
    else
      warn "Could not ask the host which release is live."
    fi
    ;;
esac
