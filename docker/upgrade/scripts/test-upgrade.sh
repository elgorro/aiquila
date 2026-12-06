#!/usr/bin/env bash
# Upgrade-path test: install the last released Nextcloud app and MCP server,
# seed data through the app's API, upgrade both to the working tree's build,
# and check that the data survived and that a chat and an MCP tool call work.
#
#   1. the release tarball (nc-vX) into custom_apps, the ghcr.io/elgorro/aiquila-mcp:X image
#   2. a user signs in to the MCP server (OAuth 2.1 + Login Flow v2): a grant in its state DB
#   3. seed.py seed: conversations, messages, usage rows, a project, a prompt, a Coworker
#      and a run, and an MCP server whose bearer token is stored encrypted
#   4. the working tree's app replaces the release, `occ upgrade` runs its migrations and
#      repair steps; the MCP server image is rebuilt from mcp-server/ on the same volume
#   5. the grant from step 2 still refreshes and calls list_files; seed.py verify
#
# Usage: ./scripts/test-upgrade.sh            (from docker/upgrade, Docker and gh needed)
# Environment:
#   UPGRADE_FROM=0.6.2       release to start from (default: the latest nc-v* release)
#   UPGRADE_NEW_TARBALL=...  app tarball to upgrade to (default: built from nextcloud-app/)
#   UPGRADE_KEEP=1           leave the stack running afterwards
# The stack is torn down (volumes included) before and after the run.

set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
STACK_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
ROOT="$(cd "$STACK_DIR/../.." && pwd)"
cd "$STACK_DIR"

NC_PORT="${UPGRADE_NC_PORT:-28080}"
MCP_PORT="${UPGRADE_MCP_PORT:-23339}"
PUBLIC="http://localhost:$NC_PORT"
BASE="http://localhost:$MCP_PORT"
CURL="curl -s"
REDIRECT_URI="http://localhost/callback"   # never followed; the code is read from the redirect
REPO="${GITHUB_REPOSITORY:-elgorro/aiquila}"
WORK="$(mktemp -d)"
export NC_URL="$PUBLIC" NC_USER=upgrader NC_PASS='upgrade-User-Passw0rd!x'
export NC_ADMIN=admin NC_ADMIN_PASS='upgrade-Admin-Passw0rd!'

# shellcheck source=../../standalone/scripts/nc-login-flow.sh
source "$ROOT/docker/standalone/scripts/nc-login-flow.sh"

sep() { echo ""; echo "── $*"; }
fail() { echo "FAIL: $*" >&2; exit 1; }
occ() { docker compose exec -T -u www-data nc php occ "$@"; }
json() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1], {}, {'d': d}))" "$1"; }
cleanup() {
  rm -rf "$WORK"
  [ "${UPGRADE_KEEP:-}" = 1 ] || docker compose down -v >/dev/null 2>&1 || true
}
trap cleanup EXIT

wait_for() { # URL PATTERN SECONDS
  local i
  for ((i = 0; i < $3; i += 3)); do
    $CURL "$1" 2>/dev/null | grep -q "$2" && return 0
    sleep 3
  done
  fail "$1 did not answer with $2 within $3 s"
}

app_version() { occ app:list --output=json | json 'd["enabled"].get("aiquila", "")'; }

# install_app TARBALL — what an operator does by hand: extract into custom_apps.
install_app() {
  docker compose cp "$1" nc:/tmp/aiquila.tar.gz
  docker compose exec -T nc sh -c '
    set -e
    rm -rf /var/www/html/custom_apps/aiquila
    tar -xzf /tmp/aiquila.tar.gz -C /var/www/html/custom_apps
    chown -R www-data:www-data /var/www/html/custom_apps/aiquila
    rm /tmp/aiquila.tar.gz'
}

# ── Versions ──────────────────────────────────────────────────────────────────
sep "Resolving the release to upgrade from"
FROM="${UPGRADE_FROM:-$(gh release list -R "$REPO" --exclude-pre-releases --limit 50 --json tagName \
  --jq '[.[].tagName | select(startswith("nc-v"))][0] | ltrimstr("nc-v")')}"
[ -n "$FROM" ] || fail "no nc-v* release found"
gh release download "nc-v$FROM" -R "$REPO" -p aiquila.tar.gz -D "$WORK/old" \
  || fail "could not download aiquila.tar.gz of nc-v$FROM"
OLD_IMAGE="ghcr.io/elgorro/aiquila-mcp:$FROM"
echo "from: Nextcloud app $FROM, MCP image $OLD_IMAGE"

NEW_TARBALL="${UPGRADE_NEW_TARBALL:-}"
if [ -z "$NEW_TARBALL" ]; then
  sep "Building the working tree's app tarball"
  bash "$ROOT/docker/scripts/build-tarball.sh"
  NEW_TARBALL="$ROOT/docker/installation/aiquila.tar.gz"
