#!/bin/bash
# Runs the PHPUnit integration tests in a container of the test network: the host needs Docker only.
#
#   tests/Integration/phpunit.sh <docker network> <PHP image> [phpunit arguments...]
#
# Called by run.sh and build/prestashop-1.7.8/ci/smoke.sh, which set the environment the tests read
# (MCP_BASE_URL, MCP_CONNECT_TO, MCP_KEY, MCP_DB_HOST, ORDER_LINES_EDITABLE, and MCP_SHOP2,
# MCP_SHOP2_BASE_URL, MCP_SHOP2_CONNECT_TO for the multistore group).
# The PHP image needs PHP 8.1+ with curl, and pdo_mysql for the tests that read the database.
#
# PHPUnit and the other dev dependencies of composer.lock are installed in a Docker volume, not in
# vendor/: vendor/ is mounted in the shop and must stay the committed production one.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../.." && pwd)
NET=${1:?usage: phpunit.sh <docker network> <PHP image> [phpunit arguments...]}
RUNNER=${2:?usage: phpunit.sh <docker network> <PHP image> [phpunit arguments...]}
shift 2
VOLUME=${TEST_VENDOR_VOLUME:-mintymcpserver-test-vendor}
COMPOSER_IMAGE=${COMPOSER_IMAGE:-composer:2}

docker run --rm -v "$REPO":/app:ro -v "$VOLUME":/deps -e COMPOSER_VENDOR_DIR=/deps/vendor -w /app \
    "$COMPOSER_IMAGE" install --no-interaction --no-progress --quiet
docker run --rm --network "$NET" --entrypoint "" -v "$REPO":/app:ro -v "$VOLUME":/deps -w /app \
    -e MCP_BASE_URL -e MCP_CONNECT_TO -e MCP_KEY -e MCP_DB_HOST -e ORDER_LINES_EDITABLE \
    -e MCP_SHOP2 -e MCP_SHOP2_BASE_URL -e MCP_SHOP2_CONNECT_TO \
    "$RUNNER" php /deps/vendor/bin/phpunit -c tests/Integration/phpunit.xml.dist --testdox "$@"
