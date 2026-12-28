# Configuration & Connectivity

## Architecture Overview

```
┌─────────────────────┐
│   MCP Client        │
│  (Claude, Cursor,   │
│   VS Code, …)       │
└─────────┬───────────┘
          │ MCP Protocol (stdio or HTTP)
          ▼
┌─────────────────────┐
│   MCP Server        │
│   (Node.js)         │
└─────────┬───────────┘
          │ WebDAV / CalDAV
          ▼
┌─────────────────────┐         ┌─────────────────────┐
│   Nextcloud         │◄────────│   AIquila App    │
│   Instance          │         │   (PHP)             │
└─────────────────────┘         └─────────┬───────────┘
                                          │ HTTPS
                                          ▼
                                ┌─────────────────────┐
                                │   Claude API        │
                                │   (Anthropic)       │
                                └─────────────────────┘
```

## MCP Server Configuration

### Environment Variables

| Variable | Required | Description |
|----------|----------|-------------|
| `NEXTCLOUD_URL` | Yes | Full URL to your Nextcloud instance (e.g., `https://cloud.example.com`) |
| `NEXTCLOUD_USER` | Yes | Nextcloud username |
| `NEXTCLOUD_PASSWORD` | Yes | App password (not your main password!) |

### Stdio MCP Client Config

Example for Claude Desktop (check your client's docs for config location):
- **Linux**: `~/.config/claude/claude_desktop_config.json`
- **macOS**: `~/Library/Application Support/Claude/claude_desktop_config.json`
- **Windows**: `%APPDATA%\Claude\claude_desktop_config.json`

```json
{
  "mcpServers": {
    "aiquila": {
      "command": "node",
      "args": ["/path/to/mcp-server/dist/index.js"],
      "env": {
        "NEXTCLOUD_URL": "https://cloud.example.com",
        "NEXTCLOUD_USER": "username",
        "NEXTCLOUD_PASSWORD": "xxxxx-xxxxx-xxxxx-xxxxx-xxxxx"
      }
    }
  }
}
```

### Using with HTTP-based MCP Clients

Remote MCP clients (Claude.ai, Cursor, VS Code extensions, etc.) connect over HTTP rather than stdio. The MCP server must be accessible from the client. Options:

1. **Local network**: Run the MCP server on a machine accessible on your network
2. **Remote server**: Deploy the MCP server on your Nextcloud host or a VPS
3. **Tailscale/VPN**: Connect your client device to your home network

HTTP-based clients also require OAuth 2.0 authentication. See the **[OAuth 2.0 Setup Guide](mcp/oauth.md)** for setup instructions.

## Nextcloud App Configuration

### Admin Settings

Path: **Settings → Administration → AIquila**

- **API Key**: the API key for your chosen provider (a Claude key starts with `sk-ant-`)
- This key is used for all users who don't have a personal key

### User Settings

Path: **Settings → AIquila**

- Users can set their own API key to override the admin key
- Useful for billing separation or different API plans

## Network Requirements

### MCP Server → Nextcloud

The MCP server needs access to:

| Endpoint | Protocol | Purpose |
|----------|----------|---------|
| `/remote.php/dav/files/{user}/` | WebDAV (HTTPS) | File operations |
| `/remote.php/dav/calendars/{user}/` | CalDAV (HTTPS) | Task management |

### Nextcloud App → Claude API

The Nextcloud server needs outbound access to:

| Host | Port | Purpose |
|------|------|---------|
| `api.anthropic.com` | 443 | Claude API calls |

### Nextcloud App → MCP server

The app connects to every server listed under **Settings → Administration → AIquila → MCP
servers** at the URL entered there. Nextcloud, not the user's browser, opens the
connection. In Docker, `localhost` therefore means the Nextcloud container.

## MCP server status

The app doesn't include an MCP server. The assistant's MCP tools need a separate one: see
the [setup guide](mcp/setup.md) or [standalone Docker](mcp/standalone-docker.md), then
[connect it](installation/aiquila-setup.md#7-connect-mcp-servers).

A background job asks each enabled server for its tools every five minutes and records its
state. Every chat, coworker run and **Test connection** updates it too. The job sends no user
data. It signs in the way a chat does, so it also renews an OAuth token that is about to expire.

| State | Shown as | Meaning | What to do |
|---|---|---|---|
| `ok` | OK | The server answers and offers tools | Nothing |
| `degraded` | Limited | It answers with an error, or offers no tools | Read the error on the entry. A `404` usually means a wrong path in the URL |
| `auth_required` | Sign-in required | Nobody has signed in, the sign-in ended, or the token is refused | Click **Authenticate**, or enter a new bearer token |
| `not_running` | Not running | The host refuses the connection, or a proxy in front says the server is gone | Start the MCP server and check its health check |
| `unreachable` | Unreachable | No answer: unknown host name, timeout, no route, or a TLS error | Check the URL, DNS, firewall and certificate, and that the container runs |
| `not_configured` | – | No server is added, or all are disabled | Add one if you want tools. Without one, the assistant works without them |

An entry that was just added or changed shows **Not checked yet** until the next check.

The overall state is the most severe one among the enabled servers. It appears as **AIquila MCP
servers** under **Settings → Administration → Overview**, in `occ aiquila:doctor`, and as the
`mcp_servers` [health check](monitoring.md#health-checks).

How a stopped MCP container looks depends on what is in front of it:

| Nextcloud connects through | A stopped container answers with | State |
|---|---|---|
| Caddy or nginx | `502`, `503` or `504` | `not_running` |
| Traefik with the Docker provider | `404 page not found`, also while the container is unhealthy | `not_running` |
| The Docker network (`http://mcp:3339`) | Nothing: Docker removes the container's name | `unreachable` |
| A port on a running host | Connection refused | `not_running` |

The job needs Nextcloud's background jobs, best run by system cron. If the last check is older
than 15 minutes, the overview and `occ aiquila:doctor` check the server themselves, for up to
about 20 seconds per server that doesn't answer.

## Security Considerations

### App Passwords

Always use Nextcloud App Passwords instead of your main password:

1. Go to **Settings → Security → Devices & sessions**
2. Enter a name (e.g., "AIquila MCP")
3. Click **Create new app password**
4. Use this password in your configuration

Benefits:
- Can be revoked independently
- Limited scope
- Doesn't expose your main password

### API Key Storage

- API keys are stored via Nextcloud's `ICredentialsManager` (encrypted at rest)
- MCP server credentials (bearer tokens, OAuth tokens, registration tokens, client secrets) are encrypted via `ICrypto` before database storage
- On upgrade, existing plaintext keys are automatically migrated to encrypted storage
- Keys are never exposed in admin UI or CLI output — only `(configured)` / `****` is shown

### HTTPS

- Always use HTTPS for your Nextcloud instance
- MCP server connections use HTTPS by default
- Self-signed certificates may require additional configuration

## Firewall Configuration

### If Nextcloud is behind a firewall

Ensure outbound HTTPS (port 443) is allowed to:
- `api.anthropic.com`

### If running MCP server remotely

The MCP server communicates via stdio with local MCP clients, so no inbound ports are needed on the MCP server machine. It only needs outbound access to your Nextcloud instance.

## Proxy Configuration

### MCP Server behind proxy

```bash
export HTTP_PROXY=http://proxy:8080
export HTTPS_PROXY=http://proxy:8080
node dist/index.js
```

### Nextcloud behind proxy

Configure in `config/config.php`:
```php
'proxy' => 'proxy:8080',
'proxyuserpwd' => 'user:password',  // if needed
```
