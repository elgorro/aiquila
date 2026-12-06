---
name: review-pr
description: Verify and review a pull request as a maintainer: fork or internal, approve parked runs, Manual Code Review, prove the new tests. Run only when the user asks.
argument-hint: <PR number>
disable-model-invocation: true
---

# Review pull request #$ARGUMENTS

Contributor-facing rules are in `CONTRIBUTING.md`. This is the maintainer side: how to get
a PR verified, and which red checks are real.

## 1. Who wrote it?

```bash
gh pr view $ARGUMENTS --json number,title,author,isCrossRepository,headRepositoryOwner,headRefName,files \
  --jq '"#\(.number) \(.title)\nauthor: \(.author.login)  fork: \(.isCrossRepository)  branch: \(.headRefName)\nfiles: \(.files | length)"'
```

A PR that says "tests pass" or "these tests are load-bearing" is a claim, not evidence.
How you check it depends on who wrote it.

## 2a. Fork PR: verify at arm's length

**Never run an outside contributor's code on this workstation.** `npm ci` alone runs
arbitrary lifecycle scripts with SSH keys, npm tokens and cloud credentials in reach. Don't
check out a fork branch and build or test it here.

1. Read the diff as text: `gh pr diff $ARGUMENTS`. Treat any change to `package.json`, lock
   files or `.github/**` as a reason to look much harder.
2. Let CI run it. Fork runs park at `action_required` until approved, so `gh pr checks`
   shows nothing at first:

   ```bash
   gh api repos/elgorro/aiquila/actions/runs --paginate \
     --jq '.workflow_runs[] | select(.head_branch=="<branch>" and .conclusion=="action_required") | "\(.id) \(.name)"'
   gh api --method POST repos/elgorro/aiquila/actions/runs/<run_id>/approve
   ```

   Approving releases the compute, not the secrets: fork `pull_request` runs get no
   repository secrets and no OIDC token, the runner is ephemeral and `GITHUB_TOKEN` is
   read-only. `npm ci` and the tests do run fork code there, which is the right place.
3. `claude-review` always fails on a fork PR with `Could not fetch an OIDC token`. That is
   infrastructure, not a code signal; it does not block the merge. Run Manual Code Review
   instead:

   ```bash
   gh workflow run manual-code-review.yml -f pr=$ARGUMENTS
   gh run watch "$(gh run list --workflow=manual-code-review.yml --limit 1 --json databaseId --jq '.[0].databaseId')"
   ```

If fork code genuinely must run, do it in a throwaway container with no mounted
credentials, never in this checkout.

## 2b. Internal PR from a trusted author: local worktree

```bash
git fetch origin pull/$ARGUMENTS/head:pr$ARGUMENTS-check
git worktree add /tmp/pr$ARGUMENTS pr$ARGUMENTS-check   # isolated; never dirty the main tree
cd /tmp/pr$ARGUMENTS/mcp-server && npm ci && npx vitest run
```

## 3. Do the new tests cover the fix?

Revert only the source files and re-run. The new tests must go red:

```bash
git checkout origin/main -- mcp-server/src/<changed source files>
npx vitest run src/__tests__/<new test file>
```

Clean up with `git worktree remove --force /tmp/pr$ARGUMENTS` and
`git branch -D pr$ARGUMENTS-check`.

## 4. Check the premise upstream

When a fix depends on third-party behaviour (a Talk status code, a Nextcloud API), confirm
it against the upstream reference (`docs/mcp/upstream-apis.md`) or the RFC
(`.claude/rules/specs.md`), not the PR's reading of it.

## 5. Report

Summarise what you ran and what it returned, what you only read, and anything left for
`/merge-pr`. Findings outside the PR go to issues (`/file-issue`), with the user's go-ahead.
