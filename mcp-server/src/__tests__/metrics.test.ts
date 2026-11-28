// SPDX-License-Identifier: MIT

// GET /metrics: OpenMetrics 1.0 text format, behind MCP_METRICS_TOKEN.

import { describe, it, expect, beforeAll, afterAll, beforeEach } from 'vitest';
import {
  _resetMetrics,
  recordToolCall,
  renderMetrics,
  watchUpstream,
  OPENMETRICS_CONTENT_TYPE,
} from '../metrics.js';
import { SERVER_VERSION } from '../server.js';
import { startStack, register, obtainTokens, mcp, modernBody, type Stack } from './rfc/harness.js';

const TOKEN = 'm'.repeat(48);

function scrape(s: Stack, token = TOKEN) {
  return fetch(`${s.base}/metrics`, {
    headers: token ? { authorization: `Bearer ${token}` } : {},
  });
}

async function metrics(s: Stack): Promise<string> {
  const res = await scrape(s);
  expect(res.status).toBe(200);
  return res.text();
}

describe('renderMetrics', () => {
  beforeEach(() => _resetMetrics());

  it('ends with # EOF and carries build_info', () => {
    const text = renderMetrics('1.2.3');
    expect(text.endsWith('# EOF\n')).toBe(true);
    expect(text).toContain('# TYPE aiquila_mcp_build_info gauge');
    expect(text).toContain('aiquila_mcp_build_info{version="1.2.3"} 1');
  });

  it('names counter families without _total and samples with it', () => {
    recordToolCall('list_files', 'ok', 0.2);
    const text = renderMetrics('1');
    expect(text).toContain('# TYPE aiquila_mcp_tool_calls counter');
    expect(text).toContain('aiquila_mcp_tool_calls_total{outcome="ok",tool="list_files"} 1');
  });

  it('keeps histogram buckets cumulative, with +Inf equal to _count', () => {
    recordToolCall('t', 'ok', 0.07);
    recordToolCall('t', 'ok', 3);
    recordToolCall('t', 'error', 120);
    const text = renderMetrics('1');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_bucket{le="0.05",tool="t"} 0');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_bucket{le="0.1",tool="t"} 1');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_bucket{le="5",tool="t"} 2');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_bucket{le="60",tool="t"} 2');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_bucket{le="+Inf",tool="t"} 3');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_count{tool="t"} 3');
    expect(text).toContain('aiquila_mcp_tool_duration_seconds_sum{tool="t"} 123.07');
  });

  it('escapes label values', () => {
    recordToolCall('a"b\\c\nd', 'ok', 0);
    expect(renderMetrics('1')).toContain('tool="a\\"b\\\\c\\nd"');
  });
});

describe('upstream errors', () => {
  beforeEach(() => _resetMetrics());

  it('counts a failed connection to Nextcloud as network, and nothing else', async () => {
    const { createServer } = await import('node:http');
    const closed = createServer();
    await new Promise<void>((r) => closed.listen(0, '127.0.0.1', r));
    const port = (closed.address() as { port: number }).port;
    await new Promise((r) => closed.close(r));

    watchUpstream(`http://127.0.0.1:${port}`);
    await fetch(`http://127.0.0.1:${port}/`).catch(() => undefined);
    expect(renderMetrics('1')).toContain('aiquila_mcp_upstream_errors_total{status="network"} 1');
  });
});

describe('GET /metrics', () => {
  describe('without MCP_METRICS_TOKEN', () => {
    let s: Stack;
    beforeAll(async () => {
      s = await startStack({ MCP_METRICS_TOKEN: undefined });
    });
    afterAll(() => s.close());

    it('is not served', async () => {
      const res = await scrape(s);
      await res.body?.cancel();
      expect(res.status).toBe(404);
    });
  });

  describe('with MCP_METRICS_TOKEN', () => {
    let s: Stack;
    let accessToken: string;
    beforeAll(async () => {
      s = await startStack({ MCP_METRICS_TOKEN: TOKEN });
      accessToken = (await obtainTokens(s, (await register(s)).client_id)).access_token;
    });
    afterAll(() => s.close());
    beforeEach(() => _resetMetrics());

    it('answers 401 without the token, and with a wrong one', async () => {
      const none = await scrape(s, '');
      expect(none.status).toBe(401);
      expect(none.headers.get('www-authenticate')).toBe('Bearer realm="metrics"');
      const wrong = await scrape(s, 'x'.repeat(48));
      expect(wrong.status).toBe(401);
      expect(wrong.headers.get('www-authenticate')).toContain('error="invalid_token"');
    });

    it('does not take an MCP access token', async () => {
      const res = await scrape(s, accessToken);
      await res.body?.cancel();
      expect(res.status).toBe(401);
    });

    it('serves OpenMetrics with the server version', async () => {
      const res = await scrape(s);
      expect(res.status).toBe(200);
      expect(res.headers.get('content-type')).toBe(OPENMETRICS_CONTENT_TYPE);
      expect(res.headers.get('cache-control')).toBe('no-store');
      const text = await res.text();
      expect(text).toContain(`aiquila_mcp_build_info{version="${SERVER_VERSION}"} 1`);
      expect(text.endsWith('# EOF\n')).toBe(true);
    });

    it('counts tool calls by tool and outcome', async () => {
      const res = await mcp(s, modernBody(1, 'tools/call', { name: 'system_status' }), {
        token: accessToken,
      });
      await res.text();
      const text = await metrics(s);
      expect(text).toMatch(
        /aiquila_mcp_tool_calls_total\{outcome="(ok|error)",tool="system_status"\} 1/
      );
      expect(text).toContain('aiquila_mcp_tool_duration_seconds_count{tool="system_status"} 1');
    });

    it('counts auth failures by reason', async () => {
      const call = () => modernBody(1, 'tools/call', { name: 'system_status' });
      await (await mcp(s, call())).body?.cancel();
      await (await mcp(s, call(), { token: 'not-a-token' })).body?.cancel();
      const narrow = await obtainTokens(s, (await register(s)).client_id, {
        scope: 'mcp:prompts',
      });
      await (await mcp(s, call(), { token: narrow.access_token })).body?.cancel();
      const text = await metrics(s);
      expect(text).toContain('aiquila_mcp_auth_failures_total{reason="missing_token"} 1');
      expect(text).toContain('aiquila_mcp_auth_failures_total{reason="invalid_token"} 1');
      expect(text).toContain('aiquila_mcp_auth_failures_total{reason="insufficient_scope"} 1');
    });

    it('counts Nextcloud error answers by status', async () => {
      await (await fetch(`${s.nc.url}/no/such/endpoint`)).body?.cancel();
      expect(await metrics(s)).toMatch(/aiquila_mcp_upstream_errors_total\{status="404"\} 1/);
    });

    it('labels no series by user', async () => {
      await (
        await mcp(s, modernBody(1, 'tools/call', { name: 'system_status' }), { token: accessToken })
      ).text();
      expect(await metrics(s)).not.toContain('alice');
    });
  });
});
