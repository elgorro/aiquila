# aiquila-hetzner — Advanced Topics

← [Overview](README.md)

## Cloud Volume + LUKS

```bash
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --volume-size 20   # plain ext4, mounted at /opt/aiquila

aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --volume-size 20 --luks   # LUKS-encrypted (experimental)
```

With `--luks`, a random key is generated and stored at `/root/.luks/aiquila.key`
on the unencrypted root disk. This protects against Hetzner volume
snapshots/transfers but not against root disk access or server compromise.
The volume is auto-unlocked on reboot via `/etc/crypttab`.

---

## Monitoring

```bash
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --monitoring
```

Adds Prometheus, Grafana, node-exporter (host metrics) and cAdvisor (container metrics)
to any of the three stacks. Grafana's address depends on the stack:

| Stack | Grafana |
|---|---|
| `mcp`, `full` | `https://<mcp-domain>/grafana` |
| `nextcloud` | `https://<nc-domain>/grafana` |

Sign in as `admin` with the generated `GRAFANA_PASSWORD` from `/opt/aiquila/.env`.
Prometheus is not published; add it to Grafana as a data source with the URL
`http://prometheus:9090`. It scrapes:

| Job | Target | Stacks | Interval |
|---|---|---|---|
| `node`, `cadvisor`, `crowdsec` | the host, the containers, CrowdSec | all | 60 s |
| `aiquila-mcp` | the MCP server's `/metrics` | `mcp`, `full` | 60 s |
| `nextcloud-aiquila` | Nextcloud's `/metrics` | `nextcloud`, `full` | 120 s |

The two AIquila jobs add a `stack` label with the stack's name. Their series and example
queries are on [Monitoring](../monitoring.md).

The CLI sets up the access both need:

- **MCP server:** a generated `MCP_METRICS_TOKEN` in `.env`, which Prometheus sends as a
  bearer token.
- **Nextcloud:** the entry `aiquila-prometheus` in `openmetrics_allowed_clients`. It allows
  only `172.31.250.0/28`, the `aiq-metrics` network that holds just Prometheus and
  Nextcloud. Don't add the range of `aiq-net`: visitors can reach Nextcloud with an address
  from it, so the metrics would become public.

If `create` or `rebuild` warns that Prometheus cannot read Nextcloud's `/metrics`, check that
list (a `403` means the address is not allowed):

```bash
cd /opt/aiquila
docker compose exec -u www-data nc php occ config:system:get openmetrics_allowed_clients
docker compose exec prometheus wget -qO /dev/null http://nc-metrics/metrics
```

The four services may use up to 1.2 GB of memory together. The default server
type has room for them on every stack.

On an existing server, `rebuild` turns monitoring on or off and otherwise leaves it as it is:

```bash
aiquila-hetzner rebuild --name <server> --ssh-key <key> --monitoring
aiquila-hetzner rebuild --name <server> --ssh-key <key> --monitoring=false   # keeps the data volumes
```

The `mcp` stack also needs `--domain` and `--nc-url`. `deploy` and `upgrade` include
monitoring when it is running, but only `rebuild` replaces `monitoring/prometheus.yml`. Run it
once on a server whose monitoring is older than the AIquila jobs.

### Container health

Every service in the three stacks has a Docker healthcheck, so `docker compose ps` shows
`healthy`, `unhealthy` or `health: starting` for each:

| Service | Probe | Start period |
|---|---|---|
| `nc` | `status.php` answers and reports `"installed":true`. A down database or Redis makes it answer `500` | 10 min (first-run install) |
| `nc-db` | `pg_isready` | — |
| `nc-redis` | `redis-cli ping` | — |
| `mcp` | `GET /health` | 10 s |
| `traefik` | `traefik healthcheck --ping` | 30 s |
| `crowdsec` | `cscli lapi status` | 2 min |
| `socket-proxy` | `GET /_ping`, passed through to the Docker socket | 10 s |
| `prometheus` | `GET /-/healthy` | 30 s |
| `grafana` | `GET /grafana/api/health` | 1 min |
| `node-exporter` | `GET /metrics` | 10 s |
| `cadvisor` | the image's own (`GET /healthz`) | 5 s |

`nc-cron` has none: busybox `crond` is the container's main process, so the container
exits, and is restarted, when it dies. Nextcloud reports whether background jobs actually
run under *Administration settings → Basic settings*.

