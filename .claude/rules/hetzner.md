---
paths:
  - "hetzner/**"
  - "docs/hetzner/**"
---

# Hetzner CLI

`hetzner/` is the Go CLI `aiquila-hetzner`, released on its own from `hetzner/VERSION`.
Checks are in `CONTRIBUTING.md#hetzner-cli`; user docs in `docs/hetzner/`.

## Stacks

`create --stack` picks one of three compose stacks, embedded by `hetzner/docker/embed.go`:

| Stack | Directory | Runs |
|---|---|---|
| `mcp` (default) | `hetzner/docker/mcp/` | MCP server only, external Nextcloud (`--nc-url`, `--nc-user`, `--nc-password`) |
| `nextcloud` | `hetzner/docker/nextcloud/` | Nextcloud with the AIquila app installed through OCC |
| `full` | `hetzner/docker/full/` | both on one server |

- Containers are prefixed `aiq-` (`aiq-mcp`, `aiq-nc`, `aiq-nc-db`, `aiq-nc-redis`,
  `aiq-traefik`, `aiq-crowdsec`, …). Keep the prefix for new services.
- The domain flag is `--mcp-domain`; Nextcloud's is `--nc-domain`. The MCP server and
  Nextcloud always get separate subdomains.
- Prometheus reads Nextcloud's `/metrics` over the network `aiq-metrics`. Its subnet is in both
  compose files and in `metricsSubnet` (`monitoring.go`). Keep Traefik off it: see
  `docs/hetzner/advanced.md#monitoring`.

## Nextcloud version

The Nextcloud image tag (`nextcloud:<major>-apache`) in `hetzner/docker/{nextcloud,full}/`
moves together with `docker/installation/Dockerfile`, `docker/e2e/` and the
`<nextcloud min-version max-version>` window in `nextcloud-app/appinfo/info.xml`.
`min-version` follows upstream maintenance: drop a major when it reaches end of life.

## Integration tests

`.github/workflows/hetzner-integration-test.yml` runs `hetzner/scripts/integration-test.ts`
against two real servers, Nextcloud with AIquila and an MCP server pointing at it. See
`docs/hetzner/integration-test.md`.

## UAT server

`aiquila-hetzner uat` (`cmd/aiquila-hetzner/uat.go`, fixtures in `internal/uat/`) runs the
long-lived seeded UAT server: [docs/hetzner/uat.md](../../docs/hetzner/uat.md). Its mock
model `hetzner/docker/uat/mock-llm/server.py` is a copy of `docker/mock-llm/server.py`,
because go:embed cannot leave the module. Copy changes over; a test fails while they differ.
