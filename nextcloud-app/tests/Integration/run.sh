#!/usr/bin/env bash
# Runs the integration suite inside the dev stack (docker/installation): a
# one-off container of the nextcloud service, sharing its data volume and
# database, with this checkout mounted read-only. Arguments go to PHPUnit.
#
#   composer test:integration
#   composer test:integration -- --filter UsageStatMapper
#
# Needs the stack running (make up) with this working tree's app installed.
# The suite's own PHPUnit (tests/Integration/composer.json) is installed on
# the host first.
set -euo pipefail

APP_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
STACK_DIR="$APP_DIR/../docker/installation"

composer install --working-dir="$APP_DIR/tests/Integration" --no-interaction --no-progress --quiet

cd "$STACK_DIR"
if [ -z "$(docker compose ps -q --status running nextcloud)" ]; then
  echo "ERROR: the dev stack's nextcloud service is not running (cd docker/installation && make up)" >&2
  exit 1
fi

exec docker compose run --rm --no-deps -T \
  --user www-data \
  --entrypoint php \
  --volume "$APP_DIR:/opt/aiquila-src:ro" \
  --workdir /opt/aiquila-src \
  ${AIQUILA_ALLOW_STALE:+--env AIQUILA_ALLOW_STALE} \
  nextcloud \
  tests/Integration/vendor/bin/phpunit -c tests/Integration/phpunit.xml "$@"
