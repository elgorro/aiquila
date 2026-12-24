---
paths:
  - "nextcloud-app/**"
---

# Nextcloud app

Checks, the psalm policy and `composer openapi` are in `CONTRIBUTING.md#nextcloud-app`.
What an agent also needs:

## Psalm

Psalm runs over `lib/` at `errorLevel=3` and **CI fails on any error**. `OCP\*` resolves
through `vendor/nextcloud/ocp` (parsed via `<extraFiles>`). The private `OC\` classes the
app touches are stubbed in `tests/stubs/`: add a stub there instead of suppressing. There is
no baseline, so fix findings rather than adding one.

## Frontend

The Vue frontend is linted with `@nextcloud/eslint-config` and **CI fails on any error**
(no baseline, as with psalm). Unit and component tests are Vitest in `src/__tests__/`,
with a [coverage ratchet](../../docs/dev/ci-cd.md#coverage):

```bash
cd nextcloud-app && npm run lint   # npm run lint:fix applies what it can
cd nextcloud-app && npm test       # npm run test:coverage is what CI runs
```

The Playwright E2E suite in `tests/e2e/` drives Firefox against the dev stack
(`make test-e2e` in `docker/installation/`). It changes the stack's `local` provider for
the run and restores it after: [Frontend E2E tests](../../docs/dev/testing.md#frontend-e2e-tests).

## OpenAPI

The specs are **OpenAPI 3.1.0** (JSON Schema 2020-12). `composer openapi` runs
`generate-spec --openapi-version 3.1.0`, then `tools/openapi-3.1.php`. The extractor only
relabels the version, so that script rewrites its 3.0 `nullable` into `type: [T, "null"]`.
Never call `vendor/bin/generate-spec` alone: it writes 3.0.3, and CI then reports a
mismatch.

After editing a controller annotated with `#[OpenAPI]`, run `composer openapi` and commit
`openapi.json`, `openapi-administration.json` and `openapi-full.json`. Document the endpoint
in `docs/dev/openapi.md`.

## Trying it in Nextcloud

Test working-tree changes in the dev stack with `/dev-stack-test`.

Controllers and endpoints follow the Nextcloud security guidelines
(<https://github.com/nextcloud/documentation/blob/master/developer_manual/prologue/security.rst>).
The usual traps: `#[NoAdminRequired]` on an admin-only endpoint, `#[NoCSRFRequired]` on
anything but an external API or a page template, user input reaching SQL, shell or a file
path unescaped, and secrets stored in the webroot instead of `ICredentialsManager` or the
data directory.
