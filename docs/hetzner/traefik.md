# aiquila-hetzner — Traefik

← [Overview](README.md)

---

## Overview

All three Hetzner stacks (`mcp`, `nextcloud`, `full`) use **Traefik v3** as the reverse
proxy. Traefik handles TLS termination via Let's Encrypt and redirects HTTP → HTTPS.
The static configuration (`traefik.yml`) is identical across all stacks; routing rules
are declared via Docker labels on each backend container.

---

## Entrypoints

| Name | Address | Purpose |
|------|---------|---------|
| `web` | `:80` | Accepts HTTP; immediately redirects to `websecure` (HTTPS) |
| `websecure` | `:443` | Accepts HTTPS; terminates TLS |

Both ports are published on the host (`ports: ["80:80", "443:443"]`).

---

## TLS / ACME

Certificates are issued by **Let's Encrypt** using the `httpChallenge` method (HTTP-01):

```yaml
certificatesResolvers:
  letsencrypt:
    acme:
      email: "${ACME_EMAIL}"
      storage: /certs/acme.json
      httpChallenge:
        entryPoint: web
```

- `ACME_EMAIL` comes from `--acme-email` (or the `acmeEmail` profile field) and is
  substituted into `traefik.yml` by `aiquila-hetzner` at provisioning time.
- Certificates are stored in the `traefik_certs` Docker volume at `/certs/acme.json`.
- HTTP-01 requires that port 80 is reachable from the internet during initial issuance
  and renewals. The Hetzner firewall rule allows TCP 80 for this reason.

---

## Docker provider & socket proxy

```yaml
providers:
  docker:
    exposedByDefault: false
    network: aiq-net
    endpoint: "tcp://socket-proxy:2375"
```

- `exposedByDefault: false` — containers are not routed by default; they must opt in
  with the label `traefik.enable=true`.
- Traefik does **not** mount the Docker socket directly. Instead it talks to
  `aiq-socket-proxy` (`tecnativa/docker-socket-proxy:3.4`), which only exposes the
  `CONTAINERS` and `NETWORKS` API endpoints. This limits the blast radius if Traefik
  is compromised.

---

## Routing & middlewares

### MCP stack

| Router | Rule | Backend | Middlewares |
|--------|------|---------|-------------|
| `mcp` | `Host(MCP_DOMAIN)` | `aiq-mcp:3339` | `crowdsec-mcp` |
| `grafana` *(monitoring profile)* | `Host(MCP_DOMAIN) && PathPrefix(/grafana)` | `aiq-grafana:3000` | `crowdsec-grafana` |

### Nextcloud stack

| Router | Rule | Backend | Middlewares |
|--------|------|---------|-------------|
| `nc` | `Host(NC_DOMAIN)` | `aiq-nc:80` | `crowdsec-nc`, `nc-headers` |
| `grafana` *(monitoring profile)* | `Host(NC_DOMAIN) && PathPrefix(/grafana)` | `aiq-grafana:3000` | `crowdsec-grafana` |

### Full stack

| Router | Rule | Backend | Middlewares |
|--------|------|---------|-------------|
| `nc` | `Host(NC_DOMAIN)` | `aiq-nc:80` | `crowdsec-nc`, `nc-headers` |
| `mcp` | `Host(MCP_DOMAIN)` | `aiq-mcp:3339` | `crowdsec-mcp` |
| `grafana` *(monitoring profile)* | `Host(MCP_DOMAIN) && PathPrefix(/grafana)` | `aiq-grafana:3000` | `crowdsec-grafana` |

**`nc-headers` middleware** adds Nextcloud-recommended security headers:

```
Strict-Transport-Security: max-age=15552000; includeSubDomains
```

**No request-size middleware on `nc`.** Traefik's `buffering` middleware is its
only body limit, and it buffers responses as well — that would deliver
AIquila's streamed chat replies in one piece. Request size is capped by PHP
instead; see [Nextcloud image and PHP](advanced.md#nextcloud-image-and-php).

---

## CrowdSec plugin

The CrowdSec bouncer runs as a Traefik plugin loaded from the experimental plugin
registry:

```yaml
experimental:
  plugins:
    crowdsec-bouncer-traefik-plugin:
      moduleName: github.com/maxlerebourg/crowdsec-bouncer-traefik-plugin
      version: v1.3.5
```

Every routed container defines its own middleware in its Docker labels, for example
`crowdsec-mcp`. Traefik ignores the labels of an unhealthy container, so a shared middleware
would take the other routes down with it:

```yaml
- "traefik.http.middlewares.crowdsec-mcp.plugin.crowdsec-bouncer-traefik-plugin.enabled=true"
- "traefik.http.middlewares.crowdsec-mcp.plugin.crowdsec-bouncer-traefik-plugin.crowdsecmode=stream"
- "traefik.http.middlewares.crowdsec-mcp.plugin.crowdsec-bouncer-traefik-plugin.updateintervalseconds=15"
- "traefik.http.middlewares.crowdsec-mcp.plugin.crowdsec-bouncer-traefik-plugin.updatemaxfailure=-1"
- "traefik.http.middlewares.crowdsec-mcp.plugin.crowdsec-bouncer-traefik-plugin.crowdseclapikey=${CROWDSEC_BOUNCER_KEY}"
```

The plugin fetches the ban list from CrowdSec every 15 seconds. A banned source IP receives a
**403** before the request reaches the backend. When CrowdSec does not answer, requests pass
(`updatemaxfailure=-1`), so an outage there does not take the server offline.

See [crowdsec.md](crowdsec.md) for details on how decisions are made and how to manage
bans.

---

## Logs

| Log | Path | Format |
|-----|------|--------|
| Daemon log | Docker JSON log (`json-file` driver) | JSON, level `INFO` |
| Access log | `/logs/access.log` | JSON, buffered (100 lines) |

The `/logs` path is a shared Docker volume also mounted read-only by `aiq-crowdsec`,
which reads the access log to detect threats.

---

## Dashboard

The Traefik dashboard is disabled (`api.dashboard: false`) and not exposed. There is
no management endpoint reachable from the network.

---

## Using nginx instead

> **Not officially supported.** The following is guidance for users who need to
> replace Traefik with nginx; no support is provided for this configuration.

To replace Traefik with nginx you would need to:

1. Turn the `traefik` and `socket-proxy` services off in `docker-compose.override.yml`, as
   shown under [Local changes](advanced.md#local-changes). Removed from
   `docker-compose.yml`, they would come back with the next `upgrade`.
2. In the same file, add an `nginx` service with a hand-written `nginx.conf` that proxies to the
   backend containers by name (e.g. `proxy_pass http://aiq-mcp:3339`).
3. Obtain and renew TLS certificates with **certbot** (standalone or webroot mode)
   and reference them from `nginx.conf`.
4. Replace the Traefik plugin with the **CrowdSec nginx bouncer**
   (`crowdsecurity/cs-nginx-bouncer`). See the
   [CrowdSec nginx bouncer documentation](https://docs.crowdsec.net/docs/bouncers/nginx/)
   for installation and configuration steps.
5. Remove all `traefik.*` Docker labels — they have no effect with nginx.

The main complexity is that Traefik's label-based routing and automatic certificate
management must be replicated manually. The CrowdSec acquisition config
(`crowdsec/acquis.yml`) stays the same since the access log format does not change.
