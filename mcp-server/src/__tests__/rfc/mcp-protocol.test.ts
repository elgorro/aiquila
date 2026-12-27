// SPDX-License-Identifier: MIT

// MCP protocol conformance, revision 2026-07-28, with the 2025-11-25
// handshake still served. One describe per spec page; each test names the
// section it checks. https://modelcontextprotocol.io/specification/2026-07-28
//
// Known deviation: with a loopback bind the SDK's own guards answer a bad
// Origin and GET/DELETE with JSON-RPC code -32000, a sub-range new
// implementations SHOULD NOT use (Overview › Error Codes). Reported upstream
// as modelcontextprotocol/typescript-sdk#3185; until it changes there these
// tests assert the HTTP status, not the code.

import { describe, it, expect, beforeAll, afterAll } from 'vitest';
import {
  startStack,
  register,
  obtainTokens,
  mcp,
  modernBody,
  rpcResult,
  sseMessages,
  MODERN,
  LEGACY,
  type Stack,
} from './harness.js';
import { TOOL_REGISTRY } from '../../tool-registry.js';
import { SERVER_INSTRUCTIONS } from '../../instructions.js';

let s: Stack;
let token: string;
// Every JSON-RPC error code the server answered with in this file, for the
// Error Codes checks at the end.
const seenCodes: number[] = [];

beforeAll(async () => {
  // files adds tools with required arguments, for the input-schema check.
  s = await startStack({ MCP_TOOLS: 'status,files', MCP_LAZY_AUTH: 'true' });
  token = (await obtainTokens(s, (await register(s)).client_id)).access_token;
});
afterAll(() => s.close());

/** rpcResult, recording the error code if there is one. */
async function rpc(res: Response): Promise<any> {
  const body = await rpcResult(res);
  if (typeof body?.error?.code === 'number') seenCodes.push(body.error.code);
  return body;
}

/** POSTs a raw message with exactly the given headers (plus content type). */
function post(body: unknown, headers: Record<string, string>): Promise<Response> {
  return fetch(`${s.base}/mcp`, {
    method: 'POST',
    headers: {
      'content-type': 'application/json',
      accept: 'application/json, text/event-stream',
      ...headers,
    },
    body: JSON.stringify(body),
  });
}

const authed = { authorization: '' };
beforeAll(() => {
  authed.authorization = `Bearer ${token}`;
});

function initialize(headers: Record<string, string> = {}): Promise<Response> {
  return post(
    {
      jsonrpc: '2.0',
      id: 1,
      method: 'initialize',
      params: {
        protocolVersion: LEGACY,
        capabilities: {},
        clientInfo: { name: 'rfc-test', version: '1.0' },
      },
    },
    headers
  );
}

