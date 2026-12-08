# UAT Environment

← [Overview](README.md)

The [integration test](integration-test.md) creates two empty servers and destroys them
within half an hour. That leaves no place to reproduce a reported bug against a realistic
instance, to run the E2E suite against populated data, to watch metrics with real numbers in
them, or to try an upgrade on data that already exists. An empty instance also hides whole
classes of bug: pagination, aggregation, migrations over existing rows, permissions across
users.

`aiquila-hetzner uat` runs one long-lived `--stack full` server with a known set of
fixtures, resets it to that set on demand, and destroys it once its expiry passes.

---

## Commands

| Command | Does |
|---|---|
| `uat up` | Creates the server if none of that name exists, then resets and seeds it. On an existing server it resets and seeds, and moves the expiry to `--ttl` from now |
| `uat reseed` | Resets an existing server to the fixtures and seeds them, without rebuilding anything |
| `uat extend --ttl 72h` | Moves the expiry to `--ttl` from now |
| `uat status` | Server, URLs, expiry, and the cost until the expiry |
| `uat credentials` | The accounts and the suites' settings, as `export` lines |
| `uat ssh allow` / `uat ssh revoke` | Adds this machine's public IP (or `--cidr`) to the SSH firewall rule, or removes it |
| `uat down` | Destroys the server, its firewall, key, Inference Token and both domains' DNS records |
| `uat sweep` | Destroys every UAT server whose expiry has passed (`--dry-run` lists them) |

Every command takes `--name` (default `aiquila-uat`) and `--token` (default
`$HCLOUD_TOKEN`). The ones that reach the server take `--ssh-key`, the private key (default
`~/.ssh/aiquila_ed25519`, generated on first use; its public half is `<key>.pub`).

```bash
export HCLOUD_TOKEN=...
aiquila-hetzner uat up \
  --nc-domain nc-uat.example.com \
  --mcp-domain mcp-uat.example.com \
  --dns-zone example.com
eval "$(aiquila-hetzner uat credentials)"
```

### `uat up` flags

