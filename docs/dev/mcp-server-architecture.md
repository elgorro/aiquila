# MCP Server Architecture (Developer Reference)

Technical architecture overview of the AIquila MCP Server for developers working on the codebase.

## Overview

The MCP server is a TypeScript/Node.js implementation of the [Model Context Protocol](https://modelcontextprotocol.io/) that exposes Nextcloud as a set of AI tools. It supports two deployment modes:

- **stdio** — local MCP clients (Claude Desktop, Cursor in stdio mode, etc.)
- **HTTP** — remote/network MCP clients (Claude.ai, Cursor, VS Code, etc.) via Docker or self-hosted

## Technology Stack

- **Runtime**: Node.js 26+
- **Language**: TypeScript 5.8+ (strict mode)
- **Protocol**: Model Context Protocol via the [TypeScript SDK](https://github.com/modelcontextprotocol/typescript-sdk) v2:
  - `@modelcontextprotocol/server` — `McpServer`, stdio transport, OAuth error and wire types
  - `@modelcontextprotocol/node` — `NodeStreamableHTTPServerTransport`
  - `@modelcontextprotocol/express` — `createMcpExpressApp`, `requireBearerAuth`, `mcpAuthMetadataRouter` (serves the discovery documents)
- **Transport**: `StdioServerTransport` or `NodeStreamableHTTPServerTransport`
- **HTTP framework**: Express 5 (via the SDK's `createMcpExpressApp`)
- **Auth**: OAuth 2.1 + PKCE, HS256 JWT via [`jose`](https://github.com/panva/jose)
- **Dependencies**:
  - `express` ^5.x — HTTP framework
  - `jose` ^6.x — JWT signing and verification
  - `express-rate-limit` ^8.x — per-IP limits on the OAuth endpoints
  - `pino` ^10.x — structured JSON logging to stderr
  - `zod` ^4.x — schema validation
- **Dev Tools**: `vitest`, `tsx`, `eslint`, `prettier`

There is no WebDAV, CalDAV or CardDAV library: those requests go through native `fetch`
in `client/` (see [Client Layer](#3-client-layer-client)).

## Project Structure

```
mcp-server/src/
├── index.ts             # Transport selector ($MCP_TRANSPORT)
├── server.ts            # McpServer factory + tool registration
├── instructions.ts      # The server's `instructions` text for server/discover and initialize
├── cache-hints.ts       # ttlMs / cacheScope for tools/list and server/discover (2026-07-28)
├── nc-context.ts        # Per-request Nextcloud identity (AsyncLocalStorage)
├── logger.ts            # pino → stderr
├── transports/
│   ├── stdio.ts         # StdioServerTransport (local MCP clients)
│   ├── http.ts          # createHttpApp(): Express app + MCP handler + auth middleware; startHttp() listens
│   ├── lazy-auth.ts     # Which JSON-RPC methods and tools are served without a token
│   ├── rate-limit.ts    # Per-user tool-call and per-address anonymous rate limits on /mcp
│   └── tool-list-changes.ts # Per-user list_changed for subscriptions/listen streams
├── sequences/
│   ├── definition.ts    # Sequence format, limits, tool names (seq_*, seq_my_*)
│   ├── template.ts      # {{inputs.x}}, {{today+7d}}, {{steps.<id>.result.<path>}}: single pass
│   ├── runner.ts        # Runs the steps as the caller; stop/continue, caps, progress, dryRun
│   ├── builtin.ts       # Built-in sequences
│   ├── store.ts         # Organization and personal sequences from the app, ETag-revalidated
│   ├── budget.ts        # Charges steps to the caller's tool-call rate limit
│   ├── catalog.ts       # sequence-catalog.json for the Nextcloud app (npm run catalog)
│   └── tools.ts         # list_sequences, run_sequence, the per-user seq_* tools
├── auth/
│   ├── router.ts        # Authorization server: metadata, /authorize, /token, /register, /revoke
│   ├── provider.ts      # NextcloudOAuthProvider — sign-in flows, JWT sign/verify, grants
│   ├── login-flow.ts    # Nextcloud Login Flow v2 client, app password check and deletion
│   ├── login-page-css.ts # Stylesheet for the sign-in page, served on its own path
│   ├── cimd.ts          # Client ID Metadata Documents: fetch and validate URL client_ids
│   ├── redirect-uri.ts  # redirect_uri matching (exact, loopback any port)
│   ├── credential-store.ts # Encrypted per-grant app passwords (AES-256-GCM or OpenBao Transit)
│   ├── store.ts         # ClientsStore, CodeStore, RefreshStore, RevocationList
│   ├── state-db.ts      # SQLite state database (node:sqlite) behind the stores
│   └── internal-token.ts # Where MCP_INTERNAL_TOKEN is accepted from; its use warning and counter
├── client/
│   ├── webdav.ts        # Files over WebDAV (RFC 4918) on native fetch
│   ├── caldav.ts        # CalDAV helper (authenticated fetch)
│   ├── ocs.ts           # OCS API (Nextcloud REST)
│   ├── aiquila.ts       # AIquila app client
│   ├── bookmarks.ts     # Bookmarks client
│   ├── mail.ts          # Mail client
│   └── maps.ts          # Maps client
├── tools/
│   ├── types.ts         # getNextcloudConfig (the request's account), shared Zod schemas
│   ├── system/          # files, status, apps, occ, security, tags
│   └── apps/            # tasks, calendar, notes, mail, contacts, bookmarks,
│                        #   cookbook, maps, shares, groups, users, aiquila
└── __tests__/           # vitest unit + integration tests
```

## Transport Layer

Transport is selected at startup via the `MCP_TRANSPORT` environment variable (`stdio` by default).

### Protocol revisions

Both transports are dual-era. They serve MCP [`2026-07-28`](https://modelcontextprotocol.io/specification/2026-07-28), which has no handshake, and the handshake-based revisions up to `2025-11-25`, on the same endpoint or process. The SDK decides the era from how the client opens:

| Client sends | Era | Served as |
|---|---|---|
| A request with `_meta["io.modelcontextprotocol/protocolVersion"]` (and, on HTTP, the matching `MCP-Protocol-Version` / `Mcp-Method` / `Mcp-Name` headers) | modern | `2026-07-28`, statelessly, one request at a time. `server/discover` returns the supported versions, capabilities, server identity and [instructions](#server-instructions) |
| `initialize`, or any request without that `_meta` field | legacy | The revision negotiated by `initialize` (`2025-11-25` or earlier) |

A modern request naming a version the server does not serve gets `400` with `UnsupportedProtocolVersionError` (`-32022`), listing the supported versions. A header that disagrees with the body gets `400` with `HeaderMismatch` (`-32020`). See [Versioning](https://modelcontextprotocol.io/specification/2026-07-28/basic/versioning) and [Streamable HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http) in the specification.

Every server instance comes from the same factory, `createServer()` in `src/server.ts`, so both eras see the same tools.

### stdio (`serveStdio`) — local MCP clients

`serveStdio(() => createServer())` reads the client's opening message and pins the connection to one `McpServer` for the life of the process. A `server/discover` probe or any request with the per-request `_meta` envelope selects `2026-07-28`; an `initialize` handshake selects the negotiated legacy revision, and the connection stays on it. A dual-era client may send `server/discover` first and fall back to `initialize`, in which case the factory runs twice and the probe instance is discarded. JSON-RPC messages flow over stdin/stdout. The tool set is resolved once at startup and cached.

```
MCP Client (e.g. Claude Desktop)
     │
     │  JSON-RPC over stdin/stdout
     ▼
serveStdio (picks the era from the opening message)
     │
     ▼
McpServer (one pinned instance, lifetime = process)
     │
     ▼
Tool handlers → Nextcloud APIs
```

### HTTP (`createMcpHandler`) — remote/network MCP clients

**Per-request stateless** in both eras: every HTTP request gets a fresh `McpServer` from the factory, which is torn down when the response closes.

```typescript
const mcpHandler = toNodeHandler(
  createMcpHandler(() => createServer(), { legacy: 'stateless' })
);
const handleMcpRequest = (req, res) => mcpHandler(req, res, req.body);
```

Key points:
- `createMcpHandler` (from `@modelcontextprotocol/server`) serves `2026-07-28` requests itself and passes legacy ones to its `legacy: 'stateless'` leg: a session-less streamable transport, so no `Mcp-Session-Id` is minted. `'reject'` would cut off every client that still opens with `initialize`
- `toNodeHandler` (from `@modelcontextprotocol/node`) adapts it to Express and forwards `req.auth` (set by `requireBearerAuth`) and the already-parsed `req.body`
- `GET` and `DELETE` on `/mcp` are answered `405` (once auth has passed): there is no standalone SSE stream and no session to end. Long-lived change notifications use `subscriptions/listen` under `2026-07-28`
- **Tool list changes** (`src/transports/tool-list-changes.ts`). App detection runs per signed-in user and is cached for 10 minutes (`src/tool-registry.ts`), so enabling or disabling an app in Nextcloud changes that user's `tools/list`. So does a change to the user's [sequences](#sequences), which are revalidated every 30 seconds:
  - `2026-07-28` requests are told `tools.listChanged: true`. When a re-detection finds a different tool list, or the user's sequences come back with a new `ETag`, `notifications/tools/list_changed` goes to that user's open `subscriptions/listen` streams that asked for `toolsListChanged`, and to no other user's. The handler uses its own event bus, which records each stream's identity when it subscribes
  - While a user has a stream open, their tool list and sequences are checked every minute, so a client holding only the stream still hears of a change. The caches decide whether that reaches Nextcloud. The timer stops when the user's last stream closes
  - The stateless 2025-era leg has no stream to notify on, so it advertises `tools.listChanged: false`. Those clients see changes on their next `tools/list`
  - The anonymous list (`MCP_LAZY_AUTH=true`, no token) is filtered by the instance's enabled apps from the last admin detection (`/ocs/v2.php/cloud/apps?filter=enabled`, an instance-wide list), and is every tool before one. A non-admin's detection is per-user and never feeds it. Each admin re-detection rebuilds it
  - Tool lists are keyed per account (`toolSetKey`) even with `MCP_TOOLS` set, because each user's sequences are their own. With `MCP_TOOLS` set, or for the environment account (stdio, no OAuth, `MCP_INTERNAL_TOKEN`), app detection does not change the list; sequences still can
- **Caching hints** (`src/cache-hints.ts`; MCP `2026-07-28`, Caching). `2026-07-28` results of `tools/list` and `server/discover` carry `ttlMs` and `cacheScope`, chosen per caller because each request gets its own server instance. 2025-era responses carry neither:

  | Result | `cacheScope` | `ttlMs` |
  |---|---|---|
  | `server/discover` | `public` (configuration and version only) | 1 hour |
  | `tools/list`, `MCP_TOOLS` set without `sequences` | `public` (the same for every caller) | 1 hour |
  | `tools/list`, signed-in user | `private` | Time left on the user's 10-minute app-detection cache, at most 30 seconds (the sequence revalidation interval) when sequences are listed |
  | `tools/list`, anonymous | `private`, so a client does not reuse it after sign-in | 10 minutes, the interval of the admin detection it follows |
  | `tools/list`, environment account (stdio, no OAuth) | `private` | 1 hour, or 30 seconds with sequences |

  `listChanged` still invalidates a fresh list on `subscriptions/listen` streams, as the Caching section allows. `cacheScope` is a hint only: every `tools/call` is authorized per request
- No client affinity is required, so distributed clients (e.g. Claude.ai, Cursor) can connect from multiple IPs
- **Rate limit** (MCP `2026-07-28`, Tools › Security Considerations: servers MUST rate limit tool invocations), in `src/transports/rate-limit.ts`. Two fixed one-minute windows, in memory per process:
  - **Tool calls**: `MCP_RATE_LIMIT` (default 300) `tools/call` messages per signed-in Nextcloud user, checked after the bearer token is verified. Each `tools/call` in a legacy JSON-RPC batch counts; other methods do not. All clients of one user share the budget, and other users are unaffected. `MCP_INTERNAL_TOKEN` calls share one budget, as they act as one account. Without OAuth, the key is the client address
  - **Anonymous requests** (`MCP_LAZY_AUTH=true`): `MCP_RATE_LIMIT_ANONYMOUS` (default 60) messages per client address, every method counting. Signed-in users are never keyed by address
  - Over the limit, the request is answered before it reaches the SDK: `429` (RFC 6585 §4) with `Retry-After` in seconds (RFC 9110 §10.2.3), `Cache-Control: no-store`, and a JSON-RPC error with no `id` and code `-32029`. Behind a reverse proxy, set `MCP_TRUST_PROXY` so the client address is the real one, not the proxy's
- The deprecated HTTP+SSE transport (`2024-11-05`) is not served

```
MCP Client (e.g. Claude.ai, Cursor, VS Code)
     │
     │  HTTPS (via Traefik/Caddy)
     ▼
Express app  ──── Bearer auth check (when MCP_AUTH_ENABLED=true)
     │
     ▼  per request:
┌─────────────────────────────┐
│  new McpServer              │
│  new StreamableHTTP         │  ← torn down on response close
│       Transport             │
└─────────────────────────────┘
     │
     ▼
Tool handlers → Nextcloud APIs
```

## Auth Layer

When `MCP_AUTH_ENABLED=true`, the server runs a built-in OAuth 2.1 + PKCE authorization server. Auth is transparent to tool handlers — they always see an already-authenticated context.

### OAuth Flow

```
1. MCP Client  →  GET /.well-known/oauth-authorization-server
                  (discovery: endpoints, capabilities)

2. MCP Client  →  POST /register  (if MCP_REGISTRATION_ENABLED=true)
                  (dynamic client registration — skipped by a client that
                  uses a Client ID Metadata Document URL as its client_id)

3. MCP Client  →  GET /authorize?response_type=code&code_challenge=...
                  (PKCE auth code request; a URL client_id is fetched and
                  validated here, see src/auth/cimd.ts)

4. Server      →  POST {NEXTCLOUD_URL}/index.php/login/v2  (Login Flow v2)
                  200 HTML sign-in page: a link to Nextcloud's login URL, and a
                  meta refresh to /auth/flow/<id>

5. User        →  signs in on Nextcloud (password, 2FA, SSO…) and grants access

6. Browser     →  GET /auth/flow/<id>  (the page reloading itself, with the
                  binding cookie). Server polls Nextcloud; once it answers with
                  {loginName, appPassword}, it reads the uid from
                  /ocs/v2.php/cloud/user with that app password

7. Server      →  302 redirect to client redirect_uri?code=<uuid>&state&iss

8. MCP Client  →  POST /token  {code, code_verifier}
                  (PKCE token exchange)

9. Server      →  {access_token: <HS256 JWT, 1h>, refresh_token: <256-bit random, 30 d>}
                  The app password moves from the code to the grant, encrypted

10. MCP Client →  POST /mcp  Authorization: Bearer <access_token>
                  (verified via requireBearerAuth, then run as the grant's user)
```

### Request identity

Under OAuth every `/mcp` request runs inside an identity context (`src/nc-context.ts`,
`AsyncLocalStorage`) set by `http.ts`:

| Request | Identity | Nextcloud account |
|---|---|---|
| OAuth bearer token | `user` | The grant's app password, decrypted for the request |
| `MCP_INTERNAL_TOKEN` | `service` | `NEXTCLOUD_USER` (deprecated, removed in 1.1.0) |
| Lazy-auth request without a token | `anonymous` | None: `getNextcloudConfig()` throws |

`getNextcloudConfig()` in `tools/types.ts` is the only place credentials come from; every
client builds its `Authorization` header from it (`basicAuth(config)`), and `user` is the uid
for DAV paths while `loginName` authenticates. With OAuth on, a call outside a context throws
instead of falling back to the environment account. stdio, and HTTP with auth off, run without
a context and use `NEXTCLOUD_USER`. A test (`nc-context.test.ts`) fails if any module other
than `tools/types.ts` reads `NEXTCLOUD_USER` or `NEXTCLOUD_PASSWORD`.

Tool detection (`tool-registry.ts`) runs as the same identity and is cached per user. So does
the capabilities read in `client/capabilities.ts`, which detection shares with tools that
[gate a version-dependent parameter](../mcp/development/adding-tools.md#gating-version-dependent-parameters).

### Token Details

| Token | Format | TTL | Storage |
|-------|--------|-----|---------|
| Authorization code | UUID | 5 min | In-memory (`CodeStore`) |
| Access token | HS256 JWT (jose) | 1 hour | Verified by signature, then checked against `RevocationList` by `gid` (grant) and `jti` |
| Refresh token | 256 random bits, base64url | 30 days, sliding (`MCP_REFRESH_TOKEN_TTL`) | `state.db` (`RefreshStore`), keyed by SHA-256 hash — the database holds no usable token |

### Auth Storage

Token state lives in one SQLite database, `state.db` (mode `0600`) in `MCP_AUTH_STATE_DIR`
(default `/app/state`), opened through Node's built-in `node:sqlite` by `StateDb`
(`src/auth/state-db.ts`). It is the source of truth: every change is a single-row write and
every lookup a keyed query, so nothing is rewritten wholesale and memory does not grow with
the number of grants. WAL mode lets several server processes on the same host share the file.

| Table | Store | Holds |
|-------|-------|-------|
| `clients` | `ClientsStore` | Dynamically registered OAuth clients and when each last obtained a token (to the hour). The periodic sweep removes clients that never obtained one, or went idle (`MCP_CLIENT_UNUSED_TTL`, `MCP_CLIENT_IDLE_TTL`) |
| `refresh_tokens` | `RefreshStore` | Refresh tokens, keyed by their SHA-256 hash, with the grant, user, client, scopes, `spent` flag and the fingerprint of the `MCP_AUTH_SECRET` they were issued under |
| `revocations` | `RevocationList` | Revoked grants and access tokens, each kept until the access tokens it covers have expired |
| `credentials` | `CredentialStore` | Each grant's app password, sealed with AES-256-GCM (key: HKDF-SHA-512 over `MCP_CREDENTIAL_KEY`) or by OpenBao Transit; the grant and user ids are the associated data |

The schema is versioned with `PRAGMA user_version`. On first start the JSON files of
earlier versions (`clients.json`, `refresh-tokens.json`, `revoked.json`, `credentials.json`)
are imported in one transaction and deleted. Nothing ever writes state back
in the old format, so a downgrade starts from an empty directory; see
[Upgrades and downgrades](../mcp/oauth.md#upgrades-and-downgrades). When the directory
cannot be written, the server runs on an in-memory database and logs how to fix the volume. A write that fails later (disk full) is logged and skipped
instead of failing the request. The exception is spending a refresh token: whether
it was spent decides between a new token and ending the grant for reuse, so a failed
write there fails the token request with `server_error` and leaves the token
redeemable.

A grant is one sign-in. Its id (`gid` in the access token, `grantId` in the refresh entry)
stays the same across refresh rotations. The grant's app password is checked against
`/ocs/v2.php/cloud/user` on every refresh, after a failed tool call (at most every 30 s), and
otherwise at most every 5 minutes; a `401` (device removed, user disabled or deleted) revokes
the grant. `revokeGrant` is the single place a grant ends, and it deletes the app password in
Nextcloud (`DELETE /ocs/v2.php/core/apppassword`). A periodic sweep ends grants whose
credential expired and deletes the app passwords of codes never redeemed and of flows never
finished.

A refresh token is marked `spent` when exchanged rather than deleted, and kept until it
would have expired. Presenting a spent token revokes its grant (RFC 9700 §4.14.2). Spending
is a conditional update, so of two requests racing to redeem one token, in one process or
two, exactly one wins and the other counts as reuse.

Authorization codes and pending sign-in flows are in-memory only (5 min and 20 min, lost on
restart by design).

### Authorization server

`src/auth/router.ts` implements the endpoints itself rather than through an SDK router:

| Endpoint | Spec | Notes |
|---|---|---|
| `/.well-known/oauth-authorization-server` | RFC 8414 | Built by `buildAuthorizationServerMetadata`, served via `mcpAuthMetadataRouter` |
| `/.well-known/oauth-protected-resource/mcp` | RFC 9728 | Also served at the root path by `http.ts` |
| `/authorize` | RFC 6749 §4.1.1, RFC 7636 | 100 req / 15 min per IP. Errors before `client_id` and `redirect_uri` are verified are a `400` JSON body, never a redirect (§4.1.2.1); afterwards they redirect with `error`, `state` and `iss` (RFC 9207 §2) |
| `/auth/flow/:id` | — | The sign-in page's reload. 600 req / 15 min per IP. Polls Nextcloud at most once per second and issues the code once access is granted. The flow is kept server-side, so the user agent cannot alter `redirect_uri`, the PKCE challenge, state or scope; it completes only with the binding cookie `/authorize` set |
| `/token` | OAuth 2.1 §4.1.3, §10.2; RFC 6749 §6 | 50 req / 15 min per IP. `no-store` + `Pragma: no-cache` (§5.1). `redirect_uri` optional; if sent, must equal the authorization request's. Refresh may narrow, never widen, the granted scope |
| `/register` | RFC 7591 | 20 req / hour per IP. Mounted only with `MCP_REGISTRATION_ENABLED=true` |
| `/revoke` | RFC 7009 | 50 req / 15 min per IP. A refresh token revokes its whole grant (§2.1), an access token only itself. Only tokens issued to the calling client; always `200` |

`resource` (RFC 8707) is optional on `/authorize` and `/token`. When present it must name this
server: the MCP endpoint URL or the server's origin, compared without scheme/host case or a
trailing slash (MCP `2026-07-28`, *Canonical Server URI*). Anything else is `invalid_target`.
Access tokens are always audience-restricted to the MCP endpoint.

Every error, on these endpoints and in the bearer check on `/mcp`, is the SDK's v2
`OAuthError`. Redirect URIs match exactly, except loopback URIs, which match on any port
(RFC 8252 §7.3) — `src/auth/redirect-uri.ts` applies the rule at `/authorize`.

### Client Configuration

Three options for OAuth clients, usable together:

**Client ID Metadata Documents** (on by default; `MCP_CIMD_ENABLED`): the client's
`client_id` is an HTTPS URL serving its metadata. `ClientsStore.getClient` checks the
pre-seeded and registered clients first, then resolves an `https://` id through
`ClientIdDocumentResolver` (`src/auth/cimd.ts`), which guards the fetch against SSRF and
caches valid documents. The checks are listed in
[OAuth setup](../mcp/oauth.md#client-id-metadata-documents).

**Dynamic registration** (any RFC 7591 client):
```
MCP_REGISTRATION_ENABLED=true
MCP_REGISTRATION_TOKEN=<secret>  # optional: gates POST /register with Bearer token
```

Registered redirect URIs must pass `RedirectUriPolicy` (`src/auth/redirect-uri.ts`), gated or
not: `invalid_redirect_uri` otherwise (RFC 7591 §3.2.2). Persisted registrations that no longer
pass are dropped on start.

A gated endpoint rejects registration without `Authorization: Bearer <MCP_REGISTRATION_TOKEN>`,
so every client has to be given the token — for the Nextcloud app that is the per-server
**Registration token** field, see
[OAuth setup](../mcp/oauth.md#connecting-the-nextcloud-app-to-a-gated-server).

**Static pre-seeded client** (for clients that do not support dynamic registration):
```
MCP_CLIENT_ID=<stable-identifier>
MCP_CLIENT_REDIRECT_URIS=<client-callback-url>
# Example: https://claude.ai/api/mcp/auth_callback for Claude.ai / Claude Code
```

## Environment Variables

### Core

| Variable | Required | Default | Notes |
|----------|----------|---------|-------|
| `NEXTCLOUD_URL` | Yes | — | Trailing slash stripped automatically |
| `NEXTCLOUD_PUBLIC_URL` | No | `NEXTCLOUD_URL` | Browser-facing Nextcloud URL for the sign-in link |
| `NEXTCLOUD_USER` | stdio, HTTP without auth | — | With OAuth only used by `MCP_INTERNAL_TOKEN` (deprecated, removed in 1.1.0) |
| `NEXTCLOUD_PASSWORD` | stdio, HTTP without auth | — | Use an app password |
| `MCP_CREDENTIAL_KEY` | With OAuth, unless OpenBao | — | Hex, ≥ 32 bytes (`openssl rand -hex 64`); encrypts stored app passwords |
| `MCP_OPENBAO_ADDR` / `MCP_OPENBAO_TOKEN` | No | — | Keep the credential key in OpenBao Transit instead; see [OAuth](../mcp/oauth.md#keeping-the-key-in-openbao) |
| `MCP_OPENBAO_TRANSIT_MOUNT` / `MCP_OPENBAO_TRANSIT_KEY` | No | `transit` / `aiquila-credentials` | Transit mount and key name |
| `MCP_TRANSPORT` | No | `stdio` | `stdio` or `http` |
| `MCP_MAX_FILE_SIZE` | No | `1073741824` | Max `write_file` content length in UTF-8 bytes (1 GB) |
| `MCP_MAX_EMBEDDED_FILE_SIZE` | No | `20971520` | Largest binary file or image returned as an embedded resource or image block by `read_file`, `get_file_content`, `analyze_image` and `mail_get_attachment`, in bytes (20 MB). A positive integer; any other value falls back to the default |
| `LOG_LEVEL` | No | `info` | `trace` / `debug` / `info` / `warn` / `error` / `fatal` |
| `MCP_OCC_ALLOWLIST` | No | *(built-in)* | Comma-separated allowlist entries for `run_occ` (`cmd` = no arguments, `cmd *` = any) |
| `MCP_TOOLS` | No | *(auto-detect)* | Comma-separated tool categories (see [upstream APIs](../mcp/upstream-apis.md)) and/or tool names to expose. Unset or empty registers the categories whose Nextcloud app is installed |
| `MCP_FACE_TOOLS_ENABLED` | No | `false` | `true` registers the `recognize` category. Face data is biometric data, so the Recognize tools never register through app detection or `MCP_TOOLS` alone; the admin opts in here. See [Recognize tools](../mcp/tools/apps/recognize.md) |
| `MCP_LOCALE` | No | system locale | BCP 47 tag for `localTime` in `get_local_time` (e.g. `sv-SE`) |

### HTTP Transport

| Variable | Required | Default | Notes |
|----------|----------|---------|-------|
| `MCP_PORT` | No | `3339` | Listening port |
| `MCP_HOST` | No | `0.0.0.0` | Bind address |
| `MCP_TRUST_PROXY` | No | `false` | Set to `1` when behind a single reverse proxy |
| `MCP_ALLOWED_HOSTS` | No | — | Comma-separated extra hostnames accepted by DNS rebinding protection (e.g. `mcp` for a Docker service name). The `MCP_AUTH_ISSUER` hostname plus `localhost` / `127.0.0.1` are always allowed |
| `MCP_CORS_ORIGINS` | No | — | Comma-separated extra origins allowed to make cross-origin browser requests. The `MCP_AUTH_ISSUER` origin is allowed by default when auth is enabled. Origins are matched exactly and echoed back — `*` is never sent, because these endpoints are credentialed. A request to `/mcp` with any other `Origin` is answered `403` |
| `MCP_ALLOW_UNAUTHENTICATED` | No | `false` | `true` lets the HTTP transport start without `MCP_AUTH_ENABLED=true`. Development only |
| `MCP_RATE_LIMIT` | No | `300` | `tools/call` and `resources/read` messages per minute per signed-in user (per client address without OAuth). `0` disables |
| `MCP_RATE_LIMIT_ANONYMOUS` | No | `60` | Unauthenticated (lazy-auth) JSON-RPC messages per minute per client address. `0` disables |
| `MCP_METRICS_TOKEN` | No | — | Bearer token for `GET /metrics` (OpenMetrics). Unset, the endpoint answers `404`. See [monitoring](../monitoring.md#mcp-server-metrics) |

### Auth (`MCP_AUTH_ENABLED=true`)

| Variable | Required | Default | Notes |
|----------|----------|---------|-------|
| `MCP_AUTH_ENABLED` | No | `false` | Enable OAuth 2.1 provider |
| `MCP_AUTH_SECRET` | If auth | — | `openssl rand -hex 32` — signs JWT access tokens |
| `MCP_AUTH_ISSUER` | If auth | — | Public HTTPS URL of this server |
| `MCP_LAZY_AUTH` | No | `false` | `true` serves `server/discover`, `initialize`, the `*/list` methods and `get_local_time` without a bearer token. Any other value requires one on every JSON-RPC method |
| `MCP_AUTH_STATE_DIR` | No | `/app/state` | Directory for persisted OAuth state |
| `MCP_REGISTRATION_ENABLED` | No | `false` | Enable dynamic client registration |
| `MCP_REGISTRATION_TOKEN` | No | — | Bearer token to gate `POST /register` |
| `MCP_REDIRECT_ALLOWLIST` | No | — | Extra redirect hosts / `scheme:` entries / `*` for registered clients (`RedirectUriPolicy`) |
| `MCP_REFRESH_TOKEN_TTL` | No | `2592000` | Refresh token lifetime in seconds (30 days), sliding on each rotation |
| `MCP_CLIENT_UNUSED_TTL` | No | `86400` | Seconds a registered client may go without a token before it is removed; `0` = never |
| `MCP_CLIENT_IDLE_TTL` | No | `0` | Seconds after its last token a registered client without a live refresh token is removed; `0` = never |
| `MCP_INTERNAL_TOKEN` | No | — | Deprecated, removed in 1.1.0. Static service-to-service bearer token; accepted only on direct connections from internal addresses. Each use is counted and logged |
| `MCP_INTERNAL_TOKEN_NETWORKS` | No | loopback + private ranges | Comma-separated CIDRs / addresses `MCP_INTERNAL_TOKEN` is accepted from |
| `MCP_CIMD_ENABLED` | No | `true` (`false` when `MCP_REGISTRATION_TOKEN` is set) | Accept Client ID Metadata Document URLs as `client_id` |
| `MCP_CLIENT_ID` | No | — | Pre-seeded static client ID |
| `MCP_CLIENT_REDIRECT_URIS` | No | `""` (empty) | Comma-separated redirect URIs for static client |

## Architecture Layers

### 1. Entry Point (`index.ts`)

Reads `MCP_TRANSPORT` and delegates to `startStdio()` or `startHttp()`. No business logic here.

### 2. Server Factory (`server.ts`)

`createServer()` instantiates an `McpServer` and registers the tools `getFilteredToolSets()` (`tool-registry.ts`) returns for the current account. Called once per connection (stdio) or once per request (HTTP). Its `toolsListChanged` option sets the `tools.listChanged` capability; HTTP passes `true` for `2026-07-28` requests and `false` for the 2025-era leg.

#### Server instructions

The `server/discover` and `initialize` results carry the same `instructions` (MCP `2026-07-28`, [Discovery](https://modelcontextprotocol.io/specification/2026-07-28/server/discover)): guidance for the model that no single tool description can give. Clients may add it to the model's context:

```text
AIquila gives access to a Nextcloud account: files and the account's Nextcloud apps. Every tool acts as that account, with its permissions.
- File paths start at the account's Nextcloud root, e.g. /Documents/report.pdf.
- To find something when you do not know which app holds it, start with unified_search, then use the tools of that app.
- Before working with relative dates such as "tomorrow", call get_local_time. It returns the server's clock and time zone, which may differ from the user's.
- Tools are listed only for apps enabled for the account, and an administrator can limit them further. If a tool is missing, say that the feature is not available here.
- Tools that delete, overwrite, send or share act at once: the server asks for no confirmation and cannot undo them. Be sure the user wants the action first.
```

To change it, edit `SERVER_INSTRUCTIONS` in `src/instructions.ts` and the copy above. Two rules apply:

- **Nothing about the instance, its configuration or its users.** With `MCP_LAZY_AUTH=true` it is served before sign-in, and `server/discover` is cached as `public`. It is a constant, the same for every caller.
- **Short.** It is sent with every `server/discover` and `initialize`, and clients may add it to every conversation. A test caps its length and checks that the tools it names exist.

### 3. Client Layer (`client/`)

Infrastructure adapters for each Nextcloud API surface:

| File | Pattern | Used by |
|------|---------|---------|
| `webdav.ts` | Stateless client per call | files, text, cookbook, office, comments |
| `caldav.ts` | Functional helper | tasks, calendar |
| `ocs.ts` | Functional helper | system tools |
| `mail.ts`, `maps.ts`, etc. | Functional helpers | app tools |

All of them are stateless. `getWebDAVClient()` binds the request's account and returns
the Files operations (PROPFIND, GET, PUT, DELETE, MKCOL, COPY, MOVE). Its requests go
through `fetchCalDAV()` like every other DAV call, so authentication, trace logging and
redirect handling live in one place, and a signed-in user's app password is never cached
beyond the call. Node's `fetch` keeps connections alive by itself. Multistatus responses
are parsed with namespace-prefix-tolerant patterns rather than an XML library, and
`src/__tests__/rfc/webdav.test.ts` holds the RFC 4918 cases.

### 4. Tool Layer (`tools/`)

Each tool module exports an array of tool definitions. Tools call client layer functions; they do not manage connections directly.

A tool may declare an `outputSchema` (a `z.object`, never another root type, since the 2025-era revisions require an object). It then returns every success through `structuredResult(schema, data, text)` from `src/tools/structured.ts`. That helper parses `data` through the schema, so fields the schema does not know are dropped instead of failing `additionalProperties: false` in the client. It puts the prose first and the JSON last, and sets `structuredContent`. Keep only identifiers required, and fill the other fields through the `str`/`int`/`bool` coercers so an upstream gap becomes `null`, not an error. The SDK rejects a success without `structuredContent` and skips the check for `isError` results. `src/__tests__/structured-results.test.ts` pins the list of such tools, and `src/__tests__/helpers/structured.ts` checks a result against its schema. Which tools return structured content is listed in [Structured results](../mcp/README.md#structured-results).

```typescript
export const myTool = {
  name: 'tool_name',
  description: 'What it does',
  inputSchema: z.object({ ... }),
  handler: async (args) => {
    // call client layer
    return { content: [{ type: 'text', text: '...' }] };
  },
};
```

### Sequences

`src/sequences/` turns predefined tool chains into tools; the behaviour is documented in
[Sequences](../mcp/tools/apps/sequences.md). The `sequences` registry entry holds the two
fixed tools, `list_sequences` and `run_sequence`. After the registry tools, `createServer()`
registers the caller's pinned sequences as `seq_*` / `seq_my_*` tools, in a fixed order.
`tool-registry.ts` hands the sequence module the caller's filtered tool set through
`configureSequences()`, so `sequences/` imports nothing from the registry.

- **Runner** (`runner.ts`). Only tools in the caller's own set run. Each step's arguments are
  resolved from the templates, then parsed with that tool's Zod schema, and the handler is
  called inside the request's identity context. Steps after the first are charged to the
  caller's tool-call rate limit (`budget.ts`; the HTTP transport passes the limiter for the
  request).
- **Store** (`store.ts`). `GET /api/sequences/effective` of the AIquila app, per account,
  revalidated with `If-None-Match` after 30 seconds. A changed `ETag` notifies
  `onSequencesChange` listeners. Every row is parsed again (`SequenceDefinitionSchema`,
  `checkTemplates`), so one the app should have refused is dropped, not run. Anonymous
  callers, and accounts without the app, get the built-ins only.
- **Catalog** (`catalog.ts`). `npm run catalog` writes `nextcloud-app/lib/Resources/sequence-catalog.json`,
  which the app validates and edits against. `sequence-catalog.test.ts` fails when the
  committed file is stale.

### 5. Auth Layer (`auth/`)

`router.ts` holds the authorization server endpoints and `provider.ts` the grant logic behind them (`NextcloudOAuthProvider`). `verifyAccessToken` throws the v2 `OAuthError` with code `invalid_token`, which `requireBearerAuth` turns into a 401 challenge (RFC 6750 §3.1); any other error becomes a 500. The provider is instantiated once and shared for the lifetime of the HTTP process. Individual stores (`ClientsStore`, `CodeStore`, `RefreshStore`) manage state independently.

## Data Flow Examples

### stdio (local MCP client)

```
User message → MCP client → tools/call JSON-RPC
  → stdin → StdioServerTransport → McpServer
  → tool handler → Nextcloud API
  → response → McpServer → StdioServerTransport → stdout
  → MCP client → user
```

### HTTP + OAuth (remote MCP client)

```
MCP client → HTTPS → Express router
  → requireBearerAuth (verify HS256 JWT)
  → createMcpHandler → per-request McpServer (modern or legacy leg)
  → tool handler → Nextcloud API
  → response → transport → HTTP response
  → (server + transport torn down on connection close)
```

## Error Handling

Three levels:

1. **Tool handler** — catches domain errors (WebDAV 404, auth failure, etc.) and returns `{ isError: true }` to Claude
2. **Server** — catches unexpected exceptions from tool handlers
3. **Main** — catches fatal startup errors (`process.exit(1)`)

All errors are logged via pino before being surfaced.

## Security

- **Credentials** — under OAuth, each user's own app password from Login Flow v2, encrypted at rest; the environment account for stdio. Never logged
- **Input validation** — Zod schemas on all tool inputs; prevents injection via type enforcement
- **OAuth/JWT** — PKCE enforced; access tokens are short-lived (1h) `at+jwt` JWTs whose type, signature, issuer and audience are verified by `jose`; the internal service token (`MCP_INTERNAL_TOKEN`) is compared with `timingSafeEqual` and accepted only on direct connections from internal addresses (`src/auth/internal-token.ts`)
- **HTTPS** — enforced by the reverse proxy (Traefik/Caddy); the MCP container itself serves plain HTTP internally
- **Rate limiting** — the OAuth endpoints are limited per client IP; `/mcp` limits tool calls per signed-in user and unauthenticated requests per client IP (see [HTTP](#http-createmcphandler--remotenetwork-mcp-clients)); password guessing is Nextcloud's to throttle, since users sign in there
- **Metrics** — `GET /metrics` (`src/metrics.ts`) is off unless `MCP_METRICS_TOKEN` is set, compared with `timingSafeEqual`; labels never carry a user or path ([Monitoring](../monitoring.md#mcp-server-metrics))
- **DNS rebinding** — `allowedHosts` derived from `MCP_AUTH_ISSUER` hostname; `localhost`/`127.0.0.1` always allowed for health checks. A request to `/mcp` whose `Origin` is not an allowed CORS origin gets `403`

## Logging

Structured JSON via [pino](https://getpino.io/), always to **stderr** (stdout is reserved for the MCP protocol in stdio mode).

```typescript
// src/logger.ts
export const logger = pino({ level: process.env.LOG_LEVEL ?? 'info' }, process.stderr);
```

| Level | Use case |
|-------|----------|
| `trace` / `debug` | Development, deep tracing |
| `info` | Default — startup, login, token events |
| `warn` | Auth failures, misconfiguration |
| `error` / `fatal` | Unexpected exceptions, fatal config errors |

Example output:
```json
{"level":30,"time":1700000000000,"msg":"[token] Access token issued","user":"alice","client":"claude-desktop"}
```

## Testing

```bash
cd mcp-server && npm test   # vitest unit tests
```

Tests live in `src/__tests__/`. Coverage includes:
- Auth provider (token sign/verify, code exchange, refresh rotation)
- Auth stores (persistence, TTL expiry)
- Transport setup (stdio + HTTP)
- Tool handlers (mocked clients)
- RFC conformance (`src/__tests__/rfc/`) — the real HTTP app from `createHttpApp()` against a
  fake Nextcloud: authorization server metadata (RFC 8414, 9728), the authorization and token
  endpoints (RFC 6749, 7636, 8707, 9207, 8252, 9700, OAuth 2.1), registration (RFC 7591),
  revocation (RFC 7009), bearer tokens (RFC 6750, 9068, 8725), and the iCalendar / vCard the
  tools write (RFC 5545, 6350). `multi-user-grants.test.ts` checks one client holding several
  users' grants at once: each acts as its own user, rotates on its own, and ends without
  affecting the others. Each `describe` cites the section it checks
- MCP protocol conformance (`src/__tests__/rfc/mcp-protocol.test.ts`) — the same harness against
  the MCP specification revision the server negotiates: Streamable HTTP, the Overview's `_meta`,
  result and error-code rules, `server/discover` and the handshake, Tools, and Subscriptions. One
  `describe` per spec page, each test naming its section, so an SDK upgrade that changes wire
  behaviour turns a test red
- Metrics (`src/__tests__/metrics.test.ts`) — the OpenMetrics exposition and `GET /metrics`

End-to-end tests are in `docker/standalone/scripts/`:
- `test-oauth.sh` — full OAuth 2.1 flow against a live server, including refresh rotation, revocation and reuse detection
- `test-tools.sh` — exercises core MCP tools against real Nextcloud
- `test-mcp-protocol.sh` — asserts on the `initialize` and `tools/list` responses
- `mcp-auth.sh` — shared by the three: loads `.env` (or the environment) and signs in through OAuth PKCE

## Build & Deployment

### Development

```bash
npm run dev                       # hot reload via tsx (stdio)
MCP_TRANSPORT=http npm run dev    # HTTP on :3339
```

### Production

```bash
npm run build   # TypeScript → dist/
```

Docker is the standard production deployment. See `docker/standalone/` (HTTP + OAuth, external Nextcloud) or `hetzner/docker/` for cloud provisioning.

## References

- [MCP TypeScript SDK](https://github.com/modelcontextprotocol/typescript-sdk)
- [Model Context Protocol spec](https://modelcontextprotocol.io/)
- [WebDAV RFC 4918](https://tools.ietf.org/html/rfc4918)
- [CalDAV RFC 4791](https://tools.ietf.org/html/rfc4791)
- [Zod Documentation](https://zod.dev/)
