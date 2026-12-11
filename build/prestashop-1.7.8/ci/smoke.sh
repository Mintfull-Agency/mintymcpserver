#!/bin/bash
# Installs a PrestaShop 1.7.8 build of the module in a throwaway shop (Docker) and smoke tests it.
#
#   build/prestashop-1.7.8/ci/smoke.sh <build dir>
#
# Checks: every PHP file parses on the shop's PHP, the module installs, the back office still
# boots (a broken services.yml takes it all down on Symfony 3.4), and the MCP endpoint answers
# (smoke.py). Containers are removed at the end; their logs are printed on failure.
# KEEP=1 keeps the shop running after a successful run, to look at it by hand.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
# issue-token.php and smoke.py are shared with the PrestaShop 9 integration tests.
SHARED=$(cd "$HERE/../../../tests/Integration" && pwd)
BUILD=$(cd "${1:?usage: smoke.sh <build dir>}" && pwd)
IMAGE=${PS_IMAGE:-prestashop/prestashop-flashlight:1.7.8.11-7.4-nginx}
DB_IMAGE=${DB_IMAGE:-mariadb:11.4}
# A free port and per-run names, so that two runs on one machine do not collide.
PORT=${PORT:-$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')}
# Tools the shop lists: those of docs/tool-catalog.json, except PrettyBlocks (not installed on the
# test shop) and the compact-mode ones (listed instead of the others only when compact mode is on).
EXPECTED_TOOLS=${EXPECTED_TOOLS:-$(python3 -I -c 'import json, sys; tools = json.load(open(sys.argv[1]))["tools"].values(); print(sum(t["group"] not in ("prettyblocks", "compact") for t in tools))' "$HERE/../../../docs/tool-catalog.json")}
RUN=mmcp178-$$
NET=$RUN-net; DB=$RUN-db; SHOP=$RUN-shop
LINT=$(mktemp)

cleanup() {
    status=$?
    if [ $status -eq 0 ] && [ -n "${KEEP:-}" ]; then
        echo "Shop kept: http://localhost:$PORT/ (back office /admin-dev, admin@prestashop.com / prestashop)"
        echo "Remove it with: docker rm -f $SHOP $DB && docker network rm $NET"
        rm -f "$LINT"; exit 0
    fi
    if [ $status -ne 0 ]; then
        echo "::group::shop logs"; docker logs "$SHOP" 2>&1 | tail -50 || true
        docker exec "$SHOP" sh -c 'tail -n 40 var/logs/*.log' 2>/dev/null || true; echo "::endgroup::"
    fi
    docker rm -f "$SHOP" "$DB" >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
    rm -f "$LINT"
    exit $status
}
trap cleanup EXIT

echo "== PHP syntax on $IMAGE"
docker run --rm --entrypoint "" -v "$BUILD":/m:ro "$IMAGE" sh -c \
    'php -v | head -1; find /m -name "*.php" -print0 | xargs -0 -n1 php -l | grep -v "^No syntax errors" || true' | tee "$LINT"
if grep -q "error" "$LINT"; then echo "PHP syntax errors"; exit 1; fi

echo "== Shop"
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" -e MARIADB_ROOT_PASSWORD=prestashop -e MARIADB_DATABASE=prestashop "$DB_IMAGE" >/dev/null
for i in $(seq 1 60); do docker exec "$DB" mariadb -uroot -pprestashop -e 'select 1' >/dev/null 2>&1 && break; sleep 2; done
docker run -d --name "$SHOP" --network "$NET" -p "$PORT:80" \
    -e MYSQL_HOST="$DB" -e MYSQL_USER=root -e MYSQL_PASSWORD=prestashop -e MYSQL_DATABASE=prestashop \
    -e PS_DOMAIN="localhost:$PORT" -e DEBUG_MODE=true \
    -v "$BUILD":/var/www/html/modules/mintymcpserver "$IMAGE" >/dev/null
for i in $(seq 1 90); do
    [ "$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PORT/")" = 200 ] && break; sleep 2
done

echo "== Install"
out=$(docker exec -u www-data "$SHOP" php bin/console prestashop:module install mintymcpserver 2>&1 | grep -v WARNING || true)
echo "$out" | tail -3
echo "$out" | grep -q "succeeded"

echo "== Core classes and static methods the build calls exist on this PrestaShop"
docker cp "$HERE/core-api.php" "$SHOP":/tmp/core-api.php
docker exec -u www-data -w /var/www/html "$SHOP" php /tmp/core-api.php /var/www/html/modules/mintymcpserver 2>/dev/null

echo "== Back office boots"
code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PORT/admin-dev/index.php?controller=AdminLogin")
echo "AdminLogin: $code"; [ "$code" = 200 ]

echo "== MCP endpoint"
docker exec "$SHOP" mkdir -p /tmp/mmcp-ci
docker cp "$SHARED/issue-token.php" "$SHOP":/tmp/mmcp-ci/issue-token.php
KEY=$(docker exec -u www-data -w /var/www/html "$SHOP" php /tmp/mmcp-ci/issue-token.php)
case "$KEY" in mcp_*) ;; *) echo "No access key: $KEY"; exit 1 ;; esac
python3 -I "$SHARED/smoke.py" "http://localhost:$PORT" "$KEY" "$EXPECTED_TOOLS"
