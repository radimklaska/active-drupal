#!/usr/bin/env bash
# Creates, lists and removes databases of an Active24 hosting through the
# provider's REST API.
#
#   active24-db.sh list
#   active24-db.sh exists NAME            exit code 0 when it exists, 3 when not
#   active24-db.sh create NAME [NOTE]     prints {"name","user","password","host?"} as JSON
#   active24-db.sh delete NAME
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
trap cleanup_work_dir EXIT

API_BASE="${ACTIVE24_API_BASE:-https://rest.active24.cz}"
HOSTING_ID="${ACTIVE24_HOSTING_ID:-}"
API_STATUS=""
API_BODY=""

# usage: api METHOD PATH [BODY_FILE]; sets API_STATUS and API_BODY.
api() {
  local method="$1" path="$2" body_file="${3:-}" dir timestamp signature
  dir="$(work_dir)"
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
  } > "$dir/curl.conf"
  API_STATUS="$(curl --silent --show-error --max-time 60 --proto '=https' --request "$method" \
    --config "$dir/curl.conf" --output "$dir/response" --write-out '%{http_code}' "$API_BASE$path")" || API_STATUS="000"
  API_BODY="$(cat "$dir/response" 2>/dev/null || true)"
  rm -f "$dir/curl.conf" "$dir/response"
}

# Stops with the provider's message, which is free of secrets, but never with the request.
api_fail() {
  local what="$1" message
  message="$(printf '%s' "$API_BODY" | jq -r '(.message // .error // .detail // empty) | tostring' 2>/dev/null | head -c 300 || true)"
  die "$what failed (HTTP $API_STATUS)${message:+: $message}"
}

hosting_id() {
  if [ -z "$HOSTING_ID" ]; then
    api GET /v1/user/self/hosting
    [ "$API_STATUS" = 200 ] || api_fail "Listing the hostings of the account"
    local count
    count="$(printf '%s' "$API_BODY" | jq 'length')"
    [ "$count" = 1 ] || die "The account has $count hostings: set ACTIVE24_HOSTING_ID to the one to use."
    HOSTING_ID="$(printf '%s' "$API_BODY" | jq -r '.[0].id')"
  fi
  assert_match "$HOSTING_ID" '^[0-9]+$' "hosting id"
  printf '%s' "$HOSTING_ID"
}

# Prints the id of the live (not deleted) database with the given name, or nothing.
database_id() {
  local name="$1" id
  id="$(hosting_id)"
  api GET "/v1/user/self/hosting/$id/db"
  [ "$API_STATUS" = 200 ] || api_fail "Listing databases"
  printf '%s' "$API_BODY" | jq -r --arg name "$name" '[.[] | select(.dbName == $name and (.deleted | not))][0].id // empty'
}

command="${1:-}"
name="${2:-}"
need curl jq python3
require_env ACTIVE24_API_KEY ACTIVE24_API_SECRET
[[ "$ACTIVE24_API_KEY" =~ ^[A-Za-z0-9_-]+$ ]] || die "ACTIVE24_API_KEY has an unexpected form."
if [ "$command" != list ]; then
  assert_match "$name" '^[A-Za-z0-9_]{1,64}$' "database name"
fi

case "$command" in
  list)
    id="$(hosting_id)"
    api GET "/v1/user/self/hosting/$id/db"
    [ "$API_STATUS" = 200 ] || api_fail "Listing databases"
    printf '%s' "$API_BODY" | jq -r '.[] | select(.deleted | not) | [.dbName, .dbType, (.note // "")] | @tsv'
    ;;

  exists)
    [ -n "$(database_id "$name")" ] || exit 3
    ;;

  create)
    require_env ACTIVE24_DOMAIN
    assert_match "$ACTIVE24_DOMAIN" '^[a-z0-9.-]+$' "ACTIVE24_DOMAIN"
    [ -z "$(database_id "$name")" ] || die "Database $name already exists."
    id="$(hosting_id)"
    dir="$(work_dir)"
    # 40 random characters from a 62-letter alphabet. The database server is reachable from the internet.
    password="$(python3 -c 'import secrets, string; print("".join(secrets.choice(string.ascii_letters + string.digits) for _ in range(40)))')"
    DB_NAME="$name" DB_PASSWORD="$password" DB_NOTE="${3:-Managed by active-drupal}" DB_TYPE="${ACTIVE24_DB_TYPE:-mariadb114}" \
      jq -n '{domain: env.ACTIVE24_DOMAIN, dbName: env.DB_NAME, dbUser: env.DB_NAME, dbPassword: env.DB_PASSWORD,
              dbType: env.DB_TYPE, defaultCollation: "utf8mb4_general_ci", note: env.DB_NOTE}' > "$dir/body.json"
    api POST "/v1/user/self/hosting/$id/db" "$dir/body.json"
    rm -f "$dir/body.json"
    [ "$API_STATUS" = 200 ] || [ "$API_STATUS" = 201 ] || api_fail "Creating database $name"
    DB_NAME="$name" DB_PASSWORD="$password" jq -cn '{name: env.DB_NAME, user: env.DB_NAME, password: env.DB_PASSWORD}'
    ;;

  delete)
    db="$(database_id "$name")"
    if [ -z "$db" ]; then
      log "Database $name does not exist; nothing to delete." >&2
      exit 0
    fi
    assert_match "$db" '^[0-9]+$' "database id"
    id="$(hosting_id)"
    api DELETE "/v1/user/self/hosting/$id/db/$db"
    [ "$API_STATUS" = 200 ] || [ "$API_STATUS" = 204 ] || api_fail "Deleting database $name"
    log "Database $name deleted." >&2
    ;;

  *)
    die "Usage: active24-db.sh list | exists NAME | create NAME [NOTE] | delete NAME"
    ;;
esac
