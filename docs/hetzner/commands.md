# aiquila-hetzner — Command Reference

← [Overview](README.md)

## Global flags

| Flag | Default | Description |
|------|---------|-------------|
| `--profile` | — | Named credential profile to use |
| `--log-file` | `aiquila-hetzner.log.json` | NDJSON audit log path; `""` to disable |

---

## `create`

Provision a new AIquila server end-to-end.

**Stack selection:**

| Flag | Default | Description |
|------|---------|-------------|
| `--stack` | `mcp` | `mcp` / `nextcloud` / `full` |

**Required — `--stack mcp`:**

| Flag | Env var | Description |
|------|---------|-------------|
| `--mcp-domain` | — | FQDN for the MCP server |
| `--nc-url` | `NEXTCLOUD_URL` | External Nextcloud URL |
| `--nc-user` | `NEXTCLOUD_USER` | Deprecated, optional: service account for `MCP_INTERNAL_TOKEN` (removed in 1.1.0). Users sign in as themselves |
| `--nc-password` | `NEXTCLOUD_PASSWORD` | Deprecated, optional: its app password |

**Required — `--stack nextcloud`:**

| Flag | Description |
|------|-------------|
| `--nc-domain` | FQDN for the Nextcloud server |
| `--nc-admin-password` | Nextcloud admin password |

**Required — `--stack full`:**

| Flag | Description |
|------|-------------|
| `--mcp-domain` | FQDN for the MCP server |
| `--nc-domain` | FQDN for the Nextcloud server |
| `--nc-admin-password` | Nextcloud admin password |

**Nextcloud self-hosted options** (`--stack nextcloud` / `full`):

| Flag | Default | Description |
|------|---------|-------------|
| `--nc-admin-user` | `admin` | Nextcloud admin username |
| `--nc-mcp-user` | `aiquila-mcp` | `full` only: non-admin account the Nextcloud app's MCP connection acts as. Created with an app password during provisioning; an existing account only gets a new app password |
| `--nc-app-version` | `latest` | AIquila app version to install (e.g. `v1.2.3`) |
| `--hetzner-inference-token` | — | [Hetzner Inference](../dev/hetzner-provider.md) Inference Token from Hetzner Console (project → Inference); configures AIquila to use it as LLM provider (env: `HETZNER_INFERENCE_TOKEN`) |
| `--hetzner-inference-create-token` | `false` | Create a usage-based Inference Token `<name>-inference` through the Hetzner API instead of passing one; `destroy` deletes it. Mutually exclusive with `--hetzner-inference-token` |
| `--hetzner-inference-cost-cap` | Hetzner default (€10) | Monthly consumption cap in EUR excl. VAT for `--hetzner-inference-create-token`, e.g. `5.00` |
| `--hetzner-inference-model` | app default (`Aleph-Alpha/Kolibri-1`) | Model id for the Hetzner Inference provider, e.g. `zai-org/GLM-5.3-Flash` for image input |

**Server options:**

| Flag | Default | Description |
|------|---------|-------------|
| `--name` | `aiquila-<random>` | Server name |
| `--type` | `cpx22` (mcp), `cpx32` (nextcloud, full) | Server type (e.g. `cpx22` / `cpx32` / `cx23` / `cx33` / `ccx13`). `ash` and `hil` have other types: pass `cpx21` or `cpx31` there |
| `--image` | `fedora-44` | OS image (`ubuntu` / `debian` / `fedora` / `centos` / `rocky` / `alma` / `opensuse` / `arch`) |
| `--location` | `nbg1` | Datacenter (`nbg1` / `fsn1` / `hel1` / `ash` / `hil` / `sin`) |

Run `aiquila-hetzner options` to list all server types, locations, and images available in your account.

**SSH key:**

| Flag | Description |
|------|-------------|
| `--ssh-key` | Path to existing SSH public key; omit to auto-generate an Ed25519 pair |

