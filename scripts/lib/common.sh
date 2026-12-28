#!/usr/bin/env bash
# Shared helpers for the scripts that run on the build machine (for example a
# GitHub Actions runner). Source this file; do not run it.
#
# Nothing here prints a secret, puts one into a command line, or keeps one on
# disk after the script ends.

set -euo pipefail

WORK_DIR=""
SSH_OPTIONS=()
SSH_TARGET=""

log()  { printf '%s\n' "$*"; }
step() { printf '\n==> %s\n' "$*"; }
warn() { printf 'Warning: %s\n' "$*" >&2; if [ -n "${GITHUB_ACTIONS:-}" ]; then printf '::warning::%s\n' "$*" >&2; fi; }
# Everything goes to standard error: a caller that captures the output must never get a message as data.
die()  { printf 'Error: %s\n' "$*" >&2; if [ -n "${GITHUB_ACTIONS:-}" ]; then printf '::error::%s\n' "$*" >&2; fi; exit 1; }

need() {
  local tool
  for tool in "$@"; do
    command -v "$tool" >/dev/null 2>&1 || die "Required tool not found: $tool"
  done
}

require_env() {
  local name
  for name in "$@"; do
    [ -n "${!name:-}" ] || die "$name is not set. Add it to the repository secrets and pass it to the workflow."
  done
}

# A private scratch directory, removed when the script ends.
#
# Call it as a plain statement and read $WORK_DIR afterwards. Never call it
# inside $(...): a subshell could not hand the path back to the script, and
# the directory, with the keys in it, would stay behind.
ensure_work_dir() {
  if [ -z "$WORK_DIR" ]; then
    WORK_DIR="$(umask 077 && mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/active-drupal.XXXXXXXX")"
  fi
}

cleanup_work_dir() {
  if [ -n "$WORK_DIR" ] && [ -d "$WORK_DIR" ]; then
    rm -rf "$WORK_DIR"
  fi
  WORK_DIR=""
}

# Scripts that need more at exit define on_exit(); the scratch directory is removed in any case.
_common_exit() {
  local code=$?
  if declare -F on_exit >/dev/null; then
    on_exit "$code" || true
  fi
  cleanup_work_dir
  exit "$code"
}
trap _common_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# True when the value may be used as a word of a remote command: no spaces,
# quotes, dollars or other characters a shell would interpret.
is_plain_word() {
  [[ "$1" =~ ^[A-Za-z0-9._/:=@+,-]+$ ]]
}

# For values that come from outside (the plan, workflow inputs): additionally
# they must not look like an option or walk up the directory tree.
assert_safe_word() {
  if ! is_plain_word "$1" || [[ "$1" == -* ]] || [[ "$1" == *..* ]]; then
    die "Refusing to use an unexpected value in a remote command: ${2:-value}"
  fi
}

assert_match() {
  # usage: assert_match VALUE REGEX WHAT
  [[ "$1" =~ $2 ]] || die "Unexpected $3."
}

# Prepares key-based SSH with strict host key checking.
ssh_setup() {
  need ssh
  require_env DEPLOY_SSH_HOST DEPLOY_SSH_USER DEPLOY_SSH_KEY DEPLOY_SSH_KNOWN_HOSTS
  local port="${DEPLOY_SSH_PORT:-22}"
  assert_match "$DEPLOY_SSH_HOST" '^[A-Za-z0-9.-]+$' "DEPLOY_SSH_HOST"
  assert_match "$DEPLOY_SSH_USER" '^[A-Za-z0-9._-]+$' "DEPLOY_SSH_USER"
  assert_match "$port" '^[0-9]{1,5}$' "DEPLOY_SSH_PORT"
  ensure_work_dir
  assert_match "$WORK_DIR" '^[A-Za-z0-9._/-]+$' "temporary directory path"
  (umask 077 && printf '%s\n' "$DEPLOY_SSH_KEY" > "$WORK_DIR/ssh_key" && printf '%s\n' "$DEPLOY_SSH_KNOWN_HOSTS" > "$WORK_DIR/known_hosts")
  SSH_TARGET="$DEPLOY_SSH_USER@$DEPLOY_SSH_HOST"
  SSH_OPTIONS=(
    -p "$port" -i "$WORK_DIR/ssh_key"
    -o IdentitiesOnly=yes -o BatchMode=yes
    -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$WORK_DIR/known_hosts" -o GlobalKnownHostsFile=/dev/null
    -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=6 -o LogLevel=ERROR
  )
}

# Runs a command on the host. The words are joined as they are, so each must be
# plain; values from outside are checked with assert_safe_word by the caller.
# Standard input is passed on: add </dev/null when the command reads none.
remote() {
  local word line=""
  for word in "$@"; do
    is_plain_word "$word" || die "Refusing to send an unexpected word to the host."
    line+="$word "
  done
  # shellcheck disable=SC2029 # The command line is built here on purpose, from checked words only.
  ssh "${SSH_OPTIONS[@]}" "$SSH_TARGET" "$line"
}

# Runs a shell script on the host. The script is the first argument, a fixed
# text from this toolkit; the remaining arguments reach it as $1, $2, ...
remote_script() {
  local script="$1" word line="bash -s --"
  shift
  for word in "$@"; do
    assert_safe_word "$word" "script argument"
    line+=" $word"
  done
  # shellcheck disable=SC2029 # As above.
  printf '%s\n' "$script" | ssh "${SSH_OPTIONS[@]}" "$SSH_TARGET" "$line"
}

# Reads one value from the plan. usage: plan_get FILE JQ_PATH
plan_get() {
  jq -r "$2 // empty" "$1"
}

