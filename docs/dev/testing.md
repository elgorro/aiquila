# Testing

← [Development Guide](development.md)

AIquila is tested in layers. Each layer answers a question the one below it cannot.

| Layer | Where | Runs against | Command |
|---|---|---|---|
| MCP server unit tests | `mcp-server/src/__tests__/` | mocks, and a fake Nextcloud for the [RFC suite](mcp-server-architecture.md) | `npm test` |
| Nextcloud app unit tests | `nextcloud-app/tests/Unit/` | `nextcloud/ocp` interfaces, mocked mappers | `composer test` |
| Nextcloud frontend unit and component tests | `nextcloud-app/src/__tests__/` | mocked API modules, happy-dom | `npm test` |
| Nextcloud frontend E2E tests | `nextcloud-app/tests/e2e/` | Firefox against the dev stack, with a mock model | `npm run test:e2e` |
| Nextcloud app integration tests | `nextcloud-app/tests/Integration/` | a real Nextcloud and its database (the dev stack) | `composer test:integration` |
| MCP end-to-end scripts | `docker/standalone/scripts/` | a live MCP server and Nextcloud | `make test-oauth`, `make test-tools`, `make test-mcp-protocol` |
| Hetzner integration test | `hetzner/scripts/integration-test.ts` | two freshly provisioned servers | [Hetzner Integration Test](../hetzner/integration-test.md) |

