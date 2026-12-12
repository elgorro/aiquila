---
paths:
  - "mcp-server/src/tools/**"
  - "mcp-server/src/tool-registry.ts"
  - "mcp-server/src/client/**"
  - "mcp-server/src/sequences/**"
  - "docs/mcp/tools/**"
  - "docs/mcp/upstream-apis.md"
---

# MCP tools

Adding or changing a tool step by step: `/new-mcp-tool`.

## Upstream app APIs

`docs/mcp/upstream-apis.md` maps every `MCP_TOOLS` category to the Nextcloud app and API it
calls, the upstream reference, when it shipped, and when it was last verified. Before
working on a tool category, read its row, then follow
`CONTRIBUTING.md#upstream-apis`: check the code against the linked reference for the
upstream version you target (not against the existing code), and update `Last verified` for
every category whose behaviour you exercised.

Get the versions for `Last verified` from the dev stack:

```bash
cd docker/installation
docker compose exec -T nextcloud su -p www-data -s /bin/sh -c "php /var/www/html/occ app:list"
docker compose exec -T nextcloud su -p www-data -s /bin/sh -c "php /var/www/html/occ status"
```

A new category gets a new row with `Introduced` as `—` (filled in at release, see
`docs/mcp/upstream-apis.md#keeping-it-current`), and its registry entry in
`src/tool-registry.ts` matches the `Upstream` column.

## After changing a tool

- `npm run catalog` in `mcp-server/` regenerates
  `nextcloud-app/lib/Resources/sequence-catalog.json`. Commit it.
- Docs: `docs/mcp/tools/**`, the tool table in `docs/mcp/README.md`, and the category's row
  in `docs/mcp/upstream-apis.md`.
- Calendar, contacts, tasks and WebDAV code also falls under `.claude/rules/specs.md`.