Traefik serves `/ping` on its `traefik` entrypoint (`:8080`), which is not published to
the host. Through the public entrypoints `/ping` answers `404`.

`nc` waits for `nc-db` and `nc-redis` to be healthy before it starts, and `traefik` waits
for `crowdsec`, so the bouncer has a local API to ask from the first request on. On a fresh
container that holds `docker compose up -d` while CrowdSec installs its hub collections.
Nothing waits for `nc` to be healthy: that would hold `docker compose up -d` for the whole
first-run install.

With the monitoring profile, Prometheus gets each container's health from cAdvisor as
`container_health_state`: `1` healthy, `0` unhealthy **or still starting**, `-1` no
healthcheck. Because a starting container reads `0`, give an alert a `for:` longer than
the longest start period, for example:

```promql
container_health_state{name=~"aiq-.*"} == 0   # for: 15m
```

---

## Extra packages

Install additional OS packages during cloud-init before Docker starts:

```bash
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --package htop --package bash-completion
```

Or use the `packages:` list in a config file. Packages are installed with the
distro-native package manager (`dnf`, `apt`, `pacman`, etc.).

---

## Swap

Useful for small instance types (`cpx12`, `cx23`) that have limited RAM:

```bash
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --swap 2G
```

Creates `/swapfile` at the specified size and enables it on boot.

---

## Private networks

```bash
# Create the network first
aiquila-hetzner network create --name mynet --cidr 10.0.0.0/16

# Attach during provisioning
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --network mynet

# Or attach to an existing server
aiquila-hetzner network attach --server myserver --network mynet
```

---

## SSH CIDR restriction

SSH (port 22) is never opened to the internet by default. When you do not pass
`--ssh-allow-cidr`, `create` detects the public IP of the machine you run it
from and restricts port 22 to that single address:

```
No --ssh-allow-cidr specified, restricting SSH to your current IP: 203.0.113.7/32
```

**Always set `--ssh-allow-cidr` explicitly** for anything long-lived — a
detected address is whatever your ISP or VPN handed you today, and it will
change. Pass the range you actually administer the server from:

```bash
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --ssh-allow-cidr 203.0.113.0/24
```

An invalid CIDR is rejected before any Hetzner resource is created. Ports
80/443 are always open to the world; only port 22 is restricted.

If you genuinely need SSH reachable from anywhere — CI provisioning, a dynamic
office IP — opt in explicitly:

```bash
aiquila-hetzner create ... --ssh-allow-any
```

That prints a warning and falls back to `0.0.0.0/0`. The same fallback applies
(also with a warning) when public-IP detection fails, so an offline or
firewalled workstation never blocks a deploy.

### Changing the CIDR later

`create` is idempotent and reuses a firewall that already carries the target
name. It will **not** rewrite the SSH rule of an existing firewall; if the rule
does not match what you asked for, you get:

```
WARNING: existing firewall "myserver-fw" allows SSH from 0.0.0.0/0, not 203.0.113.0/24 — not modified;
edit it in the Hetzner console or delete it to have it recreated
```

Adjust the rule in the Hetzner console (or delete the firewall and re-run
`create`) to change it.

---

## SSH key rotation

There is no `rotate` subcommand — key material has no automated lifecycle. Rotate
on a fixed schedule (annually is a reasonable default) and immediately whenever a
laptop holding a private key is lost, leaves the team, or is suspected compromised.

**Know this first:** `create` derives the Hetzner key name from the server name
(`<server>-key`) and, if a key with that name already exists, **reuses it as-is
without comparing fingerprints**. Generating a new local key pair and re-running
`create` therefore does *not* rotate anything — the old public key stays on the
server and keeps working. The old key must be removed explicitly.

### Rotating

