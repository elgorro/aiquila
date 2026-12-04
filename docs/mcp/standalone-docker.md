# MCP Server - Standalone Docker Setup

Run the AIquila MCP server in Docker, connecting to an **existing external Nextcloud instance**. No local Nextcloud, database, or other services needed.

## When to Use This

- You already have a Nextcloud instance (self-hosted or provider)
- You want to run the MCP server in a container for isolation
- You need HTTPS termination (included via Caddy)
- You want a quick way to expose the MCP HTTP endpoint for network clients

For the full development environment (with local Nextcloud), see [Docker Setup](../dev/docker-setup.md).

## Prerequisites

- Docker Engine 20.10+ and Docker Compose 2.0+
- A reachable Nextcloud instance with WebDAV access
- Nextcloud credentials (app password recommended)

## Quick Start

```bash
cd docker/standalone
cp .env.example .env
# Edit .env with your Nextcloud URL and credentials
nano .env
make up
```

## Configuration

Edit `.env` with your Nextcloud connection details:

| Variable | Description | Example |
|----------|-------------|---------|
| `NEXTCLOUD_URL` | Full URL of your Nextcloud instance | `https://cloud.example.com` |
| `NEXTCLOUD_USER` | Nextcloud username. Only without OAuth; with `MCP_AUTH_ENABLED=true` every user signs in as themselves (see [OAuth](oauth.md#every-tool-call-acts-as-you)) | `alice` |
| `NEXTCLOUD_PASSWORD` | App password of `NEXTCLOUD_USER` | `xxxxx-xxxxx-xxxxx` |
| `MCP_CREDENTIAL_KEY` | With OAuth: encrypts signed-in users' app passwords (`openssl rand -hex 64`) | |
| `MCP_TRUST_PROXY` | Hop count or `true` when behind a reverse proxy (see [Reverse proxy](#reverse-proxy-traefik-nginx)) | `1` |
| `LOG_LEVEL` | Log verbosity: `trace`, `debug`, `info`, `warn`, `error`, `fatal` (default: `info`) | `warn` |

### Security: Use App Passwords

For better security, create a Nextcloud app password:

1. Log in to Nextcloud
2. Go to **Settings** → **Security** → **Devices & sessions**
3. Create a new app password named "MCP Server"
4. Use the generated password in `.env`

## Access Points

| Protocol | URL | Notes |
|----------|-----|-------|
| HTTPS | `https://localhost:3340/mcp` | Self-signed (dev only — most remote clients reject self-signed certs) |

Only Caddy publishes a host port. The MCP server listens on `3339` inside the
Docker network and is not reachable from the host directly.

## MCP Client Configuration

### Local MCP Client (Remote HTTP)

For a local MCP client (e.g. Claude Desktop) connecting to the dockerized MCP server:

```json
{
  "mcpServers": {
    "aiquila": {
      "url": "https://localhost:3340/mcp"
    }
  }
}
```

The client has to trust Caddy's self-signed certificate. Caddy's local root CA is in the
`standalone_caddy_data` volume at `/data/caddy/pki/authorities/local/root.crt`.

### Remote MCP Clients (OAuth required)

> **⚠ Most remote MCP clients require a CA-trusted certificate — self-signed certs will not work.**
> The default setup serves `localhost:3340` with a self-signed cert. Remote clients
> typically reject self-signed connections. You need a public domain
> with a Let's Encrypt (or other CA-signed) certificate.
>
> #### Option A: Caddy (automatic Let's Encrypt)
> 1. Point a domain at this server's IP (e.g. `mcp.example.com`)
> 2. Set `MCP_DOMAIN=mcp.example.com` and `ACME_EMAIL=you@example.com` in `.env`
> 3. In `caddy/Caddyfile` — delete the `local_certs` block
> 4. In `docker-compose.yml` — change caddy ports to `"80:80"` and `"443:443"`
> 5. Set `MCP_AUTH_ISSUER=https://mcp.example.com` in `.env`
> 6. `make restart`
>
> #### Option B: nginx + certbot
>
> For deployments where nginx is preferred over Caddy. There is a chicken-and-egg
> problem on first run: nginx can't start without a certificate, but certbot needs
> port 80 free. Bootstrap the cert first with certbot standalone, then start the stack:
>
> ```bash
> # 1. Issue the initial cert (nginx not running yet)
> docker run --rm -p 80:80 \
>   -v $(pwd)/letsencrypt:/etc/letsencrypt \
>   certbot/certbot certonly \
>   --standalone -d your.domain.com \
>   --email you@email.com --agree-tos --non-interactive
>
> # 2. Start the stack (nginx can now find the cert)
> docker compose up -d
> ```
>
> Renewal is handled by the certbot container's renewal loop (runs every 12 hours).
>
> For SSE streaming to work correctly, your nginx config must disable buffering:
>
> ```nginx
> proxy_buffering    off;
> proxy_cache        off;
> proxy_read_timeout 3600s;
> ```

Remote MCP clients require OAuth 2.0 authentication to connect. AIquila includes a built-in OAuth provider — enable it by setting three extra variables in `.env`:

```env
MCP_AUTH_ENABLED=true
MCP_AUTH_SECRET=<run: openssl rand -hex 32>
MCP_AUTH_ISSUER=https://mcp.example.com   # your public HTTPS URL
```

Then restart and add `https://mcp.example.com/mcp` in your MCP client's settings.

See the **[OAuth 2.0 Setup Guide](oauth.md)** for the full walkthrough, including HTTPS requirements, token lifetimes, and troubleshooting.

## Available Commands

Run from `docker/standalone/`:

| Command | Action |
|---------|--------|
| `make help` | Show all commands |
| `make up` | Start MCP server + Caddy, removing containers of services no longer in the compose file |
| `make down` | Stop services |
| `make restart` | Restart services |
| `make logs` | Recent logs (last 100 lines) |
| `make logs-follow` | Stream logs in real time |
| `make status` | Service status |
| `make shell` | Shell in MCP container |
| `make update` | Pull the latest images, recreate changed containers and remove orphaned ones |
| `make clean` | Stop and remove everything |
| `make test` | Test connectivity |
| `make test-oauth` | Full OAuth 2.1 flow test, including refresh, revocation and reuse detection (defaults to `https://localhost:3340`) |
| `make test-tools` | Functional tool test against the signed-in account |
| `make test-mcp-protocol` | MCP JSON-RPC conformance assertions on `initialize` and `tools/list` |

Or from `docker/installation/`:

| Command | Action |
|---------|--------|
| `make standalone-up` | Start standalone MCP server |
| `make standalone-down` | Stop standalone MCP server |
| `make standalone-logs` | Stream standalone logs |
| `make standalone-test` | Test standalone connectivity |

## Updating

The stack runs the published `ghcr.io/elgorro/aiquila-mcp:latest` image and builds
nothing locally. A running container keeps the image it started with, so new
releases, and rebuilds that pick up a Node.js security release, only take effect
after a pull:

```bash
make update
docker compose exec mcp-server node -v
```

## Verification

```bash
# Test MCP endpoint
curl -k -X POST https://localhost:3340/mcp \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"test","version":"1.0"}},"id":1}'

# Or use the built-in test
make test
```

## Troubleshooting

### "Set NEXTCLOUD_URL in .env" error

Ensure `.env` exists and all three variables are set:

```bash
cp .env.example .env
nano .env
```

### MCP server starts but tools fail

The server starts independently of Nextcloud connectivity. Tools will fail if:

- `NEXTCLOUD_URL` is unreachable from the container
- Credentials are wrong
- The Nextcloud instance requires VPN/firewall access

Test connectivity: `make test`

### Claude.ai connector lists no tools

See [Claude.ai shows "This connector has no tools available"](oauth.md#claudeai-shows-this-connector-has-no-tools-available).

### External Nextcloud uses self-signed certificate

If your Nextcloud instance uses a self-signed certificate, add to `docker-compose.yml` under `mcp-server.environment`:

```yaml
NODE_TLS_REJECT_UNAUTHORIZED: "0"
```

**Warning**: Only use this in development. For production, mount the CA certificate instead.

### Certificate warnings on HTTPS (port 3340)

Caddy uses self-signed certificates in development. This is expected. For production, remove the `local_certs` directive from the Caddyfile.

### Port conflicts

If 3340 is in use, edit the `caddy` service in `docker-compose.yml` to change the host port (left side of the colon):

```yaml
ports:
  - "4340:443"  # Change 3340 to any free port
```

The test scripts default to `https://localhost:3340`; pass the new base URL as their
first argument (`./scripts/test-oauth.sh https://localhost:4340`).

### Reverse proxy (Traefik, nginx, …) — `ERR_ERL_UNEXPECTED_X_FORWARDED_FOR`

When the MCP server sits behind a reverse proxy, the proxy adds an `X-Forwarded-For` header. The built-in rate limiter throws `ERR_ERL_UNEXPECTED_X_FORWARDED_FOR` if Express doesn't know to trust that header.

Fix: set `MCP_TRUST_PROXY=1` in your `.env` (or however many proxy hops sit in front of the container):

```env
MCP_TRUST_PROXY=1
```

| Value | Meaning |
|-------|---------|
| `1` | Trust one hop — use this when a single reverse proxy (Traefik, nginx, Caddy) sits in front of the MCP server |
| `2`, `3`, … | Trust N hops — use when multiple proxies are stacked |
| `true` | Trust all proxies — only safe on private/trusted networks |

Restart after adding the variable:

```bash
make restart
```

### DNS resolution issues

If the MCP container cannot resolve your Nextcloud hostname, add to `docker-compose.yml` under the `mcp-server` service:

```yaml
extra_hosts:
  - "cloud.example.com:192.168.1.100"
```

## Architecture

```
┌─────────────────────────────────────┐
│         Docker Host                 │
│                                     │
│  ┌───────────────┐                  │
│  │ Caddy (HTTPS) │                  │       ┌──────────────┐
│  │ :3340         │                  │       │  External    │
│  └───────┬───────┘                  │       │  Nextcloud   │
│          │                          │       │  instance    │
│  ┌───────▼───────┐   NEXTCLOUD_URL  │       │              │
│  │  MCP Server   │ ────────────────────────>│  WebDAV      │
│  │  :3339 (http, │                  │       │  OCS API     │
│  │  internal)    │                  │       │  CalDAV      │
│  └───────────────┘                  │       └──────────────┘
└─────────────────────────────────────┘
```
