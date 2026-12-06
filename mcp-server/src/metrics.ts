// SPDX-License-Identifier: MIT

// Process-wide metrics for GET /metrics, in the OpenMetrics 1.0 text format
// (https://github.com/prometheus/OpenMetrics/blob/main/specification/OpenMetrics.md).
// Labels are bounded: tool name and outcome, auth failure reason, upstream
// status, internal-token outcome. Never a user, path or argument.

import { createHash, timingSafeEqual } from 'node:crypto';
import diagnostics from 'node:diagnostics_channel';

/** OpenMetrics text format: "The content type MUST be" this. */
export const OPENMETRICS_CONTENT_TYPE =
  'application/openmetrics-text; version=1.0.0; charset=utf-8';

type Labels = Record<string, string>;

// OpenMetrics ABNF: label values escape \, " and newline.
function escapeLabel(value: string): string {
  return value.replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\n/g, '\\n');
}

function labelString(labels: Labels): string {
  const keys = Object.keys(labels).sort();
  if (keys.length === 0) return '';
  return `{${keys.map((k) => `${k}="${escapeLabel(labels[k])}"`).join(',')}}`;
}

function formatNumber(n: number): string {
  return n === Infinity ? '+Inf' : String(n);
}

class Counter {
  private readonly values = new Map<string, number>();
  constructor(
    readonly name: string,
    readonly help: string
  ) {}

  inc(labels: Labels = {}, by = 1): void {
    const key = labelString(labels);
    this.values.set(key, (this.values.get(key) ?? 0) + by);
  }

  render(): string[] {
    // The MetricFamily is named without the suffix; samples carry `_total`.
    const lines = [`# TYPE ${this.name} counter`, `# HELP ${this.name} ${this.help}`];
    for (const [key, value] of [...this.values].sort(([a], [b]) => a.localeCompare(b))) {
      lines.push(`${this.name}_total${key} ${formatNumber(value)}`);
    }
    return lines;
  }

  reset(): void {
    this.values.clear();
  }
}

interface HistogramSeries {
  labels: Labels;
  buckets: number[];
  count: number;
  sum: number;
}

class Histogram {
  private readonly series = new Map<string, HistogramSeries>();
  constructor(
    readonly name: string,
    readonly help: string,
    readonly bounds: readonly number[]
  ) {}

  observe(labels: Labels, value: number): void {
    const key = labelString(labels);
    let s = this.series.get(key);
    if (!s) {
      s = { labels, buckets: this.bounds.map(() => 0), count: 0, sum: 0 };
      this.series.set(key, s);
    }
    this.bounds.forEach((le, i) => {
      if (value <= le) s.buckets[i]++;
    });
    s.count++;
    s.sum += value;
  }

  render(): string[] {
    const lines = [`# TYPE ${this.name} histogram`, `# HELP ${this.name} ${this.help}`];
    for (const [key, s] of [...this.series].sort(([a], [b]) => a.localeCompare(b))) {
      // Buckets are cumulative, and a +Inf bucket MUST be present; with a
      // _sum present, _count MUST equal the +Inf bucket.
      this.bounds.forEach((le, i) => {
        lines.push(
          `${this.name}_bucket${labelString({ ...s.labels, le: formatNumber(le) })} ${s.buckets[i]}`
        );
      });
      lines.push(`${this.name}_bucket${labelString({ ...s.labels, le: '+Inf' })} ${s.count}`);
      lines.push(`${this.name}_count${key} ${s.count}`);
      lines.push(`${this.name}_sum${key} ${s.sum}`);
    }
    return lines;
  }

  reset(): void {
    this.series.clear();
  }
}

const toolCalls = new Counter('aiquila_mcp_tool_calls', 'Tool calls, by tool and outcome.');
const toolDuration = new Histogram(
  'aiquila_mcp_tool_duration_seconds',
  'Tool call duration in seconds.',
  [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30, 60]
);
const authFailures = new Counter(
  'aiquila_mcp_auth_failures',
  'Requests to the MCP endpoint refused for authentication, by reason.'
);
const upstreamErrors = new Counter(
  'aiquila_mcp_upstream_errors',
  'Nextcloud requests answered with an error status (>= 400), or that failed (network), by status.'
);