```bash
# 1. Generate a new pair (do not overwrite the old one yet — you still need it)
ssh-keygen -t ed25519 -f ~/.ssh/aiquila_ed25519.new -C "aiquila $(date +%Y-%m)"

# 2. Append the new public key on the server, using the old key to get in
ssh -i ~/.ssh/aiquila_ed25519 root@<server-ip> \
  "cat >> /root/.ssh/authorized_keys" < ~/.ssh/aiquila_ed25519.new.pub

# 3. Verify the new key works — in a second terminal, before closing the first
ssh -i ~/.ssh/aiquila_ed25519.new root@<server-ip> true && echo "new key OK"

# 4. Only once step 3 succeeds, drop the old key from the server
ssh -i ~/.ssh/aiquila_ed25519.new root@<server-ip> \
  "grep -v -F -f /dev/stdin /root/.ssh/authorized_keys > /root/.ssh/ak.new && \
   mv /root/.ssh/ak.new /root/.ssh/authorized_keys" < ~/.ssh/aiquila_ed25519.pub

# 5. Promote the new key locally
mv ~/.ssh/aiquila_ed25519.new ~/.ssh/aiquila_ed25519
mv ~/.ssh/aiquila_ed25519.new.pub ~/.ssh/aiquila_ed25519.pub
```

Keep the old key until step 3 passes. Removing it first and finding the new key
does not work leaves you locked out, recoverable only through the Hetzner
console's rescue mode.

### Replacing the stored Hetzner key

The key object in the Hetzner project is only used when a server is *created*;
deleting it does not affect a running server. Replace it so future `create` runs
pick up the new material:

```bash
hcloud ssh-key delete <server>-key
hcloud ssh-key create --name <server>-key --public-key-from-file ~/.ssh/aiquila_ed25519.pub
```

`aiquila-hetzner destroy` also deletes the `<server>-key` object along with the
server.

### Revoking access

To cut off a key immediately without a full rotation, remove its line from
`/root/.ssh/authorized_keys` on each server and delete the Hetzner key object.
Existing SSH sessions survive removal — terminate them too:

```bash
ssh root@<server-ip> "pkill -f 'sshd:.*@pts' || true"
```

