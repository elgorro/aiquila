---
name: file-issue
description: File a GitHub issue for a finding outside the current task (bug, stale doc, missing test, upstream drift, follow-up), or update an existing one. Use when offering or asked to create an issue in elgorro/aiquila.
argument-hint: <short description of the finding>
---

# File an issue

Offer first. Don't file without the user's go-ahead.

## 1. Search for a duplicate

```bash
gh issue list --state all --search "<terms>" --limit 20
```

If one covers it, offer a comment with the new evidence instead, and link related issues
and PRs (`Related to #N`).

## 2. Classify

| Axis | Mechanism | Values |
|---|---|---|
| Kind of work (exactly one) | Issue type | `Bug`, `Feature`, `Docs`, `Task` |
| Component (one or more) | Labels | `component:mcp`, `component:nextcloud`, `component:infrastructure` |
| Urgency | `Priority` field | left empty: set at triage (`/triage`) |

Pick the type by how the issue gets handled: a `Bug` needs a repro and a regression test, a
`Feature` needs design and docs, `Docs` follows the documentation rules, and a `Task`
(tooling, CI, dependencies, refactoring, releases) needs neither. There is no `Chore`
type: maintenance is `Task`, filed through the "Chore" form.

Cross-cutting labels: `security` (but a suspected vulnerability goes through `SECURITY.md`,
never a public issue), `question` (the approach is still being decided) and `upstream`
(waits on another project or an upstream release).

**Milestone:** default to the next open minor; milestones mix bug fixes, bug-finding and
features, so don't look for a themed one.

```bash
gh api repos/elgorro/aiquila/milestones --jq '.[] | "\(.title) open=\(.open_issues)"'
```

## 3. Write the body with the form's headings

`gh issue create` skips the forms, so use the headings of the matching form in
`.github/ISSUE_TEMPLATE/` (`bug_report.yml`, `feature_request.yml`, `docs.yml`,
`chore.yml`): read the form's `label:` fields and use each as a `### ` heading. Every form
ends with **AI involvement**: mark it truthfully (`CONTRIBUTING.md#ai-assisted-contributions`);
nobody checked it yet means **Unattended**. Make the case with evidence (`AGENTS.md`), and
keep secrets, personal data and private hostnames out.

```bash
gh issue create --type <Bug|Feature|Docs|Task> --label component:<x> --milestone <vX.Y.Z> \
  --title "<type>(<scope>): <summary>" --body-file <body.md>
```

Report the issue URL.