# Loads and checks the plan written by "active-drupal release:plan". The plan
# is made where project code and its dependencies run, so nothing in it is
# trusted until it has the expected shape.
# shellcheck disable=SC2034 # The PLAN_* variables are read by the scripts that source this file.
plan_load() {
  local file="$1"
  need jq
  [ -f "$file" ] || die "Plan file not found: $file"
  jq -e 'type == "object"' "$file" >/dev/null 2>&1 || die "The plan is not a JSON object."

  PLAN_PROJECT="$(plan_get "$file" .project)"
  PLAN_ENV="$(plan_get "$file" .environment)"
  PLAN_TYPE="$(plan_get "$file" .type)"
  PLAN_RELEASE="$(plan_get "$file" .release)"
  PLAN_COMMIT="$(plan_get "$file" .commit)"
  PLAN_URL="$(plan_get "$file" .url)"
  PLAN_PHP="$(plan_get "$file" .php)"
  PLAN_DOMAIN="$(plan_get "$file" .domain)"
  PLAN_PRODUCTION="$(plan_get "$file" .production)"
  PLAN_ROOT="$(plan_get "$file" .paths.project_root)"
  PLAN_PROVISION="$(plan_get "$file" .database.provision)"
  PLAN_DB_PREFIX="$(plan_get "$file" .database.prefix)"
  PLAN_DB_TYPE="$(plan_get "$file" .database.type)"
  PLAN_PROTECT="$(jq -r '.protect == true' "$file")"
  PLAN_PREVIEWS_MAX="$(plan_get "$file" .previews.max)"
  PLAN_PREVIEWS_TTL="$(plan_get "$file" .previews.ttl_days)"
  PLAN_BACKUP_ENABLED="$(jq -r '.backup.enabled == true' "$file")"
  PLAN_BACKUP_MAX_AGE="$(plan_get "$file" .backup.max_age_hours)"

  assert_match "$PLAN_PROJECT" '^[a-z][a-z0-9]*(-[a-z0-9]+)*$' "project name in the plan"
  assert_match "$PLAN_ENV" '^[a-z][a-z0-9]*(-[a-z0-9]+)*$' "environment name in the plan"
  [ "${#PLAN_ENV}" -le 24 ] || die "Unexpected environment name in the plan."
  assert_match "$PLAN_TYPE" '^(production|development|preview)$' "environment type in the plan"
  assert_match "$PLAN_URL" '^https://[a-z0-9.-]+$' "address in the plan"
  assert_match "$PLAN_DOMAIN" '^[a-z0-9.-]+$' "domain in the plan"
  assert_match "$PLAN_PHP" '^[A-Za-z0-9._/-]+$' "PHP command in the plan"
  assert_match "$PLAN_ROOT" '^[A-Za-z0-9._/-]+$' "project directory in the plan"
  assert_match "$PLAN_PROVISION" '^(active24|manual)$' "database provisioning mode in the plan"
  assert_match "$PLAN_DB_PREFIX" '^[A-Za-z0-9_]{1,40}$' "database prefix in the plan"
  assert_match "$PLAN_DB_TYPE" '^[a-z0-9]+$' "database type in the plan"
  [ -z "$PLAN_PRODUCTION" ] || assert_match "$PLAN_PRODUCTION" '^[a-z][a-z0-9]*(-[a-z0-9]+)*$' "production environment in the plan"
  assert_match "${PLAN_PREVIEWS_MAX:-0}" '^[0-9]+$' "preview limit in the plan"
  assert_match "${PLAN_PREVIEWS_TTL:-0}" '^[0-9]+$' "preview lifetime in the plan"
  assert_match "${PLAN_BACKUP_MAX_AGE:-36}" '^[0-9]+$' "backup age in the plan"
  assert_safe_word "$PLAN_ROOT" "project directory"
  assert_safe_word "$PLAN_PHP" "PHP command"
  [[ "$PLAN_ROOT" == *"/$PLAN_PROJECT" ]] || die "Unexpected project directory in the plan."

  if [ -n "$PLAN_RELEASE" ]; then
    assert_match "$PLAN_RELEASE" '^[0-9]{8}-[0-9]{6}-[0-9a-f]{7,40}$' "release id in the plan"
    assert_match "$PLAN_COMMIT" '^[0-9a-f]{7,40}$' "commit in the plan"
  fi

  PLAN_ENV_DIR="$PLAN_ROOT/envs/$PLAN_ENV"
  PLAN_RELEASE_DIR="$PLAN_ENV_DIR/releases/$PLAN_RELEASE"
  PLAN_WRAPPER="$PLAN_ROOT/bin/active-drupal"
}

# The command line tool of the live release, on the host.
remote_cli() {
  remote "$PLAN_WRAPPER" "$@"
}

# Appends to the job summary when run by GitHub Actions.
summary() {
  if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    printf '%s\n' "$*" >> "$GITHUB_STEP_SUMMARY"
  fi
}

output() {
  # usage: output NAME VALUE
  if [ -n "${GITHUB_OUTPUT:-}" ]; then
    printf '%s=%s\n' "$1" "$2" >> "$GITHUB_OUTPUT"
  fi
}

# Hands on what is live, for runner-record.sh: a filter over the environments
# in the answer of "status --json", and whether the result lists all of them.
# usage: output_live STATUS_JSON COMPLETE [JQ_FILTER] [JQ_OPTIONS...]
output_live() {
  local status="$1" complete="$2" filter="${3:-.}"
  shift 2
  [ "$#" = 0 ] || shift
  output live "$(printf '%s' "$status" | jq -c "$@" --argjson complete "$complete" \
    "{complete: \$complete, environments: [.environments[] | select(.type != \"scratch\") | $filter | {name, type, url, release}]}")"
}
