---
paths:
  - "docs/**"
  - "**/*.md"
---

# Writing docs

Which page covers what, and what to leave out of docs, is in
`CONTRIBUTING.md#documentation`. On top of that:

- **One fact, one home.** Link between pages instead of restating. When two pages say the
  same thing, keep it on the page the table in `CONTRIBUTING.md#documentation` names and
  link from the other.
- **If a fact needs a date or a ticket number to make sense, it is probably not
  documentation.** It belongs in the GitHub issue or discussion. Link to it rather than
  inlining it.
- **Deployments use separate subdomains** for the MCP server and Nextcloud. Don't add
  same-domain or path-prefix reverse-proxy examples to `docs/installation/**`,
  `docs/hetzner/**` or anywhere else. Point people with that setup at the subdomain setup.
- Agent rules (`CLAUDE.md`, `AGENTS.md`, `.claude/rules/`, `.claude/skills/`) follow the same
  rule: link to `CONTRIBUTING.md` and `docs/`, don't copy them.
