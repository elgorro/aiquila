---
paths:
  - "docker/**"
---

# Docker environments

- `docker/installation/`: the dev stack (Nextcloud + MCP server, `http://localhost:8080`,
  user `testuser`). Driven through `make`; run `make help` for the targets.
- `docker/standalone/`: the MCP server against an external Nextcloud, behind Caddy at
  `https://localhost:3340` (self-signed; the scripts call `curl -sk`).

## Dev stack: use `make`, never sideload

Deploy app changes the way a release does: tarball → image → install hook. Use
`make build-tarball` and `make up` (or `make reset` for a clean slate). Don't `docker cp`
files into a running container or edit them there: that bypasses the packaging and can hide
build or install bugs. The full loop is `/dev-stack-test`.

- `make build-tarball` alone does **not** update the container. The install hook extracts
  `/tmp/aiquila.tar.gz`, which is baked into the image, so `make up` (image rebuild) is
  required.
- `make build-tarball` builds in a scratch dir inside the container from a read-only mount
  of `nextcloud-app/`. It never touches your working tree (`vendor/`, `node_modules/`,
  `js/dist/` and `composer.lock` are left alone).
- The post-install hook only runs on first install, so re-extract by hand after a recreate,
  then restart `nextcloud`: opcache revalidates only every 60 s and otherwise serves the old
  PHP.

## Dev stack logs

Level 3 = ERROR, 4 = FATAL. `serverDI` level-0 lines are noise. Two upstream errors are
expected and not ours:

- The stack runs with `debug` on, so the News app logs
  `App class OCA\News\AppInfo\Application is not setup via query()` on every `user:delete`.
- The Social app's cron job logs `Could not verify fediverse account` for every local user:
  it looks each one up over WebFinger at `https://localhost`, and the stack serves plain
  HTTP on 8080. Social stays enabled because the `social` tool category tests against it.

```bash
make nc-log   # tail data/nextcloud.log
docker compose exec -T nextcloud sh -c "grep '\"level\":[34]' /var/www/html/data/nextcloud.log | grep -v -e 'News.*Application is not setup via query' -e 'Could not verify fediverse account' | tail"
# Exercise dashboard widgets (server-rendered get_items):
curl -s -u testuser:'AIquila2026!dev' -H 'OCS-APIRequest: true' \
  "http://localhost:8080/ocs/v2.php/apps/dashboard/api/v2/widget-items?widgets[]=aiquila_usage"
```

## Standalone stack: end-to-end scripts

```bash
cd docker/standalone
make up && make logs-follow
make test
```

`scripts/test-oauth.sh` acts as an OAuth 2.1 client against a live server: discovery (incl.
the RFC 9728 `resource`) → client registration → `/authorize` → Nextcloud Login Flow v2
sign-in (`scripts/nc-login-flow.sh`; checks the RFC 9207 `iss`) → token exchange with
`resource` and without `redirect_uri` → MCP initialize → tools/list → `2026-07-28`
`server/discover` → `2026-07-28` tools/list → refresh rotation → access-token revocation
(RFC 7009) → refresh-token reuse ends the grant (RFC 9700 §4.14.2).

```bash
./scripts/test-oauth.sh                           # default: https://localhost:3340
./scripts/test-oauth.sh https://mcp.example.com   # another server
```

It needs `docker/standalone/.env` (or the same variables in the environment) with
`TEST_NC_USER` and `TEST_NC_PASSWORD` (an app password, or the password plus
`TEST_NC_TOTP_SECRET` for a 2FA account) and the auth variables. It restarts the MCP
container first for clean session state; `TEST_OAUTH_RESTART=false` skips that, for a
remote server.

`scripts/test-tools.sh` (`make test-tools`) signs in through OAuth PKCE without a restart
and exercises `system_status`, `list_files`, `create_folder`, `write_file`, `read_file`,
`search_files`, `get_file_info` and `delete`, cleaning up after itself. It needs a running
stack with auth enabled in `.env`.