| Flag | Default | |
|---|---|---|
| `--nc-domain`, `--mcp-domain` | | Required to create. Ignored on an existing server |
| `--dns-zone` | | Points both domains at the server, if they lie in the zone, and removes the records on `down` and `sweep`. Without it, point them yourself before running `up` |
| `--ttl` | `168h` | Time until `sweep` destroys the server. At most `720h` |
| `--type` | `cpx31` | The full stack needs 8 GB |
| `--location`, `--image` | `nbg1`, `create`'s | |
| `--ssh-allow-cidr` | your public IP | Where SSH is allowed from at first |
| `--hetzner-inference` | off | See [Models](#models) |
| `--hetzner-inference-cost-cap` | `1.00` | Monthly cap of that token in EUR excl. VAT |

Only a server labelled `aiquila-uat=true` is touched. A reseed deletes users, so `uat`
refuses any other server, including one that has the same name.

---

## Fixtures

The seed goes through `occ` for accounts and settings, and through Nextcloud's and the
AIquila app's own HTTP APIs for everything else, on the public URL. The fixtures take the
same write paths, Traefik included, as a user does. They are defined in
`hetzner/internal/uat/fixtures.go`.

| What | Through | Content |
|---|---|---|
| Groups | `occ group:add` | `uat-staff`, `uat-managers`, `uat-readonly` |
| Users | `occ user:add` | `uat-alice` (two groups, 5 GB quota), `uat-bob`, `uat-carol` (German), `uat-dave` (disabled after seeding), `uat-erin` (no group, 100 MB quota) |
| Files | WebDAV | Markdown, text, CSV, JSON, SVG, PNG, a 6 MiB binary, names with spaces and umlauts, a nested project tree, 120 files in one folder |
| Tags | WebDAV system tags | `uat-urgent`, `uat-review` (assigned to files), `uat-restricted` (not assignable by users) |
| Shares | OCS Share API | to a group, to a user read-only, to a user for editing, a public link, and one owned by the disabled account |
| Calendar | CalDAV | a `uat` calendar for Alice and Bob: recurring, all-day, past, upcoming and multi-day entries, dated relative to the seed |
| Conversations | AIquila API | 7, one with 25 exchanges; every message writes a usage row |
| Coworkers | AIquila API | 4 with 1–3 runs each; one paused, one disabled |

The seed reads the counts back from the app and fails on a mismatch. It takes a few
minutes: the app allows 30 chat messages and 20 Coworker runs per user and minute, and the
seed waits out the limit when it reaches it, as a client should.

To try a change to the fixtures without a server, seed the local dev stack. It also runs a
reseed, and resets the stack afterwards:

```bash
cd docker/installation && docker compose --profile e2e up -d mock-llm
cd ../../hetzner
UAT_DEV_STACK=1 UAT_DEV_ADMIN_USER=admin UAT_DEV_ADMIN_PASSWORD=... \
  go test ./internal/uat/ -run DevStack -v -timeout 30m
```

It points the stack's `local` provider at `mock-llm` for the run and restores it afterwards.
Like a reseed, it deletes the stack's `e2euser` and `e2eadmin`, which the next Playwright run
creates again.

### Reset

A reseed first deletes what the seed owns: every user, group and system tag whose name
starts with `uat-`, and the E2E accounts `e2euser` and `e2eadmin`. Deleting a user removes
their files, shares, calendars, conversations, Coworkers and usage rows with them, so the
server is back at the fixtures without a rebuild. Users, groups and tags without the prefix
are left alone, as is the `admin` account.

Background jobs that were queued for a deleted user, such as file metadata or the first-run
wizard, can run after the delete and recreate that user's empty home directory. `user:add`
then refuses the name. Before it creates each account, the seed removes that user's home
directory if no file is left in it. One that still holds files stops the seed with an
error.

---

## Models

The seed and the E2E suite use a mock model on the server: `docker/mock-llm/server.py`,
answering with a fixed reply. It runs as its own compose project (`aiq-uat`, container
`aiq-uat-mock`) from `/opt/aiquila/uat/`, on the stack's network and without a published
port. `upgrade` and `rebuild` only manage `/opt/aiquila/docker-compose.yml`, so they leave it
alone. The seed points the app's `local` provider at it and makes `local` the default.

With `--hetzner-inference`, `up` also creates a [Hetzner Inference](../dev/hetzner-provider.md)
token capped at `--hetzner-inference-cost-cap`. The seed still uses the mock, because its
conversations and Coworkers name the `local` provider, and the default provider goes back
to Hetzner Inference afterwards, for trying the app by hand. The choice is made when the
server is created. To change it, recreate the server.

---

## Credentials

`up` generates a password for the admin and for every account. It keeps them on the server
in `/opt/aiquila/uat/credentials.json` (mode 600), so every machine that can reach the
server over SSH seeds and tests with the same ones. A password never appears on a command
line: `occ` gets it through its environment, over SSH on stdin.

`uat credentials` prints:

| Variables | For |
|---|---|
| `UAT_NC_URL`, `UAT_MCP_URL`, `UAT_ADMIN_USER`, `UAT_ADMIN_PASSWORD`, `UAT_PASSWORD_ALICE` … | signing in by hand |
| `E2E_BASE_URL`, `E2E_EXEC`, `E2E_NC_CONTAINER`, `E2E_MOCK_URL`, `E2E_USER`, `E2E_USER_PASSWORD`, `E2E_ADMIN_USER`, `E2E_ADMIN_PASSWORD` | the [Playwright suite](../dev/testing.md#against-the-uat-server) |
| `INTEGRATION_TARGET=existing`, `NC_DOMAIN`, `MCP_DOMAIN`, `NC_ADMIN_USER`, `NC_ADMIN_PASSWORD`, `SSH_KEY_PATH` | the [integration runner](integration-test.md#against-the-uat-server) |

With `--github-env` it prints `::add-mask::` for every value first, then appends the lines
to `$GITHUB_ENV` instead of printing them. In GitHub Actions the `uat` commands also mask the
passwords and the server's IP before printing anything that holds them. The workflow pipes
every command's output through `hetzner/scripts/mask-ips` as well, because `create` prints
the IP before `uat` can mask it.

---

## Running the suites against it

```bash
eval "$(aiquila-hetzner uat credentials)"

cd nextcloud-app && npm run test:e2e                     # Playwright
cd hetzner/scripts && npm install && npx tsx integration-test.ts   # integration checks
```

The Playwright setup changes the app's provider settings for its run and restores them
afterwards, as it does on the dev stack. Both suites need SSH to the server (`occ`, `docker
ps`), so run them from an address the firewall allows (`uat ssh allow`).

---

## In GitHub Actions

`.github/workflows/uat.yml` runs any of `status`, `up`, `reseed`, `extend` and `down` on
manual dispatch, optionally followed by the Playwright suite and the integration checks.
Daily it runs `uat sweep`. See [CI/CD](../dev/ci-cd.md#uat-environment-uatyml) for its
inputs and secrets.

A runner's address changes with every run. The workflow adds it to the SSH rule before the
action (`uat ssh allow`) and removes it in a final step that always runs (`uat ssh revoke`).
If the server was created from a workflow run, the SSH rule ends up empty and the rule is
dropped; `uat ssh allow` from your machine adds it back.

---

## Lifecycle and cost

The server carries its expiry as the label `aiquila-uat-expires` (Unix seconds). Nothing
else is needed to clean up: the labels also hold both domains and the DNS zone.

- `up` sets it to `--ttl` from now (default 7 days), when it creates the server and on every
  later `up`. `extend` moves it without reseeding.
- The workflow's daily `uat sweep` destroys every server labelled `aiquila-uat=true` whose
  expiry has passed, with its DNS records and Inference Token. A server whose expiry label
  is missing or unreadable counts as expired.
- `--ttl` is capped at 30 days, so a server that nobody extends is gone within a month at
  most.

**Running cost:** a running server is billed by the hour, used or not. `uat status` shows the
server type's price and roughly what it costs until the expiry. A `cpx31` for the default
7 days costs 168 times its hourly price. Hetzner's current price is in
`aiquila-hetzner options` and on the
[Hetzner Cloud price list](https://www.hetzner.com/cloud/). On top of that:

| Resource | Cost |
|---|---|
| Server (`--type`, default `cpx31`) | hourly price × hours until `down` or the sweep |
| DNS records | none |
| Hetzner Inference (`--hetzner-inference` only) | per request, capped per month by the token |
| Workflow runs | GitHub Actions minutes |

A server that expires while someone still needs it is gone with its data. Push the expiry
out with `uat extend` or a later `up` well before it passes.
