# OAuth 2.1 Authentication

AIquila's HTTP transport includes a built-in OAuth 2.1 provider so any MCP client that supports OAuth can connect to a remote server without an external identity service. Authentication is **opt-in** — existing stdio setups (local MCP clients) are completely unaffected.

The authorization server follows **OAuth 2.1**
([`draft-ietf-oauth-v2-1-17`](https://datatracker.ietf.org/doc/draft-ietf-oauth-v2-1/)), which
the MCP authorization specification builds on:

- authorization code grant with PKCE `S256` only; no implicit or password grant
- exact redirect URI matching, except that loopback redirects may use any port
- bearer tokens in the `Authorization` header only, never in the query string
- refresh tokens rotate on every use, and reusing one ends the grant
- an authorization code is single-use; replaying a redeemed one ends the grant it started
- access tokens are JWTs typed `at+jwt` (RFC 9068) and checked for type, issuer and audience
- `redirect_uri` is optional in the token request, because PKCE already binds the code. An
  OAuth 2.0 client that sends it must send the value from the authorization request

## How It Works

When OAuth is enabled, the standard flow looks like this:

1. **The MCP client discovers** the authorization server: the `401` from `/mcp` points it to the
   protected resource metadata (`/.well-known/oauth-protected-resource/mcp`, RFC 9728), which
   names this server as the authorization server; its metadata is at
   `/.well-known/oauth-authorization-server` (RFC 8414)
2. **The client opens the server's sign-in page**, which links to your Nextcloud
3. **You sign in on Nextcloud itself** — with your password, two-factor authentication,
   SSO or whatever your instance requires — and grant access to *AIquila MCP*
4. **Nextcloud issues an app password** for this connection, and the page continues to the
   client on its own
5. **An access token (JWT) is issued** and stored by the client; all subsequent MCP requests
   carry it automatically

Signing in uses Nextcloud
[Login Flow v2](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/LoginFlow/index.html#login-flow-v2),
the same flow the Nextcloud desktop and mobile clients use. The MCP server never sees your
password or second factor.

### Every tool call acts as you

Tools run with the app password Nextcloud issued to *you*, so Nextcloud applies your
permissions to every call: you see your own files, calendars and conversations, and an
admin-only tool (`run_occ`, `list_users`, `disable_user`, …) works only if you are an
admin. There is no shared service account behind OAuth sign-ins; `NEXTCLOUD_USER` and
`NEXTCLOUD_PASSWORD` are not used for them.

Each connection appears in your Nextcloud under **Settings → Security → Devices &
sessions** as `AIquila MCP (<client>)`. Removing it there ends the connection: the next tool
call fails, and the one after it is answered `401` so the client asks you to sign in again.

The tool list is detected per user as well: the apps enabled for an admin, or for anyone
else the apps that publish a capability or a navigation entry to them. A few apps that show
regular users neither (Text, Translate, Registration, Terms of service, Assistant, the social
sharing apps) stay listed, and a call reports the app missing if it is. `MCP_TOOLS`
overrides detection in every case.

With [lazy authentication](#lazy-authentication) on, `tools/list` before you sign in shows the tools of the apps enabled on the instance, as the
last admin detection saw them: an admin's sign-in reads the instance's enabled apps, a list
that is the same whoever asks. A regular user's detection never shapes it. Until an admin
has used the server since it started, the anonymous list is every tool. It shows no one's
sequences and nothing else about any user. It does show anyone who can reach `/mcp` which
apps the instance has enabled. Set `MCP_TOOLS` if that is too much.

## Lazy authentication

By default every request to `/mcp` needs a Bearer token, including `server/discover`,
`initialize` and `tools/list`. A request without one gets a `401` whose `WWW-Authenticate`
header points at the [protected resource metadata](#7-confirm-protected-requests-are-rejected), so a client
still finds the authorization server, signs you in and retries. Claude.ai works this way.

Some clients want to inspect a connector before you sign in, to show what it can do.
`MCP_LAZY_AUTH=true` lets them: the server then serves a small set of methods
anonymously and challenges only when a request would touch your Nextcloud instance.
The price is that anyone who can reach `/mcp` can read the tool catalog, which tells
them it is an AIquila endpoint and which tools it offers.

**Readable without a token when `MCP_LAZY_AUTH=true`:**

- `server/discover` (protocol `2026-07-28`)
- `initialize`, `notifications/initialized`, `ping` (the handshake of `2025-11-25` and earlier)
- `tools/list`, `resources/list`, `resources/templates/list`, `prompts/list`
- the `get_local_time` tool, which reports the server's clock and timezone

**Everything else still requires a Bearer token**: every tool that reaches Nextcloud (files,
calendar, contacts, Talk, …). Refusals are an HTTP `401` carrying a `WWW-Authenticate`
header, which is the signal that makes a client pause, run the OAuth flow, and retry the
same call. A JSON-RPC batch is a single HTTP request, so one protected message in a batch
gates the whole batch. `subscriptions/listen`, which holds a change-notification stream
open, also requires a token.

The method is read from the JSON-RPC body. Under `2026-07-28` the client also mirrors it
into the `Mcp-Method` header, and the server rejects a request whose header and body
disagree, so a header cannot get a protected call past the check.

Requests served without a token are rate limited per client address
(`MCP_RATE_LIMIT_ANONYMOUS`, default 60 per minute). Signed-in users have their own
per-user budget for tool calls (`MCP_RATE_LIMIT`, default 300 per minute). Over either
limit the server answers `429` with `Retry-After`. Behind a reverse proxy, set
`MCP_TRUST_PROXY` so the address is the client's, not the proxy's. See
[HTTP transport](../dev/mcp-server-architecture.md#http-createmcphandler--remotenetwork-mcp-clients).

> **Behaviour change (v0.8.0).** From v0.3.30 to v0.7.x lazy authentication was on unless
> you set `MCP_LAZY_AUTH=false`. It is now off unless you set `MCP_LAZY_AUTH=true`. An
> existing stack that never set the variable stops answering `tools/list` without a token
> after the upgrade. Clients that sign in on the `401`, Claude.ai among them, are not
> affected. A script that lists tools without a token gets `401` now: give it a token, or
> set `MCP_LAZY_AUTH=true`.

| Variable | Default | Effect |
|----------|---------|--------|
| `MCP_LAZY_AUTH` | `false` | `true` serves `server/discover`, the `initialize` handshake, the `*/list` methods and `get_local_time` without a token, so clients can inspect the connector before sign-in. Any other value, or none, requires a Bearer token on every JSON-RPC method. |

The startup log tells you which mode you are in:

```
Lazy auth disabled — every JSON-RPC method requires a bearer token (set MCP_LAZY_AUTH=true to serve tools/list without one)
```

## Prerequisites

- AIquila MCP server running in HTTP transport mode (e.g. via [Standalone Docker](standalone-docker.md))
- A **public HTTPS URL** for the MCP server — the client must be able to reach it over the internet with a valid TLS certificate
- Your Nextcloud reachable **from the browser** of whoever signs in, since they sign in on it
- `openssl` available locally to generate the secrets

## Setup

### 1. Generate the secrets

```bash
openssl rand -hex 32   # MCP_AUTH_SECRET: signs access tokens
openssl rand -hex 64   # MCP_CREDENTIAL_KEY: encrypts the app passwords of signed-in users
```

Keep both safe. Anyone with `MCP_AUTH_SECRET` can forge tokens; anyone with
`MCP_CREDENTIAL_KEY` *and* a copy of the state directory can read the stored app passwords.
To keep the credential key out of the server entirely, use
[OpenBao](#keeping-the-key-in-openbao) instead.

### 2. Configure your `.env`

In `docker/standalone/.env`, add the auth variables below the Nextcloud block:

```env
MCP_AUTH_ENABLED=true
MCP_AUTH_SECRET=<first openssl output>
MCP_CREDENTIAL_KEY=<second openssl output>
MCP_AUTH_ISSUER=https://mcp.example.com
```

| Variable | Required | Description |
|---|---|---|
| `MCP_AUTH_ENABLED` | — | Set to `true` to enable OAuth. Default: `false` |
| `MCP_AUTH_SECRET` | When auth on | HS256 signing key. Min 32 characters. Generate with `openssl rand -hex 32` |
| `MCP_CREDENTIAL_KEY` | When auth on, unless OpenBao | Hex key material, at least 32 bytes; 64 recommended (`openssl rand -hex 64`). See [Stored credentials](#stored-credentials) |
| `MCP_AUTH_ISSUER` | When auth on | Public HTTPS base URL of your MCP server (no trailing slash) |
| `NEXTCLOUD_PUBLIC_URL` | When `NEXTCLOUD_URL` is internal | The Nextcloud URL browsers use. The sign-in link points there. Default: `NEXTCLOUD_URL` |

`MCP_AUTH_ISSUER` must exactly match the public URL your MCP client uses to reach your server. It appears in the OAuth metadata that clients fetch, so any mismatch will break the flow.

Set `NEXTCLOUD_PUBLIC_URL` when the MCP server reaches Nextcloud over an internal address,
such as `http://nc` on a Docker network. The server calls Nextcloud on `NEXTCLOUD_URL` and
sends the browser to the same path on `NEXTCLOUD_PUBLIC_URL`. It refuses a sign-in link
Nextcloud returns on any other origin. When `NEXTCLOUD_PUBLIC_URL` is unset and the host in
`NEXTCLOUD_URL` is a single-label name (a container name such as `nc`), the server logs a
`[startup]` warning; a malformed `NEXTCLOUD_PUBLIC_URL` stops it at startup.

`NEXTCLOUD_USER` and `NEXTCLOUD_PASSWORD` are not needed with OAuth on. They are used only by
`MCP_INTERNAL_TOKEN`, which is deprecated and removed in 1.1.0 (see [Security Notes](#security-notes)).

### 3. Configure client registration

A client has to be known to the server before it can sign in. There are three ways, and
they can be combined.

**Option A — Client ID Metadata Documents (on by default)**

Nothing to configure. A client that supports
[Client ID Metadata Documents](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/)
(CIMD) uses an HTTPS URL as its `client_id`; that URL serves a JSON document with the
client's name and redirect URIs. The server fetches and validates the document when the
client first appears, so there is no registration step and no per-client state on the
server. The MCP specification (`2026-07-28`) makes CIMD the preferred mechanism, and
clients choose it whenever the metadata advertises `client_id_metadata_document_supported`.

| Variable | Default | Effect |
|---|---|---|
| `MCP_CIMD_ENABLED` | `true`, or `false` when `MCP_REGISTRATION_TOKEN` is set | `false` stops accepting URL `client_id`s and drops `client_id_metadata_document_supported` from the metadata |

CIMD lets any client start the sign-in flow — the user still has to enter valid Nextcloud
credentials. If you gate registration with `MCP_REGISTRATION_TOKEN` you have chosen who may
be a client, so CIMD is off by default in that case; set `MCP_CIMD_ENABLED=true` to have
both. See [Client ID Metadata Documents](#client-id-metadata-documents) under Security Notes
for what the server checks.

**Option B — Dynamic registration**

Enable dynamic registration so clients can self-register on first connect:

```env
MCP_REGISTRATION_ENABLED=true
# Optional: require a token to gate who may register
MCP_REGISTRATION_TOKEN=<openssl rand -hex 32>
```

This is the RFC 7591 approach. The MCP specification deprecates it in favour of CIMD but
keeps it for backward compatibility, and many clients still rely on it.

A registered client may only use redirect URIs the server trusts. Otherwise anyone could
register a redirect to their own host, send a user a sign-in link, and receive the
authorization code. The following are always allowed:

- loopback URIs on any port, such as `http://127.0.0.1:<port>/…` or `http://[::1]:<port>/…`, for native clients
- `https://` on `claude.ai`, `claude.com` and the host of `NEXTCLOUD_URL`. The AIquila
  Nextcloud app registers itself with a callback on that host
- private-use schemes that contain a dot, such as `com.example.app:/callback` (RFC 8252 §7.1)

| Variable | Default | Effect |
|---|---|---|
| `MCP_REDIRECT_ALLOWLIST` | empty | Comma-separated extra entries: a host (`vscode.dev`), a scheme (`cursor:`), or `*` for any `https` host |

Registration with any other redirect URI fails with `invalid_redirect_uri`. Plain `http`
is only allowed on loopback. Clients registered earlier whose redirect URIs no longer pass
are dropped when the server starts, and register again. If Nextcloud is reached over an
internal address (`NEXTCLOUD_URL=http://nc`), list its public host in
`MCP_REDIRECT_ALLOWLIST`. The Hetzner full stack does this by default.

Registered clients that are of no further use are removed, so abandoned registrations do
not pile up in the state database. A client that holds a live refresh token is always kept.

| Variable | Default | Effect |
|---|---|---|
| `MCP_CLIENT_UNUSED_TTL` | `86400` (1 day) | Seconds a registered client may go without obtaining a token before it is removed. `0` keeps it forever |
| `MCP_CLIENT_IDLE_TTL` | `0` (never) | Seconds after a client's last token, once it holds no live refresh token, before it is removed |

A removed client gets `invalid_client` and has to register again. Clients registered by
an older version carry no record of use. They are kept while they hold a live refresh
token and otherwise count as unused.

With `MCP_REGISTRATION_TOKEN` set, `POST /register` answers `401` unless the request
carries `Authorization: Bearer <token>` (RFC 7591 §3.1 initial access token). Clients must
therefore be told the token — see
[Connecting the Nextcloud app to a gated server](#connecting-the-nextcloud-app-to-a-gated-server).

**Option C — Static pre-seeded client**

For clients that support neither, pre-seed a client ID and redirect URI:

```env
MCP_CLIENT_ID=<stable-identifier>
MCP_CLIENT_REDIRECT_URIS=<your-client-callback-url>
```

Check your MCP client's documentation for its callback URL. Example:
- **Claude.ai / Claude Code**: `https://claude.ai/api/mcp/auth_callback`

All three options work side by side.

#### Connecting the Nextcloud app

The AIquila Nextcloud app picks its client the way any MCP client should; see
[OAuth client registration](../installation/aiquila-setup.md#oauth-client-registration).
Against this server that means:

- Nextcloud on a public HTTPS address: the app uses its
  [Client ID Metadata Document](#client-id-metadata-documents) and needs no registration.
  This requires `MCP_CIMD_ENABLED` (on unless `MCP_REGISTRATION_TOKEN` is set), and the
  Nextcloud host must not resolve to a private address.
- Otherwise it registers dynamically, as below.
- With Option C, set `MCP_CLIENT_REDIRECT_URIS` to the redirect URI the app's form shows and
  enter `MCP_CLIENT_ID` in its **Client ID** field.

#### Connecting the Nextcloud app to a gated server

When dynamic registration is the path, the app registers itself on **Authenticate**.
If the server gates registration, paste the same value you set in
`MCP_REGISTRATION_TOKEN` into the **Registration token** field:

**Settings → Administration → AIquila → MCP servers** → edit the server → set
*Authentication* to **OAuth 2.0** → **Registration token**.

The token is encrypted at rest with Nextcloud's crypto service and only ever sent to the
server's `registration_endpoint`. Leave it empty for servers with open registration.
Changing the token revokes and discards the previously registered client's tokens, so the
next **Authenticate** registers again against the gated endpoint.

### 4. Ensure your server is reachable over HTTPS

Most MCP clients require a valid (non-self-signed) TLS certificate. Options:

- **Caddy with a real domain** — Point a domain at your server's IP, update the Caddyfile to use your domain instead of `local_certs`, and Caddy will obtain a Let's Encrypt certificate automatically.
- **nginx + certbot** — See [nginx + Let's Encrypt](standalone-docker.md#option-b-nginx--certbot) in the standalone Docker guide.
- **Cloudflare Tunnel** — Route traffic through Cloudflare without opening firewall ports.
- **Any reverse proxy** — Nginx, Traefik, etc. — as long as the upstream URL matches `MCP_AUTH_ISSUER`.

> **Reverse proxy users:** If you run the MCP server behind Traefik, nginx, or any other proxy, also set `MCP_TRUST_PROXY=1` in your `.env`. Without it the built-in rate limiter will throw `ERR_ERL_UNEXPECTED_X_FORWARDED_FOR` when the proxy adds forwarding headers. See [Reverse proxy troubleshooting](standalone-docker.md#reverse-proxy-traefik-nginx--err_erl_unexpected_x_forwarded_for).

### 5. Restart the MCP server

```bash
cd docker/standalone
make restart
```

Confirm auth is active in the logs:

```
OAuth 2.0 authentication enabled (issuer: https://mcp.example.com)
```

### 6. Verify the OAuth metadata endpoint

```bash
curl https://mcp.example.com/.well-known/oauth-authorization-server
```

You should receive a JSON document similar to:

```json
{
  "issuer": "https://mcp.example.com/",
  "service_documentation": "https://github.com/elgorro/aiquila",
  "authorization_endpoint": "https://mcp.example.com/authorize",
  "response_types_supported": ["code"],
  "code_challenge_methods_supported": ["S256"],
  "token_endpoint": "https://mcp.example.com/token",
  "token_endpoint_auth_methods_supported": ["client_secret_post", "none"],
  "grant_types_supported": ["authorization_code", "refresh_token"],
  "scopes_supported": ["mcp:tools"],
  "revocation_endpoint": "https://mcp.example.com/revoke",
  "revocation_endpoint_auth_methods_supported": ["client_secret_post", "none"],
  "registration_endpoint": "https://mcp.example.com/register",
  "authorization_response_iss_parameter_supported": true,
  "client_id_metadata_document_supported": true
}
```

`registration_endpoint` appears only with `MCP_REGISTRATION_ENABLED=true`, and
`client_id_metadata_document_supported` only while CIMD is enabled.

`scopes_supported` lists `mcp:tools` only, in this document and in the protected
resource metadata, because the server serves tools and no prompts or resources.

The scope is required at `/mcp`:

- An authorization request without `scope` is granted the default, `mcp:tools`
  (RFC 6749 §3.3).
- A token whose scope lacks `mcp:tools` gets `403 Forbidden` with
  `WWW-Authenticate: Bearer error="insufficient_scope", scope="mcp:tools", resource_metadata="…"`
  (RFC 6750 §3.1; MCP Authorization, Runtime Insufficient Scope Errors). The client
  signs in again with that scope.
- Grants issued before the server asked for scopes were stored without one. They are
  read as `mcp:tools`, and the next refresh returns that scope.
- `MCP_INTERNAL_TOKEN` carries `mcp:tools`.

A grant issued with a wider scope keeps it, and a refresh without `scope` returns the
scope originally granted (RFC 6749 §6).

### 7. Confirm protected requests are rejected

Any request to `/mcp` without a token, listing the tools included, is refused:

```bash
curl -i https://mcp.example.com/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

You should get `401 Unauthorized` with a challenge header pointing at the protected
resource metadata:

```http
HTTP/1.1 401 Unauthorized
WWW-Authenticate: Bearer error="invalid_token", error_description="Missing Authorization header", resource_metadata="https://mcp.example.com/.well-known/oauth-protected-resource/mcp", scope="mcp:tools"
```

That header is what makes an MCP client prompt you to sign in and then retry the same
call. With `MCP_LAZY_AUTH=true` ([lazy authentication](#lazy-authentication)) the
`tools/list` above returns `200`, and you get the `401` from a tool that touches Nextcloud
instead, such as `tools/call` with `list_files`.

## Client-Specific Setup

### Claude.ai / Claude Code

Claude uses Client ID Metadata Documents when the server advertises them, which it does by
default — no registration settings are needed. With CIMD disabled, enable dynamic
registration instead (`MCP_REGISTRATION_ENABLED=true`).

In Claude.ai, go to **Customize** → **Connectors** → **Add custom connector** and enter:

```
https://mcp.example.com/mcp
```

Claude.ai will walk you through the OAuth flow: open your Nextcloud from the sign-in page, sign in there as the account you want Claude.ai to act as, and grant access. Claude.ai then acts as that account.

In Claude Code (CLI), add the server:

```bash
claude mcp add --transport http https://mcp.example.com/mcp
```

### Cursor

Cursor supports MCP via HTTP. If your Cursor version does not use CIMD, enable dynamic registration with `MCP_REGISTRATION_ENABLED=true`.

In Cursor, add the server URL `https://mcp.example.com/mcp` in **Settings → MCP** (or your `~/.cursor/mcp.json`). Cursor will initiate the OAuth flow on first use.

### VS Code (MCP extensions)

VS Code MCP extensions (e.g. Continue, GitHub Copilot with MCP support) use CIMD or dynamic registration, depending on the extension. If it does not use CIMD, enable `MCP_REGISTRATION_ENABLED=true`, then add the server URL in the extension's settings.

### Other MCP clients

For any MCP client that supports OAuth 2.0 with PKCE:

1. If the client supports Client ID Metadata Documents, nothing is needed. Otherwise enable `MCP_REGISTRATION_ENABLED=true` (dynamic registration), **or** configure `MCP_CLIENT_ID` + `MCP_CLIENT_REDIRECT_URIS` with your client's callback URL.
2. Point your client at `https://mcp.example.com/mcp`.
3. Follow the OAuth flow prompted by your client.

## Token Lifetime

| Token | Lifetime | Notes |
|---|---|---|
| Access token | 1 hour | JWT signed with `MCP_AUTH_SECRET` |
| Refresh token | 30 days (`MCP_REFRESH_TOKEN_TTL`) | 256 random bits; rotated on each use. The server stores only its SHA-256 hash |

The refresh lifetime is sliding: every rotation issues a token with the full lifetime, so a
client used at least once per period stays signed in. Set `MCP_REFRESH_TOKEN_TTL` in
seconds to change it, for example `86400` to require a daily sign-in.

Refresh tokens, revocations and the encrypted app passwords are kept in
`MCP_AUTH_STATE_DIR`, so sessions survive a restart as long as that directory is persistent
and writable.

### Ending a session

Every sign-in starts a *grant*. The refresh tokens rotated from it, and the access tokens
issued along the way, all belong to that grant.

- **Revoking a refresh token** at `/revoke` ends the whole grant. Its access tokens stop
  working at once, not when they expire (RFC 7009 §2.1).
- **Revoking an access token** ends only that token. The refresh token keeps working.
- **Presenting an authorization code a second time** ends the grant it started, provided
  the replay passes the client and PKCE checks (OAuth 2.1 §4.1.3, §7.5.3).
- **Presenting a refresh token a second time** ends the grant. A rotated token that comes
  back means two parties hold it, and the server cannot tell which one is the client, so
  it revokes everything and logs `Refresh token reuse detected` at `warn` (RFC 9700
  §4.14.2). A client that retries a refresh after a lost response triggers this too, and
  has to sign in again.
- **Removing the device in Nextcloud** (Settings → Security → Devices & sessions), or
  disabling or deleting the user, ends the grant: Nextcloud rejects its app password. The
  server notices at the next refresh, after a failed tool call, or within five minutes,
  whichever comes first.
- **Ending a grant deletes its app password in Nextcloud.** Whichever way a grant ends, the
  server deletes the app password, so the device disappears from the user's list. If
  Nextcloud cannot be reached at that moment, a warning is logged and the user can remove
  the device themselves.
- **Changing the Nextcloud password does not end a grant**, just as it does not end the
  desktop or mobile clients' app passwords. To cut off a client, remove its device in
  Nextcloud or revoke its refresh token.

## Stored credentials

Each grant holds the app password Nextcloud issued for it. The server needs it for every
tool call, so it is stored, encrypted, in the state database `state.db` in
`MCP_AUTH_STATE_DIR` (file mode `0600`). The plaintext exists only in memory while a request that needs it runs, and
never appears in the logs. The app password is sealed the moment Nextcloud hands it over,
before the client has exchanged its code. If the server restarts mid sign-in, the stored
value still expires, and its app password is then deleted in Nextcloud.

- **Cipher:** AES-256-GCM with a random 96-bit IV per value. 256 bits is the largest AES key.
- **Key:** HKDF-SHA-512 (RFC 5869) over `MCP_CREDENTIAL_KEY`. A 64-byte (512-bit) key is
  recommended.
- **Binding:** the grant id and user id are authenticated as associated data, so a stored
  value cannot be moved to another grant or user.
- **Changing `MCP_CREDENTIAL_KEY`** makes every stored app password unreadable: each grant
  ends at its next use, and its user signs in again. The server cannot delete those app
  passwords in Nextcloud any more, so users may want to remove the old *AIquila MCP*
  devices themselves.

`MCP_CREDENTIAL_KEY` is separate from `MCP_AUTH_SECRET`: rotating the token-signing secret
ends sessions, but the app passwords can still be read and are deleted in Nextcloud.

### Keeping the key in OpenBao

With `MCP_OPENBAO_ADDR` set, values are encrypted by the
[Transit](https://openbao.org/docs/secrets/transit/) engine of an
[OpenBao](https://openbao.org) server instead, and the key never leaves it. OpenBao rotates
the key (`rotate`, then `rewrap`) without the MCP server noticing. Its API is Vault's, so a
HashiCorp Vault server works too. `MCP_CREDENTIAL_KEY` is then not needed.

| Variable | Default | Description |
|---|---|---|
| `MCP_OPENBAO_ADDR` | — | OpenBao URL, e.g. `https://bao.internal:8200`. Turns the backend on |
| `MCP_OPENBAO_TOKEN` | — | Token the server authenticates with. Required with `MCP_OPENBAO_ADDR` |
| `MCP_OPENBAO_TRANSIT_MOUNT` | `transit` | Mount path of the Transit engine |
| `MCP_OPENBAO_TRANSIT_KEY` | `aiquila-credentials` | Transit key name |

The key must be an AEAD type: `aes256-gcm96` (the default), `chacha20-poly1305` or
`xchacha20-poly1305`. Give the server a token that can only encrypt and decrypt with that key,
and make it periodic. The server renews it every hour.

```bash
bao secrets enable transit
bao write -f transit/keys/aiquila-credentials type=aes256-gcm96
bao policy write aiquila-mcp - <<'POLICY'
path "transit/encrypt/aiquila-credentials" { capabilities = ["update"] }
path "transit/decrypt/aiquila-credentials" { capabilities = ["update"] }
path "auth/token/renew-self"               { capabilities = ["update"] }
POLICY
bao token create -orphan -policy=aiquila-mcp -no-default-policy -period=24h
```

If OpenBao cannot be reached at startup, the server logs an error and keeps running. Tool
calls get `503` until OpenBao answers, and sessions are kept. A sign-in granted meanwhile
completes once OpenBao is back, as long as its page is still open.

## Upgrades and downgrades

State only moves forward. The server migrates older state when it starts, and never
writes it back in an older format.

**Upgrading from JSON state.** Earlier versions kept the state in `clients.json`,
`refresh-tokens.json`, `revoked.json` and `credentials.json`. On first start the server
imports them into `state.db` and deletes them. A file that is not valid JSON is not
imported: the server logs a warning on every start and leaves it in place, to fix or
delete. Versions that renamed the imported files `*.migrated` instead left a frozen copy
of the state behind (refresh-token keys, sealed app passwords, grants that no longer
exist); the server deletes those copies on start too.

**Downgrading below the database.** Do not hand an older server old state, such as a
copy of `MCP_AUTH_STATE_DIR` from before the upgrade. A token rotated or revoked since
then would come back as unspent and valid, and reuse detection could not catch it, because the record that it was spent is
gone. Start the older version on an empty state directory instead:

1. Stop the MCP server.
2. End the grants in Nextcloud. The app passwords sealed in `state.db` stay valid there
   until they are removed. Every user can remove the `AIquila MCP (…)` devices under
   **Settings → Security → Devices & sessions**. An admin can do it for one user with
   `occ user:auth-tokens:list <user>` and `occ user:auth-tokens:delete <user> <id>`.
3. Empty `MCP_AUTH_STATE_DIR`, then start the older image.

Every client then registers again and every user signs in again. Pre-seeded clients
come from the environment, so they are not affected.

## Security Notes

- **`MCP_AUTH_SECRET` is critical.** Rotate it by updating the env var and restarting. Every session ends: access tokens no longer verify, and refresh tokens issued under the old secret are dropped from the state directory on start, so clients sign in again.
- **The MCP server never handles your Nextcloud password.** You sign in on Nextcloud, so
  Nextcloud's own brute-force protection, password policy and two-factor authentication
  apply unchanged. If Nextcloud is unreachable, sign-ins fail.
- The sign-in page is served over HTTPS (enforced by your reverse proxy). Never run the auth-enabled server without TLS.
- **A sign-in is bound to the browser that started it.** `/authorize` sets a cookie
  (`__Host-aiquila-login` over HTTPS; `HttpOnly`, `SameSite=Lax`), and the sign-in page
  completes only when that cookie comes back, so a flow started by someone else issues no code
  (login CSRF, RFC 6749 §10.12). A script that drives the flow with `curl` must keep cookies
  between `/authorize` and `/auth/flow/…` (`-c` / `-b`).
- **The sign-in page warns about clients that only redirect to this device.** It always
  shows the redirect URI. When every redirect URI a client registered is loopback
  (`127.0.0.1`, `[::1]`, `localhost`), whether by dynamic registration or a Client ID
  Metadata Document, it also says that the application runs on this device, that any
  program here can use that name, and that you should continue only if you started the
  sign-in yourself. A metadata document cannot stop a local process from presenting another
  client's `client_id` and receiving the code on its own loopback port (MCP `2026-07-28`,
  Authorization › Security Considerations › Localhost Redirect URI Risks; RFC 8252 §8.6).
- **Granting access is a decision on Nextcloud's page.** Like any device-style sign-in (see
  RFC 8628 §5.4), someone could start a flow and send you its Nextcloud link. Nextcloud's
  grant page names the requesting device, `AIquila MCP (<client>)`: grant access only to
  a connection you started yourself.
- **`MCP_INTERNAL_TOKEN`** is a static bearer token for service-to-service calls (the
  Nextcloud container calling the MCP container on the Docker network). It bypasses OAuth
  entirely: anyone holding it can call every tool as `NEXTCLOUD_USER`, and it never
  expires. **Deprecated, removed in 1.1.0**, together with per-user MCP grants in the
  Nextcloud app, which then calls the server as each signed-in user
  ([#739](https://github.com/elgorro/aiquila/issues/739)). The server logs a warning at
  startup while it is set, and another on use, at most every 10 minutes with the number
  of uses since the last one. `aiquila_mcp_internal_token_requests_total`
  ([metrics](../monitoring.md#mcp-server-metrics)) counts every use, so you can see
  whether anything still relies on it. It is accepted only on a direct connection from a loopback or private address
  (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `100.64.0.0/10`, `::1`,
  `fc00::/7`) that carries no `Forwarded`, `X-Forwarded-For` or `X-Real-IP` header, so it
  never works through the public reverse proxy. `MCP_INTERNAL_TOKEN_NETWORKS` (comma-separated
  CIDRs or addresses) replaces those ranges. Generate it with `openssl rand -hex 32`, keep it
  out of client configuration, and leave it unset if nothing on the internal network needs it.
- **Browser requests to `/mcp` with an `Origin` header** are refused with `403` unless the
  origin is the `MCP_AUTH_ISSUER` origin or listed in `MCP_CORS_ORIGINS` (MCP Streamable HTTP,
  DNS rebinding protection). Requests without `Origin`, which is every server-side client,
  are unaffected.
- **Nothing on `/mcp` is readable without a token** by default. With `MCP_LAZY_AUTH=true` ([lazy authentication](#lazy-authentication)), tool names, descriptions and input schemas are, along with the server's timezone. No Nextcloud data is exposed either way, but the tool list maps the attack surface for anyone who finds the endpoint. Turn it on only if a client you use needs it.

### Client ID Metadata Documents

A CIMD `client_id` is chosen by whoever starts the flow, and the server fetches it. The
fetch is open to any public HTTPS host and checked as follows:

- The `client_id` must be an `https` URL with a path, without userinfo, fragment or dot
  segments.
- Every address the host resolves to is checked against the special-purpose ranges of
  RFC 6890 (private, loopback, link-local — where cloud metadata services live — CGNAT,
  multicast, IPv4-mapped IPv6 and others). If any one is listed, nothing is fetched. The
  connection goes to the address that passed the check, so a DNS answer that changes
  between check and connect cannot redirect it.
- Redirects are not followed. The response must be `200` with a JSON content type and at
  most 5 KB, and the fetch times out after 5 seconds.
- The document must name itself: its `client_id` must equal the URL exactly. It needs a
  `client_name` and at least one redirect URI, and must not carry a client secret. Only
  public clients (`token_endpoint_auth_method` absent or `none`) are accepted.
- Each redirect URI must share the `client_id` URL's origin, or be a loopback URI
  (`http://127.0.0.1`, `http://localhost`, `http://[::1]` on any port) for native clients.
- Valid documents are cached according to their `Cache-Control` header — 15 minutes when
  it has none, never more than 24 hours. Failures are never cached.

The document's `client_name` is chosen by its author, so the consent page shows the **host
of the `client_id` URL** instead. That host is the part of the client's identity the server
has verified.

A rejected document is logged at `warn` with the reason:

```
[auth] Client ID metadata document rejected  reason="… resolves to a special-purpose address (169.254.169.254)"
```

## Troubleshooting

### `/.well-known/oauth-authorization-server` returns 404

The OAuth router only mounts when `MCP_AUTH_ENABLED=true`. Check the container logs for the "OAuth 2.0 authentication enabled" line. If it's absent, the env var is not being read — verify your `.env` file and restart.

### `/mcp` returns 500 instead of 401 for an expired token

Fixed. Older versions raised a generic error when an access token was invalid or expired,
which the MCP SDK turned into `500 Internal Server Error`. Clients read that as a server
fault rather than a cue to re-authenticate, so the session appeared to hang after a token
aged out. The server now answers `401` with a `WWW-Authenticate` challenge and the client
silently refreshes. Upgrade if you see 500s correlated with the one-hour token lifetime.

### Client shows "unable to connect" or "invalid issuer"

`MCP_AUTH_ISSUER` must exactly match the URL your MCP client uses to reach the server, including scheme and any subdomain. Compare the value in `/.well-known/oauth-authorization-server` → `"issuer"` with the URL you entered in your client.

### The sign-in page does not continue after granting access

- The page reloads itself every few seconds; keep it open while you sign in on Nextcloud
  in the other tab. A sign-in expires after 20 minutes.
- Confirm `NEXTCLOUD_URL` is reachable from inside the container: `make shell` → `curl $NEXTCLOUD_URL/status.php`
- The page must be completed in the browser that opened it. A client that hands the
  authorization URL to a different browser than the one it receives the redirect in breaks
  the cookie binding.

### "Nextcloud sign-in is unavailable"

The server could not start a Login Flow v2: Nextcloud is unreachable from the MCP server, or
answered with an error. Check the log for `Could not start Login Flow v2`.

### The "Open Nextcloud" link points at an internal host

Set `NEXTCLOUD_PUBLIC_URL` to the address browsers use; see [step 2](#2-configure-your-env).
The startup log warns about this case with `NEXTCLOUD_URL host "…" looks internal`.

### `MCP_AUTH_SECRET`, `MCP_CREDENTIAL_KEY` or `MCP_AUTH_ISSUER` missing on startup

The server will exit with a clear error message if either variable is missing when `MCP_AUTH_ENABLED=true`:

```
Error: MCP_AUTH_ISSUER must be set when MCP_AUTH_ENABLED=true
Error: MCP_AUTH_SECRET must be set when MCP_AUTH_ENABLED=true
Error: MCP_CREDENTIAL_KEY must be set when MCP_AUTH_ENABLED=true (openssl rand -hex 64), or MCP_OPENBAO_ADDR to keep the key in OpenBao
```

Set the missing variable in `.env` and restart.

### Claude.ai shows "This connector has no tools available"

Sign-in and `initialize` succeed, but the connector lists no tools. Work through these in
order.

**Ignore a `405` on `GET /mcp`.** The browser console may show a `GET` to
`claude.ai/v1/toolbox/shttp/mcp/…` failing with `405 Method Not Allowed`. That is expected,
not the fault. Protocol `2026-07-28` has no standalone GET stream. For traffic from clients
of earlier revisions, the server SHOULD answer `GET` and `DELETE` on the MCP endpoint with
`405` ([Streamable HTTP, *Backward Compatibility → Earlier Streamable HTTP
Revisions*](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http)),
and AIquila does. Anthropic's [connector troubleshooting
checklist](https://claude.com/docs/connectors/building/troubleshooting) also treats a `401` or
`405` on the MCP path as fine. Leave the reverse proxy, SSE and buffering settings alone on
account of it.

**Check what the server registered.** When the server builds an account's tool list, it
logs which tools it chose and why:

```
[tools] Tool filtering applied  {"tools": …, "source": "…"}
```

| `source` | Meaning |
|----------|---------|
| `app-detection` | Tools for the apps enabled on Nextcloud, detected as the signed-in account |
| `MCP_TOOLS` | The explicit list in `MCP_TOOLS` |
| `instance apps (not signed in)` | An anonymous `tools/list` (see [Lazy authentication](#lazy-authentication)), filtered by the apps an admin's detection last found on the instance |
| `all (not signed in)` | An anonymous `tools/list` before any admin detection; the list narrows once you sign in |
| `all (fallback)` | App detection failed, so every tool was registered. The preceding warning `Could not detect enabled apps` gives the reason |

A large tool list is unlikely to be the cause, because Claude documents no limit on the
number of tools ([size and timeout
limits](https://claude.com/docs/connectors/building/index#design-within-the-size-and-timeout-limits)).
With `all (fallback)`, fix the detection error, or set
`MCP_TOOLS=files,status,search,shares,calendar,contacts,notes` (any list of
[categories](upstream-apis.md)), so you are not debugging two problems at once.

**If the server registered tools, the empty list comes from Claude.ai.** Claude.ai fetches
the tool list and caches it [for up to about six
hours](https://claude.com/docs/connectors/building/files#test-in-claude-code), and that cache
can stay empty or out of date even though the server returns the current list. Try these in
order:

1. If the connector is connected but Claude says in a chat that it has no tools, turn the
   connector off and on in that chat's tools menu and ask again. This is a [known Claude.ai
   issue](https://github.com/anthropics/claude-ai-mcp/issues/1264), and the server receives
   no request while it happens.
2. In Claude.ai, open **Customize** → **Connectors**, select the connector and choose
   **Refresh tools list** from its three-dot menu, then start a new chat. A chat that is
   already open can keep the old list. If that doesn't help, disconnect the connector and
   connect it again.
3. If the list stays empty, remove the connector and add it again with the same URL. Don't
   add a query parameter to the URL to force a fresh connector. AIquila's protected resource
   metadata names the endpoint without a query, and RFC 9728 §3.3 requires the client to
   reject metadata whose `resource` differs from the URL it used. The token endpoint also
   refuses a `resource` carrying that query (RFC 8707 §2), so sign-in fails.
4. If you set `MCP_LAZY_AUTH=true`, remove it and restart. Every request then needs a
   token, so Claude.ai has to finish sign-in before it lists tools. This rules out lazy
   authentication as the cause.

**Report it upstream if no tool list is ever requested.** Watch the server log while you
connect. If `initialize` or `server/discover` arrives but no `tools/list` follows, the
request never left Claude.ai. Report it on
[`anthropics/claude-ai-mcp`](https://github.com/anthropics/claude-ai-mcp/issues) with your
server URL, UTC timestamps and the status codes your reverse proxy logged after `initialize`
and, if Claude.ai showed an error page, the
`ofid_…` reference ID from its URL (`…/settings/connectors?step=start_error&flow_id=ofid_…`).
That ID is what lets Anthropic trace the attempt.

### Client reconnects frequently

Some clients (e.g. Claude.ai) connect from multiple backend IPs. AIquila uses per-request stateless transport — each request is handled independently with no session affinity required, so this is handled automatically.

If you see frequent reconnects, the container may be restarting and clearing in-memory tokens. Check `make logs` for crash/restart cycles.

### Pre-seeded client has no redirect URIs (warning in logs)

If you see:

```
[config] MCP_CLIENT_ID is set but MCP_CLIENT_REDIRECT_URIS is empty
```

Set `MCP_CLIENT_REDIRECT_URIS` to your client's callback URL, or switch to dynamic registration with `MCP_REGISTRATION_ENABLED=true`.
