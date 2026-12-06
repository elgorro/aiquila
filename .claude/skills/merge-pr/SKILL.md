---
name: merge-pr
description: Check a pull request is mergeable and squash-merge it with a trimmed commit message. Run only when the user asks.
argument-hint: <PR number>
disable-model-invocation: true
---

# Merge pull request #$ARGUMENTS

1. **State:**

   ```bash
   gh pr view $ARGUMENTS --json mergeable,mergeStateStatus,reviewDecision,headRepositoryOwner,headRepository,headRefName
   ```

   - `BLOCKED` + `REVIEW_REQUIRED`: needs an approving review.
   - `UNSTABLE`: only a non-required check is red (typically `claude-review` on a fork).
     Mergeable.
   - Required checks are `ESLint & Prettier`, `MCP Server Tests` and `Nextcloud App Tests`.

2. **Up to date:** `behind_by` must be 0.

   ```bash
   gh api repos/elgorro/aiquila/compare/main...<owner>:<repo>:<branch> --jq '{ahead_by,behind_by}'
   ```

3. **Closing keyword:** the description has `Closes #N` (or `Fixes` / `Resolves`) for the
   issue it resolves. A bare `(#N)` does not close it.

4. **Commit message:** squash-merge to match history (`fix(mcp): ... (#504)`). Squash keeps
   the contributor as author. The squash body defaults to the PR description, HTML comments
   and checklists included: trim it to what belongs in history, keep the closing keyword and
   co-author lines.

   ```bash
   gh pr merge $ARGUMENTS --squash --subject "<conventional title> (#$ARGUMENTS)" --body-file <trimmed body>
   ```

Show the user the subject and trimmed body and get a yes before running the merge.