How the unit suite is written (stubs, mocks, the PHPUnit settings that fail on
notices) is in [Running tests](development.md#running-tests).

One unit test uses real HTTP: `McpClientHttpTest` runs `McpClientService` with its own
HTTP client against PHP's built-in web server on loopback, on a port the system picks. It
checks which requests arrive when an MCP server redirects, and which state each kind of
failure is recorded as. `MockHttpClient` follows no
redirect and resolves no name, so a test that uses it cannot tell whether the real client
would reach an internal address. It needs no network and no dev stack.

## Frontend E2E tests

The component tests mock the API, so they cannot see what only shows in a real
browser against a real Nextcloud: a reply that streams but reaches the page in one
block, a sidebar link that navigates away again, a Files action that never opens.
The Playwright suite in `nextcloud-app/tests/e2e/` drives Firefox through the app
in the dev stack.

It covers:

- **Streaming chat** (`chat-streaming.spec.js`): the reply has to appear word by
  word. The page records every text the streaming bubble shows and the test asks
  for at least three partial ones. A buffered stream and a fall-back to the
  non-streaming endpoint both turn it red.
- **Conversations and projects** (`conversations.spec.js`): create, rename,
  switch and delete in the sidebar; switch between projects.
- **Admin settings** (`admin-settings.spec.js`): the provider's health light and
  Test connection, an unsaved endpoint disabling that test, unsaved edits
  surviving a reload of the provider list, a bad API key failing the test without
  being saved, a link to another tab switching to it on the open page, and the
  setup checks on the overview page.
- **Health checks** (`health.spec.js`): the admin endpoint reports the checks and
  refuses everyone else, and `/metrics` shows them after the background job ran.
- **MCP sign-in** (`mcp-oauth.spec.js`): signing in to an OAuth-protected MCP
  server and coming back to the settings page, when it works and when it is
  refused. The mock is the MCP server and its authorization server; Playwright
  answers for the authorize page, which the browser cannot reach.
- **Personal settings** (`personal-settings.spec.js`): pick a provider, and
  follow the instance default again.
- **Dashboard** (`dashboard.spec.js`): the usage and conversations widgets.
- **File actions** (`file-actions.spec.js`): "Ask AIquila" and "Process with
  AIquila…" from a file's menu in Files.

### How it runs

The model is `docker/mock-llm/server.py`, the dev stack's `mock-llm` service
(profile `e2e`). It answers as an OpenAI-compatible endpoint with a fixed reply,
one word every 250 ms. It is also a minimal OAuth authorization server for the MCP
sign-in test. The global setup (`tests/e2e/global-setup.js`):

1. checks that Nextcloud is installed, AIquila is enabled and the mock answers;
2. points the app's `local` provider at the mock and makes it the default. The
   values it replaces are saved to `tests/e2e/.state/config-backup.json`, and the
   global teardown puts them back. A backup left by a run that never reached its
   teardown is kept and restored by the next one;
3. creates or resets two accounts, `e2euser` and `e2eadmin` (in `admin`), in
   English and without the first-run wizard, and deletes `e2euser`'s conversations
   and projects;
4. signs both in and keeps the sessions for the specs.

During a run the stack's `local` provider answers with the mock, for everyone. The
tests run one at a time, as they share one Nextcloud and one app config.

### Running it locally

The suite tests the installed app, so deploy the working tree first:

```bash
cd docker/installation
make build-tarball && make up
docker compose exec -T nextcloud bash /docker-entrypoint-hooks.d/post-installation/aiquila-install.sh
make test-e2e                              # starts mock-llm, installs Firefox, runs the suite
make test-e2e ARGS="chat-streaming --headed"   # arguments go to Playwright
```

From `nextcloud-app/`, `npm run test:e2e` runs the suite against a stack whose
`mock-llm` is already up (`docker compose --profile e2e up -d mock-llm`).

On failure Playwright keeps a trace, a screenshot and a video of each failed test
in `tests/e2e/.results/`, and writes an HTML report to `tests/e2e/.report/`
(`npx playwright show-trace <trace.zip>` opens a trace).

| Variable | Default | |
|---|---|---|
| `E2E_BASE_URL` | `http://localhost:8080` | Nextcloud as the browser reaches it |
| `E2E_NC_CONTAINER` | `aiquila-nextcloud` | container the setup runs `occ` in |
| `E2E_MOCK_URL` | `http://mock-llm:8000` | the mock as Nextcloud reaches it |
| `E2E_USER`, `E2E_USER_PASSWORD` | `e2euser` | the account the specs use |
| `E2E_ADMIN_USER`, `E2E_ADMIN_PASSWORD` | `e2eadmin` | the admin account the specs use |
| `E2E_KEEP_CONFIG` | unset | `1` leaves the mock configured after the run |
| `E2E_EXEC` | unset | a command that runs a shell command line on the Docker host of a remote Nextcloud, such as `ssh -i KEY root@HOST`; the setup appends its `docker exec` to it |

On a Nextcloud that is not on this machine (`E2E_BASE_URL` other than `localhost`), the
setup refuses the default passwords: it makes `e2eadmin` an admin, and the defaults are in
this repository.

### Against the UAT server

The [UAT server](../hetzner/uat.md) runs the same mock model, so the suite runs there
unchanged. `aiquila-hetzner uat credentials` prints every variable above, including
`E2E_EXEC`. The setup's `occ` calls go over SSH, with passwords on stdin rather than on the
command line:

```bash
eval "$(aiquila-hetzner uat credentials)"
cd nextcloud-app && npm run test:e2e
```

### Writing a test

Find elements the way a user does: by role and visible English name
(`getByRole('button', { name: 'Send' })`). Fall back to a class only where nothing
visible tells elements apart, such as the streaming bubble (`.draft-assistant`).
Arrange data the test needs but does not test through the app's API
(`api()` in `tests/e2e/helpers.js`), and give it a title the test can find.

### In CI

`frontend-e2e.yml` runs the suite nightly, on demand, and on pull requests that
change the suite. It is not a required check. See
[CI/CD](ci-cd.md#frontend-e2e-frontend-e2eyml).

## Integration tests

The unit tests never touch a database: mappers are mocked, so a query that names
a missing column, or a migration that never ran, looks fine there. The
integration suite runs the app's SQL against the real schema.

It checks:

- **Mappers** (`Db/`): every public mapper method runs against the database and its
  result is asserted, including ordering, paging, scoping to a user or team, and the
  aggregates the usage dashboard and export read.
- **Entities** (`Schema/EntitySchemaTest`): every entity field has a column in its
  mapper's table with a type that round-trips, and every column has a field.
- **Migrations** (`Schema/MigrationsTest`): every `Version*` migration is recorded as
  run, and running each one's `changeSchema()` again against the migrated database
  would change nothing (Nextcloud's own dry-run diff is empty). That is what lets an
  upgrade that failed halfway be retried.

### How it runs

`composer test:integration` starts a one-off container of the dev stack's
`nextcloud` service (`docker compose run`). It shares the stack's data volume, so
it sees the same `config.php` and database, and it mounts `nextcloud-app/`
read-only at `/opt/aiquila-src`, which is why `phpunit.xml` turns off PHPUnit's
test run history (`recordTestRunHistory="false"`). The bootstrap loads
Nextcloud's `lib/base.php`, so the code under test is the app Nextcloud has
installed, with server's own classes and database connection.

PHPUnit comes from `tests/Integration/composer.json`, not from the app's dev
dependencies. Those include packages that autoload files on startup (amphp,
through psalm) and that clash with other apps' copies once Nextcloud loads them,
plus `doctrine/dbal` 4 where server ships 3.x. `run.sh` installs it on the host
before the run.

Each test runs inside a database transaction that is rolled back afterwards, and
owns its rows through a random user id, so a run leaves the stack's data as it was.
Tests of a global aggregate compare against the rows already there.

### Running it locally

The installed app has to be this working tree's. The bootstrap compares the
installed `lib/` and `appinfo/info.xml` with the checkout and stops if they
differ:

```bash
cd docker/installation
make build-tarball && make up
docker compose exec -T nextcloud bash /docker-entrypoint-hooks.d/post-installation/aiquila-install.sh
docker compose exec -T nextcloud su -p www-data -s /bin/sh -c "php /var/www/html/occ upgrade"   # if migrations changed

cd ../../nextcloud-app
composer test:integration                              # or: make test-integration in docker/installation
composer test:integration -- --filter UsageStatMapper  # arguments go to PHPUnit
```

`AIQUILA_ALLOW_STALE=1` skips the comparison, for example to run the suite against
an installed release.

On a long-lived dev stack the migrations ran over several upgrades rather than
from an empty database. CI starts from an empty database every time; to do the
same locally, `make reset` recreates the stack. The upgrade from the last release over seeded
data is tested separately: [Upgrade path](ci-cd.md#upgrade-path-upgradeyml).

### Writing a test

Extend `OCA\AIquila\Tests\Integration\IntegrationTestCase`:

- `$this->service(Foo::class)` gets a service from Nextcloud's container.
- `$this->insert($mapper, Entity::class, [...])` builds an entity from field values
  and inserts it.
- `$this->user` is a fresh user id for the test; use it, or a value derived from it,
  for every row the test writes.

Data providers run after the bootstrap, so they can read the installed app (the
schema tests list `lib/Db` and `lib/Migration` that way).

### In CI

The `Nextcloud App Integration Tests` job in `test.yml` builds the tarball, starts
the dev stack's Nextcloud, Postgres and Redis on an empty database, waits for the
post-installation hook to enable the app, and runs the suite. It runs when
`nextcloud-app/` changes and is not a required check. See
[CI/CD](ci-cd.md#test-workflow-testyml).
