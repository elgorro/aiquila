# AIquila MCP Server Setup Guide

This guide will walk you through setting up the AIquila MCP Server to connect any MCP-compatible client to your Nextcloud instance.

## Prerequisites

- **Node.js** 26.13.1 or higher
- **Nextcloud** instance with WebDAV access
- **Nextcloud credentials** (URL, username, password)
- **MCP-compatible client** (Claude Desktop, Claude Code, Cursor, VS Code, etc.)

## Installation

### 1. Install AIquila

If you haven't already, install AIquila following the [main installation guide](../installation.md).

### 2. Build the MCP Server

```bash
cd mcp-server
npm install
npm run build
```

This will:
- Install all dependencies
- Compile TypeScript to JavaScript in the `dist/` directory

## Configuration

### Environment Variables

The MCP server requires three environment variables to connect to your Nextcloud:

- `NEXTCLOUD_URL` - Your Nextcloud instance URL (e.g., `https://cloud.example.com`)
- `NEXTCLOUD_USER` - Your Nextcloud username
- `NEXTCLOUD_PASSWORD` - Your Nextcloud password or app-specific password

These are the account stdio and unauthenticated HTTP act as. With OAuth on
(`MCP_AUTH_ENABLED=true`) each user signs in with their own Nextcloud account and the server
acts as them, so `NEXTCLOUD_USER` and `NEXTCLOUD_PASSWORD` are not needed; set
`MCP_CREDENTIAL_KEY` instead. See [OAuth](oauth.md).

Optional:

