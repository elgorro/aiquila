// SPDX-License-Identifier: MIT

// MCP 2026-07-28, Caching (server/utilities/caching):
// - Cacheable Results: servers MUST include caching hints on complete
//   results of server/discover and tools/list.
// - Time-to-Live: servers MUST provide a ttlMs >= 0; 0 means immediately stale.
// - Cache Scope: "public" only for a response with no user-specific data;
//   "private" caches MUST NOT be shared across authorization contexts, and
//   suit "filtered list results that vary per user".
// - Security Considerations: cacheScope alone MUST NOT be relied on for
//   access control; tools/call is still gated per request.
// The 2025-11-25 handshake has no caching fields.

import { describe, it, expect, beforeAll, afterAll } from 'vitest';
import {
  startStack,
  register,
  obtainTokens,
  mcp,
  modernBody,
  rpcResult,
  LEGACY,
  type Stack,
} from './harness.js';
import { STATIC_TTL_MS } from '../../cache-hints.js';
import { USER_CACHE_TTL_MS } from '../../tool-registry.js';
import { STORE_TTL_MS } from '../../sequences/store.js';

async function result(s: Stack, method: string, token?: string) {
  return (await rpcResult(await mcp(s, modernBody(1, method), { token }))).result;
}

describe('Caching: tool lists that vary per caller (app detection on)', () => {
  let s: Stack;
  let alice: string;
  beforeAll(async () => {
    s = await startStack({ MCP_TOOLS: undefined, MCP_LAZY_AUTH: 'true' });
    s.nc.enabledApps.set('alice', ['notes']);
    alice = (await obtainTokens(s, (await register(s)).client_id)).access_token;
  });
  afterAll(() => s.close());

  it('Cache Scope: a signed-in user\'s tools/list is "private"', async () => {
    const r = await result(s, 'tools/list', alice);
    expect(r.resultType).toBe('complete');
    expect(r.cacheScope).toBe('private');
  });

  it("Time-to-Live: fresh no longer than the user's detection cache and the sequence interval", async () => {
    const r = await result(s, 'tools/list', alice);
    expect(Number.isInteger(r.ttlMs)).toBe(true);
    expect(r.ttlMs).toBeGreaterThan(0);
    // Sequences are core, so they are listed and bound the TTL.
    expect(r.tools.map((t: { name: string }) => t.name)).toContain('run_sequence');
    expect(r.ttlMs).toBeLessThanOrEqual(Math.min(USER_CACHE_TTL_MS, STORE_TTL_MS));
  });

  it('Cache Scope: the anonymous list is "private" too, so it is not reused after sign-in', async () => {
    const r = await result(s, 'tools/list');
    expect(r.cacheScope).toBe('private');
    expect(r.ttlMs).toBe(USER_CACHE_TTL_MS);
  });

  it('Cache Scope: server/discover is the same for everyone, so "public"', async () => {
    const anonymous = await result(s, 'server/discover');
    const signedIn = await result(s, 'server/discover', alice);
    for (const r of [anonymous, signedIn]) {
      expect(r.cacheScope).toBe('public');
      expect(r.ttlMs).toBe(STATIC_TTL_MS);
    }
    const { ttlMs: _a, ...a } = anonymous;
    const { ttlMs: _b, ...b } = signedIn;
    expect(a).toEqual(b);
  });

  it('Security Considerations: a cacheable list does not open tools/call to the anonymous', async () => {
    const res = await mcp(s, modernBody(1, 'tools/call', { name: 'list_notes', arguments: {} }));
    expect(res.status).toBe(401);
    await res.body?.cancel();
  });
});

describe('Caching: a tool list MCP_TOOLS fixes for everyone', () => {
  let s: Stack;
  let token: string;
  beforeAll(async () => {
    s = await startStack({ MCP_TOOLS: 'status,files', MCP_LAZY_AUTH: 'true' });
    token = (await obtainTokens(s, (await register(s)).client_id)).access_token;
  });
  afterAll(() => s.close());

  it('Choosing a Cache Scope: identical for all callers, so "public" with a long TTL', async () => {
    const anonymous = await result(s, 'tools/list');
    const signedIn = await result(s, 'tools/list', token);
    expect(anonymous.tools).toEqual(signedIn.tools);
    for (const r of [anonymous, signedIn]) {
      expect(r.cacheScope).toBe('public');
      expect(r.ttlMs).toBe(STATIC_TTL_MS);
    }
  });

  it('the 2025-11-25 leg carries no caching fields', async () => {
    const res = await fetch(`${s.base}/mcp`, {
      method: 'POST',
      headers: {
        'content-type': 'application/json',
        accept: 'application/json, text/event-stream',
        'mcp-protocol-version': LEGACY,
        authorization: `Bearer ${token}`,
      },
      body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} }),
    });
    const body = await rpcResult(res);
    expect(body.result.tools.length).toBeGreaterThan(0);
    expect(body.result).not.toHaveProperty('ttlMs');
    expect(body.result).not.toHaveProperty('cacheScope');
  });
});

describe('Caching: MCP_TOOLS with sequences', () => {
  let s: Stack;
  let token: string;
  beforeAll(async () => {
    s = await startStack({ MCP_TOOLS: 'status,sequences', MCP_LAZY_AUTH: 'true' });
    token = (await obtainTokens(s, (await register(s)).client_id)).access_token;
  });
  afterAll(() => s.close());

  it('each user\'s sequences are listed, so the list is "private" and follows their revalidation', async () => {
    const r = await result(s, 'tools/list', token);
    expect(r.cacheScope).toBe('private');
    expect(r.ttlMs).toBeLessThanOrEqual(STORE_TTL_MS);
  });
});
