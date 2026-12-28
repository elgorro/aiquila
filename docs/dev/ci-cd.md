# CI/CD Workflows

AIquila uses GitHub Actions for continuous integration and deployment.

## Workflows Overview

| Workflow | Trigger | Purpose |
|----------|---------|---------|
| `test.yml` | PR to main | Run tests, per component |
| `lint.yml` | PR to main | ESLint, type check and Prettier on the MCP server; ESLint on the Nextcloud app's Vue frontend |
| `php-images.yml` | Weekly, manual, PRs touching `docker/**` / `hetzner/docker/**` | Flag images that ship an outdated PHP |
| `claude-code-review.yml` | PR to main | Automatic code review (internal PRs and bots) |
| `manual-code-review.yml` | Manual dispatch | Maintainer-triggered review, for fork PRs |
| `claude.yml` | `@claude` mention | Respond to a mention on an issue or PR |
| `mcp-release.yml` | Version change in `mcp-server/` | Auto-release MCP server (GitHub Release + Docker + npm + MCP Registry) |
| `nc-release.yml` | Version change in `nextcloud-app/` | Auto-release & publish NC app (nightly + stable) |
| `hetzner-release.yml` | Version change in `hetzner/` | Auto-release Hetzner CLI (GitHub Release + cosign) |
| `hetzner-integration-test.yml` | Manual dispatch | Full two-server E2E integration test |
| `uat.yml` | Manual dispatch, daily | Create, reseed, extend or destroy the UAT server and run the suites against it; daily, destroy it once expired |
| `e2e.yml` | PRs and pushes touching the MCP server or `docker/e2e/`, nightly, manual | Docker E2E: MCP reaching Nextcloud by its internal hostname |
| `frontend-e2e.yml` | PRs touching the E2E suite or `docker/mock-llm/`, nightly, manual | Playwright against the dev stack |
| `upgrade.yml` | PRs and pushes touching migrations, MCP auth or `docker/upgrade/`, nightly, manual | Upgrade from the last release with seeded data |

## Test Workflow (`test.yml`)

Runs on every pull request to `main`. Three component jobs, plus an experimental
run of the Nextcloud app on the next PHP minor and its integration suite, each of
which only does work when its component actually changed.

A `changes` job diffs the PR against its base commit and publishes one boolean per
component; each test job then gates its steps on the relevant one.

