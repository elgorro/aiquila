#!/usr/bin/env bash
# MCP JSON-RPC conformance check for AIquila: signs in through OAuth PKCE,
# then asserts on the initialize and tools/list responses. Exits non-zero on
# the first failed assertion and names it.
# Reads credentials from .env in the standalone dir, or from the environment.
# Usage: ./test-mcp-protocol.sh [base-url]
#   base-url defaults to https://localhost:3340 (via Caddy, self-signed TLS)

set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
STANDALONE_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

BASE="${1:-https://localhost:3340}"
CURL="curl -sk"

# shellcheck source=mcp-auth.sh
source "$SCRIPT_DIR/mcp-auth.sh"
load_test_env "$STANDALONE_DIR"
# shellcheck source=nc-login-flow.sh
source "$SCRIPT_DIR/nc-login-flow.sh"

PROTOCOL_VERSION="2025-03-26"
CORE_TOOLS="system_status list_files create_folder write_file read_file delete"

fail() { echo "FAIL: $*" >&2; exit 1; }

# The last JSON-RPC message of a plain JSON or SSE body on stdin.
rpc_body() {
  python3 -c "
import sys
raw = sys.stdin.read().strip()
if raw.startswith('data:') or '\ndata:' in raw:
    lines = [l[5:].strip() for l in raw.splitlines() if l.startswith('data:')]
    raw = lines[-1] if lines else raw
print(raw)"
}

mcp_access_token "$BASE" "protocol-test"

HEADERS=(-H "Content-Type: application/json" -H "Accept: application/json, text/event-stream"
  -H "Authorization: Bearer $ACCESS_TOKEN")

echo "── initialize ($PROTOCOL_VERSION)"
RESP=$($CURL -D - -X POST "$BASE/mcp" "${HEADERS[@]}" \
  -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"initialize\",\"params\":{\"protocolVersion\":\"$PROTOCOL_VERSION\",\"capabilities\":{},\"clientInfo\":{\"name\":\"conformance-test\",\"version\":\"1.0\"}}}")
SESSION_ID=$(echo "$RESP" | { grep -i '^mcp-session-id:' || true; } | tr -d '\r' | sed 's/[Mm]cp-[Ss]ession-[Ii]d: //')
BODY=$(echo "$RESP" | sed '1,/^\r$/d' | rpc_body)
echo "$BODY" | python3 -c "
import json, sys
r = json.load(sys.stdin).get('result') or {}
checks = [
    ('result.protocolVersion == \"$PROTOCOL_VERSION\"', r.get('protocolVersion') == '$PROTOCOL_VERSION'),
    ('result.serverInfo.name == \"aiquila\"', (r.get('serverInfo') or {}).get('name') == 'aiquila'),
    ('result.capabilities.tools is set', (r.get('capabilities') or {}).get('tools') is not None),
]
bad = [name for name, ok in checks if not ok]
for name, ok in checks:
    print(('  ✓ ' if ok else '  ✗ ') + name)
sys.exit(1 if bad else 0)" || fail "initialize assertions"
[ -n "$SESSION_ID" ] && HEADERS+=(-H "Mcp-Session-Id: $SESSION_ID")

echo "── tools/list"
$CURL -X POST "$BASE/mcp" "${HEADERS[@]}" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' | rpc_body | python3 -c "
import json, sys
tools = (json.load(sys.stdin).get('result') or {}).get('tools') or []
names = {t.get('name') for t in tools}
missing = [n for n in sys.argv[1].split() if n not in names]
print(f'  {\"✓\" if tools else \"✗\"} result.tools is non-empty ({len(tools)} tools)')
for n in sys.argv[1].split():
    print(('  ✓ ' if n in names else '  ✗ ') + n)
sys.exit(1 if not tools or missing else 0)" "$CORE_TOOLS" || fail "tools/list assertions"

echo "All protocol assertions passed"
