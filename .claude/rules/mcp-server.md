---
paths:
  - "mcp-server/**"
---

# MCP server

Commands are in `CONTRIBUTING.md#mcp-server`. CI requires `npm run lint`,
`npm run typecheck` and `npx prettier --check src/`, and runs `npm run test:coverage`,
which fails below the threshold in `vitest.config.ts`.

Run it locally:

```bash
npm run dev                      # hot reload via tsx, stdio transport
MCP_TRANSPORT=http npm run dev   # Streamable HTTP at http://localhost:3339/mcp
```

## Environment variables

The reference table is `docs/dev/mcp-server-architecture.md#environment-variables`; user-facing
setup is `docs/mcp/setup.md`, auth variables `docs/mcp/oauth.md`. A new or changed variable
updates the reference table and the user-facing page in the same PR.

## Tests

Tests live in `src/__tests__/`. New behaviour needs a test that fails without the change.
`src/__tests__/auth/` covers the OAuth provider, store and token flows.

- `src/__tests__/rfc/` is the RFC conformance suite: it runs the real app from
  `createHttpApp()` against a fake Nextcloud and cites the RFC section each test checks.
  When protocol or format behaviour changes, add or adjust the test there with its
  section.
- `rfc/mcp-protocol.test.ts` does the same for the MCP specification, one `describe` per
  spec page.

End-to-end scripts against a running stack (OAuth flow, tool calls) are in
`.claude/rules/docker.md`.

## Tools and protocol

Changing a tool: `.claude/rules/mcp-tools.md` and `/new-mcp-tool`. Changing auth, transports
or anything that follows an RFC or the MCP spec: `.claude/rules/specs.md`.
