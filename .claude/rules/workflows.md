---
paths:
  - ".github/**"
---

# GitHub workflows

Document CI behaviour changes in `docs/dev/ci-cd.md`.

## Required checks must always report

**Never put a `paths:` filter on the trigger of a workflow whose job is a required status
check, and never gate such a job with a job-level `if:`.** Either way the job does not run,
so it never reports, and the PR hangs on `Expected — Waiting for status to be reported` with
no way to clear it. Let the job always run and gate its *steps* instead:
`.github/workflows/test.yml` has a `changes` job that diffs against the base commit and
publishes per-component booleans, and each test job gates its steps on those. A workflow
change sets every component to true, so CI revalidates itself. `lint.yml` does the same
inline.

Required checks are `ESLint & Prettier`, `MCP Server Tests` and `Nextcloud App Tests`:

```bash
gh api repos/elgorro/aiquila/branches/main/protection --jq '.required_status_checks.contexts'
```

## Fork safety

- **No `pull_request_target` trigger, anywhere.** It runs with the base repo's secrets on
  fork-controlled code. Plain `pull_request` runs from a fork get no secrets and no OIDC
  token, which is why approving a parked fork run is safe.
- A side effect: `claude-review` always fails on fork PRs with `Could not fetch an OIDC
  token`. Manual Code Review (`manual-code-review.yml`, `workflow_dispatch`, write access
  only) covers them: it checks out the default branch, not the PR head, and grants no shell
  tool, so fork code is read as data and never executed. Keep it that way.

## Bots

`claude-code-action` rejects non-human actors unless they are in `allowed_bots`
(`claude-code-review.yml`). `dependabot[bot]` is allow-listed. A new bot needs adding there,
or it fails with `Workflow initiated by non-human actor`.

## Release workflows

Never push a tag with `git push` from a release job; let `softprops/action-gh-release`
create it (`docs/dev/ci-cd.md#automated-release-workflows` explains why).
