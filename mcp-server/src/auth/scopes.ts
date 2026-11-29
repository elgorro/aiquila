// SPDX-License-Identifier: MIT

/**
 * The one scope the server serves: calling tools at the MCP endpoint. It is
 * advertised in `scopes_supported` and the WWW-Authenticate challenge, and
 * required of every bearer token at /mcp (MCP 2026-07-28, Authorization ›
 * Scope Challenge Handling; RFC 6750 §3.1).
 */
export const MCP_TOOLS_SCOPE = 'mcp:tools';

/** The scopes the endpoint requires of a token. */
export const REQUIRED_SCOPES = [MCP_TOOLS_SCOPE];

/**
 * The scope a grant carries. RFC 6749 §3.3: when the client omits `scope`, the
 * authorization server MUST either use a pre-defined default or fail the
 * request; the default here is `mcp:tools`.
 *
 * Grants issued before scopes were requested were stored with none. They
 * stand for everything the server offered then, so an empty set reads as the
 * default too: such a grant is upgraded on its next refresh rather than
 * refused at the endpoint.
 */
export function grantScopes(scopes: readonly string[] | undefined): string[] {
  return scopes && scopes.length > 0 ? [...scopes] : [...REQUIRED_SCOPES];
}
