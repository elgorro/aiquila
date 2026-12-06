// SPDX-License-Identifier: MIT

// The MCP endpoint as an OAuth protected resource (RFC 6750, RFC 9068,
// RFC 8725). The MCP protocol itself is in mcp-protocol.test.ts.

import { describe, it, expect, beforeAll, afterAll } from 'vitest';
import { _resetMetrics, renderMetrics } from '../../metrics.js';
import { SignJWT } from 'jose';
import {
  startStack,
  register,
  obtainTokens,
  mcp,
  modernBody,
  decodeJwt,
  MODERN,
  type Stack,
} from './harness.js';

let s: Stack;
let clientId: string;
let accessToken: string;
beforeAll(async () => {
  s = await startStack();
  clientId = (await register(s)).client_id;
  accessToken = (await obtainTokens(s, clientId)).access_token;
});
afterAll(() => s.close());

const PROTECTED = () => modernBody(1, 'tools/call', { name: 'run_setup_checks', arguments: {} });

async function status(token: string | undefined, headers: Record<string, string> = {}) {
  const res = await mcp(s, PROTECTED(), { token, headers });
  await res.body?.cancel();
  return res;
}

function sign(claims: Record<string, unknown>, header: Record<string, unknown> = {}) {
  const now = Math.floor(Date.now() / 1000);
  return new SignJWT({
    sub: 'alice',
    client_id: clientId,
    scope: '',
    gid: 'g',
    jti: crypto.randomUUID(),
    iss: s.base,
    aud: s.resource,
    iat: now,
    exp: now + 600,
    ...claims,
  })
    .setProtectedHeader({ alg: 'HS256', typ: 'at+jwt', ...header })
    .sign(new TextEncoder().encode(process.env.MCP_AUTH_SECRET));
}

describe('RFC 6750 — bearer token usage', () => {
  it('§2.1: accepts the token in the Authorization header', async () => {
    expect((await status(accessToken)).status).toBe(200);
  });

  it('§3: a request without a token gets 401 and a Bearer challenge', async () => {
    const res = await status(undefined);
    expect(res.status).toBe(401);
    expect(res.headers.get('www-authenticate')).toMatch(/^Bearer /);
  });

  it('§3.1: an invalid token gets 401 with error="invalid_token"', async () => {
    const res = await status('not-a-token');
    expect(res.status).toBe(401);
    expect(res.headers.get('www-authenticate')).toContain('error="invalid_token"');
  });

  it('§2.3 / OAuth 2.1 §5.2: a token in the query string is not accepted', async () => {
    const res = await fetch(`${s.base}/mcp?access_token=${accessToken}`, {
      method: 'POST',
      headers: {
        'content-type': 'application/json',
        accept: 'application/json, text/event-stream',
        'mcp-protocol-version': MODERN,
        'mcp-method': 'tools/call',
        'mcp-name': 'run_setup_checks',
      },
      body: JSON.stringify(PROTECTED()),
    });
    await res.body?.cancel();
    expect(res.status).toBe(401);
  });

  it('a non-Bearer scheme is not accepted', async () => {
    const res = await status(undefined, { authorization: `Basic ${accessToken}` });
    expect(res.status).toBe(401);
  });

  it('challenges with the scope clients should request', async () => {
    const res = await status(undefined);
    expect(res.headers.get('www-authenticate')).toContain('scope="mcp:tools"');
  });
});

// Without MCP_LAZY_AUTH=true (the default since #1104) the discovery and
// listing methods are protected like any other: RFC 6750 §3 challenge, with
// resource_metadata (RFC 9728 §5.1) so a client can still find the
// authorization server and sign in.
describe('RFC 6750 §3 — every JSON-RPC method needs a token by default', () => {
  it.each([
    ['server/discover', () => modernBody(1, 'server/discover')],
    ['tools/list', () => modernBody(1, 'tools/list')],
    [
      'initialize',
      () => ({
        jsonrpc: '2.0',
        id: 1,
        method: 'initialize',
        params: {
          protocolVersion: '2025-11-25',
          capabilities: {},
          clientInfo: { name: 'rfc', version: '0' },
        },
      }),
    ],
  ])('%s without a token gets 401 and a Bearer challenge', async (_m, body) => {
    const res = await mcp(s, body());
    await res.body?.cancel();
    expect(res.status).toBe(401);
    const challenge = res.headers.get('www-authenticate') ?? '';
    expect(challenge).toMatch(/^Bearer /);
    expect(challenge).toContain(
      `resource_metadata="${s.base}/.well-known/oauth-protected-resource/mcp"`
    );
  });

  it('tools/list with a token is served', async () => {
    const res = await mcp(s, modernBody(1, 'tools/list'), { token: accessToken });
    expect(res.status).toBe(200);
    await res.body?.cancel();
  });
});