const internalTokenRequests = new Counter(
  'aiquila_mcp_internal_token_requests',
  'Requests to the MCP endpoint that presented MCP_INTERNAL_TOKEN (deprecated), by outcome.'
);

/** Name under which a pinned sequence tool is counted: their names are user-chosen. */
export const SEQUENCE_TOOL_LABEL = 'seq_*';

/** Records one finished tool call. */
export function recordToolCall(tool: string, outcome: 'ok' | 'error', seconds: number): void {
  toolCalls.inc({ tool, outcome });
  toolDuration.observe({ tool }, seconds);
}

/** The reasons an MCP request is refused for authentication. */
export type AuthFailureReason = 'missing_token' | 'invalid_token' | 'insufficient_scope';

export function recordAuthFailure(reason: AuthFailureReason): void {
  authFailures.inc({ reason });
}

/** One request that presented MCP_INTERNAL_TOKEN: let through, or refused by network. */
export function recordInternalTokenRequest(outcome: 'accepted' | 'rejected'): void {
  internalTokenRequests.inc({ outcome });
}

export function recordUpstreamError(status: string): void {
  upstreamErrors.inc({ status });
}

let upstreamOrigin: string | undefined;
let subscribed = false;

/**
 * Counts error answers from Nextcloud (NEXTCLOUD_URL's origin). Every client
 * goes through native fetch, which publishes undici's diagnostics channels;
 * requests to anything else (OpenBao, client metadata documents) are left out.
 */
export function watchUpstream(nextcloudUrl: string | undefined): void {
  try {
    upstreamOrigin = nextcloudUrl ? new URL(nextcloudUrl).origin : undefined;
  } catch {
    upstreamOrigin = undefined;
  }
  if (subscribed) return;
  subscribed = true;
  diagnostics.subscribe('undici:request:headers', (message) => {
    const { request, response } = message as {
      request: { origin?: string };
      response: { statusCode: number };
    };
    if (upstreamOrigin && request.origin === upstreamOrigin && response.statusCode >= 400) {
      recordUpstreamError(String(response.statusCode));
    }
  });
  // Also fires when the connection fails (refused, reset, TLS, DNS). A
  // request the server aborted itself (a ranged read cut short, a timeout it
  // set) is not Nextcloud's error.
  diagnostics.subscribe('undici:request:error', (message) => {
    const { request, error } = message as {
      request: { origin?: string };
      error?: { name?: string; code?: string };
    };
    if (error?.name === 'AbortError' || error?.code === 'UND_ERR_ABORTED') return;
    if (upstreamOrigin && request.origin === upstreamOrigin) recordUpstreamError('network');
  });
}

/** The exposition, ending with `# EOF` as OpenMetrics requires. */
export function renderMetrics(version: string): string {
  const lines = [
    '# TYPE aiquila_mcp_build_info gauge',
    '# HELP aiquila_mcp_build_info The running server version; always 1.',
    `aiquila_mcp_build_info${labelString({ version })} 1`,
    ...toolCalls.render(),
    ...toolDuration.render(),
    ...authFailures.render(),
    ...upstreamErrors.render(),
    ...internalTokenRequests.render(),
    '# EOF',
  ];
  return lines.join('\n') + '\n';
}

/** True when `presented` is MCP_METRICS_TOKEN. Constant-time. */
export function isMetricsToken(presented: string, expected: string): boolean {
  const hash = (s: string) => createHash('sha256').update(s).digest();
  return timingSafeEqual(hash(presented), hash(expected));
}

/** Tests only. */
export function _resetMetrics(): void {
  toolCalls.reset();
  toolDuration.reset();
  authFailures.reset();
  upstreamErrors.reset();
  internalTokenRequests.reset();
}
