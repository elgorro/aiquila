# Hetzner Integration Test

## Overview

This page covers the integration test against real servers. The unit tests
(`cd hetzner && go test ./...`) need no credentials or network: `internal/hcloudtest`
fakes the Hetzner Cloud API on loopback and the real hcloud-go client talks to it, and
`internal/sshtest` runs an in-process SSH server that records each command and serves
SFTP from memory. Commands reach both fakes through `HCLOUD_ENDPOINT` and
`HETZNER_ENDPOINT` (one fake serves both APIs) and `provision.Dial`.

The integration test provisions two real Hetzner Cloud servers — a Nextcloud server with the
AIquila app installed and an MCP server pointing at it — runs a fixed list of checks against
the live HTTPS endpoints, then destroys both servers.

It is driven by `hetzner/scripts/integration-test.ts`. Each step is a deterministic check
with its own outcome, and the run's exit code is the result: no step's verdict depends on
text an LLM wrote.

---

## Assertion model

Every step ends in one of four outcomes:

| Outcome | Meaning | Fails the run |
|---------|---------|---------------|
| `pass` | The step's assertions held | no |
| `fail` | An assertion failed or a command exited non-zero; the detail names which | yes |
| `blocked` | A step it depends on did not pass, so it did not run | yes |
| `skip` | Its test group is turned off | no |

A step passes only on an explicit check: an HTTP status and a field in the JSON body, a
script's exit code, or a container name in `docker ps`. The shell scripts it runs
(`test-oauth.sh`, `test-tools.sh`, `test-mcp-protocol.sh`) exit non-zero on the first
failed assertion or count their failures, so their exit code is the verdict.

Dependencies are explicit. Provisioning gates the readiness polls, and the readiness polls
gate the checks against the live servers, so one broken server shows as one `fail` and
the steps behind it as `blocked` rather than as a cascade of timeouts.

The runner writes:

- **`integration-result.json`** (path from `INTEGRATION_RESULT_FILE`): each step's number,
  name, group, outcome, detail and duration, plus the toggles the run used. The workflow
  uploads it as the `integration-result` artifact.
- **The job summary**: the same steps as a table (`GITHUB_STEP_SUMMARY`).
- **An `::error` annotation** per failed step, titled with its number, so a red run names
  the failing step on the run page.

### Masking

The generated admin password is masked with `::add-mask::` before anything is logged.
Every output line of every command is scanned for IPv4 addresses, and each new one is
masked before the line is written, so server IPs never reach the log. The workflow masks
the domain and zone inputs before the runner starts.

### Exploratory agent

`RUN_AGENT_EXPLORE=true` (workflow input `run_agent_explore`, off by default) lets a
Claude agent look around the live servers after the scripted checks and before the
destroy step: container logs, setup checks, odd responses. It is told not to change
anything. Its report lands in the result file under `agent` and in the log. It is never
parsed and never changes the exit code.

---

## Test groups

The checks are split into seven independently togglable groups. Five are **on by default**; the
connector test (which calls the Anthropic API) and the inference test (which calls Hetzner
Inference) are **off by default**.

| Group | Env var | Default | Steps |
|-------|---------|---------|-------|
| `oauth` | `RUN_OAUTH_TEST` | `true` | 8 — full OAuth PKCE flow |
| `tools` | `RUN_TOOLS_TEST` | `true` | 9 — MCP tool operations |
| `mcp_protocol` | `RUN_MCP_PROTOCOL_TEST` | `true` | 10 — raw JSON-RPC conformance assertions |
| `nc_app` | `RUN_NC_APP_TEST` | `true` | 11 — AIquila app REST endpoint check |
| `connector` | `RUN_CONNECTOR_TEST` | `false` | 12 — MCP-Connector round-trip (Anthropic API) |
| `infra` | `RUN_INFRA_TEST` | `true` | 13–14 — TLS certificate + CrowdSec container |
| `inference` | `RUN_INFERENCE_TEST` | `false` | 15, 17 — Hetzner Inference request + token cleanup |

A disabled group's steps are recorded as `skip`. Steps 1–7 and 16 always run.

---

## Test steps

