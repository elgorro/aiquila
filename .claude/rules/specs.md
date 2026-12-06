---
paths:
  - "mcp-server/src/auth/**"
  - "mcp-server/src/transports/**"
  - "mcp-server/src/server.ts"
  - "mcp-server/src/index.ts"
  - "mcp-server/src/nc-context.ts"
  - "mcp-server/src/client/{caldav,webdav}.ts"
  - "mcp-server/src/tools/{dav-utils,vcard}.ts"
  - "mcp-server/src/tools/apps/{calendar,calendar-rooms,contacts,tasks}.ts"
  - "mcp-server/src/__tests__/rfc/**"
  - "mcp-server/src/__tests__/auth/**"
  - "docs/mcp/oauth.md"
  - "docker/standalone/scripts/test-oauth.sh"
  - "nextcloud-app/openapi*.json"
---

# Protocols and formats: verify against the spec

**Check protocol and format behaviour against the RFC itself**, when writing, reviewing or
documenting it. Don't rely on memory, blog posts, library docs, or how Nextcloud or a client
happens to behave. Read the normative text on [rfc-editor.org](https://www.rfc-editor.org/)
and check its errata and any RFC that obsoletes or updates it.

| Area | RFCs |
|---|---|
| OAuth / auth | 6749 (OAuth 2.0), 7636 (PKCE), 6750 (Bearer), 8414 (AS metadata), 7591 (dynamic client registration), 9728 (protected resource metadata), 8707 (resource indicators), 7519 (JWT), 7009 (revocation), 9207 (`iss` in the authorization response), 8252 (native apps), 9700 (security BCP) |
| HTTP / WebDAV | 9110 (HTTP semantics, incl. conditional requests; obsoletes 7232), 4918 (WebDAV) |
| Calendar / contacts | 5545 (iCalendar), 4791 (CalDAV), 6350 (vCard 4.0), 2426 (vCard 3.0, obsoleted by 6350 but still sent by clients), 6352 (CardDAV) |
| Other | 5646 (BCP 47 language tags), 2119 / 8174 (MUST / SHOULD keywords) |
| API description | OpenAPI 3.1.0 (not an RFC: [spec.openapis.org/oas/v3.1.0](https://spec.openapis.org/oas/v3.1.0)), JSON Schema 2020-12 |

- Read MUST / SHOULD / MAY per RFC 2119. A SHOULD is not optional without a reason.
- Cite the RFC and section in the code comment or PR description where behaviour depends on
  it (e.g. `RFC 6749 §5.2`), so reviewers can check the same text.
- Where the MCP specification or Nextcloud deviates from or profiles an RFC, verify against
  that spec revision too and note the deviation.
- Protocol behaviour gets a test in `mcp-server/src/__tests__/rfc/` citing its section.

## OAuth 2.1

The MCP server's authorization server implements **OAuth 2.1**, currently
[`draft-ietf-oauth-v2-1-17`](https://datatracker.ietf.org/doc/draft-ietf-oauth-v2-1/). It
consolidates 6749, 7636, 6750, 8252 and 9700, and where it changes 6749 the draft wins. In
particular: PKCE S256 on every code, no implicit or password grant, exact redirect matching
(loopback any port), one-time-use refresh tokens with reuse detection, and an optional
`redirect_uri` at the token endpoint (§10.2: still enforced when an OAuth 2.0 client sends
it). Before relying on it, check the datatracker for a newer draft or the published RFC and
update the revision here.

Auth is the MCP authorization spec on top of the OAuth RFCs. Check both. After an auth
change, run `docker/standalone/scripts/test-oauth.sh` against the standalone stack
(`.claude/rules/docker.md`).

## MCP protocol

The MCP specification is not an RFC, but the same rule applies: verify against the
published revision, not memory. The latest revision is **`2026-07-28`**
(<https://modelcontextprotocol.io/specification/2026-07-28>). It drops the `initialize`
handshake: each request carries its version in `_meta`
(`io.modelcontextprotocol/protocolVersion`, mirrored in the `MCP-Protocol-Version` header),
and `server/discover` lists supported versions. Revisions up to `2025-11-25` use the
handshake.

- Before relying on a revision, check
  <https://modelcontextprotocol.io/specification/versioning> for a newer **Current** one,
  and update the revision here when it changes.
- Check which revisions the installed SDK actually negotiates
  (`grep -h "PROTOCOL_VERSION.* = " mcp-server/node_modules/@modelcontextprotocol/core/dist/*.mjs`).
  That can lag the latest spec, and the behaviour you implement must match the revision
  being negotiated.
