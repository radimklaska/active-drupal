#!/usr/bin/env bash
# Creates, lists and removes databases of an Active24 hosting through the
# provider's REST API.
#
#   active24-db.sh list
#   active24-db.sh exists NAME            exit code 0 when it exists, 3 when not
#   active24-db.sh create NAME [NOTE]     prints {"name","user","password"} as JSON
#   active24-db.sh delete NAME
#
# Note: the provider keeps the name of a deleted database reserved. A database
# with the same name cannot be created again, so delete only what is no longer
# needed under that name.
#
# Environment:
#   ACTIVE24_API_KEY, ACTIVE24_API_SECRET   API access of the account (required)
#   ACTIVE24_DOMAIN                          domain the hosting serves (required for "create")
#   ACTIVE24_HOSTING_ID                      which hosting; found automatically when the account has one
#   ACTIVE24_DB_TYPE                         default mariadb114
#   ACTIVE24_API_BASE                        default https://rest.active24.cz
#
# The password of a new database is generated here and printed once, as part
# of the JSON on standard output. Send that output straight to where it is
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
  local list count
  if [ -z "$HOSTING_ID" ]; then
    api GET /v1/user/self/hosting
    [ "$API_STATUS" = 200 ] || api_fail "Listing the hostings of the account"
    list="$(items)" || exit 1
    count="$(printf '%s' "$list" | jq 'length')"
    [ "$count" = 1 ] || die "The account has $count hostings: set ACTIVE24_HOSTING_ID to the one to use."
    HOSTING_ID="$(printf '%s' "$list" | jq -r '.[0].id')"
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
  DATABASE_USER="$(printf '%s' "$list" | jq -r --arg name "$1" '[.[] | select(.dbName == $name and (.deleted | not))][0].dbUser // empty')"
  [ -z "$DATABASE_ID" ] || assert_match "$DATABASE_ID" '^[0-9]+$' "database id"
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
require_env ACTIVE24_API_KEY ACTIVE24_API_SECRET
assert_match "$ACTIVE24_API_KEY" '^[A-Za-z0-9_-]+$' "ACTIVE24_API_KEY"
case "$command" in
  list) ;;
  exists | create | delete) assert_match "$name" '^[A-Za-z0-9_]{1,64}$' "database name" ;;
  *) die "Usage: active24-db.sh list | exists NAME | create NAME [NOTE] | delete NAME" ;;
esac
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
    find_database "$name"
    [ -z "$DATABASE_ID" ] || die "Database $name already exists."
    ensure_work_dir
    # 40 random characters from a 62-letter alphabet. The database server is reachable from the internet.
    password="$(python3 -c 'import secrets, string; print("".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(40)))')"
    [ "${#password}" = 40 ] || die "Could not generate a password."
    user="$(user_for "$name")"
    assert_match "$user" '^ad[0-9a-f]{13}$' "database user name"
    DB_NAME="$name" DB_USER="$user" DB_PASSWORD="$password" DB_NOTE="${3:-Managed by active-drupal}" DB_TYPE="${ACTIVE24_DB_TYPE:-mariadb114}" \
      jq -n '{domain: env.ACTIVE24_DOMAIN, dbName: env.DB_NAME, dbUser: env.DB_USER, dbPassword: env.DB_PASSWORD,
              dbType: env.DB_TYPE, defaultCollation: "utf8mb4_general_ci", note: env.DB_NOTE}' > "$WORK_DIR/body.json"
    api POST "/v1/user/self/hosting/$HOSTING_ID/db" "$WORK_DIR/body.json"
    rm -f "$WORK_DIR/body.json"
    api_succeeded || api_fail "Creating database $name"
    # Believe the list, not the answer: the database must be there now.
    find_database "$name"
    [ -n "$DATABASE_ID" ] || die "The provider accepted the request, but database $name does not exist."
    # The user name is taken from the provider's record, in case it changed what was asked for.
    assert_match "$DATABASE_USER" '^[A-Za-z0-9_]{1,64}$' "database user name from the provider"
    DB_NAME="$name" DB_USER="$DATABASE_USER" DB_PASSWORD="$password" jq -cn '{name: env.DB_NAME, user: env.DB_USER, password: env.DB_PASSWORD}'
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
