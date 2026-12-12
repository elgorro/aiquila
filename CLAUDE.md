# AIquila — Claude Code Configuration

@AGENTS.md

This file holds what every session needs. The rest loads on demand:

| Where | Loads | Holds |
|---|---|---|
| `AGENTS.md` (imported above) | always | tool-neutral agent rules; points at `CONTRIBUTING.md` |
| `.claude/rules/*.md` | when a file matching the rule's `paths:` is read or edited | per-area rules: `nextcloud-app/`, `mcp-server/`, specs and auth, MCP tools, `docs/`, `docker/`, `hetzner/`, `.github/` |
| `.claude/skills/*/SKILL.md` | when invoked as `/name`, or picked by its description | procedures: `/review-pr`, `/merge-pr`, `/file-issue`, `/triage`, `/release`, `/dev-stack-test`, `/new-mcp-tool` |
| `.claude/settings.json` | always | shared permissions and the format hook |
| `CLAUDE.local.md` | always, if present | your private notes: hosts, networks, where credentials live. Gitignored, never committed |

One fact, one home. A rule or skill links to `CONTRIBUTING.md`, `AGENTS.md` or `docs/`
instead of restating them.

## Project overview

Monorepo, three independently released components:

- **`mcp-server/`**: TypeScript/Node.js MCP server. npm package `aiquila-mcp` (npmjs.com
  account `aiquila`), versioned in `package.json`
- **`nextcloud-app/`**: PHP Nextcloud app (Composer), versioned in `appinfo/info.xml`.
  Developed and tested on PHP 8.5; the declared floor is 8.4
- **`hetzner/`**: Go CLI `aiquila-hetzner`, versioned in `hetzner/VERSION`

The MCP server and the Nextcloud app share one version number. Docs live in `docs/`.
Docker environments live in `docker/`: dev in `installation/`, prod in `standalone/`.

Commands per component are in `CONTRIBUTING.md` (MCP server, Nextcloud app, Hetzner CLI).
Editing a `.ts` file under `mcp-server/src/` runs prettier on it automatically (the
`PostToolUse` hook in `.claude/settings.json`). `npx prettier --check src/` before committing
still applies.

## Architecture

- **Transports**: stdio (Claude Desktop) or Streamable HTTP (Docker/Claude.ai)
- **Auth**: built-in OAuth 2.1 provider (`MCP_AUTH_ENABLED=true`), PKCE, HS256 JWT via
  `jose`. Users sign in on Nextcloud through Login Flow v2. Every tool call acts as the
  signed-in user with the app password Nextcloud issued (`src/nc-context.ts`), stored
  encrypted per grant
- **Logging**: structured JSON to stderr via pino (`LOG_LEVEL`, default `info`). Always
  stderr: stdout is reserved for the MCP protocol (stdio transport)
- **Deployment**: the MCP server and Nextcloud run on separate subdomains. Same-domain or
  path-prefix setups are not supported, and the docs don't describe them

Full details: `docs/dev/mcp-server-architecture.md`, including the environment variable
reference.

## Workflow

Branches, Conventional Commits with scope, closing keywords and the PR template are in
`CONTRIBUTING.md` and `AGENTS.md`. On top of that:

### A PR is not done until its checks are green

**Opening a PR is not the end of the task. Watch it to a conclusion.** `gh pr create`
returns a URL, not a result. Run `gh pr checks <N> --watch` and report the actual outcome.
Never describe a PR as finished, ready or passing on the strength of a local run alone. CI
tests things a working tree does not: a clean checkout, `npm ci` against the committed
lockfile, and a different Node, PHP and Go than yours.

If a check goes red, fix it in the same PR. The exception is `claude-review` on a fork PR,
which always fails with `Could not fetch an OIDC token` (see `/review-pr`).

Required checks are `ESLint & Prettier`, `MCP Server Tests` and `Nextcloud App Tests`. A
check stuck on `Expected — Waiting for status to be reported` is usually a workflow that
never ran (see `.claude/rules/workflows.md`).

### Documentation is part of the change

**Checking the docs is mandatory on every change. Updating them is mandatory when
behaviour changed**, in the same PR, not a follow-up. Which page covers what:
`CONTRIBUTING.md#documentation`.

- **Docs exist for the area you touched:** check them against the code as it is now, not
  only the lines your change affects. Fix stale statements in the same PR.
- **No docs exist for it:** say so and offer to write them. Don't skip it silently.

### Findings go to GitHub issues

Work turns up things outside the task: bugs, stale docs, missing tests, upstream drift,
follow-up ideas. Don't leave them in the chat transcript. For each one, offer to:

- **create** an issue (`/file-issue`: type, component labels, milestone);
- **update** an existing issue that already covers it, with a comment that adds the new
  evidence;
- **link** related issues and PRs (`Related to #N`, or a closing keyword when the PR
  resolves the issue).

Search first (`gh issue list --state all --search "<terms>"`) so you don't open a
duplicate. Offer, and don't file without the user's go-ahead.
