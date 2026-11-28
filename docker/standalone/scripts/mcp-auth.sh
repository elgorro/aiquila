# shellcheck shell=bash
# Sourced by test-oauth.sh, test-tools.sh and test-mcp-protocol.sh.
#
# load_test_env STANDALONE_DIR — loads STANDALONE_DIR/.env when it exists, then
# sets NC_USER, NC_PASS and NC_TOTP. Without a .env the variables must already
# be in the environment (the Hetzner integration test passes them that way).
load_test_env() {
  local dir=$1
  if [ -f "$dir/.env" ]; then
    set -a; source "$dir/.env"; set +a
  fi
  # The Nextcloud account the test signs in with through Login Flow v2: an app
  # password, or the account password (plus TEST_NC_TOTP_SECRET with 2FA).
  NC_USER="${TEST_NC_USER:-${NEXTCLOUD_USER:-}}"
  NC_PASS="${TEST_NC_PASSWORD:-${NEXTCLOUD_PASSWORD:-}}"
  NC_TOTP="${TEST_NC_TOTP_SECRET:-}"
  if [ -z "$NC_USER" ] || [ -z "$NC_PASS" ]; then
    if [ -f "$dir/.env" ]; then
      echo "ERROR: set TEST_NC_USER and TEST_NC_PASSWORD in .env" >&2
    else
      echo "ERROR: no .env in $dir (cp .env.example .env) and TEST_NC_USER / TEST_NC_PASSWORD not set" >&2
    fi
    exit 1
  fi
}

# mcp_access_token BASE CLIENT_NAME — registers a public client, signs in
# through /authorize and Login Flow v2 (PKCE S256, RFC 7636), exchanges the
# code and sets ACCESS_TOKEN. Needs $CURL, NC_USER, NC_PASS and nc-login-flow.sh.
mcp_access_token() {
  local base=$1 name=$2 redirect="https://localhost/callback"
  local discovery register_path token_path verifier challenge state reg client_id jar location code resp
  discovery=$($CURL "$base/.well-known/oauth-authorization-server")
  register_path=$(echo "$discovery" | python3 -c "import sys,json; from urllib.parse import urlparse; print(urlparse(json.load(sys.stdin)['registration_endpoint']).path)")
  token_path=$(echo "$discovery" | python3 -c "import sys,json; from urllib.parse import urlparse; print(urlparse(json.load(sys.stdin)['token_endpoint']).path)")

  verifier=$(openssl rand -base64 96 | tr -d '=/+\n' | head -c 128)
  challenge=$(printf '%s' "$verifier" | openssl dgst -sha256 -binary | openssl base64 | tr '+/' '-_' | tr -d '=\n')
  state=$(openssl rand -hex 8)

  reg=$($CURL -X POST "$base$register_path" -H "Content-Type: application/json" \
    -d "{\"client_name\":\"$name\",\"redirect_uris\":[\"$redirect\"],\"grant_types\":[\"authorization_code\"],\"response_types\":[\"code\"],\"token_endpoint_auth_method\":\"none\"}")
  client_id=$(echo "$reg" | python3 -c "import sys,json; print(json.load(sys.stdin)['client_id'])")
  echo "client_id : $client_id"

  jar=$(mktemp)
  location=$(mcp_authorize "$base" "$jar" \
    --data-urlencode "response_type=code" \
    --data-urlencode "client_id=$client_id" \
    --data-urlencode "redirect_uri=$redirect" \
    --data-urlencode "state=$state" \
    --data-urlencode "code_challenge=$challenge" \
    --data-urlencode "code_challenge_method=S256")
  rm -f "$jar"
  code=$(echo "$location" | grep -o 'code=[^&]*' | cut -d= -f2 || true)
  [ -n "$code" ] || { echo "ERROR: Sign-in failed — no auth code in redirect" >&2; exit 1; }

  resp=$($CURL -X POST "$base$token_path" \
    -H "Content-Type: application/x-www-form-urlencoded" \
    --data-urlencode "grant_type=authorization_code" \
    --data-urlencode "code=$code" \
    --data-urlencode "redirect_uri=$redirect" \
    --data-urlencode "code_verifier=$verifier" \
    --data-urlencode "client_id=$client_id")
  ACCESS_TOKEN=$(echo "$resp" | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])")
  echo "token     : ${ACCESS_TOKEN:0:20}..."
}
