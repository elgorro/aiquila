# Testing

← [Development Guide](development.md)

AIquila is tested in layers. Each layer answers a question the one below it cannot.

| Layer | Where | Runs against | Command |
|---|---|---|---|
| MCP server unit tests | `mcp-server/src/__tests__/` | mocks, and a fake Nextcloud for the [RFC suite](mcp-server-architecture.md) | `npm test` |
| Nextcloud app unit tests | `nextcloud-app/tests/Unit/` | `nextcloud/ocp` interfaces, mocked mappers | `composer test` |
| Nextcloud frontend component tests | `nextcloud-app/src/__tests__/` | mocked API modules, happy-dom | `npm test` |
| Nextcloud app integration tests | `nextcloud-app/tests/Integration/` | a real Nextcloud and its database (the dev stack) | `composer test:integration` |
| MCP end-to-end scripts | `docker/standalone/scripts/` | a live MCP server and Nextcloud | `make test-oauth`, `make test-tools`, `make test-mcp-protocol` |
| Hetzner integration test | `hetzner/scripts/integration-test.ts` | two freshly provisioned servers | [Hetzner Integration Test](../hetzner/integration-test.md) |

How the unit suite is written (stubs, mocks, the PHPUnit settings that fail on
notices) is in [Running tests](development.md#running-tests).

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
read-only at `/opt/aiquila-src`. The bootstrap loads Nextcloud's `lib/base.php`,
so the code under test is the app Nextcloud has installed, with server's own
classes and database connection.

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
