---
name: triage
description: Find open issues missing a type or Priority and set them; assign issues to external contributors. Run only when the user asks.
disable-model-invocation: true
---

# Triage issues

Every open issue has a type and a `Priority`. Issue types and fields are defined on the
`elgorro` account, so they apply to all its repos; changing the definitions needs the
`user` token scope (`gh auth refresh -s user`). The classification axes are in
`/file-issue` and `CONTRIBUTING.md#issue-types-and-labels`.

- Don't add a type for anything that cuts across the others. That belongs in a label.
- Types and fields exist on issues only. PRs carry the component labels and take their
  type from the Conventional Commits prefix in the title.
- Each form in `.github/ISSUE_TEMPLATE/` sets its type with the top-level `type:` key. A form
  cannot set an issue field, so a new issue arrives without `Priority`: an empty `Priority`
  means untriaged. Blank issues are off for everyone but maintainers, and support requests
  belong in Discussions, not issues.
- In the web UI, search with `type:Bug` and filter on `Priority` in the issue list's filter
  bar or a project view.

## 1. Find untriaged issues

```bash
gh api graphql --paginate -f query='query($endCursor:String){repository(owner:"elgorro",name:"aiquila"){
  issues(states:OPEN,first:100,after:$endCursor){pageInfo{hasNextPage endCursor} nodes{number title
  issueType{name} issueFieldValues(first:10){nodes{... on IssueFieldSingleSelectValue{
  field{... on IssueFieldSingleSelect{name}}}}}}}}}' \
  --jq '.data.repository.issues.nodes[]
        | select(.issueType == null or ([.issueFieldValues.nodes[].field.name] | index("Priority") | not))
        | "\(.number) \(.title)"'
```

## 2. Propose, then set

For each one, read it and propose a type, `Priority` (`Urgent`, `High`, `Medium`, `Low`),
optionally `Effort` (`High`, `Medium`, `Low`, a rough size read next to Priority when
filling a milestone) and component labels. `Target date` only when outside work such as an
upstream release depends on it; it is a soft target, and milestones carry no due dates.
Leave `Start date` unset. Get the user's go-ahead, then:

```bash
gh issue edit <N> --type <Type> --add-label component:<x>
# Field and option IDs
gh api graphql -f query='{repository(owner:"elgorro",name:"aiquila"){issueFields(first:10){nodes{
  ... on IssueFieldSingleSelect{id name options{id name}} ... on IssueFieldDate{id name}}}}}'
# Set a single-select field (issue node ID from `gh issue view <N> --json id`)
gh api graphql -f query='mutation{setIssueFieldValue(input:{issueId:"<issue id>",
  issueFields:[{fieldId:"<field id>",singleSelectOptionId:"<option id>"}]}){clientMutationId}}'
```

`gh` has no flag for issue fields, hence GraphQL.

## 3. Review issues waiting on upstream

An issue that waits on another project or an upstream release carries the `upstream` label
and stays open, so the same problem isn't reported again. On each triage, check whether
the upstream change has landed:

```bash
gh issue list --label upstream --json number,title,milestone \
  --jq '.[] | "\(.number) [\(.milestone.title // "-")] \(.title)"'
```

For each one, follow the link to the upstream issue, PR or release in its body. If the
change has landed, drop the label and plan the remaining work, or close the issue if nothing
is left on our side. If not, leave it as it is.

## Labels

- `dependencies`, `javascript`, `php`, `go`, `docker`, `docker_compose` and `github_actions`
  come from Dependabot's defaults (`.github/dependabot.yml` sets no `labels:`). Don't rename them.
- Renaming `good first issue` or `help wanted` drops the repo from GitHub's
  contributor-discovery listings.
- Rename with `gh label edit <old> --name <new>`, which keeps every assignment; creating a
  new label and deleting the old one loses them.
- `.github/labels.yml` is the checked-in registry and nothing syncs it. After changing labels
  through the API, regenerate it (the command is in its header) and commit it.

## Assigning an external contributor

GitHub only accepts assignees who are repo collaborators or who have commented on that
specific issue; a `Fixes #N` on their PR doesn't count. `gh issue edit --add-assignee` exits
0 and silently does nothing when this fails, so verify:

```bash
gh api repos/elgorro/aiquila/assignees/<user>     # 204 = assignable, 404 = not
gh issue view <N> --json assignees --jq '.assignees[].login'
```

If not assignable, ask them to comment on the issue, or grant **Triage** (assignable, no
write access).
