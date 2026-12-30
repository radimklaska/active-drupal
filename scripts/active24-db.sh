#!/usr/bin/env bash
# Creates, lists and removes databases of an Active24 hosting through the
# provider's REST API.
#
#   active24-db.sh list
#   active24-db.sh exists NAME            exit code 0 when it exists, 3 when not
#   active24-db.sh credentials NAME       prints new {"name","user","password"} as JSON; asks the provider nothing
#   active24-db.sh create NAME [NOTE]     creates the database with the credentials given as that JSON on standard input
#   active24-db.sh delete NAME
#
# What to know about this provider:
#   - A password can be set only when the database is created. The API accepts
#     a later change and answers "success", but the old password stays. So the
#     credentials are generated first ("credentials"), stored where they are
#     needed, and only then used to create the database ("create").
#   - The name of a deleted database stays reserved: a database with the same
#     name cannot be created again. Delete only what is no longer needed under
#     that name.
#   - The name of a database user may be 15 characters long.
#   - Failed changes are answered with HTTP 200 and an error in the body.
#   - A new database accepts logins some twenty seconds after it was created.
#
# Environment:
#   ACTIVE24_API_KEY, ACTIVE24_API_SECRET   API access of the account (not needed for "credentials")
#   ACTIVE24_DOMAIN                          domain the hosting serves (required for "create")
#   ACTIVE24_HOSTING_ID                      which hosting; without it the one that serves ACTIVE24_DOMAIN,
#                                            or the only one of the account
#   ACTIVE24_DB_TYPE                         default mariadb114
#   ACTIVE24_API_BASE                        default https://rest.active24.cz
#
# "credentials" prints a password. Send its output straight to where it is
# needed; do not log it.

set -euo pipefail

# shellcheck source-path=SCRIPTDIR
# shellcheck source=lib/common.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib/common.sh"

API_BASE="${ACTIVE24_API_BASE:-https://rest.active24.cz}"
HOSTING_ID="${ACTIVE24_HOSTING_ID:-}"
API_STATUS=""
API_BODY=""
DATABASE_ID=""

# Functions below report through these variables and are called as plain
# statements, so that an error stops the script wherever it happens.

# usage: api METHOD PATH [BODY_FILE]; sets API_STATUS and API_BODY.
api() {
  local method="$1" path="$2" body_file="${3:-}" timestamp signature
  ensure_work_dir
  timestamp="$(date -u +%s)"
  # Signature: HMAC-SHA1 of "METHOD path timestamp". The secret reaches the helper through the environment.
  signature="$(A24_MESSAGE="$method $path $timestamp" python3 -c '
import hashlib, hmac, os
print(hmac.new(os.environ["ACTIVE24_API_SECRET"].encode(), os.environ["A24_MESSAGE"].encode(), hashlib.sha1).hexdigest())')"
  # The credentials go to curl in a private file, not on its command line.
  {
    printf 'user = "%s:%s"\n' "$ACTIVE24_API_KEY" "$signature"
    printf 'header = "Date: %s"\n' "$(date -u -d "@$timestamp" +%Y%m%dT%H%M%SZ)"
    printf 'header = "Accept: application/json"\n'
    if [ -n "$body_file" ]; then
      printf 'header = "Content-Type: application/json"\n'
      printf 'data = "@%s"\n' "$body_file"
    fi
  } > "$WORK_DIR/curl.conf"
  API_STATUS="$(curl --silent --show-error --max-time 60 --proto '=https' --request "$method" \
    --config "$WORK_DIR/curl.conf" --output "$WORK_DIR/response" --write-out '%{http_code}' "$API_BASE$path")" || API_STATUS="000"
  API_BODY="$(cat "$WORK_DIR/response" 2>/dev/null || true)"
  rm -f "$WORK_DIR/curl.conf" "$WORK_DIR/response"
}