describe('Streamable HTTP (basic/transports/streamable-http)', () => {
  it('Security: a present Origin that is not allowed gets 403', async () => {
    const res = await mcp(s, modernBody(1, 'tools/list'), {
      headers: { origin: 'https://evil.example' },
    });
    await res.body?.cancel();
    expect(res.status).toBe(403);
  });

  it('Security: the issuer origin is an allowed Origin', async () => {
    const res = await mcp(s, modernBody(1, 'tools/list'), {
      headers: { origin: new URL(s.base).origin },
    });
    await res.body?.cancel();
    expect(res.status).toBe(200);
  });

  it('Security: a Host header that is not allowed is refused (DNS rebinding)', async () => {
    const { request } = await import('node:http');
    const port = new URL(s.base).port;
    const code = await new Promise<number>((resolve, reject) => {
      const req = request(
        {
          host: '127.0.0.1',
          port,
          path: '/mcp',
          method: 'POST',
          headers: {
            host: `rebind.example:${port}`,
            'content-type': 'application/json',
            accept: 'application/json, text/event-stream',
            'mcp-protocol-version': MODERN,
            'mcp-method': 'tools/list',
          },
        },
        (res) => {
          res.resume();
          resolve(res.statusCode ?? 0);
        }
      );
      req.on('error', reject);
      req.end(JSON.stringify(modernBody(1, 'tools/list')));
    });
    expect(code).toBe(403);
  });

  it('Sending Messages: a request is answered as application/json or text/event-stream', async () => {
    const res = await mcp(s, modernBody(1, 'tools/list'));
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type')).toMatch(/^(application\/json|text\/event-stream)/);
    expect(Array.isArray((await rpc(res)).result.tools)).toBe(true);
  });

  it('Sending Messages: an accepted notification gets 202 and no body', async () => {
    const res = await post(
      { jsonrpc: '2.0', method: 'notifications/initialized' },
      { 'mcp-protocol-version': LEGACY }
    );
    expect(res.status).toBe(202);
    expect(await res.text()).toBe('');
  });

  it('Protocol Version Header: a header that disagrees with _meta is 400 -32020', async () => {
    const res = await mcp(s, modernBody(1, 'tools/list'), {
      headers: { 'mcp-protocol-version': LEGACY },
    });
    expect(res.status).toBe(400);
    expect((await rpc(res)).error.code).toBe(-32020);
  });

  it('Protocol Version Header: an unsupported version is 400 -32022 with data.supported', async () => {
    const body = modernBody(1, 'tools/list');
    body.params._meta['io.modelcontextprotocol/protocolVersion'] = '1999-01-01';
    const res = await mcp(s, body, { headers: { 'mcp-protocol-version': '1999-01-01' } });
    expect(res.status).toBe(400);
    const { error } = await rpc(res);
    expect(error.code).toBe(-32022);
    expect(error.data.supported).toContain(MODERN);
  });

  it('Protocol Version Header: an unknown method is 404 -32601', async () => {
    const res = await mcp(s, modernBody(1, 'no/such/method'), { token });
    expect(res.status).toBe(404);
    expect((await rpc(res)).error.code).toBe(-32601);
  });

  it('Standard Request Headers: a missing Mcp-Method is 400 -32020', async () => {
    const res = await post(modernBody(1, 'tools/list'), {
      'mcp-protocol-version': MODERN,
      ...authed,
    });
    expect(res.status).toBe(400);
    expect((await rpc(res)).error.code).toBe(-32020);
  });

  it('Standard Request Headers: a missing Mcp-Name on tools/call is 400 -32020', async () => {
    const res = await post(modernBody(1, 'tools/call', { name: 'system_status', arguments: {} }), {
      'mcp-protocol-version': MODERN,
      'mcp-method': 'tools/call',
      ...authed,
    });
    expect(res.status).toBe(400);
    expect((await rpc(res)).error.code).toBe(-32020);
  });

  it('Server Validation: an Mcp-Method that disagrees with the body is rejected', async () => {
    const res = await mcp(s, modernBody(1, 'tools/call', { name: 'system_status' }), {
      token,
      headers: { 'mcp-method': 'tools/list' },
    });
    expect(res.status).toBe(400);
    expect((await rpc(res)).error.code).toBe(-32020);
  });

  it('Backward Compatibility: GET and DELETE are 405', async () => {
    for (const method of ['GET', 'DELETE']) {
      const res = await fetch(`${s.base}/mcp`, {
        method,
        headers: { ...authed, accept: 'text/event-stream' },
      });
      await res.body?.cancel();
      expect(res.status, method).toBe(405);
    }
  });

  it('Backward Compatibility: Mcp-Session-Id and Last-Event-ID are ignored', async () => {
    const res = await mcp(s, modernBody(1, 'tools/list'), {
      headers: { 'mcp-session-id': 'made-up-session', 'last-event-id': '42' },
    });
    expect(res.status).toBe(200);
    expect(res.headers.get('mcp-session-id')).toBeNull();
    expect(Array.isArray((await rpc(res)).result.tools)).toBe(true);
  });

  it('Backward Compatibility: no session id is minted, not even on initialize', async () => {
    const res = await initialize();
    expect(res.status).toBe(200);
    expect(res.headers.get('mcp-session-id')).toBeNull();
    await res.body?.cancel();
  });
});

describe('Overview (basic/index)', () => {
  it('_meta: a request without clientCapabilities is 400 -32602', async () => {
    const body = modernBody(1, 'tools/list');
    delete (body.params._meta as Record<string, unknown>)[
      'io.modelcontextprotocol/clientCapabilities'
    ];
    const res = await mcp(s, body);
    expect(res.status).toBe(400);
    expect((await rpc(res)).error.code).toBe(-32602);
  });

  it('Result Responses: every result carries resultType', async () => {
    for (const method of ['server/discover', 'tools/list']) {
      const { result } = await rpc(await mcp(s, modernBody(1, method), { token }));
      expect(typeof result.resultType, method).toBe('string');
    }
    const call = await rpc(
      await mcp(s, modernBody(1, 'tools/call', { name: 'get_local_time', arguments: {} }))
    );
    expect(typeof call.result.resultType).toBe('string');
  });

  it('Result Responses: _meta carries io.modelcontextprotocol/serverInfo (SHOULD)', async () => {
    const { result } = await rpc(await mcp(s, modernBody(1, 'tools/list')));
    expect(result._meta['io.modelcontextprotocol/serverInfo'].name).toBe('aiquila');
  });
});

