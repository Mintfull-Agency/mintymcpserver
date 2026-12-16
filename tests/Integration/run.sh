#!/bin/bash
# Integration tests: installs the module in a throwaway PrestaShop 9 shop (Docker) and checks
# through MCP what its riskiest writes really do in the database.
#
#   tests/Integration/run.sh [module dir]          # default: this repository
#   PS_IMAGE=prestashop/prestashop-flashlight:9.0.0-8.1-nginx tests/Integration/run.sh
#
# The module directory is mounted as is, working tree included. In CI, vendor/ is the committed
# production one; after a local composer install it holds the dev dependencies and a dev autoloader,
# which hides a forgotten composer build-vendor: the script warns about it.
# Steps: the module installs, the back office boots, smoke.py calls every read tool, integration.py
# runs the write scenarios.
# Containers are removed at the end; their logs are printed on failure.
# KEEP=1 keeps the shop running after a successful run, to look at it by hand.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
MODULE=$(cd "${1:-$HERE/../..}" && pwd)
IMAGE=${PS_IMAGE:-prestashop/prestashop-flashlight:9.2.0-8.1-nginx}
DB_IMAGE=${DB_IMAGE:-mariadb:11.4}
# A free port and per-run names, so that two runs on one machine do not collide.
PORT=${PORT:-$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')}
RUN=mmcp-it-$$
NET=$RUN-net; DB=$RUN-db; SHOP=$RUN-shop

cleanup() {
    status=$?
    if [ $status -eq 0 ] && [ -n "${KEEP:-}" ]; then
        echo "Shop kept: http://localhost:$PORT/ (back office /admin-dev, admin@prestashop.com / prestashop)"
        echo "Remove it with: docker rm -f $SHOP $DB && docker network rm $NET"
        exit 0
    fi
    if [ $status -ne 0 ]; then
        echo "::group::shop logs"; docker logs "$SHOP" 2>&1 | tail -50 || true
        docker exec "$SHOP" sh -c 'grep -h -E "\.(ERROR|CRITICAL)" var/logs/*.log | tail -n 20' 2>/dev/null || true; echo "::endgroup::"
    fi
    docker rm -f "$SHOP" "$DB" >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
    exit $status
}
trap cleanup EXIT

# git status, not git diff: the dev packages composer install adds are untracked directories.
if git -C "$MODULE" rev-parse --git-dir >/dev/null 2>&1 && [ -n "$(git -C "$MODULE" status --porcelain -- vendor)" ]; then
    echo "WARNING: vendor/ differs from the committed one (composer install?): this run does not test the"
    echo "         autoloader that ships. Run composer build-vendor first to test it."
fi

echo "== Shop ($IMAGE)"
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" -e MARIADB_ROOT_PASSWORD=prestashop -e MARIADB_DATABASE=prestashop "$DB_IMAGE" >/dev/null
ready=
for i in $(seq 1 60); do docker exec "$DB" mariadb -uroot -pprestashop -e 'select 1' >/dev/null 2>&1 && ready=1 && break; sleep 2; done
[ -n "$ready" ] || { echo "MariaDB did not start within 120 s"; exit 1; }
docker run -d --name "$SHOP" --network "$NET" -p "127.0.0.1:$PORT:80" \
    -e MYSQL_HOST="$DB" -e MYSQL_USER=root -e MYSQL_PASSWORD=prestashop -e MYSQL_DATABASE=prestashop \
    -e PS_DOMAIN="localhost:$PORT" -e DEBUG_MODE=true \
    -v "$MODULE":/var/www/html/modules/mintymcpserver:ro "$IMAGE" >/dev/null
ready=
for i in $(seq 1 90); do
    [ "$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PORT/")" = 200 ] && ready=1 && break; sleep 2
done
[ -n "$ready" ] || { echo "The shop did not answer 200 within 180 s"; exit 1; }
PS_VERSION=$(docker exec -w /var/www/html "$SHOP" php -r 'require "vendor/autoload.php"; echo PrestaShop\PrestaShop\Core\Version::VERSION;')
docker exec "$SHOP" php -r 'echo "PHP ", PHP_VERSION, PHP_EOL;'; echo "PrestaShop $PS_VERSION"
# The only place that knows from which version the order line tools are gone: from PrestaShop 9.2 the
# core line handlers need the back-office container (OrderLineTools), so the module does not list them.
# smoke.py counts the tools with it, integration.py checks the order lines with it.
ORDER_LINES_EDITABLE=$(python3 -I -c 'import sys; print(int(tuple(map(int, sys.argv[1].split(".")[:2])) < (9, 2)))' "$PS_VERSION")
# Tools the shop lists: those of docs/tool-catalog.json (read from this repository: a release zip
# does not ship it), except PrettyBlocks (not installed on the
# test shop), the compact-mode ones (listed instead of the others only when compact mode is on) and
# the order line tools where they are gone.
if [ -z "${EXPECTED_TOOLS:-}" ]; then
    EXPECTED_TOOLS=$(python3 -I - "$HERE/../../docs/tool-catalog.json" "$ORDER_LINES_EDITABLE" <<'PY'
import json, sys
tools = json.load(open(sys.argv[1]))['tools']
skip = set() if sys.argv[2] == '1' else {'order_add_product', 'order_update_product', 'order_delete_product'}
print(sum(t['group'] not in ('prettyblocks', 'compact') and name not in skip for name, t in tools.items()))
PY
)
fi

echo "== Install"
out=$(docker exec -u www-data "$SHOP" php bin/console prestashop:module install mintymcpserver 2>&1 | grep -v WARNING || true)
echo "$out" | tail -3
echo "$out" | grep -q "succeeded"

echo "== Back office boots"
# PrestaShop 9 redirects AdminLogin to its Symfony login page: follow it, the page at the end must answer 200.
# The first request builds the Symfony cache and may time out: up to three tries.
for i in 1 2 3; do
    read -r code url < <(curl -s -L -o /dev/null -w '%{http_code} %{url_effective}\n' "http://localhost:$PORT/admin-dev/index.php?controller=AdminLogin")
    echo "Login page: $code $url"; [ "$code" = 200 ] && break
done
[ "$code" = 200 ]

echo "== MCP endpoint"
docker exec "$SHOP" mkdir -p /tmp/mmcp-ci
docker cp "$HERE/issue-token.php" "$SHOP":/tmp/mmcp-ci/issue-token.php
KEY=$(docker exec -u www-data -w /var/www/html "$SHOP" php /tmp/mmcp-ci/issue-token.php)
case "$KEY" in mcp_*) ;; *) echo "No access key: $KEY"; exit 1 ;; esac

echo "== Smoke test: every read tool"
python3 -I "$HERE/smoke.py" "http://localhost:$PORT" "$KEY" "$EXPECTED_TOOLS" --reads-only

echo "== Write scenarios"
DB_CONTAINER="$DB" ORDER_LINES_EDITABLE="$ORDER_LINES_EDITABLE" python3 -I "$HERE/integration.py" "http://localhost:$PORT" "$KEY"