- `MCP_MAX_FILE_SIZE` - Maximum `write_file` content length in UTF-8 bytes (default `1073741824` = 1 GB)
- `MCP_MAX_EMBEDDED_FILE_SIZE` - Largest binary file or image `read_file`, `get_file_content`, `analyze_image` and `mail_get_attachment` return (as an [embedded resource](tools/system-tools.md#binary-files) or an image block), and largest file `resources/read` returns, in bytes (default `20971520` = 20 MB). A positive integer; any other value is ignored for the default
- `LOG_LEVEL` - Log verbosity sent to stderr: `trace`, `debug`, `info` (default), `warn`, `error`, `fatal`
- `MCP_RATE_LIMIT` - HTTP only: `tools/call` and `resources/read` messages per minute per signed-in user, or per client address without OAuth (default `300`; `0` disables). Over the limit the server answers `429` with `Retry-After`
- `MCP_RATE_LIMIT_ANONYMOUS` - HTTP only: unauthenticated requests per minute per client address, for the methods [lazy authentication](oauth.md#lazy-authentication) serves without a token (default `60`; `0` disables)
- `MCP_METRICS_TOKEN` - HTTP only: bearer token that turns on `GET /metrics` (OpenMetrics). Unset, the endpoint answers `404`. See [MCP server metrics](../monitoring.md#mcp-server-metrics)
- `MCP_REGISTRATION_ENABLED` - OAuth only: `true` turns on dynamic client registration at `POST /register` (default `false`). See [Which clients can connect](#which-clients-can-connect)
- `MCP_REGISTRATION_TOKEN` - OAuth only: bearer token a client must send to `POST /register` (default unset: registration, once enabled, is open). Setting it also turns off Client ID Metadata Documents unless `MCP_CIMD_ENABLED=true`
- `MCP_OCC_ALLOWLIST` - Comma-separated OCC allowlist entries for `run_occ`, replacing the read-only default. `cmd` allows no arguments, `cmd *` any. Commands that change state are opt-in here and in the Nextcloud app's `occ_allowlist` — see [run_occ](tools/system-tools.md#the-allowlist)
- `MCP_FACE_TOOLS_ENABLED` - Set to `true` to register the [Recognize tools](tools/apps/recognize.md). They stay off otherwise, whatever `MCP_TOOLS` says, because face data is biometric data and every call shares person names, file paths and GPS positions with the AI provider behind the client

### Setting Up Environment Variables

#### Option 1: Using .env file (Recommended for development)

Create a `.env` file in the `mcp-server` directory:

```bash
NEXTCLOUD_URL=https://cloud.example.com
NEXTCLOUD_USER=your-username
NEXTCLOUD_PASSWORD=your-password
```

**Note**: Never commit this file to version control. It's already in `.gitignore`.

#### Option 2: System environment variables

Add to your shell configuration (`.bashrc`, `.zshrc`, etc.):

```bash
export NEXTCLOUD_URL="https://cloud.example.com"
export NEXTCLOUD_USER="your-username"
export NEXTCLOUD_PASSWORD="your-password"
```

### Security Best Practice: App Passwords

For better security, use Nextcloud **App Passwords** instead of your main password:

1. Log in to Nextcloud
2. Go to **Settings** → **Security**
3. Under **Devices & sessions**, create a new app password
4. Name it "MCP Server" or similar
5. Use this generated password for `NEXTCLOUD_PASSWORD`

## MCP Client Configuration

Both transports serve MCP `2026-07-28` and the handshake-based revisions up to `2025-11-25`, so a client needs no protocol setting: the server follows whichever one the client opens with. See [Protocol revisions](../dev/mcp-server-architecture.md#protocol-revisions).

### Stdio Client Setup (Claude Desktop, Cursor, etc.)

Most local MCP clients use stdio transport. Below is the configuration format — check your client's documentation for the config file location.

**Claude Desktop config locations:**
- **macOS**: `~/Library/Application Support/Claude/claude_desktop_config.json`
- **Windows**: `%APPDATA%\Claude\claude_desktop_config.json`
- **Linux**: `~/.config/Claude/claude_desktop_config.json`

Add the AIquila MCP server to your client's config:

```json
{
  "mcpServers": {
    "aiquila": {
      "command": "node",
      "args": ["/absolute/path/to/aiquila/mcp-server/dist/index.js"],
      "env": {
        "NEXTCLOUD_URL": "https://cloud.example.com",
        "NEXTCLOUD_USER": "your-username",
        "NEXTCLOUD_PASSWORD": "your-app-password"
      }
    }
  }
}
```

**Important**: Replace `/absolute/path/to/aiquila` with the actual absolute path on your system.

### Alternative: Using npm Script

Instead of `node dist/index.js`, you can use the npm start script:

```json
{
  "mcpServers": {
    "aiquila": {
      "command": "npm",
      "args": ["start"],
      "cwd": "/absolute/path/to/aiquila/mcp-server",
      "env": {
        "NEXTCLOUD_URL": "https://cloud.example.com",
        "NEXTCLOUD_USER": "your-username",
        "NEXTCLOUD_PASSWORD": "your-app-password"
      }
    }
  }
}
```

### Restart Your Client

After saving the configuration:
1. Quit your MCP client completely
2. Restart it
3. The MCP server will automatically start when the client launches

## Verification

### Check Connection

Ask Claude:
```
Can you list the files in my Nextcloud root directory?
```

If successful, you should see a list of your Nextcloud files.

### View Available Tools

You can check which tools are available by asking:
```
What Nextcloud tools are available?
```

You should see 70+ tools across categories including file operations, calendar, tasks, contacts, mail, bookmarks, maps, cookbook, notes, tags, user/group management, and more.

## Troubleshooting

### Connection Issues

**Problem**: "Missing Nextcloud credentials" error

**Solution**: Ensure all three environment variables are set correctly in your MCP client config.

---

**Problem**: "Failed to connect to Nextcloud"

**Solution**:
- Verify `NEXTCLOUD_URL` is correct and accessible
- Check if your Nextcloud instance requires HTTPS
- Test WebDAV access manually: `curl -u username:password https://cloud.example.com/remote.php/dav/files/username/`

---

**Problem**: "Authentication failed"

**Solution**:
- Verify username and password/app-password are correct
- Try generating a new app password
- Check if two-factor authentication is enabled (use app password)

### Build Issues

**Problem**: TypeScript compilation errors

**Solution**:
```bash
cd mcp-server
rm -rf node_modules dist
npm install
npm run build
```

---

**Problem**: Module not found errors

**Solution**: Ensure you're using Node.js 26.13.1 or higher:
```bash
node --version
```

### Runtime Issues

**Problem**: Tools not appearing in your MCP client

**Solution**:
1. Check your client's logs for MCP errors
2. Verify the MCP server path in config is absolute
3. Restart your MCP client completely

For a remote connector in Claude.ai that signs in but lists no tools, see
[Claude.ai shows "This connector has no tools available"](oauth.md#claudeai-shows-this-connector-has-no-tools-available).

---

**Problem**: `Permission denied. OCC commands require admin rights…` from `run_setup_checks`, `install_app`, the integrity checks or the `aiquila_*` tools

**Solution**: These tools run OCC on the Nextcloud server through the AIquila app, which only admins may call. Sign in as a Nextcloud admin (for stdio, set `NEXTCLOUD_USER` to one). See [How OCC-backed tools run](tools/system-tools.md#how-occ-backed-tools-run).

---

**Problem**: `install_app is off by default…` (or `uninstall_app`, `aiquila_configure`)

**Solution**: These tools change the instance, so the AIquila app's `occ_allowlist` refuses their commands unless an admin opts in. Add `app:install *`, `app:remove *` or `aiquila:configure *` as described in [The allowlist](tools/system-tools.md#the-allowlist).

## Docker Setup (HTTP Transport)

For running the MCP server in Docker with HTTP/SSE transport, see the [Docker Setup Guide](../dev/docker-setup.md).

The Docker environment automatically configures the MCP server with:
- `MCP_TRANSPORT=http` - Streamable HTTP transport (supports SSE)
- `MCP_PORT=3339` - MCP endpoint
- Caddy reverse proxy for HTTPS with self-signed certificates
- Nextcloud connectivity via internal Docker network

Quick start:
```bash
cd docker/installation
cp .env.example .env
make up
```

The MCP server will be available at:
- **HTTPS**: `https://localhost:3340/mcp` (via Caddy, self-signed cert)
- **HTTP**: `http://localhost:3339/mcp` (direct)

## Standalone Docker (External Nextcloud)

If you already have a Nextcloud instance and just want to run the MCP server in Docker:

```bash
cd docker/standalone
cp .env.example .env
nano .env    # Set NEXTCLOUD_URL, NEXTCLOUD_USER, NEXTCLOUD_PASSWORD
make up
```

The MCP server will be available at:
- **HTTPS**: `https://localhost:3340/mcp` (self-signed cert)
- **HTTP**: `http://localhost:3339/mcp`

See [Standalone Docker Setup](standalone-docker.md) for full documentation.

### Connecting Remote MCP Clients (HTTP + OAuth)

HTTP-based MCP clients (Claude.ai, Claude Code, Cursor, VS Code extensions, etc.) require OAuth 2.0 to connect to remote MCP servers. AIquila ships with a built-in OAuth provider — no external service needed. See the **[OAuth 2.0 Setup Guide](oauth.md)** for setup instructions.

#### Which clients can connect

With `MCP_AUTH_ENABLED=true`, a client has to be known to the server before a user can sign
in through it. There are three ways, and they can be combined:

| Way | Turned on by | Default |
|---|---|---|
| Client ID Metadata Documents (CIMD): the client identifies itself with an HTTPS URL | `MCP_CIMD_ENABLED` | On, off when `MCP_REGISTRATION_TOKEN` is set |
| Dynamic registration: the client registers itself at `POST /register` | `MCP_REGISTRATION_ENABLED=true` | Off |
| Pre-registered client: you choose the client ID and redirect URIs | `MCP_CLIENT_ID` and `MCP_CLIENT_REDIRECT_URIS` | None |

By default only clients that support CIMD can connect. For a client that relies on dynamic
registration, set `MCP_REGISTRATION_ENABLED=true`; without it the server's metadata has no
`registration_endpoint`. `MCP_REGISTRATION_TOKEN` alone does not enable registration, but it
does turn CIMD off, so set the two together.

[Configure client registration](oauth.md#3-configure-client-registration) covers each way in
detail, including which redirect URIs a registered client may use.

## Development Mode

For active development with hot reload:

```bash
cd mcp-server

# stdio mode (default) - for local MCP clients
npm run dev

# HTTP mode - for network/Docker-style access
MCP_TRANSPORT=http npm run dev
# Server starts at http://localhost:3339/mcp
```

This uses `tsx` to watch for file changes and automatically restart the server.

## Testing

Run the test suite:

```bash
cd mcp-server
npm test
```

## Next Steps

- Read the [Tools Reference](README.md#tools-reference) to learn what you can do
- Explore [Usage Examples](README.md#usage-examples)
- Learn to extend the server: [Development Guides](development/)

## Getting Help

- **Issues**: [GitHub Issues](https://github.com/elgorro/aiquila/issues)
- **Discussions**: [GitHub Discussions](https://github.com/elgorro/aiquila/discussions)
- **Documentation**: [Main docs](../README.md)