| Job (status check) | Runs when | Does |
|---|---|---|
| `MCP Server Tests` | `mcp-server/**` changed (excluding `*.md`), or `docs/mcp/upstream-apis.md`, which a test checks against the tool registry | `npm ci`, `npm run test:coverage` ([coverage](#coverage)), `npm run build`, [dependency audit](#dependency-audit) |
| `Nextcloud App Tests` | `nextcloud-app/**` changed (excluding `*.md`) | Composer install, `composer coverage` (the tests, with [coverage](#coverage)), `composer psalm`, regenerate the OpenAPI spec and fail if it differs, [dependency audit](#dependency-audit), `npm ci`, `npm run test:coverage` (the frontend tests, with [coverage](#coverage)) |
| `Hetzner CLI Tests` | `hetzner/**` or `docker/mock-llm/**` changed (excluding `*.md`); the UAT stack embeds a copy of the mock model and a test keeps the two equal | `go vet ./...`, fail if `gofmt -l .` lists any file (fix with `gofmt -w .` in `hetzner/`), `scripts/coverage.sh` (`go test ./...` with [coverage](#coverage)) |
| `Nextcloud App Tests (PHP 8.6, experimental)` | as `Nextcloud App Tests` | `composer test` with `--fail-on-deprecation`, and `composer psalm` targeting that version, on the next PHP minor. `continue-on-error`, and not a required check |
| `Nextcloud App Integration Tests` | as `Nextcloud App Tests` | Builds the dev stack from the checkout on an empty database and runs `composer test:integration` ([Testing](testing.md#integration-tests)). Not a required check |

Two rules worth knowing:

- **Markdown-only changes under a component do not trigger its tests.**
- **Any change under `.github/workflows/` sets every component to true**, so CI
  revalidates itself whenever a workflow is edited.

A docs-only PR reports all three jobs green in seconds without installing anything.

### Why the jobs are not filtered off the trigger

`MCP Server Tests` and `Nextcloud App Tests` are **required status checks**. A
required job that does not run is never *reported*, and GitHub then blocks the PR
forever on `Expected — Waiting for status to be reported`. A `paths:` filter on the
trigger, or a job-level `if:`, both cause this. That is why the jobs always run and
gate their **steps** instead. Keep that shape when adding a job that becomes required.

List the current required checks with:

```bash
gh api repos/elgorro/aiquila/branches/main/protection --jq '.required_status_checks.contexts'
```

### Coverage

Each component's test step measures **statement coverage** and fails when it drops below
a recorded baseline. It is a ratchet, not a target: untested areas stay allowed, and a
change may not leave the total lower than it found it. Each job writes its number and
baseline to the run summary.

| Component | Command (from the component directory) | Baseline |
|---|---|---|
| MCP server | `npm run test:coverage` | `coverage.thresholds.statements` in `vitest.config.ts` |
| Nextcloud app, PHP | `composer coverage` (needs pcov or Xdebug; CI uses pcov) | `tests/coverage-baseline.txt` |
| Nextcloud app, frontend | `npm run test:coverage` | `coverage.thresholds.statements` in `vitest.config.js` |
| Hetzner CLI | `make coverage` (runs `scripts/coverage.sh`) | `coverage-baseline.txt` |

Reports land in `coverage/` (`nextcloud-app/build/coverage/` for PHP), which git
ignores. The MCP server measures `src/` without `src/__tests__/`, the Nextcloud app
`lib/` for PHP and `src/` without `src/__tests__/` for the frontend, the Hetzner CLI every package except the test fakes `internal/hcloudtest` and
`internal/sshtest`.

A baseline is the measured value truncated to one decimal. When a change raises
coverage, raise the baseline in the same PR; the check prints a notice once the total
is a full point above it. Lower a baseline only when deleting tested code is the point
of the change, and say so in the PR description.

### Dependency audit

The last steps of `MCP Server Tests` and `Nextcloud App Tests` check the committed lock
files against known advisories. They run even when the tests failed, so one run reports
both.

| Component | Command | Fails on |
|---|---|---|
| MCP server | `node ../.github/scripts/npm-audit.mjs --level=high` | npm advisories rated high or critical, dev dependencies included: the build and the tests run them |
| Nextcloud app | `composer audit --locked` | any Composer advisory, dev packages included. Packagist often publishes an advisory without a severity, so a threshold would let it through |
| Nextcloud app | `node ../.github/scripts/npm-audit.mjs --level=high --omit=dev` | npm advisories rated high or critical in production dependencies, the ones in the shipped bundle |

Run the same commands from the component directory before pushing a dependency change.

The fix for a failing audit is to update the dependency. For a transitive npm package,
an `overrides` entry in `package.json` pins a fixed version. When no fixed release exists,
or the advisory cannot apply (a dev-only tool that never sees the vulnerable input), accept
it with the reason in the same PR:

- **Composer:** `config.audit.ignore` in `composer.json`, mapping the advisory ID
  (`PKSA-…` or `GHSA-…`) or CVE to the reason.
- **npm:** `auditIgnore` in `package.json`, mapping the `GHSA-…` ID to the reason. npm has
  no ignore list of its own; `npm-audit.mjs` reads this one, prints each accepted
  advisory with its reason, and warns about entries npm no longer reports.

Remove the entry once a fixed release lands. The audit runs only on pull requests that
change the component, so an advisory published against code already on `main` surfaces
through Dependabot alerts first, then fails the next PR that touches the component.

## Lint Workflow (`lint.yml`)

Runs on every pull request to `main`. The `ESLint & Prettier` job is a required
status check, so it always runs, and uses the same inline change detection, one flag
per component. A change under `.github/workflows/` sets both.

- **MCP server**: linted when a non-Markdown file under `mcp-server/` outside `tests/`
  changed.
- **Nextcloud frontend**: linted when something under `nextcloud-app/src/`,
  `nextcloud-app/package.json`, its lockfile or a `nextcloud-app/*.config.js` changed.

**MCP server checks:**
- ESLint for TypeScript errors (warnings are allowed, errors fail). `no-explicit-any` is
  an error in production code and off under `src/__tests__/`, where mocks are cast to
  `any`; a needed `any` elsewhere takes an `eslint-disable-next-line` comment
- `tsc --noEmit` type check (`npm run typecheck`) — the only type check in CI, since
  `npm run build` emits with `--noCheck` and vitest transpiles without checking
- Prettier for formatting consistency

**Nextcloud frontend check:** ESLint with `@nextcloud/eslint-config`
(`recommendedJavascript`: Vue 3, with the `<script>` blocks read as JavaScript), from
`nextcloud-app/eslint.config.js`. The config also enforces code style, so there is no
separate Prettier step. Errors fail; there is no baseline, as with Psalm. A finding is
fixed, or its rule is turned off in `eslint.config.js` with a comment on why. The JSDoc
completeness rules are off: this is app code, not a library.

**Fix locally before pushing:**
```bash
cd mcp-server
npm run lint:fix
npm run format

cd nextcloud-app
npm run lint:fix
```

## PHP Images Workflow (`php-images.yml`)

Checks that every PHP-based image the stacks use ships the latest PHP release of its
branch: the `FROM` of `docker/installation/Dockerfile`, Adminer in the installation
compose file, and `nextcloud` in the Hetzner `nextcloud` / `full` stacks. The refs are
read from those files, so the check follows the pins. For each one,
`docker/scripts/check-php-images.sh` reads `PHP_VERSION` from the image config on
Docker Hub and compares it with php.net's latest release for that branch.

It runs weekly, on demand, and on PRs that touch `docker/**` or `hetzner/docker/**`.
It is **not** a required check, which is why its trigger may carry a `paths:` filter;
keep it out of branch protection, or an upstream lag would block every PR.

**When it goes red:** a floating tag (`nextcloud:35-apache`) usually catches up within
a day of a PHP release — re-run it then. A pinned tag (`adminer:<version>`) needs a
bump to a release built on the fixed PHP. Run it locally with
`docker/scripts/check-php-images.sh`, or pass `image:tag` arguments to check other
images.

Dependabot does not cover this: it compares tags, and a floating tag that is rebuilt
in place never changes.

## Dependency Updates (`.github/dependabot.yml`)

Dependabot runs weekly across every ecosystem in the repo:

| Ecosystem | Directory | Commit prefix |
|---|---|---|
| npm | `/mcp-server` | `chore(mcp)` |
| npm | `/nextcloud-app` | `chore(nextcloud)` |
| composer | `/nextcloud-app`, `/nextcloud-app/tests/Integration` | `chore(nextcloud)` |
| gomod | `/hetzner` | `chore(hetzner)` |
| docker (Dockerfile `FROM`) | `/docker/installation`, `/mcp-server` | `chore` |
| docker-compose (`image:` lines) | each `docker/` and `hetzner/docker/` stack | `chore` |
| github-actions | `/` | `chore` |

Minor and patch updates are grouped into a single PR per ecosystem; majors
arrive as individual PRs so they can be evaluated on their own. Each ecosystem
is capped at 5 open PRs.

What Dependabot does not see (floating tags, toolchain lines, CI runtime versions),
and how an update round or a security release is run, is in
[Updates and security releases](update-plan.md).

The `docker` ecosystem reads only Dockerfiles; compose files need the separate
`docker-compose` ecosystem. PostgreSQL majors are ignored there, because they need a
dump and restore ([Upgrading PostgreSQL to 18](../hetzner/advanced.md#upgrading-postgresql-to-18)).

Two things follow from this:

- **Follow the [image tag policy](#docker-image-tags).** Dependabot keeps a tag's
  precision: it bumps `v3.7.19` to `v3.7.20`, but never proposes anything for a
  service on `v3` or `:latest`.
- **Transitive vulnerabilities usually need a lockfile refresh, not a bump.**
  Direct dependencies tend to declare their own dependencies as ranges, so the
  fix is often `npm audit fix` plus committing the lockfile. Check the alert's
  dependency path before assuming a direct dependency is at fault.

### Docker image tags

Every compose and Dockerfile image follows one rule:

- **Exact version tag** (`traefik:v3.7.19`, `redis:8.10.3-alpine`, `postgres:18.7`) for
  every image whose upstream publishes versions. Dependabot raises the bumps, so each
  change arrives as a reviewed PR.
- **Floating tag**, only for images upstream rebuilds in place for security fixes:
  `nextcloud:35-apache` (PHP), `node:26-alpine` (Node.js) and
  `tecnativa/docker-socket-proxy:3.4` (HAProxy and Alpine; upstream publishes no
  version tags). A pull picks up the rebuild: `--pull` in the dev Makefile and the
  release build, and `aiquila-hetzner deploy` on servers. Dependabot proposes only their
  major bumps, and the [PHP Images workflow](#php-images-workflow-php-imagesyml) flags
  the PHP ones when they fall behind.
- **First-party images** (`aiquila-mcp:latest`, `aiquila-nextcloud`) are the exception.
  Releases version them, and `aiquila-hetzner upgrade` pins the MCP tag on servers.

Exact pins in a Hetzner server's rendered `docker-compose.yml` change when the stack is
rebuilt, or through `aiquila-hetzner upgrade --images`, which moves the third-party
images to the release's pins. Without `--images`, `upgrade` pins only the MCP image and
lists the rest as drift ([`upgrade` › Third-party images](../hetzner/commands.md#third-party-images)).

## Code Review Workflows

### Automatic (`claude-code-review.yml`)

Runs on every pull request to `main` and posts inline comments.

Permissions are `contents: read` plus `pull-requests: write`. The write scope is what
lets the review post its comments — with `pull-requests: read` the job still succeeds
and still runs Claude, but every finding is silently dropped, which looks exactly like
a clean review.

`claude-code-action` refuses non-human actors unless they are listed in
`allowed_bots`. `dependabot[bot]` is allow-listed; any other bot needs adding there
or its PRs fail with `Workflow initiated by non-human actor`. The allow-list
lowercases and strips a trailing `[bot]`, so either spelling matches.

### Fork pull requests

**The automatic review cannot run on a fork PR.** GitHub does not mint an OIDC token
for a `pull_request` event from a fork, so the job fails with
`Could not fetch an OIDC token` no matter what permissions the workflow declares.
That red check is infrastructure, not a verdict on the code, and should not block a
merge.

Two other things follow from the same rule, and are worth understanding before
approving anything:

- A fork's workflow runs park at `action_required` until a maintainer approves them,
  so no checks appear at first. Approving releases the **compute**, not the secrets —
  repository secrets are never passed to a fork's `pull_request` run.
- Never check out a fork branch and build or test it on your own machine. `npm ci`
  alone executes arbitrary lifecycle scripts with your SSH keys, npm tokens and cloud
  credentials in reach. Let CI run it, or use a throwaway container.

There is deliberately **no `pull_request_target` trigger** in this repository. That is
the trigger that *would* hand secrets to fork-controlled code. Keep it that way.

### Manual (`manual-code-review.yml`)

The review path for fork PRs. Triggered by a maintainer:

```bash
gh workflow run manual-code-review.yml -f pr=504
```

- `workflow_dispatch` can only be started by an account with **write access**, so an
  outside contributor cannot trigger a review of their own pull request.
- It runs in the base-repository context, which is exactly what the `pull_request`
  event denies a fork — so the credentials are available.
- **Fork code is never executed.** The job checks out this repository's default
  branch, *not* the PR head, and Claude is given only the inline-comment tool: no
  shell, no install, no build, no test run. The diff is read as data.
- Permissions are `contents: read` plus `pull-requests: write`, so the worst case for
  a hostile diff attempting prompt injection is an unwanted comment.

## Automated Release Workflows

AIquila uses automated release workflows that trigger when you bump the version number and push to `main`.

> **Never push a tag with `git push` from a release job.** `GITHUB_TOKEN` is a GitHub App
> token without the `workflows` scope, and the `permissions:` block cannot grant that scope.
> Git then refuses any ref push whose tree differs from the default branch under
> `.github/workflows/` — so a second PR touching a workflow, merging in the seconds between
> a release commit and its tag push, kills the release. All three workflows let
> `softprops/action-gh-release` create the tag through the Releases API instead, pinned to
> the right commit with `target_commitish: ${{ github.sha }}`.

### Releasing the MCP server and the Nextcloud app

Both components share one version number and are released together, from one PR:

```bash
git checkout -b chore/release-X.Y.Z

cd mcp-server
npm version X.Y.Z --no-git-tag-version   # package.json, package-lock.json
npm run build                            # syncs the versions in server.json
vim server.json                          # the ghcr.io image tag is not synced

cd ../nextcloud-app
npm version X.Y.Z --no-git-tag-version   # package.json, package-lock.json
vim appinfo/info.xml                     # <version>X.Y.Z</version>
```

Merging the PR starts both release workflows, which compare the version with the previous
commit on `main`. The release notes are generated from the commit subjects since the
component's previous tag.

### MCP Server Release (`mcp-release.yml`)

**Triggers:** Automatically when version changes in `mcp-server/package.json` on push to `main`

**What it does:**
1. Detects version change in `package.json`
2. Runs tests and builds the project
3. Creates tag `mcp-vX.X.X`
4. Packages: `dist/`, `package.json`, `README.md`
5. Creates GitHub release with `aiquila-mcp-vX.X.X.tar.gz`
6. In parallel (after release):
   - Pushes Docker image to GHCR (`ghcr.io/elgorro/aiquila-mcp`, tags `X.X.X` and `latest`), pulling `node:26-alpine` afresh so each release ships the latest Node.js patch
   - Publishes npm package (`aiquila-mcp` on npmjs.com)
7. **Waits for manual approval** of the `mcp-publish` environment, once both npm and Docker succeeded
8. Publishes to MCP Registry (`io.github.elgorro/aiquila-mcp`)
9. Tags the Docker image `stable`

**How to release:** see [Releasing the MCP server and the Nextcloud app](#releasing-the-mcp-server-and-the-nextcloud-app).
npm and GHCR are published without approval; the MCP Registry publish and the `stable` tag
wait for it. Open the workflow run in
[Actions](https://github.com/elgorro/aiquila/actions/workflows/mcp-release.yml), click
**Review deployments** and approve `mcp-publish`.

### Nextcloud App Release (`nc-release.yml`)

**Triggers:** Automatically when version changes in `nextcloud-app/appinfo/info.xml` on push to `main`

**What it does:**
1. Detects version change in `info.xml`
2. Runs composer tests
3. Builds frontend (`npm run build`)
4. Creates tag `nc-vX.X.X`
5. Packages app (excludes: tests/, vendor/, node_modules/, src/)
6. Signs package (if `NC_SIGN_KEY` secret exists)
7. Creates GitHub release with `aiquila.tar.gz` and signature
8. **Publishes nightly** to the Nextcloud App Store beta channel (`"nightly": true`) — no approval needed
9. **Waits for manual approval** (via GitHub environment protection)
10. Publishes stable release to Nextcloud App Store

**How to release:** see [Releasing the MCP server and the Nextcloud app](#releasing-the-mcp-server-and-the-nextcloud-app).
The nightly is published without approval; the stable release waits for it. Open the
workflow run in [Actions](https://github.com/elgorro/aiquila/actions/workflows/nc-release.yml),
click **Review deployments** and approve `nextcloud-appstore`.

A release is complete only when both runs are approved: `mcp-publish` in
`mcp-release.yml` and `nextcloud-appstore` in `nc-release.yml`.

### Hetzner CLI Release (`hetzner-release.yml`)

**Triggers:** Automatically when version changes in `hetzner/VERSION` on push to `main`

**What it does:**
1. Detects version change in `hetzner/VERSION`
2. Builds Linux amd64/arm64 Go binaries. The app and MCP server version in the tree is built
   in as the default target of `upgrade`; the build fails if the two differ
3. Generates SHA-256 checksums
4. Signs all artifacts with cosign (GitHub OIDC — no secrets needed), one
   `<artifact>.sigstore.json` bundle each, carrying both the signature and the
   certificate. Verify with `cosign verify-blob --bundle <artifact>.sigstore.json`.
   Each signature is tried three times, since the runner's OIDC token endpoint
   fails transiently now and then
5. Creates tag `hetzner-vX.X.X` and GitHub Release

**How to release:** set `hetzner/VERSION` in a PR of its own or with the change that needs
the release. Merging it starts the workflow. The app and MCP server version in the tree must
be released by then, or in the same merge: `upgrade` installs it by default. A CLI release
moves that default, so users of an older CLI pass `--version` to get a newer one.

### Hetzner Integration Test (`hetzner-integration-test.yml`)

**Triggers:** Manual dispatch (`workflow_dispatch`)

**What it does:**
1. Provisions two Hetzner cloud servers:
   - Nextcloud server (`cpx22`) — Nextcloud with the AIquila app installed
   - MCP server (`cpx12`) — MCP server pointing at the Nextcloud instance
2. Runs 7 test groups: `oauth`, `tools`, `mcp_protocol`, `nc_app`, `connector` (off by default), `infra`,
   `inference` (off by default; creates an Inference Token capped at €1 and sends one prompt, a few cents a run)
3. Always destroys servers on completion (orphan cleanup ensures no leaked resources); the
   `inference` group then checks that no Inference Token is left

Each step is a deterministic check; the job fails when any step fails, and the job summary
and the `integration-result` artifact list every step's outcome. See the
[assertion model](../hetzner/integration-test.md#assertion-model).

**Required secrets:** `HCLOUD_TOKEN` (also creates the inference group's Inference Token);
`ANTHROPIC_API_KEY` for the optional connector test and exploratory agent

See [`docs/hetzner/ci-flow.md`](../hetzner/ci-flow.md) for the detailed timeline and cost breakdown.

### UAT environment (`uat.yml`)

**Triggers:** manual dispatch; daily at 04:23 UTC.

**What it does:** on dispatch, builds `aiquila-hetzner` and runs `uat <action>` (`status`,
`up`, `reseed`, `extend` or `down`) on the long-lived UAT server. With `run_e2e` it then runs
the Playwright suite against it, with `run_integration` the integration checks
(`INTEGRATION_TARGET=existing`, no provisioning). Results go to the `uat-results` artifact.
The runner's address is added to the server's SSH rule first and removed in a final step that
always runs. The daily run is `uat sweep`, which destroys the server once its expiry label has
passed. One run at a time (`concurrency: uat`). Every command's output goes through
`hetzner/scripts/mask-ips`, and the domains and credentials are masked. See
[UAT Environment](../hetzner/uat.md).

| Input | Default | |
|---|---|---|
| `action` | `status` | `up`, `reseed`, `extend`, `status`, `down` |
| `ttl` | `168h` | for `up` and `extend` |
| `server_type` | `cpx32` | for `up` when it creates the server |
| `hetzner_inference` | `false` | for `up` when it creates the server |
| `run_e2e`, `run_integration` | `false` | run the suites afterwards |

**Secrets:** `HCLOUD_TOKEN`; `UAT_SSH_PRIVATE_KEY` (the server's SSH key: generate it once with
`ssh-keygen -t ed25519 -N ''`; whoever creates the server must use the same key);
`UAT_NC_DOMAIN`, `UAT_MCP_DOMAIN` and, for DNS records, `UAT_DNS_ZONE`. The domains are
secrets so that they are masked in the logs.

### Docker E2E (`e2e.yml`)

**Triggers:** pull requests and pushes to `main` touching `mcp-server/`, `docker/e2e/`
or the shared Login Flow helper; nightly; manual dispatch. It is not a required
check, so its `paths:` filter cannot leave a PR waiting.

**What it does:** builds the MCP image from the checkout and starts it next to a stock
`nextcloud:35-apache` in `docker/e2e/`, with `NEXTCLOUD_URL=http://nc` and
`NEXTCLOUD_PUBLIC_URL` on the runner's localhost — the topology of the Hetzner full stack.
`docker/e2e/scripts/test-internal-host.sh` then signs in a non-admin user and a TOTP user
through OAuth 2.1 and Login Flow v2, and checks that the sign-in link is on the public URL,
that tools act as the signed-in user and admin-only tools are refused, and that revoking the
refresh token removes the "AIquila MCP" device in Nextcloud. It ends by starting the server
without `NEXTCLOUD_PUBLIC_URL` and expecting the startup warning. No secrets are used.

Run it locally (needs the Docker buildx plugin):

```bash
cd docker/e2e
docker compose up -d --build
./scripts/test-internal-host.sh
docker compose down -v
```

### Upgrade path (`upgrade.yml`)

**Triggers:** pull requests and pushes to `main` touching `nextcloud-app/lib/Migration/`,
`mcp-server/src/auth/` (the grant storage), `docker/upgrade/`, `docker/mock-llm/` or the shared Login Flow
helper; nightly, since a repair step or a new `nextcloud:35-apache` image can break an
upgrade without a migration changing; manual dispatch, with an optional `from` release. It
is not a required check, so its `paths:` filter cannot leave a PR waiting.

**What it does:** every other test starts from an empty database. This one starts from the
last `nc-v*` release, in `docker/upgrade/` (PostgreSQL, stock `nextcloud:35-apache`, the
release's `ghcr.io/elgorro/aiquila-mcp` image, and the canned OpenAI-compatible model in
`docker/mock-llm/` that the app's `local` provider talks to). `docker/upgrade/scripts/test-upgrade.sh`:

1. installs the release tarball into `custom_apps` and signs a user in to the MCP server
   (OAuth 2.1 and Login Flow v2), which leaves a grant in its state database;
2. seeds through the app's own API (`scripts/seed.py`): conversations and messages, the
   usage rows they write, a project, a prompt, a Coworker with a run, and an MCP server
   with an encrypted bearer token. Seeding through the API keeps the fixtures valid as the
   schema changes;
3. replaces the app with the working tree's build and runs `occ upgrade`, then rebuilds the
   MCP server from `mcp-server/` on the same state volume. When the working tree has the
   released version, the installed copy is bumped one patch level, as Nextcloud only
   upgrades an app whose `info.xml` is newer;
4. checks that every shipped migration is recorded as run, that the old access token and a
   token refreshed from the old grant still call `list_files`, that everything seeded reads
   back unchanged, that a chat, a Coworker run and the seeded MCP server still work, and
   that the app logged no errors.

Run it locally (needs Docker with buildx, and `gh` to download the release):

```bash
cd docker/upgrade
./scripts/test-upgrade.sh                        # builds the app tarball first
UPGRADE_FROM=0.6.2 ./scripts/test-upgrade.sh     # start from another release
UPGRADE_NEW_TARBALL=../installation/aiquila.tar.gz UPGRADE_KEEP=1 ./scripts/test-upgrade.sh
```

### Secrets

#### For MCP Server Publishing (One-time setup — no secrets required)

Both the npm publish and MCP Registry publish jobs authenticate via **GitHub OIDC** — no
long-lived tokens to store or rotate.

**npm Trusted Publisher (one-time setup on npmjs.com)**
- Go to: [npmjs.com](https://www.npmjs.com) → sign in → package `aiquila-mcp` → Settings →
  Trusted Publishers → Add a publisher
- Provider: **GitHub Actions**
- Repository: `elgorro/aiquila`
- Workflow filename: `mcp-release.yml`
- Environment: *(leave blank)*

Once configured, the `npm-publish` job authenticates via GitHub OIDC automatically.
No token to rotate or store.

The MCP Registry publish step also uses **GitHub OIDC** (`id-token: write` permission) — no extra secret needed.

### Setup Required GitHub Secrets

Navigate to: **Repository Settings → Secrets and variables → Actions → New repository secret**

#### For Nextcloud App Signing (Required)

1. **`NC_SIGN_KEY`** - Your private key content
   ```bash
   # Copy your private key content
   cat ~/.nextcloud/certificates/aiquila.key
   # Paste entire content (including BEGIN/END lines) into secret
   ```

The certificate is not a secret: the App Store holds it from the app's registration.

#### For Nextcloud App Store Publishing (Required for auto-publish)

2. **`NEXTCLOUD_APPSTORE_TOKEN`** - Your app store API token
   - Get from: [apps.nextcloud.com](https://apps.nextcloud.com) → Account Settings → API Token

#### For Hetzner Integration Test (Required for E2E tests)

3. **`HCLOUD_TOKEN`** — Hetzner project API token with Read & Write (provisions and destroys test servers, DNS records and the inference test's Inference Token)

4. **`ANTHROPIC_API_KEY`** — Anthropic API key (used by the connector test group)

#### For the UAT environment

5. **`UAT_SSH_PRIVATE_KEY`**, **`UAT_NC_DOMAIN`**, **`UAT_MCP_DOMAIN`**, **`UAT_DNS_ZONE`** —
   see [UAT environment](#uat-environment-uatyml). `HCLOUD_TOKEN` is shared with the
   integration test.

### Setup Manual Approval Gates

Two environments hold a release until a maintainer approves it:

| Environment | Workflow | Job it holds |
|---|---|---|
| `mcp-publish` | `mcp-release.yml` | `mcp-registry-publish` (and `tag-stable` after it) |
| `nextcloud-appstore` | `nc-release.yml` | the stable App Store publish (the nightly goes out without it) |

For each:

1. Go to **Repository Settings → Environments**
2. Create the environment
3. Enable "Required reviewers" and add yourself
4. Under "Deployment branches and tags", allow `main` only
5. Save

Versions to bump for a release are listed under
[Releasing the MCP server and the Nextcloud app](#releasing-the-mcp-server-and-the-nextcloud-app).

### Frontend E2E (`frontend-e2e.yml`)

**Triggers:** nightly; manual dispatch; pull requests touching `nextcloud-app/tests/e2e/`,
`nextcloud-app/playwright.config.js`, `docker/mock-llm/` or the workflow. It is not a
required check while the suite settles, so a flaky selector does not block a merge, and
its `paths:` filter cannot leave a PR waiting.

**What it does:** starts the dev stack (`make up` in `docker/installation/`) on an empty
database, waits for the install hook to enable the app, and runs `make test-e2e`: the
Playwright suite in Firefox, with the `mock-llm` service as the model. On failure it
uploads the traces, screenshots, videos and HTML report as the `playwright-results`
artifact, and prints the container logs. No secrets are used.

Caddy gets host port 8443 here (`CADDY_HTTPS_PORT`), because 443 is sometimes taken on the
runner; the suite uses `http://localhost:8080` and does not go through Caddy. The step logs
what listens on 443 before the start, and all listening ports when `make up` fails.

What the suite covers and how to run it locally:
[Frontend E2E tests](testing.md#frontend-e2e-tests).

## Local Development

### Running Tests Locally

**MCP Server:**
```bash
cd mcp-server
npm test           # Run once
npm run test:watch # Watch mode
```

**Nextcloud App:**
```bash
cd nextcloud-app
composer install
composer test
```

### Running Linters Locally

```bash
cd mcp-server
npm run lint       # Check for errors
npm run lint:fix   # Auto-fix errors
npm run typecheck  # Type check (tsc --noEmit)
npm run format     # Format with Prettier

cd nextcloud-app
npm run lint       # ESLint on the Vue frontend
npm run lint:fix   # Auto-fix what it can
```

### Pre-commit Checklist

Before pushing:
1. `npm run lint` passes
2. `npm test` passes
3. `npm run typecheck` passes (no type errors)

## Troubleshooting

### A check is stuck on "Expected — Waiting for status to be reported"

The check is **required** in branch protection, but its job never ran, so it never
reported. Nothing you push will clear it and there is no run to re-run.

The cause is almost always a `paths:` filter on the workflow's trigger, or a
job-level `if:`, that filtered the job out for this PR. Fix the workflow rather than
the PR: let the job always run and gate its steps instead — see
`.github/workflows/test.yml`. Removing the check from branch protection also clears
it, at the cost of the gate.

### `claude-review` is red on a fork PR

Expected, and not a verdict on the code — a fork gets no OIDC token, so the job
cannot authenticate. Do not let it block the merge. Run the manual review instead:

```bash
gh workflow run manual-code-review.yml -f pr=<N>
```

### A fork PR shows no checks at all

Its workflow runs are parked awaiting maintainer approval:

```bash
gh api repos/elgorro/aiquila/actions/runs --paginate \
  --jq '.workflow_runs[] | select(.head_branch=="<branch>" and .conclusion=="action_required") | "\(.id) \(.name)"'
gh api --method POST repos/elgorro/aiquila/actions/runs/<run_id>/approve
```

Read the diff before approving — the runner executes the fork's test code.

### Tests Failing in CI

- Check Node.js version matches (26)
- Check PHP version matches (8.5)
- Run tests locally to reproduce

### Lint Errors

```bash
# See what would change
npx prettier --check src/

# Auto-fix
npm run lint:fix && npm run format
```

### Release Not Triggering

- Ensure version actually changed in the correct file:
  - MCP: `mcp-server/package.json`
  - Nextcloud: `nextcloud-app/appinfo/info.xml`
- Check you pushed to `main` branch
- Check workflow runs in Actions tab
- Ensure changes are in the correct directory path
- Workflow ignores changes to `*.md` files and `tests/` directories

### npm Publish Fails

- Verify the **Trusted Publisher** is configured on npmjs.com for the `aiquila-mcp` package
  (see "For MCP Server Publishing" under Secrets above)
- If the job reports a 401 or "no authentication" error, confirm `permissions: id-token: write`
  is present in the `npm-publish` job and the Trusted Publisher entry matches the repository
  and workflow filename exactly
- Check that the version being published doesn't already exist on npmjs.com (re-publishing the same version fails)
- Run `npm pack` locally in `mcp-server/` to confirm the package builds cleanly before pushing

### MCP Registry Publish Fails

- The job uses GitHub OIDC (`id-token: write`) — no extra secret required, but the repository must be in the `io.github.elgorro` namespace for the OIDC claim to match
- If `mcp-publisher login github-oidc` fails, check that the job's `permissions` block includes `id-token: write`
- If `mcp-publisher publish` reports a version conflict, confirm `server.json` version update step ran successfully in the workflow logs

### App Store Publishing Fails

- Verify secrets are set: `NC_SIGN_KEY`, `NEXTCLOUD_APPSTORE_TOKEN`
- Check signature is valid (download .tar.gz and .sig, verify locally)
- Ensure app is registered at apps.nextcloud.com
- Check app store API response in workflow logs

## Customization

### Adding New Test Jobs

Edit `.github/workflows/test.yml`. Add a boolean for the component to the `changes`
job, then gate the new job's steps on it — do **not** filter the job off the trigger
or skip it with a job-level `if:`, or it can never become a required check:

```yaml
jobs:
  changes:
    outputs:
      mynewthing: ${{ steps.filter.outputs.mynewthing }}
    # ... add `mynewthing=$(match '^my-new-thing/')` to the filter step

  my-new-thing:
    name: My New Thing Tests
    runs-on: ubuntu-latest
    needs: changes
    steps:
      - uses: actions/checkout@v5
        if: needs.changes.outputs.mynewthing == 'true'
      # ... further steps, each with the same `if:`

      - name: No My New Thing changes
        if: needs.changes.outputs.mynewthing != 'true'
        run: echo "Nothing to test." >> "$GITHUB_STEP_SUMMARY"
```

The job name is what branch protection matches, so keep it stable once the check is
required.

### Changing Node.js Version

Update in all workflows:
```yaml
- name: Setup Node.js
  uses: actions/setup-node@v7
  with:
    node-version: '26'  # Change version here
```
