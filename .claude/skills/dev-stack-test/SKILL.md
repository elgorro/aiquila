---
name: dev-stack-test
description: Install the working tree's Nextcloud app into the docker/installation dev stack and check it for runtime errors. Use to try a nextcloud-app change in a real Nextcloud, or to exercise MCP tools against it.
---

# Test working-tree changes in the dev stack

Deploy through `make`, the way a release does (tarball → image → install hook). Never
`docker cp` or edit files in the running container. Background:
`.claude/rules/docker.md`.

All commands run from `docker/installation/`:

```bash
make build-tarball   # repackage nextcloud-app/ from the working tree
make up              # rebuilds the image with the new tarball; build-tarball alone changes nothing
# The post-install hook only runs on first install, so re-extract after a recreate:
docker compose exec -T nextcloud bash /docker-entrypoint-hooks.d/post-installation/aiquila-install.sh
# Only if migrations changed:
docker compose exec -T nextcloud su -p www-data -s /bin/sh -c "php /var/www/html/occ upgrade"
# opcache revalidates every 60 s; restart so the new PHP runs:
docker compose restart nextcloud
```

`make reset` instead gives a clean slate (it deletes the stack's volumes: ask first).

## Check for errors

Exercise the change (UI at `http://localhost:8080`, user `testuser`, or the endpoints), then
look for new ERROR/FATAL lines. The filter drops the two expected upstream errors:

```bash
docker compose exec -T nextcloud sh -c "grep '\"level\":[34]' /var/www/html/data/nextcloud.log | grep -v -e 'News.*Application is not setup via query' -e 'Could not verify fediverse account' | tail"
make test            # NC checks + MCP tools
```

Report what you exercised and the log result, including "no new errors" when that is what
you saw.