fi
[ -f "$NEW_TARBALL" ] || fail "no tarball at $NEW_TARBALL"
NEW_VERSION=$(tar -xzOf "$NEW_TARBALL" aiquila/appinfo/info.xml | grep -oP '(?<=<version>)[^<]+')
echo "to:   Nextcloud app $NEW_VERSION (working tree)"

# ── Old release ───────────────────────────────────────────────────────────────
sep "Starting Nextcloud, the mock model and MCP server $FROM"
docker compose down -v >/dev/null 2>&1 || true
export MCP_IMAGE="$OLD_IMAGE"
docker compose pull mcp
docker compose up -d --no-build
wait_for "$PUBLIC/status.php" '"installed":true' 600
wait_for "$BASE/health" 'ok' 120

sep "Installing Nextcloud app $FROM"
install_app "$WORK/old/aiquila.tar.gz"
occ app:enable aiquila
[ "$(app_version)" = "$FROM" ] || fail "app version after install is '$(app_version)', expected $FROM"
# The MCP server and the model are on the Docker network, a private address.
occ config:system:set allow_local_remote_servers --value=true --type=boolean >/dev/null
occ config:app:set aiquila provider --value=local >/dev/null
occ config:app:set aiquila local_base_url --value=http://mock-llm:8000 >/dev/null
occ config:app:set aiquila model_local --value=upgrade-mock >/dev/null
docker compose exec -T -u www-data -e OC_PASS="$NC_PASS" nc php occ user:add --password-from-env "$NC_USER" >/dev/null
echo "app $FROM enabled, provider 'local' → mock-llm, user $NC_USER created"

# ── MCP grant ─────────────────────────────────────────────────────────────────
DISCOVERY=$($CURL "$BASE/.well-known/oauth-authorization-server")
REGISTER=$(echo "$DISCOVERY" | json 'd["registration_endpoint"]')
TOKEN=$(echo "$DISCOVERY" | json 'd["token_endpoint"]')
RESOURCE=$($CURL "$BASE/.well-known/oauth-protected-resource/mcp" | json 'd["resource"]')

META='"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientInfo":{"name":"upgrade","version":"1.0"},"io.modelcontextprotocol/clientCapabilities":{}}'
call_tool() { # NAME ARGS_JSON, with ACCESS_TOKEN; prints the JSON-RPC response
  $CURL -X POST "$BASE/mcp" -H "Authorization: Bearer $ACCESS_TOKEN" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: tools/call' -H "Mcp-Name: $1" \
    -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$1\",\"arguments\":$2,$META}}" \
    | python3 -c '
import sys
raw = sys.stdin.read().strip()
if raw.startswith("data:") or "\ndata:" in raw:
    raw = [l[5:].strip() for l in raw.splitlines() if l.startswith("data:")][-1]
print(raw)'
}
check_list_files() {
  local out
  out=$(call_tool list_files '{"path":"/"}')
  grep -q 'upgrade-seed.txt' <<<"$out" || fail "list_files $1 does not show upgrade-seed.txt: ${out:0:500}"
  echo "list_files $1: ok"
}

sep "Signing $NC_USER in to MCP server $FROM"
$CURL -f -o /dev/null -u "$NC_USER:$NC_PASS" -T - "$PUBLIC/remote.php/dav/files/$NC_USER/upgrade-seed.txt" <<<"seed" \
  || fail "upload of upgrade-seed.txt failed"
CLIENT_ID=$($CURL -X POST "$REGISTER" -H 'Content-Type: application/json' -d "{
  \"client_name\":\"upgrade-test\",\"redirect_uris\":[\"$REDIRECT_URI\"],
  \"grant_types\":[\"authorization_code\",\"refresh_token\"],\"response_types\":[\"code\"],
  \"token_endpoint_auth_method\":\"none\"}" | json 'd["client_id"]')
VERIFIER=$(openssl rand -base64 96 | tr -d '=/+\n' | head -c 64)
CHALLENGE=$(printf '%s' "$VERIFIER" | openssl dgst -sha256 -binary | openssl base64 | tr '+/' '-_' | tr -d '=\n')
JAR="$WORK/cookies"
LOCATION=$(NC_USER=$NC_USER NC_PASS=$NC_PASS NC_TOTP='' mcp_authorize "$BASE" "$JAR" \
  --data-urlencode response_type=code --data-urlencode "client_id=$CLIENT_ID" \
  --data-urlencode "redirect_uri=$REDIRECT_URI" --data-urlencode state=upgrade \
  --data-urlencode "code_challenge=$CHALLENGE" --data-urlencode code_challenge_method=S256 \
  --data-urlencode "resource=$RESOURCE")