describe('Discovery (server/discover) and Versioning (basic/lifecycle)', () => {
  it('server/discover answers with supportedVersions, capabilities, ttlMs and cacheScope', async () => {
    const { result } = await rpc(await mcp(s, modernBody(1, 'server/discover')));
    expect(result.supportedVersions).toContain(MODERN);
    expect(result.capabilities.tools).toBeDefined();
    expect(typeof result.ttlMs).toBe('number');
    expect(typeof result.cacheScope).toBe('string');
  });

  it('server/discover is served without a token', async () => {
    const res = await mcp(s, modernBody(1, 'server/discover'));
    expect(res.status).toBe(200);
    await res.body?.cancel();
  });

  it('an initialize still negotiates a handshake revision on the same endpoint', async () => {
    const res = await initialize();
    expect(res.status).toBe(200);
    expect((await rpc(res)).result.protocolVersion).toBe(LEGACY);
  });

  it('DiscoverResult: instructions are the same on both legs, with and without a token', async () => {
    const results = [
      await rpc(await mcp(s, modernBody(1, 'server/discover'))),
      await rpc(await mcp(s, modernBody(1, 'server/discover'), { token })),
      await rpc(await initialize()),
      await rpc(await initialize(authed)),
    ];
    expect(results.map((r) => r.result.instructions)).toEqual(
      Array(results.length).fill(SERVER_INSTRUCTIONS)
    );
  });

  it('DiscoverResult: instructions are short and name only tools that exist', () => {
    expect(SERVER_INSTRUCTIONS.length).toBeLessThanOrEqual(1500);
    const names = new Set(TOOL_REGISTRY.flatMap((entry) => entry.tools.map((t) => t.name)));
    const mentioned = SERVER_INSTRUCTIONS.match(/\b[a-z]+(?:_[a-z]+)+\b/g) ?? [];
    expect(mentioned.length).toBeGreaterThan(0);
    for (const name of mentioned) expect(names, name).toContain(name);
  });
});

describe('Tools (server/tools)', () => {
  const list = async (t?: string) =>
    (await rpc(await mcp(s, modernBody(1, 'tools/list'), { token: t }))).result.tools.map(
      (tool: { name: string }) => tool.name
    );

  it('Capabilities: tools/list is in the same order on repeated calls (SHOULD)', async () => {
    const first = await list(token);
    expect(first.length).toBeGreaterThan(0);
    expect(await list(token)).toEqual(first);
  });

  it('Capabilities: the list does not vary per connection', async () => {
    // Each request is its own connection and server instance here.
    const lists = await Promise.all([list(token), list(token), list(token)]);
    expect(lists[1]).toEqual(lists[0]);
    expect(lists[2]).toEqual(lists[0]);
  });

  it('Tool Names: every registered name is 1-128 chars of [A-Za-z0-9_.-] and unique', () => {
    const names = TOOL_REGISTRY.flatMap((entry) => entry.tools.map((t) => t.name));
    expect(names.length).toBeGreaterThan(0);
    for (const name of names) expect(name, name).toMatch(/^[A-Za-z0-9_.-]{1,128}$/);
    expect(new Set(names).size).toBe(names.length);
  });

  it('Error Handling: an unknown tool is a protocol error (-32602)', async () => {
    const res = await mcp(s, modernBody(1, 'tools/call', { name: 'no_such_tool', arguments: {} }), {
      token,
    });
    const body = await rpc(res);
    expect(body.error.code).toBe(-32602);
    expect(body.result).toBeUndefined();
  });

  it('Error Handling: arguments that fail the input schema are a result with isError', async () => {
    const res = await mcp(
      s,
      modernBody(1, 'tools/call', { name: 'read_file', arguments: { path: 42 } }),
      { token }
    );
    const body = await rpc(res);
    expect(body.error).toBeUndefined();
    expect(body.result.isError).toBe(true);
  });
});

describe('Subscriptions (basic/patterns/subscriptions)', () => {
  it('notifications/subscriptions/acknowledged is the first message and carries the id', async () => {
    const res = await mcp(
      s,
      modernBody(7, 'subscriptions/listen', { notifications: { toolsListChanged: true } }),
      { token }
    );
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type')).toMatch(/^text\/event-stream/);
    const stream = sseMessages(res);
    const first = await stream.waitFor(() => true);
    await stream.cancel();
    expect(first.method).toBe('notifications/subscriptions/acknowledged');
    expect(first.params._meta['io.modelcontextprotocol/subscriptionId']).toBe(7);
  });
});

describe('Overview (basic/index) › Error Codes', () => {
  // Runs last: checks the codes every test above was answered with.
  it('nothing in -32020..-32099 is emitted except the three defined codes', () => {
    expect(seenCodes.length).toBeGreaterThan(0);
    const reserved = seenCodes.filter((c) => c <= -32020 && c >= -32099);
    for (const code of reserved) expect([-32020, -32021, -32022]).toContain(code);
  });

  it('-32002 and -32042 are never emitted', () => {
    expect(seenCodes).not.toContain(-32002);
    expect(seenCodes).not.toContain(-32042);
  });
});
