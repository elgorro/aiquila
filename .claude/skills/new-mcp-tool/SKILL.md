---
name: new-mcp-tool
description: Checklist for adding or changing an MCP tool or tool category in mcp-server/ - upstream check, registry entry, tests, sequence catalog, docs. Use when creating a tool, a new category, or changing a tool's parameters or output.
---

# Add or change an MCP tool

The coding guide is `docs/mcp/development/adding-tools.md` (one tool) and
`docs/mcp/development/adding-apps.md` (a new category for a Nextcloud app). This is the
checklist around it.

1. **Upstream first.** Read the category's row in `docs/mcp/upstream-apis.md` and the API
   reference it links, for the upstream version you target
   (`.claude/rules/mcp-tools.md`). Protocol code (CalDAV, CardDAV, WebDAV, iCalendar, vCard)
   also goes against the RFC (`.claude/rules/specs.md`).
2. **Code.** The tool goes in `mcp-server/src/tools/apps/<app>.ts` or `tools/system/`, the
   API client in `src/client/` if it needs one.
3. **Registry.** A new category gets an entry in `src/tool-registry.ts`:
   `{ category, appIds, tools }`. `appIds: null` means always on; otherwise it lists the
   Nextcloud app ids it needs, matching the `Upstream` column of its new
   `docs/mcp/upstream-apis.md` row (with `Introduced` as `—`, filled in at release).
4. **Tests** in `src/__tests__/`, failing without the change. Protocol behaviour gets a test in
   `src/__tests__/rfc/` citing its section.
5. **Sequence catalog.** `npm run catalog` regenerates
   `nextcloud-app/lib/Resources/sequence-catalog.json`. Commit it with the tool.
6. **Checks** from `mcp-server/`: `npm run lint`, `npm run typecheck`,
   `npx prettier --check src/`, `npm test`.
7. **Try it** against the dev stack when it calls a Nextcloud app (`/dev-stack-test`), then
   update `Last verified` in the category's `docs/mcp/upstream-apis.md` row (app version from
   `occ app:list`, Nextcloud version from `occ status`, date).
8. **Docs**, in the same PR:
   - `docs/mcp/tools/apps/<app>.md` or `docs/mcp/tools/system-tools.md`
   - the tool table in `docs/mcp/README.md`
   - the category's row in `docs/mcp/upstream-apis.md`
