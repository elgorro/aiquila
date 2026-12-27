// SPDX-License-Identifier: MIT

/**
 * Caching hints (`ttlMs`, `cacheScope`) for the cacheable results the SDK
 * builds itself: `tools/list` and `server/discover`. MCP 2026-07-28, Caching
 * (https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/caching):
 *
 * - Cacheable Results: servers MUST include them on these results. The SDK
 *   defaults to `{ ttlMs: 0, cacheScope: "private" }`, which tells a client
 *   the list is stale the moment it arrives.
 * - Time-to-Live: `ttlMs` is how long the client MAY consider the result
 *   fresh; it MUST be >= 0. It is a hint: the data MAY change before it ends.
 * - Cache Scope: `"public"` only when the response has no user-specific
 *   data; `"private"` caches MUST NOT be shared across authorization
 *   contexts, which is what a list that varies per user needs.
 * - Interaction with Notifications: `listChanged` and `ttlMs` may be given
 *   together; a notification invalidates a still-fresh result.
 *
 * A server instance serves one request, inside that request's identity
 * context, so the hint is chosen per caller.
 */

import type { CacheHint } from '@modelcontextprotocol/server';
import { currentIdentity } from './nc-context.js';
import {
  hasExplicitToolList,
  toolSetExpiresAt,
  toolSetKey,
  USER_CACHE_TTL_MS,
} from './tool-registry.js';
import { STORE_TTL_MS } from './sequences/store.js';

/**
 * TTL for results that change only with the server's configuration or
 * version: `server/discover`, and a tool list MCP_TOOLS fixes for everyone.
 */
export const STATIC_TTL_MS = 60 * 60 * 1000;

/**
 * The hint for this caller's `tools/list`, given the tool names it lists.
 *
 * - MCP_TOOLS set and no sequences: the list is the same for every caller,
 *   signed in or not, so it is `public` for STATIC_TTL_MS.
 * - Otherwise the list depends on who asks (app detection per user, the
 *   user's own sequences, the instance-app list before sign-in), so it is
 *   `private`, and fresh no longer than the caller's cached detection lasts:
 *   - a signed-in user: the time left on their app-detection cache, and at
 *     most the sequence revalidation interval when sequences are listed;
 *   - anonymous: USER_CACHE_TTL_MS, since it follows an admin's detection,
 *     which reruns at that interval. `private` also keeps a client from
 *     reusing it once it signs in, when the list changes;
 *   - the environment account (stdio, no OAuth): its detection never
 *     expires, so STATIC_TTL_MS, or the sequence interval with sequences.
 */
export function toolsListCacheHint(toolNames: ReadonlySet<string>): CacheHint {
  const sequences = toolNames.has('run_sequence');
  if (hasExplicitToolList() && !sequences) return { ttlMs: STATIC_TTL_MS, cacheScope: 'public' };

  const identity = currentIdentity();
  let ttl = STATIC_TTL_MS;
  if (identity?.kind === 'anonymous') {
    ttl = USER_CACHE_TTL_MS;
  } else {
    const expiresAt = toolSetExpiresAt(toolSetKey(identity));
    if (expiresAt !== undefined && Number.isFinite(expiresAt)) {
      ttl = Math.min(ttl, expiresAt - Date.now());
    }
    if (sequences) ttl = Math.min(ttl, STORE_TTL_MS);
  }
  return { ttlMs: Math.max(0, Math.floor(ttl)), cacheScope: 'private' };
}

/**
 * The hint for `server/discover`. Its instructions are a constant; its
 * supported versions, server info and capabilities depend on the configuration
 * and version only: the resources capability follows the file tools, which are
 * core (always listed) unless MCP_TOOLS, the same for everyone, leaves them
 * out. So it is `public`.
 */
export function discoverCacheHint(): CacheHint {
  return { ttlMs: STATIC_TTL_MS, cacheScope: 'public' };
}