// MCP 2026-07-28, Authorization › Scope Challenge Handling › Runtime
// Insufficient Scope Errors, on top of RFC 6750 §3.1.
describe('MCP 2026-07-28 Authorization — scope enforcement', () => {
  it('Runtime Insufficient Scope Errors: a token without mcp:tools gets 403', async () => {
    const narrow = await obtainTokens(s, clientId, { scope: 'mcp:prompts' });
    const res = await status(narrow.access_token);
    expect(res.status).toBe(403);
    const challenge = res.headers.get('www-authenticate') ?? '';
    expect(challenge).toMatch(/^Bearer /);
    expect(challenge).toContain('error="insufficient_scope"');
    expect(challenge).toContain('scope="mcp:tools"');
    expect(challenge).toContain(
      `resource_metadata="${s.base}/.well-known/oauth-protected-resource/mcp"`
    );
  });

  it('RFC 6750 §3.1: the 403 body carries error insufficient_scope', async () => {
    const narrow = await obtainTokens(s, clientId, { scope: 'mcp:prompts' });
    const res = await mcp(s, PROTECTED(), { token: narrow.access_token });
    expect((await res.json()).error).toBe('insufficient_scope');
  });

  it('a token granted mcp:tools among other scopes is accepted', async () => {
    const wide = await obtainTokens(s, clientId, { scope: 'mcp:tools mcp:prompts' });
    expect((await status(wide.access_token)).status).toBe(200);
  });

  it('an access token minted before scopes were requested is not refused for scope', async () => {
    const { payload } = decodeJwt(accessToken);
    const legacy = await sign({ scope: '', gid: payload.gid });
    expect((await status(legacy)).status).toBe(200);
  });

  it('the 401 challenge for an invalid token names the scope too', async () => {
    const res = await status('not-a-token');
    expect(res.headers.get('www-authenticate')).toContain('scope="mcp:tools"');
  });
});

describe('RFC 9068 / RFC 8725 — JWT access tokens', () => {
  it('RFC 9068 §2.1: issued tokens are typed at+jwt', () => {
    expect(decodeJwt(accessToken).header.typ).toBe('at+jwt');
  });

  it('RFC 9068 §2.2: carries iss, exp, aud, sub, client_id, iat, jti', () => {
    const { payload } = decodeJwt(accessToken);
    for (const claim of ['iss', 'exp', 'aud', 'sub', 'client_id', 'iat', 'jti']) {
      expect(payload[claim], claim).toBeDefined();
    }
    expect(payload.client_id).toBe(clientId);
  });

  it('RFC 9068 §2.2.3: scope is a space-separated string', () => {
    expect(typeof decodeJwt(accessToken).payload.scope).toBe('string');
  });

  it('RFC 9068 §4: a JWT without typ at+jwt is rejected', async () => {
    const token = await sign({}, { typ: 'JWT' });
    expect((await status(token)).status).toBe(401);
  });

  it('RFC 8725 §3.1: alg none is rejected', async () => {
    const { payload } = decodeJwt(accessToken);
    const unsigned =
      Buffer.from(JSON.stringify({ alg: 'none', typ: 'at+jwt' })).toString('base64url') +
      '.' +
      Buffer.from(JSON.stringify(payload)).toString('base64url') +
      '.';
    expect((await status(unsigned)).status).toBe(401);
  });

  it('RFC 9068 §4: a token for another audience is rejected', async () => {
    expect((await status(await sign({ aud: 'https://other.example/mcp' }))).status).toBe(401);
  });

  it('RFC 9068 §4: a token from another issuer is rejected', async () => {
    expect((await status(await sign({ iss: 'https://other.example' }))).status).toBe(401);
  });

  it('RFC 9068 §4: an expired token is rejected', async () => {
    const past = Math.floor(Date.now() / 1000) - 3600;
    expect((await status(await sign({ iat: past - 60, exp: past }))).status).toBe(401);
  });

  it('a token signed with another key is rejected', async () => {
    const forged = await new SignJWT(decodeJwt(accessToken).payload)
      .setProtectedHeader({ alg: 'HS256', typ: 'at+jwt' })
      .sign(new TextEncoder().encode('x'.repeat(64)));
    expect((await status(forged)).status).toBe(401);
  });
});

describe('MCP_INTERNAL_TOKEN at the HTTP layer', () => {
  const INTERNAL = 'i'.repeat(64);
  let t: Stack;
  beforeAll(async () => {
    t = await startStack({ MCP_INTERNAL_TOKEN: INTERNAL });
    _resetMetrics();
  });
  afterAll(() => t.close());

  it('is accepted on a direct loopback connection', async () => {
    const res = await mcp(t, modernBody(1, 'tools/list'), { token: INTERNAL });
    await res.body?.cancel();
    expect(res.status).toBe(200);
  });

  it('is an invalid token when the request came through a proxy', async () => {
    const res = await mcp(t, modernBody(1, 'tools/list'), {
      token: INTERNAL,
      headers: { 'x-forwarded-for': '203.0.113.7' },
    });
    await res.body?.cancel();
    expect(res.status).toBe(401);
    expect(res.headers.get('www-authenticate')).toContain('error="invalid_token"');
  });

  it('counts each use by outcome, and nothing for other tokens', async () => {
    const res = await mcp(t, modernBody(1, 'tools/list'), { token: 'not-the-internal-token' });
    await res.body?.cancel();
    const metrics = renderMetrics('test');
    expect(metrics).toContain('aiquila_mcp_internal_token_requests_total{outcome="accepted"} 1');
    expect(metrics).toContain('aiquila_mcp_internal_token_requests_total{outcome="rejected"} 1');
  });
});