Since SSH is restricted to a single CIDR by default (see
[SSH CIDR restriction](#ssh-cidr-restriction)), tightening that range is a fast
containment step while you rotate.

---

## SSH host keys

Every command that connects to a server (`create`, `deploy`, `logs`, `rebuild`,
`upgrade`, `uat`) checks the server's SSH host key against
`~/.ssh/aiquila_known_hosts`, a file of its own, separate from `~/.ssh/known_hosts`:

- **No key recorded for the address:** the CLI records the one the server presents and
  prints its fingerprint (`Recorded host key SHA256:… for <ip>`). This is trust on first
  use, like OpenSSH's `StrictHostKeyChecking=accept-new`.
- **Key recorded and it matches:** the command goes ahead.
- **Key recorded and it differs:** the command stops before sending anything, with
  `host key of <ip> changed`.

`create` forgets any key recorded for the new server's IP before it connects, because
Hetzner reuses addresses. Its first connection records the new key.

The first connection is unverified. To check it, compare the fingerprint the CLI printed
with the server's own, from the Hetzner Console's web console:

```bash
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
```

### When the key changed

A changed key is expected after you rebuilt the server from an image or replaced it
outside `create`. Then remove the old entry and connect again:

```bash
ssh-keygen -R <server-ip> -f ~/.ssh/aiquila_known_hosts
```

If you changed nothing on the server, don't remove the entry. Someone may be
intercepting the connection; check the fingerprint through the web console as above.

Running the CLI on a new machine, or in CI with an empty home directory, starts with no
keys recorded. Copy `~/.ssh/aiquila_known_hosts` along with the SSH key to keep the
check.

## DNS automation

Create A (and AAAA) records automatically after the server IP is assigned:

```bash
aiquila-hetzner create --mcp-domain mcp.example.com \
  --nc-url https://nc.example.com \
  --dns-zone example.com
```

Uses the same Cloud API token (`$HCLOUD_TOKEN`). The record name is derived from
the server `--name` flag (e.g. `mcp` → `mcp.example.com`).

---

## Partial-deployment recovery

If provisioning fails after the server is created (e.g. SSH timeout), the CLI
prints a partial summary (name, IP, SSH command, and hourly cost) and asks
whether to keep or delete the server.

With `--noconfirm` the server is deleted automatically.

```
╔════════════════════════════════════════════╗
║  ⚠  Partial deployment — server is live   ║
╠════════════════════════════════════════════╣
  Name:    aiquila-abc123
  Server:  1.2.3.4
  SSH:     ssh -i ~/.ssh/aiquila_ed25519 root@1.2.3.4
  Cost:    €0.0149/hr  €9.99/mo (gross incl. VAT)  ← still accruing
╚════════════════════════════════════════════╝

  Keep this server? [y/N]:
```

To delete a kept server later: `aiquila-hetzner delete --name <name>`.

---

## Updating the .env configuration

The generated `/opt/aiquila/.env` file contains all runtime configuration for the stack.
This section explains what each variable does, how to change individual values safely,
and what to expect from `rebuild`.

### What's generated

**MCP stack** (`/opt/aiquila/.env`):

| Variable | Source | Description |
|----------|--------|-------------|
| `NEXTCLOUD_URL` | `--nc-url` | Nextcloud instance URL |
| `NEXTCLOUD_USER` | `--nc-user` | Deprecated, written only when given: service account for `MCP_INTERNAL_TOKEN` (removed in 1.1.0) |
| `NEXTCLOUD_PASSWORD` | `--nc-password` | Deprecated, as above |
| `MCP_TRANSPORT` | static `http` | Transport mode (always HTTP in Docker) |
| `MCP_PORT` | static `3339` | Internal MCP port |
| `MCP_AUTH_ENABLED` | static `true` | OAuth 2.0 enabled |
| `MCP_AUTH_SECRET` | auto 64-char hex | JWT signing key |
| `MCP_CREDENTIAL_KEY` | auto 128-char hex (512 bits) | Encrypts signed-in users' app passwords at rest |
| `MCP_AUTH_ISSUER` | `https://<domain>` | OAuth issuer URL |
| `MCP_CLIENT_ID` | empty | OAuth client ID (set for static pre-seeded client) |
| `MCP_CLIENT_REDIRECT_URIS` | empty | Redirect URIs for pre-seeded client |
| `MCP_REGISTRATION_ENABLED` | static `true` | Allow dynamic client registration |
| `MCP_REGISTRATION_TOKEN` | auto 32-char hex | Token required for dynamic registration |
| `MCP_CIMD_ENABLED` | not written | Client ID Metadata Documents. Off while `MCP_REGISTRATION_TOKEN` is set; add `MCP_CIMD_ENABLED=true` to accept them — see [OAuth setup](../mcp/oauth.md#3-configure-client-registration) |
| `MCP_REDIRECT_ALLOWLIST` | not written | Extra redirect hosts for registered clients. The full stack's compose file defaults it to `NC_DOMAIN`, so the Nextcloud app can register — see [OAuth setup](../mcp/oauth.md#3-configure-client-registration) |
| `MCP_DOMAIN` | `--mcp-domain` | Traefik routing domain |
| `ACME_EMAIL` | `--acme-email` | Let's Encrypt notifications |
| `CROWDSEC_BOUNCER_KEY` | auto 64-char hex | CrowdSec bouncer API key |
| `GRAFANA_PASSWORD` | auto 32-char hex | Grafana admin password |
| `MCP_METRICS_TOKEN` | auto 64-char hex | Bearer token for the MCP server's `/metrics`, sent by Prometheus |
| `LOG_LEVEL` | static `info` | Pino log level (`trace`/`debug`/`info`/`warn`/`error`) |

The compose file also passes these server options through when you add them to
`.env`: `MCP_REFRESH_TOKEN_TTL`, `MCP_CLIENT_UNUSED_TTL`, `MCP_CLIENT_IDLE_TTL`,
`MCP_LAZY_AUTH`, `MCP_TOOLS`, `MCP_FACE_TOOLS_ENABLED`, `MCP_OCC_ALLOWLIST`, `MCP_MAX_FILE_SIZE`,
`MCP_LOCALE`, `MCP_ALLOWED_HOSTS`, `MCP_CORS_ORIGINS` and the OpenBao variables. The full stack also
passes through `MCP_INTERNAL_TOKEN` and `MCP_INTERNAL_TOKEN_NETWORKS`. An empty value
means the server default. The compose files always add `mcp` to `MCP_ALLOWED_HOSTS`, the
name containers reach the server by. See the [environment variable reference](../dev/mcp-server-architecture.md#environment-variables)
for what each one does.
Two server options are pinned in the compose file rather than read from `.env`:
`MCP_AUTH_STATE_DIR`, because the OAuth state has to stay on the volume mounted at
`/app/state`, and `MCP_TRUST_PROXY`, set to `1` because Traefik is always exactly one
proxy hop in front of the server. Trusting more hops would let clients spoof their
address in `X-Forwarded-For` and evade the per-IP rate limits.

**Nextcloud stack** (`/opt/aiquila/.env`):

| Variable | Source | Description |
|----------|--------|-------------|
| `NC_DOMAIN` | `--nc-domain` | Nextcloud domain |
| `ACME_EMAIL` | `--acme-email` | Let's Encrypt notifications |
| `NC_ADMIN_USER` | `--nc-admin-user` | Nextcloud admin username |
| `NC_ADMIN_PASSWORD` | `--nc-admin-password` | Nextcloud admin password |
| `POSTGRES_PASSWORD` | auto 64-char hex | PostgreSQL password |
| `CROWDSEC_BOUNCER_KEY` | auto 64-char hex | CrowdSec bouncer API key |
| `GRAFANA_PASSWORD` | auto 32-char hex | Grafana admin password |

**Full stack** (`/opt/aiquila/.env`): all variables from both tables above, plus:

| Variable | Source | Description |
|----------|--------|-------------|
| `NC_MCP_USER` | `--nc-mcp-user` (default `aiquila-mcp`) | The non-admin account `MCP_INTERNAL_TOKEN` (the Nextcloud app) acts as, created via OCC. OAuth sign-ins act as the signed-in user |
| `NC_MCP_PASSWORD` | generated via OCC | Its app password |

### How to update a variable in-place

Most variables only require a container restart to take effect:

```bash
# SSH into the server
ssh -i ~/.ssh/aiquila_ed25519 root@<server-ip>

# Edit the .env file
nano /opt/aiquila/.env

# Restart the affected service(s) to pick up the change
cd /opt/aiquila && docker compose up -d
```

This workflow is appropriate for: `LOG_LEVEL`, Nextcloud credentials (`NEXTCLOUD_URL` /
`NEXTCLOUD_USER` / `NEXTCLOUD_PASSWORD`), and OAuth settings such as
`MCP_AUTH_SECRET` or `MCP_REGISTRATION_TOKEN`.

### What `rebuild` does to the .env

`rebuild` reads the server's `.env` and writes it back with changes only where it has to:

- Every value and comment already there stays, including keys the CLI never writes
  (`LOG_LEVEL=debug`, `MCP_TOOLS`, the OpenBao variables, …).
- On the MCP stack, `NEXTCLOUD_URL`, `NEXTCLOUD_USER`, `NEXTCLOUD_PASSWORD`, `MCP_DOMAIN`,
  `MCP_AUTH_ISSUER` and `ACME_EMAIL` come from the rebuild's flags, config file or profile.
  An input left empty keeps the server's value.
- On the Nextcloud and full stacks only `ACME_EMAIL` does.
- A key the file lacks is added, with a generated value for a secret.
- The generated secrets are kept: `MCP_AUTH_SECRET`, `MCP_CREDENTIAL_KEY`,
  `MCP_REGISTRATION_TOKEN`, `CROWDSEC_BOUNCER_KEY`, `GRAFANA_PASSWORD` and
  `MCP_METRICS_TOKEN`. Signed-in users stay signed in. An empty `MCP_REGISTRATION_TOKEN` stays empty, so open registration stays
  open.

The output names the secrets it kept, rotated and generated, and the keys it added. It
never shows a value. Without a `.env` on the server, `rebuild` writes a freshly generated
one on the MCP stack, as `create` does. On the other two it stops, because new passwords would
not match the existing database.

`--rotate-secrets` replaces `MCP_AUTH_SECRET` and `MCP_REGISTRATION_TOKEN`. The new
`MCP_AUTH_SECRET` ends every session, so every user signs in again, and clients that
register with the old token need the new one. It never rotates the others:

- `MCP_CREDENTIAL_KEY` seals the app passwords in the state volume. A new key would leave
  every one unreadable, and undeletable in Nextcloud.
- `CROWDSEC_BOUNCER_KEY` and `GRAFANA_PASSWORD` are stored in the `crowdsec_db` and
  `grafana_data` volumes when the stack first starts. A new value in `.env` alone would no
  longer match. To change them, follow the steps below.
- `MCP_METRICS_TOKEN` only opens the metrics. To change it, edit `.env` and run
  `docker compose --profile monitoring up -d --force-recreate mcp prometheus`.

### Variables requiring extra care

Some variables cannot be changed by simply editing `.env` and restarting:

- **`POSTGRES_PASSWORD`** — changing this breaks the running database container because
  the value inside PostgreSQL does not update automatically. After editing `.env` you
  must also update the password inside the database:
  ```bash
  docker compose exec nc-db psql -U nextcloud -c "ALTER USER nextcloud PASSWORD 'newpass';"
  ```

- **`CROWDSEC_BOUNCER_KEY`** — must match the key registered in the CrowdSec local API.
  After changing the value in `.env`, re-register the bouncer:
  ```bash
  docker compose exec crowdsec cscli bouncers add traefik-bouncer --key <new-key>
  docker compose up -d && docker compose restart traefik
  ```
  Traefik keeps using the old key until it restarts. With a wrong key it gets no bans and
  lets every request pass.

- **`GRAFANA_PASSWORD`** — Grafana applies it only when it creates the admin account on
  first start; after that the password lives in the `grafana_data` volume. Change both:
  ```bash
  docker compose exec grafana grafana cli admin reset-admin-password <new-password>
  # then set GRAFANA_PASSWORD=<new-password> in .env
  ```

- **`NC_MCP_PASSWORD`** (full stack only) — this is a Nextcloud app password. Changing
  it in `.env` alone will not work because the old password still exists in Nextcloud.
  Generate a new app password via OCC, update `.env` to match, then revoke the old one:
  ```bash
  docker compose exec nc php occ user:auth-tokens:add --name "AIquila MCP" aiquila-mcp
  # Copy the output into NC_MCP_PASSWORD in .env, then: docker compose up -d mcp
  docker compose exec nc php occ user:auth-tokens:list aiquila-mcp
  docker compose exec nc php occ user:auth-tokens:delete aiquila-mcp <old-token-id>
  ```

## Local changes

`upgrade` and `rebuild` replace `/opt/aiquila/docker-compose.yml` with the file the CLI
ships. Put your own services and settings in `/opt/aiquila/docker-compose.override.yml`
instead. Docker Compose loads it on top by itself, and the CLI reads it but never writes it.
`upgrade` includes it in its backup.

If `.env` sets `COMPOSE_FILE`, Compose loads the files listed there and no override file by
itself. The CLI follows that list.

```yaml
# /opt/aiquila/docker-compose.override.yml
services:
  # Change a setting of a service the CLI ships
  nc-redis:
    environment:
      TZ: Europe/Berlin

  # Keep a service off: it only starts with a profile nobody uses
  traefik:
    profiles: [disabled]

volumes:
  # Use another volume. !override replaces the definition instead of merging into it
  nc_db_data: !override
    name: my_database
```

Check the result with `docker compose config` and apply it with `docker compose up -d`.
Turning a service off does not stop its running container: use `docker rm -f <container>`.

**Edits already made in `docker-compose.yml`:** run `aiquila-hetzner upgrade --dry-run`.

- It stops, and changes nothing, when the new file would drop a service, define a volume
  differently, mount another volume or directory in its place (the service would start on
  other, empty data) or change the project name.
  Move those to the override file and run it again.
- It lists other settings the new file drops or changes, by name and without values. Some
  come from an older release and need nothing. Move the ones you added.
- It lists services the new file adds. A service you removed is among them, and the next
  `deploy` would start it.

### Watchtower

[Watchtower](https://github.com/nicholas-fedor/watchtower) recreates containers when the
image behind their tag changes. It is not part of the stacks, for two reasons:

- It needs the raw Docker socket, which amounts to root on the server. The stacks give
  Traefik only a filtered socket proxy.
- It gains little. Most images are pinned to exact versions, so it sees only a rebuild of the same
  version. New versions come with [`upgrade --images`](commands.md#third-party-images), and
  rebuilds with [`deploy`](commands.md#deploy).

To run it anyway, add it to the override file and name the containers it may touch. Leave
out Nextcloud, the database, Redis and the MCP server: those move through `upgrade`, which
takes a backup first.

```yaml
services:
  watchtower:
    image: nickfedor/watchtower:1.26.0
    container_name: aiq-watchtower
    restart: unless-stopped
    network_mode: none
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock
    command: --cleanup --schedule "0 0 4 * * *" aiq-traefik aiq-crowdsec aiq-prometheus aiq-grafana
```

Its version is yours to update: neither Dependabot nor `upgrade` knows about it.

---

## Nextcloud image and PHP

The `nextcloud` and `full` stacks run the stock `nextcloud:35-apache` image. It is a
floating tag: upstream rebuilds it for Nextcloud point releases and for PHP security
releases, but a server keeps running the image it pulled until you pull again.

```bash
cd /opt/aiquila
docker compose pull nc
docker compose up -d nc
docker compose exec nc php -v
```

To pull every service of the stack at once, run
[`aiquila-hetzner deploy`](commands.md#deploy) from your workstation instead.

The Compose service is `nc`; `aiq-nc` is the container name, which `docker exec`
accepts but `docker compose` does not. If you run extra compose files (`-f`) or
profiles on top of the stack, pass the same flags — and leave out `--remove-orphans`,
which removes every container the current command line does not define.

### PHP settings

The stack sets these on the `nc` service:

| Setting | Value | Where |
|---|---|---|
| `memory_limit` | 512M | `PHP_MEMORY_LIMIT` env |
| `upload_max_filesize`, `post_max_size` | 512M | `PHP_UPLOAD_LIMIT` env |
| `expose_php` | Off | `php-hardening` config |
| `max_input_nesting_level` | 32 (PHP default 64) | `php-hardening` config |
| `max_input_vars` | 1000 | `php-hardening` config |
| `display_errors` | Off | `php-hardening` config |

The `php-hardening` config is defined inline at the bottom of `docker-compose.yml`
and mounted as `conf.d/zz-aiquila-hardening.ini`, so it loads after the image's own
`nextcloud.ini`. Inline `configs` need Docker Compose 2.23.1 or newer.

`PHP_UPLOAD_LIMIT` is the only request-size cap: Traefik has none on the `nc` router
(see [Traefik](traefik.md#routing--middlewares)). WebDAV `PUT` uploads stream to
Nextcloud and are not bound by it; clients chunk large files anyway.

## Background jobs (cron)

The `nextcloud` and `full` stacks run Nextcloud background jobs in a separate
`nc-cron` service (container `aiq-nc-cron`). It uses the same image, data volume and
environment as `nc`, but its entrypoint is the image's `/cron.sh`, which runs
`cron.php` as `www-data` every 5 minutes. Provisioning sets the background-jobs mode
to **cron** (`occ background:cron`), so a new instance never runs on Nextcloud's
default AJAX mode.

AJAX mode only runs a job while someone has the web UI open; sync clients and DAV
traffic never trigger it. AIquila's coworkers and batch folder tasks are background
jobs (`CoworkerRunJob`, `CoworkerBatchPollJob`), so **they do not run without
cron**, and neither do core jobs such as version and trash-bin expiry, calendar
reminders and activity mails.

Check that it is working:

```bash
cd /opt/aiquila
docker compose exec -T -u www-data nc php occ config:app:get core backgroundjobs_mode   # cron
docker compose exec -T -u www-data nc php occ config:app:get core lastcron              # advances every ~5 min
docker compose logs --tail 20 nc-cron
```

### Enabling cron on an existing instance

A server whose `/opt/aiquila/docker-compose.yml` has no `nc-cron` service has been
running on AJAX, and its job queue may hold a large backlog. Switching to cron
releases all of it at once — including queued version and trash-bin expiry commands,
which delete data, and calendar reminders that may be months old. Look before you
switch:

```bash
cd /opt/aiquila
# 1. Inspect the backlog
docker compose exec -T nc-db psql -U nextcloud -d nextcloud -c \
  "SELECT class, count(*) FROM oc_jobs GROUP BY class ORDER BY 2 DESC LIMIT 20;"

# 2. Decide on retention before the expiry jobs run (defaults to "auto")
docker compose exec -T -u www-data nc php occ config:system:get versions_retention_obligation
docker compose exec -T -u www-data nc php occ config:system:get trashbin_retention_obligation

# 3. Add the nc-cron service from hetzner/docker/<stack>/docker-compose.yml to
#    /opt/aiquila/docker-compose.yml, not the override file (it reuses the nc environment via &nc-env), then:
docker compose exec -T -u www-data nc php occ background:cron
docker compose up -d nc-cron
```

`aiquila-hetzner upgrade` writes the current template, which has `nc-cron`, but does not
start it: do steps 1 and 2 before the next `docker compose up -d`, which would.

## Upgrading PostgreSQL to 18

The Nextcloud and full stacks ship **PostgreSQL 18** (`postgres:18.7`). A PostgreSQL *major* upgrade does
not happen automatically — the on-disk data format changes between majors, so starting the
new image against a data volume created by an older major (e.g. `postgres:16`) will fail.

**Fresh deployments need no action.** Servers created with `aiquila-hetzner` before 0.4.15
run `postgres:16`. `upgrade` leaves them on it, with the data mount that version needs. To
migrate, dump before changing the image and restore afterwards. The commands use the volume
of the `nextcloud` stack, `aiq-nc_db_data`; on the `full` stack it is `aiq-full_nc_db_data`.

```bash
# 1. While still on the old image, dump the database:
docker compose exec -u www-data nc php occ maintenance:mode --on
docker compose exec -T nc-db pg_dump -U nextcloud -Fc nextcloud > nextcloud.dump
docker compose exec -T nc-db pg_restore --list < nextcloud.dump | head   # the dump is readable

# 2. Stop the stack. In docker-compose.yml, change two lines of nc-db:
#      image: postgres:18.7
#      - nc_db_data:/var/lib/postgresql        (without /data)
docker compose down

# 3. Remove the old data volume, then start only the database on the new image:
docker volume rm aiq-nc_db_data
docker compose up -d --wait nc-db

# 4. Restore into the fresh PostgreSQL 18 cluster:
docker compose exec -T nc-db pg_restore -U nextcloud -d nextcloud --clean --if-exists < nextcloud.dump

# 5. Bring the rest of the stack back up:
docker compose up -d
docker compose exec -u www-data nc php occ maintenance:mode --off
```

For the local dev stack (`docker/installation/`) the service is `db` and the volume is
`aiquila_postgres_data`; adjust the names accordingly.

### Where the data volume is mounted

With PostgreSQL 18 the database volume is mounted at **`/var/lib/postgresql`**, not at
`/var/lib/postgresql/data`:

```yaml
volumes:
  - nc_db_data:/var/lib/postgresql
```

`postgres:18` and newer keep their data in a major-version subdirectory
(`/var/lib/postgresql/18/docker`) so that in-place `pg_upgrade` works. The image refuses to
start when it finds a mount at the old `/var/lib/postgresql/data` path, reporting
`there appears to be PostgreSQL data in: /var/lib/postgresql/data (unused mount/volume)`
and entering a restart loop — which also blocks Nextcloud, the MCP server and Caddy, since
they all wait for the database to become healthy.

If you are running a stack that predates this change, its volume still holds a
pre-18 layout and **cannot be reused in place**. Follow the dump/restore steps above; step
3 removes the old volume, which is exactly what is needed here.

PostgreSQL 17 and older need the mount at `/var/lib/postgresql/data`. With the volume on the
parent directory they start on a new, empty database in an unnamed volume. `upgrade` and
`rebuild` compare the mount of the running container with the new file, and stop when the
database would start on other data.

#### PostgreSQL 16 started on an empty database

`aiquila-hetzner upgrade` 0.5.1 to 0.5.10 wrote the PostgreSQL 18 mount for servers still on
`postgres:16`. `deploy` and `docker compose up -d` carry the old mount over, so nothing seems
wrong. Once the container is removed and created again, for example by `docker compose down`
and `up -d`, the database comes up empty. The old data is still in the named volume. **Don't
remove any volume, and don't run `docker compose down -v`.**

If the database is not empty yet, run `upgrade` with a newer CLI: it corrects the file.
Otherwise it stops and says that the database is in an unnamed volume. Then, in
`/opt/aiquila`:

```bash
# 1. Keep a copy of the database in use now, in case something was written to it:
docker compose exec -T nc-db pg_dump -U nextcloud -Fc nextcloud > empty-db.dump

# 2. In docker-compose.yml, set the mount of nc-db back to
#      - nc_db_data:/var/lib/postgresql/data
#    and recreate the container on it:
docker compose up -d --wait nc-db

# 3. Nextcloud's tables are back:
docker compose exec -T nc-db psql -U nextcloud -c '\dt' | tail -n 3
docker compose restart nc
```

If you have been working on the new database since, compare both before you decide which one
to keep.