# Stops with the provider's message, which is free of secrets, but never with the request.
api_fail() {
  local what="$1" message
  message="$(printf '%s' "$API_BODY" | jq -r '
    [(.message // empty), (.error // empty), (.detail // empty),
     (if (.errors | type) == "object" then (.errors | to_entries[] | "\(.key): \(.value | if type == "array" then join(", ") else tostring end)") else empty end)]
    | map(tostring) | join("; ")' 2>/dev/null | head -c 300 || true)"
  die "$what failed (HTTP $API_STATUS)${message:+: $message}"
}

# The provider answers some failed changes with HTTP 200 and says so in the body.
api_succeeded() {
  [ "$API_STATUS" = 200 ] || [ "$API_STATUS" = 201 ] || [ "$API_STATUS" = 204 ] || return 1
  [ "$(printf '%s' "$API_BODY" | jq -r 'if type == "object" and has("status") then .status else "success" end' 2>/dev/null)" = success ]
}

# Lists come either as an array or wrapped as {"items": [...]}.
items() {
  printf '%s' "$API_BODY" | jq -c 'if type == "array" then . elif type == "object" and (.items | type) == "array" then .items else error("unexpected answer") end' 2>/dev/null \
    || die "The provider answered in an unexpected form."
}

# Sets HOSTING_ID.
resolve_hosting() {
  local list count id
  local -a ids matches=()
  if [ -z "$HOSTING_ID" ]; then
    api GET /v1/user/self/hosting
    [ "$API_STATUS" = 200 ] || api_fail "Listing the hostings of the account"
    list="$(items)" || exit 1
    count="$(printf '%s' "$list" | jq 'length')"
    if [ "$count" = 1 ]; then
      HOSTING_ID="$(printf '%s' "$list" | jq -r '.[0].id')"
    else
      # Several hostings: the right one is the one that serves the domain.
      [ -n "${ACTIVE24_DOMAIN:-}" ] || die "The account has $count hostings: set ACTIVE24_HOSTING_ID to the one to use."
      mapfile -t ids < <(printf '%s' "$list" | jq -r '.[].id')
      for id in "${ids[@]}"; do
        assert_match "$id" '^[0-9]+$' "hosting id"
        api GET "/v1/user/self/hosting/$id/vhost"
        [ "$API_STATUS" = 200 ] || api_fail "Listing the domains of hosting $id"
        list="$(items)" || exit 1
        if printf '%s' "$list" | jq -e --arg domain "$ACTIVE24_DOMAIN" 'any(.[]; .domain == $domain)' >/dev/null; then
          matches+=("$id")
        fi
      done
      [ "${#matches[@]}" = 1 ] \
        || die "The account has $count hostings and ${#matches[@]} of them serve $ACTIVE24_DOMAIN. Assign the domain to one, or set ACTIVE24_HOSTING_ID to the one to use."
      HOSTING_ID="${matches[0]}"
    fi
  fi
  assert_match "$HOSTING_ID" '^[0-9]+$' "hosting id"
}

# Sets DATABASE_ID to the id of the live (not deleted) database with the given name, or to nothing.
find_database() {
  local list
  api GET "/v1/user/self/hosting/$HOSTING_ID/db"
  [ "$API_STATUS" = 200 ] || api_fail "Listing databases"
  list="$(items)" || exit 1
  DATABASE_ID="$(printf '%s' "$list" | jq -r --arg name "$1" '[.[] | select(.dbName == $name and (.deleted | not))][0].id // empty')"
  [ -z "$DATABASE_ID" ] || assert_match "$DATABASE_ID" '^[0-9]+$' "database id"
}

# 40 random characters from a 62-letter alphabet. The database server is reachable from the internet.
new_password() {
  python3 -c 'import secrets, string; print("".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(40)), end="")'
}

# The provider allows 15 characters for the name of a database user, fewer than a readable
# database name needs, and user names share one server with every other customer. So the
# user is named after a fingerprint of the database name: "ad" and 13 hexadecimal digits.
user_for() {
  printf 'ad%s' "$(printf '%s' "$1" | sha256sum | cut -c1-13)"
}

command="${1:-}"
name="${2:-}"
need curl jq python3
case "$command" in
  list) ;;
  exists | credentials | create | delete) assert_match "$name" '^[A-Za-z0-9_]{1,64}$' "database name" ;;
  *) die "Usage: active24-db.sh list | exists NAME | create NAME [NOTE] | delete NAME" ;;
