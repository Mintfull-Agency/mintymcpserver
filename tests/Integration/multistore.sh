#!/bin/bash
# Turns the test shop into a multistore with a second shop (setup-multistore.php), then runs the
# multistore group of the PHPUnit integration tests through the token of that shop.
#
#   tests/Integration/multistore.sh <docker network> <shop container> <shop port> <PHP image>
#
# Called by run.sh and build/prestashop-1.7.8/ci/smoke.sh after the other tests, with the
# environment of phpunit.sh exported. The second shop answers on shop2.localhost:<port>.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
usage='usage: multistore.sh <docker network> <shop container> <shop port> <PHP image>'
NET=${1:?$usage}
SHOP=${2:?$usage}
PORT=${3:?$usage}
RUNNER=${4:?$usage}
DOMAIN="shop2.localhost:$PORT"

docker exec "$SHOP" mkdir -p /tmp/mmcp-ci
docker cp "$HERE/setup-multistore.php" "$SHOP":/tmp/mmcp-ci/setup-multistore.php
# The whole output, printed on failure; the JSON is its last line (PS_DEV_MODE may print notices before it).
if ! output=$(docker exec -u www-data -w /var/www/html "$SHOP" php /tmp/mmcp-ci/setup-multistore.php "$DOMAIN" 2>&1); then
    echo "setup-multistore.php failed:"; echo "$output"; exit 1
fi
MCP_SHOP2=$(tail -n 1 <<<"$output")
case "$MCP_SHOP2" in '{"id_shop":'*) ;; *) echo "No second shop:"; echo "$output"; exit 1 ;; esac
export MCP_SHOP2 MCP_SHOP2_BASE_URL="http://$DOMAIN" MCP_SHOP2_CONNECT_TO="$DOMAIN:$SHOP:80"
"$HERE/phpunit.sh" "$NET" "$RUNNER" --group multistore