| # | Check | Passes when |
|---|-------|-------------|
| 1 | Build `aiquila-hetzner` from source | `go build` exits 0 |
| 2 | Generate the names (`nc-inttest-<ts>`, `mcp-inttest-<ts>`) and the admin password | always |
| 3 | Provision the **Nextcloud server** (`--stack nextcloud`, `NC_SERVER_TYPE`) | `create` exits 0 |
| 4 | Provision the **MCP server** (`--stack mcp`, `MCP_SERVER_TYPE`), concurrently with 3 | `create` exits 0 |
| 5 | Poll `https://<NC_DOMAIN>/status.php` (up to 5 min) | `installed` is `true` |
| 6 | `GET /ocs/v2.php/cloud/apps/aiquila` as admin | HTTP 200, `ocs.data.id` is `aiquila` |
| 7 | Poll `https://<MCP_DOMAIN>/.well-known/oauth-authorization-server` (up to 5 min) | HTTP 200 with an `issuer` |
| 8 | **[oauth]** `docker/standalone/scripts/test-oauth.sh` | exit 0 |
| 9 | **[tools]** `docker/standalone/scripts/test-tools.sh` | exit 0 (no failed tool step) |
| 10 | **[mcp_protocol]** `docker/standalone/scripts/test-mcp-protocol.sh` | `initialize` (`2025-03-26`) returns that `protocolVersion`, `serverInfo.name` `aiquila` and a `capabilities.tools`; `tools/list` is non-empty and has `system_status`, `list_files`, `create_folder`, `write_file`, `read_file`, `delete` |
| 11 | **[nc_app]** `GET /apps/aiquila/api/settings` and `GET /ocs/v2.php/cloud/capabilities` as admin; `GET /apps/aiquila/api/admin/health` as admin and without a login | HTTP 200 with a JSON body; the capabilities include `aiquila`; the health endpoint answers `401` without a login, and as admin no check is at `warning` or `error` (`provider_configured` may be on a new server without an Inference Token) |
| 12 | **[connector]** `mcp-server/scripts/test-mcp-connector.ts` | exit 0 |
| 13 | **[infra]** `GET https://<MCP_DOMAIN>/mcp` with TLS verification on | the certificate verifies and the status is 4xx |
| 14 | **[infra]** SSH to the MCP server, `docker ps` | `aiq-crowdsec` is running |
| 15 | **[inference]** SSH to the Nextcloud server, `occ aiquila:test --provider hetzner` | exit 0 and a non-empty response |
| 16 | Destroy both servers and their DNS records | both `destroy` calls exit 0 |
| 17 | **[inference]** `GET /v1/inference_tokens?label_selector=aiquila-server=<nc server>` on the Hetzner API | no token listed |

Step 16 runs whatever happened before it. The workflow's safety-net step (`if: always()`)
also calls `aiquila-hetzner list` and destroys any lingering `nc-inttest-*` /
`mcp-inttest-*` servers, in case the runner crashes mid-run.

The scripts in steps 8–10 sign in as `admin` with the generated password through Login
Flow v2. With no `docker/standalone/.env` they read `TEST_NC_USER` / `TEST_NC_PASSWORD`
from the environment, and `TEST_OAUTH_RESTART=false` stops `test-oauth.sh` from restarting
a local container. Steps 14 and 15 use the key `create` generated (`~/.ssh/aiquila_ed25519`, or
`SSH_KEY_PATH`).

### Hetzner Inference

With the `inference` group on, step 3 adds `--hetzner-inference-create-token
--hetzner-inference-cost-cap 1.00`: `create` makes an Inference Token labelled
`aiquila-server=<nc server>` with the project API token in `HCLOUD_TOKEN` and configures the
AIquila app with it, so no further secret is needed. `HCLOUD_TOKEN` needs **Read & Write**
permission. Step 15 sends one prompt to the app's default model through
`occ aiquila:test`, which goes through the same provider code a chat does. Step 17 runs even
when the destroy step failed. It fails if a labelled token is still listed, and deletes it,
so a leaked token does not keep billing. `INFERENCE_COST_CAP` changes the cap; €1 is the
lowest Hetzner accepts. See [Hetzner provider](../dev/hetzner-provider.md) for tokens and
limits.

