# Monitoring — OpenMetrics / Prometheus

The AIquila Nextcloud app exports usage and task-processing metrics in the
[OpenMetrics](https://openmetrics.io/) format, so admins can monitor AI adoption,
token spend and system health with Prometheus and Grafana.
The MCP server exports its own request metrics in the same format; see
[MCP server metrics](#mcp-server-metrics).

Servers created with [`aiquila-hetzner`](hetzner/advanced.md#monitoring) and `--monitoring`
scrape both without further setup. The steps below are for your own Prometheus.

The metrics are served through Nextcloud's built-in `/metrics` endpoint
(**Nextcloud 33+**). AIquila registers its exporters via `appinfo/info.xml`; no extra
configuration is required once the app is installed.

## Exported metrics

All series are emitted by Nextcloud with a `nextcloud_` prefix. Values are aggregated
**globally across all users** — there are no per-user labels (this keeps cardinality
bounded and avoids exposing individual usage to anyone scraping the endpoint).

| Series | Type | Labels | Description |
|--------|------|--------|-------------|
| `nextcloud_aiquila_tokens_used_total` | counter | `model`, `request_type`, `direction` (`input`/`output`) | Total tokens consumed |
| `nextcloud_aiquila_prompt_cache_tokens_total` | counter | `model`, `request_type`, `kind` (`creation`/`read`) | Prompt-cache tokens written and read. Only providers that report them (Anthropic) contribute |
| `nextcloud_aiquila_tasks_total` | counter | `status` | Coworker task runs processed |
| `nextcloud_aiquila_task_duration_seconds` (`_bucket`, `_sum`, `_count`) | histogram | `task_type`, `status` (`success`/`error`) | How long tasks took, in seconds. See [Task durations](#task-durations) |
| `nextcloud_aiquila_conversations_total` | counter | — | Conversations created |
| `nextcloud_aiquila_mcp_server_status` | gauge | `server_id`, `server` | Per MCP server: `1` = enabled and in state `ok`, `0` = disabled, not checked yet or in any other [state](connectivity.md#mcp-server-status). Updated every five minutes, scraped or not |
| `nextcloud_aiquila_check_status` | gauge | `check` | Per health check: `1` = passing, `0` = warning or error. See [Health checks](#health-checks) |

### Where the numbers come from

The two token series are sums over AIquila's usage rows, one per model call. What a row
holds, who can read it, how long it is kept, and how to export the rows themselves
as CSV or JSON are on [Usage analytics](analytics.md).

### Task durations

The histogram covers the Nextcloud tasks AIquila serves (`task_type="core:text2text"` and
so on), coworker runs (`docs:summarize`, `agent:run`, …) and runs started from a selection
in Files (`summarize`, `translate`, …). It counts from the first task that ends after the
app is installed or updated.

- **What is measured:** a Nextcloud task from when a worker picks it up, a coworker run
  from its start, a run from Files from when it is queued. Waiting for a provider's batch
  API is included. Durations are whole seconds.
- **What is not counted:** cancelled tasks and runs, and tasks that fail before they start.
- **Buckets:** 1, 2, 5, 10, 20 and 30 seconds; 1, 2, 5, 10 and 30 minutes; 1, 6 and
  24 hours.

Nextcloud's exporter cannot write a histogram family, so `/metrics` lists the three series
without a `# TYPE` line. `histogram_quantile()` works on them as usual.

### Health checks

The checks are AIquila's [setup checks](installation/aiquila-setup.md#setup-checks) and the
required steps of `occ aiquila:doctor`:

| `check` | Fails when |
|---|---|
| `provider_configured` | The default provider isn't configured |
| `provider_reachable` | The default provider can't be reached, rejects the key, is rate limiting, or doesn't offer the configured model |
| `hetzner_model_served` | A Hetzner Inference token is set, and it's rejected or the model is no longer served |
| `php_extensions` | A required PHP extension is missing |
| `streaming_not_buffered` | A proxy buffers or compresses streamed replies |
| `text_assistant` | Never: it only reports whether Assistant or AIquila serves the Text editor's menu |
| `mcp_servers` | An enabled MCP server isn't in state `ok`. Passes when none is set up. See [MCP server status](connectivity.md#mcp-server-status) |
| `task_providers` | No AIquila provider is registered with Nextcloud task processing |
| `task_types` | Nextcloud offers none of AIquila's task types, for example because an admin disabled them |

Some checks wait on the network, so a scrape doesn't run them. A background job does, every
five minutes, and `/metrics` shows its last result:

- **It needs Nextcloud's background jobs**, best run by system cron.
- **The job runs only while something scrapes `/metrics`.** An hour after the last scrape it
  stops contacting the provider. The first scrape therefore has no `check_status` samples;
  they appear after the next run.
- **A result older than 30 minutes is left out**, so a stopped cron shows as a missing
  series, not as a green one. Alert on both:

```yaml
- alert: AiquilaCheckFailing
  expr: nextcloud_aiquila_check_status == 0
  for: 15m
- alert: AiquilaChecksMissing
  expr: absent(nextcloud_aiquila_check_status)
  for: 30m
```

The job runs under PHP's command-line configuration, so `php_extensions` describes that one.
The JSON endpoint below runs in the web server.

#### As JSON

`GET /apps/aiquila/api/admin/health` runs the checks when called and returns them. It is
admin-only: use an admin's app password, and send `OCS-APIRequest: true`.

```bash
curl -s -u admin:<app-password> -H 'OCS-APIRequest: true' \
  https://<your-nextcloud>/apps/aiquila/api/admin/health
```

```json
{
  "healthy": false,
  "checks": [
    { "id": "provider_configured", "status": "success", "message": "OK" },
    { "id": "provider_reachable", "status": "error", "message": "The default provider cannot be reached or rejects the credentials." }
  ]
}
```

- **`status`** is `success`, `info`, `warning` or `error`. `healthy` is `false` when any
  check is at `warning` or `error`. The HTTP status is `200` either way.
- **`message`** is a fixed text without provider names, URLs or keys. The details are under
  **Settings → Administration → Overview**.
- A call can take several seconds. The limit is 10 calls per minute and user.

## Enabling the endpoint

Nextcloud's `/metrics` endpoint is gated by an **IP allowlist**, not a token. Only the
client ranges listed in the `openmetrics_allowed_clients` system config may scrape it
(default: `127.0.0.0/16` and `::1/128`). Add the address range of your Prometheus host
in `config.php`:

```php
'openmetrics_allowed_clients' => ['127.0.0.0/16', '::1/128', '10.0.0.0/24'],
```

or via OCC:

```bash
php occ config:system:set openmetrics_allowed_clients 0 --value='127.0.0.0/16'
php occ config:system:set openmetrics_allowed_clients 1 --value='10.0.0.0/24'
```

Setting the list replaces the default, so keep the loopback ranges. Behind a reverse proxy in
Docker, don't allow the network the proxy shares with Nextcloud: Docker can pass visitors on
with an address from that network, which would make the metrics public.

The endpoint is then reachable at:

```
https://<your-nextcloud>/metrics
```

Verify AIquila series are present (run from an allowlisted host):

```bash
curl -s https://<your-nextcloud>/metrics | grep nextcloud_aiquila_
```

## Prometheus scrape config

```yaml
scrape_configs:
  - job_name: nextcloud-aiquila
    metrics_path: /metrics
    scheme: https
    static_configs:
      - targets: ['your-nextcloud:443']
```

(Ensure the Prometheus host's source IP is covered by `openmetrics_allowed_clients`.)

## MCP server metrics

The MCP server serves `GET /metrics` in the OpenMetrics text format
(`application/openmetrics-text; version=1.0.0`) on its HTTP transport. stdio has no
endpoint.

| Series | Type | Labels | Description |
|--------|------|--------|-------------|
| `aiquila_mcp_tool_calls_total` | counter | `tool`, `outcome` (`ok`/`error`) | Tool calls. A result with `isError` counts as `error` |
| `aiquila_mcp_tool_duration_seconds` | histogram | `tool` | Tool call duration |
| `aiquila_mcp_auth_failures_total` | counter | `reason` (`missing_token`, `invalid_token`, `insufficient_scope`) | Requests to `/mcp` answered `401` or `403` |
| `aiquila_mcp_upstream_errors_total` | counter | `status` (the HTTP status, or `network`) | Requests to `NEXTCLOUD_URL` answered with a status of `400` or more, or that failed to connect |
| `aiquila_mcp_internal_token_requests_total` | counter | `outcome` (`accepted`, `rejected`) | Requests to `/mcp` that presented `MCP_INTERNAL_TOKEN` (deprecated, removed in 1.1.0). `rejected` means it came from outside `MCP_INTERNAL_TOKEN_NETWORKS` or through a proxy |
| `aiquila_mcp_build_info` | gauge | `version` | Always `1` |

No series is labelled by user, path or argument. Pinned sequence tools (`seq_…`) are
counted together as `tool="seq_*"`, because their names come from users. Counters
start at zero when the process starts.

`aiquila_mcp_upstream_errors_total` includes answers the tools expect, such as the
`404` from checking whether a file exists. Alert on `status=~"5..|network"`.

### Enabling it

The endpoint is off until `MCP_METRICS_TOKEN` is set, and then answers only requests
that carry it as a bearer token. Anything else gets `401`, and with no token set the
endpoint answers `404`. Use a random value that differs from every other secret:

```bash
openssl rand -hex 32
```

An OAuth access token does not open the endpoint. Prometheus can scrape the container
directly on port `3339` or go through the reverse proxy like any client.

```bash
curl -s -H "Authorization: Bearer $MCP_METRICS_TOKEN" https://mcp.example.com/metrics
```

```yaml
scrape_configs:
  - job_name: aiquila-mcp
    metrics_path: /metrics
    scheme: https
    authorization:
      type: Bearer
      credentials_file: /etc/prometheus/aiquila-mcp-token
    static_configs:
      - targets: ['mcp.example.com:443']
```

## Grafana

Point Grafana at the Prometheus data source and build panels from the series above.
Useful starting queries:

- **Token spend rate** — `sum by (model) (rate(nextcloud_aiquila_tokens_used_total[1h]))`
- **Prompt-cache hit ratio** — share of the prompt served from cache. `input` excludes
  cached tokens, so the denominator adds all three:
  `sum by (model) (rate(nextcloud_aiquila_prompt_cache_tokens_total{kind="read"}[1h])) / (sum by (model) (rate(nextcloud_aiquila_prompt_cache_tokens_total[1h])) + sum by (model) (rate(nextcloud_aiquila_tokens_used_total{direction="input"}[1h])))`.
  A model that keeps writing (`kind="creation"`) without reading has something
  changing in its prefix; see [Prompt caching](dev/prompt-caching.md#reading-the-result)
- **Task success ratio** —
  `sum(nextcloud_aiquila_tasks_total{status="success"}) / sum(nextcloud_aiquila_tasks_total)`
- **Task latency (p95)** —
  `histogram_quantile(0.95, sum by (le, task_type) (rate(nextcloud_aiquila_task_duration_seconds_bucket[1h])))`
- **MCP server health** — `nextcloud_aiquila_mcp_server_status` (stat panel, mapped 1→up / 0→down)
- **Failing health checks** — `nextcloud_aiquila_check_status == 0`
- **Conversations created** — `nextcloud_aiquila_conversations_total`
- **MCP tool error ratio** —
  `sum by (tool) (rate(aiquila_mcp_tool_calls_total{outcome="error"}[5m])) / sum by (tool) (rate(aiquila_mcp_tool_calls_total[5m]))`
- **MCP tool latency (p95)** —
  `histogram_quantile(0.95, sum by (le, tool) (rate(aiquila_mcp_tool_duration_seconds_bucket[5m])))`