esac
if [ "$command" = credentials ]; then
  user="$(user_for "$name")"
  assert_match "$user" '^ad[0-9a-f]{13}$' "database user name"
  # Its own statement, so that a failure stops the script before anything is printed.
  password="$(new_password)"
  assert_match "$password" '^[A-Za-z0-9]{40}$' "generated password"
  DB_NAME="$name" DB_USER="$user" DB_PASSWORD="$password" jq -cn '{name: env.DB_NAME, user: env.DB_USER, password: env.DB_PASSWORD}'
  exit 0
fi

require_env ACTIVE24_API_KEY ACTIVE24_API_SECRET
assert_match "$ACTIVE24_API_KEY" '^[A-Za-z0-9_-]+$' "ACTIVE24_API_KEY"
resolve_hosting

case "$command" in
  list)
    api GET "/v1/user/self/hosting/$HOSTING_ID/db"
    [ "$API_STATUS" = 200 ] || api_fail "Listing databases"
    list="$(items)" || exit 1
    printf '%s' "$list" | jq -r '.[] | select(.deleted | not) | [.dbName, .dbType, (.note // "")] | @tsv'
    ;;

  exists)
    find_database "$name"
    [ -n "$DATABASE_ID" ] || exit 3
    ;;

  create)
    require_env ACTIVE24_DOMAIN
    assert_match "$ACTIVE24_DOMAIN" '^[a-z0-9.-]+$' "ACTIVE24_DOMAIN"
    # The credentials come from "credentials", after they were stored where the site will read them.
    credentials="$(cat)"
    printf '%s' "$credentials" | jq -e --arg name "$name" \
      'type == "object" and .name == $name and (.user | type) == "string" and (.password | type) == "string" and (.password | test("^[A-Za-z0-9]{40}$"))' >/dev/null 2>&1 \
      || die "Give the credentials of $name as JSON on standard input: the output of \"active24-db.sh credentials $name\"."
    user="$(printf '%s' "$credentials" | jq -r '.user')"
    assert_match "$user" '^[A-Za-z0-9_]{1,15}$' "database user name"
    find_database "$name"
    [ -z "$DATABASE_ID" ] || die "Database $name already exists."
    ensure_work_dir
    printf '%s' "$credentials" | DB_NOTE="${3:-Managed by active-drupal}" DB_TYPE="${ACTIVE24_DB_TYPE:-mariadb114}" \
      jq '{domain: env.ACTIVE24_DOMAIN, dbName: .name, dbUser: .user, dbPassword: .password,
           dbType: env.DB_TYPE, defaultCollation: "utf8mb4_general_ci", note: env.DB_NOTE}' > "$WORK_DIR/body.json"
    unset credentials
    api POST "/v1/user/self/hosting/$HOSTING_ID/db" "$WORK_DIR/body.json"
    rm -f "$WORK_DIR/body.json"
    api_succeeded || api_fail "Creating database $name"
    # Believe the list, not the answer: the database must be there now.
    find_database "$name"
    [ -n "$DATABASE_ID" ] || die "The provider accepted the request, but database $name does not exist."
    log "Database $name created." >&2
    ;;

  delete)
    find_database "$name"
    if [ -z "$DATABASE_ID" ]; then
      log "Database $name does not exist; nothing to delete." >&2
      exit 0
    fi
    api DELETE "/v1/user/self/hosting/$HOSTING_ID/db/$DATABASE_ID"
    api_succeeded || api_fail "Deleting database $name"
    log "Database $name deleted." >&2
    ;;
esac
