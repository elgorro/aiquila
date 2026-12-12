---
name: release
description: Prepare a release PR of the MCP server and Nextcloud app (shared version) or the Hetzner CLI - version choice, every file to bump, the approvals after merge. Run only when the user asks.
argument-hint: <version, or empty to propose one>
disable-model-invocation: true
---

# Release $ARGUMENTS

The workflows do the publishing; a release is a version bump merged to `main`. The process
is `docs/dev/ci-cd.md#automated-release-workflows`. Read it, then:

## 1. Pick the version

Default to the next **patch** (0.7.0 → 0.7.1), also for additive features, new options,
dependency refreshes and security fixes. Propose a minor bump only for a breaking change (an
API removed, a default changed, a rename) or a large coordinated rollout, and say why.

The MCP server and the Nextcloud app always share one version. The Hetzner CLI has its own
(`hetzner/VERSION`).

```bash
git log --oneline "$(git describe --tags --match 'mcp-v*' --abbrev=0)"..HEAD -- mcp-server nextcloud-app
```

## 2. Bump every location

On a `chore/release-X.Y.Z` branch:

- `mcp-server/package.json` and `package-lock.json`: `npm version X.Y.Z --no-git-tag-version`
- `mcp-server/server.json`: `npm run build` syncs the `version` fields; the
  `ghcr.io/elgorro/aiquila-mcp:<version>` image tag is **not** synced, edit it by hand
- `nextcloud-app/package.json` and `package-lock.json`: `npm version X.Y.Z --no-git-tag-version`
- `nextcloud-app/appinfo/info.xml`: `<version>`
- `hetzner/VERSION`, when the Hetzner CLI is part of the release
- `docs/mcp/upstream-apis.md`: every row whose `Introduced` is `—` gets this version, its
  commit and date ([which commit](../../../docs/mcp/upstream-apis.md#keeping-it-current))

```bash
git grep -n "<old version>" -- mcp-server/package.json mcp-server/server.json nextcloud-app/package.json nextcloud-app/appinfo/info.xml hetzner/VERSION
```

Commit as `chore: release X.Y.Z of the MCP server and Nextcloud app` (add the Hetzner CLI
version when included), open the PR and watch the checks.

## 3. After the merge

Merging starts `mcp-release.yml`, `nc-release.yml` and (if `VERSION` changed)
`hetzner-release.yml`. npm, GHCR and the App Store nightly publish without approval. The
release is complete only when the user approves both protected environments in Actions
(**Review deployments**): `mcp-publish` (MCP Registry + `stable` tag) and
`nextcloud-appstore` (stable App Store release). Watch the runs and report each one's
outcome.
