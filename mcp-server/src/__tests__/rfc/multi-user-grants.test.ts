// SPDX-License-Identifier: MIT

// One client registration holding grants for several end users at once: the
// shape of a multi-user MCP client (the Nextcloud app's per-user connections,
// discussion #901). Each grant is its own authorization: it acts as its own
// user, rotates its own refresh token, and ends without touching the others.
//
// MCP 2026-07-28 Authorization, "Token Handling": the server validates that a
// token was issued for it. RFC 8707 §2: tokens are audience-restricted to the
// requested resource. OAuth 2.1 (draft-ietf-oauth-v2-1-17) §4.3.1: reuse of a
// rotated refresh token revokes "the active refresh token as well as the
// access authorization grant associated with it" — that grant, not others.
// RFC 7009 §2.1: revoking a refresh token invalidates the access tokens "based
// on the same authorization grant".

import { describe, it, expect, beforeAll, afterAll } from 'vitest';
import {
  startStack,
  register,
  form,
  obtainTokens,
  mcp,
  modernBody,
  rpcResult,
  decodeJwt,
  type Stack,
} from './harness.js';

let s: Stack;
let clientId: string;
beforeAll(async () => {
  s = await startStack();
  clientId = (await register(s)).client_id;
});
afterAll(() => s.close());

interface Grant {
  access_token: string;
  refresh_token: string;
}

const signIn = (username: string): Promise<Grant> => obtainTokens(s, clientId, { username });

function refresh(refreshToken: string): Promise<Response> {
  return fetch(
    `${s.base}/token`,
    form({ grant_type: 'refresh_token', refresh_token: refreshToken, client_id: clientId })
  );
}

async function rotate(g: Grant): Promise<Grant> {
  const res = await refresh(g.refresh_token);
  expect(res.status).toBe(200);
  return res.json();
}

/** The uids Nextcloud saw a system_status call made with this token as. */
async function actsAs(token: string): Promise<{ status: number; users: (string | undefined)[] }> {
  const from = s.nc.requests.length;
  const res = await mcp(s, modernBody(1, 'tools/call', { name: 'system_status', arguments: {} }), {
    token,
  });
  if (res.status === 200) await rpcResult(res);
  const users = new Set<string | undefined>();
  for (let i = from; i < s.nc.requests.length; i++) {
    if (s.nc.requests[i].url.startsWith('/ocs/v2.php/cloud/capabilities'))
      users.add(s.nc.userOf(i));
  }
  return { status: res.status, users: [...users] };
}

async function status(token: string): Promise<number> {
  return (await mcp(s, modernBody(2, 'tools/list'), { token })).status;
}

describe('one client, many users', () => {
  it('each grant acts as the user who signed in, audience-restricted to this server', async () => {
    const alice = await signIn('alice');
    const bob = await signIn('bob');

    expect(await actsAs(alice.access_token)).toEqual({ status: 200, users: ['alice'] });
    expect(await actsAs(bob.access_token)).toEqual({ status: 200, users: ['bob'] });

    const a = decodeJwt(alice.access_token).payload;
    const b = decodeJwt(bob.access_token).payload;
    // RFC 9068 §2.2: the client is named in the token; both grants share it.
    expect(a.client_id).toBe(clientId);
    expect(b.client_id).toBe(clientId);
    expect(a.aud).toBe(s.resource);
    expect(b.aud).toBe(s.resource);
    expect(a.sub).not.toBe(b.sub);
  });

  it('grants rotate independently, and concurrent refreshes of different users all succeed', async () => {
    const grants = await Promise.all([signIn('alice'), signIn('bob'), signIn('alice')]);
    const rotated = await Promise.all(grants.map(rotate));

    for (const [i, g] of rotated.entries()) {
      expect(g.refresh_token).not.toBe(grants[i].refresh_token);
      expect(await status(g.access_token)).toBe(200);
    }
    expect((await actsAs(rotated[1].access_token)).users).toEqual(['bob']);
  });

  it("refresh token reuse ends that grant only, not the user's other grants or another user's", async () => {
    const victim = await signIn('alice');
    const sameUser = await signIn('alice');
    const other = await signIn('bob');

    const next = await rotate(victim);
    const reuse = await refresh(victim.refresh_token);
    expect(reuse.status).toBe(400);
    expect((await reuse.json()).error).toBe('invalid_grant');

    // The whole victim grant is gone (draft-ietf-oauth-v2-1-17 §4.3.1) …
    expect((await refresh(next.refresh_token)).status).toBe(400);
    expect(await status(next.access_token)).toBe(401);
    // … and nothing else is.
    expect(await status(sameUser.access_token)).toBe(200);
    expect(await status(other.access_token)).toBe(200);
    expect((await rotate(sameUser)).access_token).toBeTruthy();
    expect((await rotate(other)).access_token).toBeTruthy();
  });

  it("RFC 7009 §2.1: revoking one user's refresh token leaves every other grant working", async () => {
    const alice = await signIn('alice');
    const bob = await signIn('bob');

    const res = await fetch(
      `${s.base}/revoke`,
      form({ token: bob.refresh_token, token_type_hint: 'refresh_token', client_id: clientId })
    );
    expect(res.status).toBe(200);

    expect(await status(bob.access_token)).toBe(401);
    expect((await refresh(bob.refresh_token)).status).toBe(400);
    expect(await actsAs(alice.access_token)).toEqual({ status: 200, users: ['alice'] });
  });

  it("a token from one user's grant never reaches Nextcloud as another user", async () => {
    const alice = await signIn('alice');
    const bob = await signIn('bob');
    const from = s.nc.requests.length;
    await Promise.all([
      actsAs(alice.access_token),
      actsAs(bob.access_token),
      actsAs(alice.access_token),
    ]);
    // Anonymous requests (status.php) carry no user; every other one is
    // one of the two signed-in users.
    const seen = new Set<string>();
    for (let i = from; i < s.nc.requests.length; i++) {
      const user = s.nc.userOf(i);
      if (user !== undefined) seen.add(user);
    }
    expect([...seen].sort()).toEqual(['alice', 'bob']);
  });
});