CODE=$(python3 -c "import sys; from urllib.parse import urlparse, parse_qs; print(parse_qs(urlparse(sys.argv[1]).query).get('code', [''])[0])" "$LOCATION")
[ -n "$CODE" ] || fail "no code in the redirect: $LOCATION"
TOKENS=$($CURL -X POST "$TOKEN" --data-urlencode grant_type=authorization_code \
  --data-urlencode "code=$CODE" --data-urlencode "code_verifier=$VERIFIER" \
  --data-urlencode "client_id=$CLIENT_ID" --data-urlencode "resource=$RESOURCE")
ACCESS_TOKEN=$(echo "$TOKENS" | json 'd["access_token"]') || fail "code exchange failed: $TOKENS"
REFRESH_TOKEN=$(echo "$TOKENS" | json 'd["refresh_token"]')
check_list_files "on $FROM"

# ── Seed ──────────────────────────────────────────────────────────────────────
sep "Seeding data through the app's API"
MCP_URL=http://mcp:3339/mcp MCP_TOKEN="$ACCESS_TOKEN" python3 "$SCRIPT_DIR/seed.py" seed "$WORK/snapshot.json"

# ── Upgrade ───────────────────────────────────────────────────────────────────
sep "Upgrading the Nextcloud app to the working tree"
install_app "$NEW_TARBALL"
if [ "$(printf '%s\n%s\n' "$FROM" "$NEW_VERSION" | sort -V | tail -1)" = "$FROM" ]; then
  # Same version as the release (main between releases): Nextcloud upgrades an
  # app only when info.xml says it is newer, so bump the patch level here.
  IFS=. read -r MA MI PA <<<"$FROM"
  NEW_VERSION="$MA.$MI.$((${PA%%[!0-9]*} + 1))"
  docker compose exec -T nc sed -i "s|<version>[^<]*</version>|<version>$NEW_VERSION</version>|" \
    /var/www/html/custom_apps/aiquila/appinfo/info.xml
  echo "working tree is not newer than $FROM; installed as $NEW_VERSION so the upgrade runs"
fi
LOG_LINES=$(docker compose exec -T nc sh -c 'wc -l < /var/www/html/data/nextcloud.log 2>/dev/null || echo 0' | tr -d '[:space:]')
occ upgrade
occ app:enable aiquila >/dev/null 2>&1 || true
[ "$(app_version)" = "$NEW_VERSION" ] || fail "app version after upgrade is '$(app_version)', expected $NEW_VERSION"
# Every migration class the new app ships must be recorded as executed.
SHIPPED=$(docker compose exec -T nc sh -c 'ls /var/www/html/custom_apps/aiquila/lib/Migration' \
  | sed -n 's/^Version\([0-9]*Date[0-9]*\)\.php$/\1/p' | sort)
EXECUTED=$(docker compose exec -T db psql -U nextcloud -tAc "SELECT version FROM oc_migrations WHERE app = 'aiquila'" | sort)
NOT_RUN=$(comm -23 <(echo "$SHIPPED") <(echo "$EXECUTED"))
[ -z "$NOT_RUN" ] || fail "migrations not executed after the upgrade: $NOT_RUN"
echo "all $(echo "$SHIPPED" | wc -l) migrations executed"
echo "app upgraded: $FROM → $NEW_VERSION"

sep "Upgrading the MCP server to the working tree"
export MCP_IMAGE=aiquila-mcp-upgrade:working-tree
docker compose build mcp
docker compose up -d mcp
wait_for "$BASE/health" 'ok' 120

# ── Verify ────────────────────────────────────────────────────────────────────
sep "MCP grant from $FROM after the upgrade"
check_list_files "with the access token issued by $FROM"
TOKENS=$($CURL -X POST "$TOKEN" --data-urlencode grant_type=refresh_token \
  --data-urlencode "refresh_token=$REFRESH_TOKEN" --data-urlencode "client_id=$CLIENT_ID" \
  --data-urlencode "resource=$RESOURCE")
ACCESS_TOKEN=$(echo "$TOKENS" | json 'd["access_token"]') || fail "refreshing the $FROM grant failed: $TOKENS"
check_list_files "with a token refreshed from the $FROM grant"

sep "Seeded data and smoke checks through the app's API"
python3 "$SCRIPT_DIR/seed.py" verify "$WORK/snapshot.json"

sep "Nextcloud log since the upgrade"
ERRORS=$(docker compose exec -T nc sh -c "tail -n +$((LOG_LINES + 1)) /var/www/html/data/nextcloud.log" \
  | grep '"level":[34]' | grep '"app":"aiquila"' || true)
[ -z "$ERRORS" ] || { echo "$ERRORS" | tail -20 >&2; fail "the app logged errors during or after the upgrade"; }
echo "no app errors logged"

sep "Upgrade $FROM → $NEW_VERSION: all checks passed"
