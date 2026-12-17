#!/bin/bash
# Turns the test shop into a multistore (setup-multistore.php): a second shop, and a group of two
# shops sharing their stock. Then runs the multistore group of the PHPUnit integration tests through
# the tokens of those shops.
#
#   tests/Integration/multistore.sh <docker network> <shop container> <shop port> <PHP image>
#
# Called by run.sh and build/prestashop-1.7.8/ci/smoke.sh after the other tests, with the
# environment of phpunit.sh exported. The shops answer on shop2.localhost:<port>, shop3. and shop4.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
usage='usage: multistore.sh <docker network> <shop container> <shop port> <PHP image>'
NET=${1:?$usage}
SHOP=${2:?$usage}
PORT=${3:?$usage}
RUNNER=${4:?$usage}
DOMAIN="localhost:$PORT"

docker exec "$SHOP" mkdir -p /tmp/mmcp-ci
docker cp "$HERE/setup-multistore.php" "$SHOP":/tmp/mmcp-ci/setup-multistore.php
# The whole output, printed on failure; the JSON is its last line (PS_DEV_MODE may print notices before it).
if ! output=$(docker exec -u www-data -w /var/www/html "$SHOP" php /tmp/mmcp-ci/setup-multistore.php "$DOMAIN" 2>&1); then
    echo "setup-multistore.php failed:"; echo "$output"; exit 1
fi
MCP_MULTISTORE=$(tail -n 1 <<<"$output")
case "$MCP_MULTISTORE" in '{"second":'*) ;; *) echo "No multistore shops:"; echo "$output"; exit 1 ;; esac
# The shops are reached at http://<their domain>, sent to the shop container.
export MCP_MULTISTORE MCP_MULTISTORE_TARGET="$SHOP:80"
"$HERE/phpunit.sh" "$NET" "$RUNNER" --group multistore