A key that already exists in the Hetzner project under the derived name
`<server>-key` is reused without a fingerprint comparison, so supplying a new
`--ssh-key` does not by itself replace the key on an existing server — see
[SSH key rotation](advanced.md#ssh-key-rotation).

**Networking & DNS:**

| Flag | Description |
|------|-------------|
| `--dns-zone` | Hetzner DNS zone (e.g. `example.com`); creates `<name>.<zone>` A record |
| `--ssh-allow-cidr` | Restrict SSH to this CIDR (e.g. `203.0.113.0/24`); default: your detected public IP as `/32` |
| `--ssh-allow-any` | Open SSH to `0.0.0.0/0` — disables public-IP detection, prints a warning |
| `--network` | Attach server to an existing private network |

**Storage:**

| Flag | Default | Description |
|------|---------|-------------|
| `--volume-size` | 0 (disabled) | Cloud Volume size in GB, mounted at `/opt/aiquila` |
| `--luks` | false | LUKS-encrypt the volume (requires `--volume-size`; experimental) |
| `--storage-box` | 0 (disabled) | Storage Box ID — mount at `/mnt/storagebox` via CIFS |
| `--storage-box-password` | generated | Storage Box password, also used for the CIFS mount (`$HETZNER_STORAGE_BOX_PASSWORD`); must meet [Hetzner's policy](storage-box.md#cli-flags). Generated: [how](storage-box.md#generated-password) |
| `--swap` | — | Create swap file (e.g. `1G`, `2G`) |

**Services & extras:**

| Flag | Description |
|------|-------------|
| `--monitoring` | Add Prometheus + Grafana at `/grafana`; see [Monitoring](advanced.md#monitoring) |
| `--acme-email` | Email for Let's Encrypt expiry notices |
| `--label` | Resource label `key=value` (repeatable; applied to server, firewall, key, volume) |
| `--package` | Extra package to install via cloud-init (repeatable) |
| `--config` | Path to YAML/JSON deployment config file |
| `--token` | Hetzner API token (default: `$HCLOUD_TOKEN`) |
| `--dry-run` | Print plan without making any API calls |
| `--noconfirm` | Skip interactive cost/recovery prompts (CI/CD; warnings still printed) |

---

## `destroy` / `delete`

Remove a server and all associated resources (firewall, SSH key, Cloud Volume, and the
Inference Token `--hetzner-inference-create-token` made for it).
Both commands are equivalent.

| Flag | Description |
|------|-------------|
| `--name` | Server name (required) |
| `--token` | Hetzner API token |
| `--dns-zone` | Delete `<name>.<zone>` A/AAAA records after destroy |

---

## `rebuild`

Re-upload config files and restart the Docker stack on an existing server
without tearing down infrastructure. The server's `.env` is kept, secrets included, so
users stay signed in; see [What `rebuild` does to the .env](advanced.md#what-rebuild-does-to-the-env).

It recognises the stack from the server's `docker-compose.yml` and writes that stack's
files. On the `nextcloud` and `full` stacks it keeps the Nextcloud and MCP image versions
(use [`upgrade`](#upgrade) to move AIquila) and brings the other images to this CLI's pins.
It stops before changing anything when:

- the server runs an older PostgreSQL major, which needs a
  [dump and restore](advanced.md#upgrading-postgresql-to-18) first;
- a given domain differs from the one the server was created with;
- the server's `.env` or `docker-compose.yml` is missing;
- replacing `docker-compose.yml` would lose a service, volume or data mount you added or
  changed there (see [Local changes](advanced.md#local-changes));
- the database container would start on other data than it uses now (see
  [Where the data volume is mounted](advanced.md#where-the-data-volume-is-mounted)).

| Flag | Description |
|------|-------------|
| `--name` | Server name (required unless provided by `--config`) |
| `--ssh-key` | Path to SSH private key for server access (required) |
| `--config` | Path to YAML/JSON config file |
| `--domain` | MCP domain, overrides the config (required on the mcp stack) |
| `--nc-url` | Override Nextcloud URL (mcp stack only) |
| `--nc-user` | Override Nextcloud username (mcp stack only) |
| `--nc-password` | Override Nextcloud password (mcp stack only) |
| `--acme-email` | Override ACME email |
| `--monitoring` | Turn monitoring on, or off with `--monitoring=false`. Default: keep what the server runs |
| `--rotate-secrets` | Replace `MCP_AUTH_SECRET` and `MCP_REGISTRATION_TOKEN`; every user signs in again |
| `--token` | Hetzner API token |

---

## `upgrade`

Bring an existing deployment (any stack) to a new release without editing files by hand.
Over SSH it:

1. **Checks** the server: stack type, running MCP and AIquila app versions, at least 2 GiB
   free on `/opt/aiquila` and `/var/lib/docker`, Nextcloud not in maintenance mode and with no
   pending upgrade, no directory in `custom_apps/` that is not an app, and no step of an
   earlier `upgrade` still running.
2. **Plans** the changes and prints them. Keys added to `.env` are named; values never are.
   It stops before planning when the app or the MCP server is newer than the requested
   release: Nextcloud would run the older app on a database the newer one has migrated.
   When nothing would change it stops here, so running it twice is a no-op. It also stops,
   with an error, when replacing `docker-compose.yml` would lose a service, volume or data
   mount you added or changed there (see [Local changes](advanced.md#local-changes)), or when
   the database container would start on
   [other data](advanced.md#where-the-data-volume-is-mounted) than it uses now. Other service
   settings the new file drops or changes are listed by name.
3. **Backs up** to `/opt/aiquila/backups/<UTC timestamp>/` (mode 700): `.env`,
   `docker-compose.yml`, your override file if there is one, a `pg_dump` of the database, a tarball of Nextcloud's `config/` and
   `custom_apps/aiquila`, the MCP state volume, and the MCP image id. The MCP state database
   is copied with SQLite's `VACUUM INTO` inside the running container, so the backup is a
   consistent snapshot even while the server writes. Only the newest `--keep-backups` are kept.
   The log of every step that changes something is saved there too.
4. **Migrates the configuration**: adds what the release needs to `.env`, generating values
   where that is safe (`MCP_CREDENTIAL_KEY`, `GRAFANA_PASSWORD`, `MCP_METRICS_TOKEN`), keeps every existing value, and replaces
   `docker-compose.yml` with this CLI's template, MCP image pinned to the release. Every
   third-party image the run does not move keeps the pin the server already had (see
   [Third-party images](#third-party-images)). A variable the template requires that cannot
   be generated stops the upgrade before anything changes.
5. **Updates** only the components: the AIquila app from the release's `aiquila.tar.gz`
   (old copy moved outside the webroot, put back if the installation or `occ upgrade`
   fails). `occ upgrade` runs with the App Store turned off, so the app stays on the
   requested release and your other apps keep their versions. Then
   `docker compose up -d --no-deps mcp`. Every compose call includes the monitoring profile when it
   is running, and none uses `--remove-orphans`. With `--images`, the running services whose
   image moves are then recreated with `docker compose up -d --no-deps <service>…`.
   Nothing else is recreated; other compose changes apply when you next recreate those
   services yourself.
   The first upgrade to a release that enforces CrowdSec's bans also reloads the `crowdsec`
   container, so its [whitelists](crowdsec.md#whitelists) apply before the MCP server enforces
   anything. Nextcloud and Grafana start enforcing bans when you recreate them, for example
   with `deploy`.
6. **Verifies**: the MCP healthcheck, both versions, no pending Nextcloud upgrade, an MCP
   smoke test (`server/discover`, `tools/list`) from inside the container, and that every
   recreated service is running and healthy within 10 minutes (see
   [Container health](advanced.md#container-health)).

It ends with the commands that restore the previous configuration, image and app from the
backup; on a failure it prints them straight away. The MCP state is not restored. A copy
from before the upgrade would bring back refresh tokens that were rotated or revoked since,
as valid ones. So once the new MCP container has started, the rollback empties the state
volume instead: every user signs in again, and the old app passwords have to be removed in
Nextcloud (see [Upgrades and downgrades](../mcp/oauth.md#upgrades-and-downgrades)). If the
upgrade fails before the MCP container is replaced, the state is left alone. The state
backup is kept for disaster recovery only.

### When the SSH connection drops

The backup, the app update, the CrowdSec reload, the MCP start and the `--images` recreation
each run on the server as a systemd unit, so they do not depend on the connection:

- **The connection drops:** the CLI notices within about 45 seconds, reconnects, shows the
  output it missed and goes on. No step runs twice.
- **It cannot reconnect within about 5 minutes:** the CLI stops and prints the unit and the log of the step
  that was running. That step still runs to its end, and an app update that fails still puts the
  old app back. The steps after it do not run. The same happens when you stop the CLI or
  your computer goes down, but then without the message.
- **To finish the upgrade**, run the same command again. It does what is left, or stops and
  says so while a step is still running.
- **If your own IP address changed**, the firewall can block SSH: see
  [SSH CIDR restriction](advanced.md#ssh-cidr-restriction).

On the server:

```bash
systemctl list-units 'aiquila-upgrade-*'      # a step that is running
ls /opt/aiquila/backups/<UTC timestamp>/      # <step>.log, and <step>.exit with its exit status
```

A second run takes its own backup, of the server as the first run left it. To return to the
state before the upgrade, use the backup of the first run.

### Third-party images

Each CLI release pins the third-party images (Traefik, CrowdSec, Redis, the socket proxy,
PostgreSQL, the monitoring services) to exact tags, per the
[image tag policy](../dev/ci-cd.md#docker-image-tags). The plan compares every service's
`image:` on the server with the release's template and lists each one that differs, for
example `traefik: traefik:v3 → traefik:v3.7.19`.

- **Without `--images`** each of them keeps the image the server runs, also in the new
  `docker-compose.yml`, so a later `deploy` does not move it either.
- **With `--images`** they move to the release's pins. The new images are pulled during
  planning, and only the services that were running are recreated. A service that is
  defined but not running, such as one of an unused monitoring profile, gets the new pin
  in the file and stays stopped.
- **Never moved**, with or without `--images`: Nextcloud core (`nc`, `nc-cron`), which
  upgrades one major at a time through `occ upgrade`, and a PostgreSQL major, which needs
  a dump and restore ([Upgrading PostgreSQL to 18](advanced.md#upgrading-postgresql-to-18)).
  An older major also keeps
  [the data mount it needs](advanced.md#where-the-data-volume-is-mounted).
  A PostgreSQL minor moves with `--images`.
- **Never downgraded**: an image whose tag on the server is a later version than the
  release's pin keeps it.
- **Set in your override file**: the image named there wins, so `--images` leaves the
  service alone. If the file sets the MCP image, `upgrade` stops, because the server would
  not move to the release.

The rollback commands then also recreate those services from the restored
`docker-compose.yml`. Their previous images are still in the server's image cache.

| Flag | Default | Description |
|------|---------|-------------|
| `--name` | — | Server name (required) |
| `--version` | the release this CLI was built with | App and MCP server release to upgrade to (e.g. `0.7.6`). The CLI has its own version number. A development build defaults to `latest`, which leaves the app as it is |
| `--dry-run` | `false` | Run the checks and print the plan without changing anything |
| `--noconfirm` | `false` | Apply the plan without asking |
| `--images` | `false` | Also move third-party images to this release's pins and recreate the changed services (never Nextcloud core or a PostgreSQL major) |
| `--keep-backups` | `5` | Backups to keep in `/opt/aiquila/backups` |
| `--ssh-key` | `~/.ssh/aiquila_ed25519` | SSH private key path |
| `--token` | `$HCLOUD_TOKEN` | Hetzner API token |

```bash
aiquila-hetzner upgrade --name my-server --dry-run
aiquila-hetzner upgrade --name my-server
aiquila-hetzner upgrade --name my-server --images --dry-run   # what --images would move
```

---

## `deploy`

Pull the latest images of **every** service and recreate the stack on a running server.
This can upgrade Nextcloud core along the way; to move to a new AIquila release, use
[`upgrade`](#upgrade). It does not pass `--remove-orphans`, so containers you run on the
server from extra compose files stay up.

| Flag | Default | Description |
|------|---------|-------------|
| `--name` | — | Server name (required) |
| `--ssh-key` | `~/.ssh/aiquila_ed25519` | SSH private key path |
| `--token` | `$HCLOUD_TOKEN` | Hetzner API token |

---

## `logs`

Stream Docker Compose logs from a server.

| Flag | Default | Description |
|------|---------|-------------|
| `--name` | — | Server name (required) |
| `--ssh-key` | `~/.ssh/aiquila_ed25519` | SSH private key path |
| `--service` | all | Service to tail |
| `--tail` | 100 | Lines to show before streaming |
| `--token` | `$HCLOUD_TOKEN` | Hetzner API token |

---

## `list`

Show all servers in the project.

```
NAME           TYPE    LOCATION  STATUS   IPv4
aiquila-abc    cpx22   nbg1      running  1.2.3.4
```

| Flag | Description |
|------|-------------|
| `--label` | Filter by label selector (e.g. `env=prod`) |
| `--token` | Hetzner API token |

---

## `start` / `stop` / `restart`

Power-manage a server.

| Flag | Description |
|------|-------------|
| `--name` | Server name (required) |
| `--hard` | Hard power-off / reset instead of graceful (not available for `start`) |
| `--token` | Hetzner API token |

`start` also accepts the alias `boot`.

---

## `options`

List all server types, locations, and system images available in your Hetzner
account. Use this to find valid values for `--type`, `--location`, and `--image`.

```bash
aiquila-hetzner options
```

Output is three tables: **Server types** (name, cores, RAM, disk, arch),
**Locations** (name, city, country), and **Images** (name, description).

| Flag | Description |
|------|-------------|
| `--token` | Hetzner API token (default: `$HCLOUD_TOKEN`) |

---

## `uat`

Runs the long-lived UAT server: a `--stack full` server seeded with fixtures, reset on demand
and destroyed once its expiry label passes. Subcommands `up`, `reseed`, `extend`, `status`,
`credentials`, `ssh allow` / `ssh revoke`, `down` and `sweep`; flags and fixtures in
[UAT Environment](uat.md).

---

## `dns`

Manage Hetzner DNS records via the Cloud Zone API (uses `$HCLOUD_TOKEN`).

```bash
# Create A (and optionally AAAA) records
aiquila-hetzner dns create \
  --name mcp --zone example.com \
  --ip 1.2.3.4 [--ipv6 2001:db8::1]

# Delete records
aiquila-hetzner dns delete --name mcp --zone example.com
```

| Flag | Description |
|------|-------------|
| `--name` | Subdomain / record name (required) |
| `--zone` | DNS zone / apex domain (required) |
| `--ip` | IPv4 address for the A record (required for `create`) |
| `--ipv6` | IPv6 address for the AAAA record |
| `--token` | Hetzner API token (default: `$HCLOUD_TOKEN` or profile) |

---

## `firewall`

Inspect and modify firewall rules. The firewall is looked up as `<server-name>-fw`.

```bash
# List inbound rules
aiquila-hetzner firewall rules --name myserver

# Allow a port (optionally restricted to a CIDR)
aiquila-hetzner firewall allow --name myserver \
  --port 5432 --proto tcp --cidr 10.0.0.0/8 \
  --description "PostgreSQL from VPC"

# Remove an allow rule
aiquila-hetzner firewall deny --name myserver --port 5432
```

| Flag | Default | Description |
|------|---------|-------------|
| `--name` | — | Server name (required) |
| `--port` | — | Port or range, e.g. `5432` or `5432-5440` |
| `--proto` | `tcp` | Protocol: `tcp` or `udp` |
| `--cidr` | `0.0.0.0/0` + `::/0` | Source CIDR (repeatable; `allow` only) |
| `--description` | — | Rule description (`allow` only) |
| `--token` | `$HCLOUD_TOKEN` | Hetzner API token |

---

## `network`

Manage Hetzner private networks.

```bash
aiquila-hetzner network create  --name mynet --cidr 10.0.0.0/16
aiquila-hetzner network attach  --server myserver --network mynet
aiquila-hetzner network detach  --server myserver --network mynet
aiquila-hetzner network delete  --name mynet
```

`network create` is idempotent — it returns successfully if the network already exists.

| Flag | Default | Description |
|------|---------|-------------|
| `--name` | — | Network name |
| `--cidr` | `10.0.0.0/16` | Network CIDR (create only) |
| `--zone` | `eu-central` | Network zone: `eu-central` / `us-east` / `us-west` / `ap-southeast` |
| `--server` | — | Server name (attach / detach) |
| `--network` | — | Network name (attach / detach) |
| `--label` | — | Label `key=value` (repeatable; create only) |
| `--token` | `$HCLOUD_TOKEN` | Hetzner API token |

---

## `snapshot`

Manage server snapshots.

```bash
aiquila-hetzner snapshot create --name myserver --description "Before upgrade"
aiquila-hetzner snapshot list   [--name myserver]
aiquila-hetzner snapshot delete --id 12345678
```

| Flag | Description |
|------|-------------|
| `--name` | Server name (create: required; list: filter) |
| `--description` | Snapshot description (default: auto-generated with timestamp) |
| `--label` | Label `key=value` (repeatable; create only) |
| `--id` | Snapshot ID (required for delete) |
| `--token` | Hetzner API token |