---

## Triggering via GitHub Actions

```
Actions → Hetzner Integration Test → Run workflow
```

### Infrastructure inputs

| Input | Required | Default | Description |
|-------|----------|---------|-------------|
| `nc_domain` | yes | — | FQDN for the Nextcloud test server |
| `mcp_domain` | yes | — | FQDN for the MCP test server |
| `dns_zone` | yes | — | Hetzner DNS zone (e.g. `example.com`) |
| `nc_server_type` | no | `cpx22` | Hetzner server type for NC (2 vCPU / 4 GB) |
| `mcp_server_type` | no | `cpx12` | Hetzner server type for MCP (1 vCPU / 2 GB) |

### Test group toggles

| Input | Default | Description |
|-------|---------|-------------|
| `run_oauth_test` | `true` | OAuth PKCE flow |
| `run_tools_test` | `true` | MCP tools functional test |
| `run_mcp_protocol_test` | `true` | MCP JSON-RPC conformance assertions |
| `run_nc_app_test` | `true` | NC AIquila app REST smoke test |
| `run_connector_test` | `false` | MCP-Connector (requires Anthropic API; adds cost) |
| `run_infra_test` | `true` | TLS certificate + CrowdSec checks |
| `run_inference_test` | `false` | Hetzner Inference request and token cleanup (adds cost) |
| `run_agent_explore` | `false` | Exploratory Claude agent after the checks (informational; adds cost) |

---

## Required GitHub secrets

| Secret | Description |
|--------|-------------|
| `HCLOUD_TOKEN` | Hetzner project API token, Read & Write (servers, DNS, and the Inference Token of the inference test) |
| `ANTHROPIC_API_KEY` | Only for the connector test and the exploratory agent; neither runs by default |

---

## Running locally

```bash
export HCLOUD_TOKEN=...
export ANTHROPIC_API_KEY=...   # only for RUN_CONNECTOR_TEST / RUN_AGENT_EXPLORE
export NC_DOMAIN=nc-inttest.example.com
export MCP_DOMAIN=mcp-inttest.example.com
export DNS_ZONE=example.com
export NC_SERVER_TYPE=cpx22   # optional, default cpx22
export MCP_SERVER_TYPE=cpx12  # optional, default cpx12

# Override group defaults if needed
export RUN_CONNECTOR_TEST=true   # off by default
export RUN_INFERENCE_TEST=true   # off by default
export RUN_INFRA_TEST=false      # skip for quick dev runs

cd hetzner/scripts
npm install
npx tsx integration-test.ts
```

The runner finds the repository from its own location (override with `WORKSPACE`) and
writes `integration-result.json` to the current directory unless `INTEGRATION_RESULT_FILE`
says otherwise.

---

## Against the UAT server

`INTEGRATION_TARGET=existing` runs the same checks against servers that already exist, such
as the [UAT server](uat.md), and creates and destroys nothing. Steps 3, 4, 16 and 17 are
recorded as `skip` with `existing target`, and the steps behind them run as if they had
passed. The runner signs in as `NC_ADMIN_USER` (default `admin`) with `NC_ADMIN_PASSWORD`;
`DNS_ZONE` is not needed. The SSH steps use `SSH_KEY_PATH` against `NC_DOMAIN` and
`MCP_DOMAIN`, which on a full stack are the same server.

```bash
eval "$(aiquila-hetzner uat credentials)"   # sets all of the above
cd hetzner/scripts && npm install && npx tsx integration-test.ts
```

The `inference` group only passes if the server was created with `--hetzner-inference`.

---

## Cost

| Resource | Notes |
|----------|-------|
| Hetzner cpx22 (NC, ~25 min) | [Hetzner's hourly price](https://www.hetzner.com/cloud) |
| Hetzner cpx12 (MCP, ~25 min) | [Hetzner's hourly price](https://www.hetzner.com/cloud) |
| Anthropic API — connector test | ~$0.05–$0.20 if `run_connector_test=true` |
| Anthropic API — exploratory agent | ~$0.10–$0.50 if `run_agent_explore=true` |
| Hetzner Inference — inference test | a few cents for one short prompt if `run_inference_test=true`; the token is capped at €1 per month |
