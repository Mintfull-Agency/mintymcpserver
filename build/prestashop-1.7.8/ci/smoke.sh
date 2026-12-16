#!/bin/bash
# Installs a PrestaShop 1.7.8 build of the module in a throwaway shop (Docker) and smoke tests it.
#
#   build/prestashop-1.7.8/ci/smoke.sh <build dir>
#
# Checks: every PHP file parses on the shop's PHP, the module installs, the back office still
# boots (a broken services.yml takes it all down on Symfony 3.4), and the MCP endpoint answers
# (tests/Integration/SmokeTest.php, through tests/Integration/phpunit.sh). Needs Docker and curl only. Containers are removed at the end; their logs are printed on failure.
# KEEP=1 keeps the shop running after a successful run, to look at it by hand.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
# issue-token.php, phpunit.sh and SmokeTest.php are shared with the PrestaShop 9 integration tests.
SHARED=$(cd "$HERE/../../../tests/Integration" && pwd)
BUILD=$(cd "${1:?usage: smoke.sh <build dir>}" && pwd)
IMAGE=${PS_IMAGE:-prestashop/prestashop-flashlight:1.7.8.11-7.4-nginx}
DB_IMAGE=${DB_IMAGE:-mariadb:11.4}
# A free port and per-run names, so that two runs on one machine do not collide.
free_port() {
    local port
    for _ in $(seq 1 50); do
        port=$((20000 + RANDOM % 40000))
        (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null || { echo "$port"; return; }
    done
    echo "No free port found" >&2; return 1
}
PORT=${PORT:-$(free_port)}
# PHP image the tests run on: PHPUnit needs PHP 8.1+, the shop runs 7.4. No database access here.
TEST_IMAGE=${TEST_IMAGE:-composer:2}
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
docker run -d --name "$SHOP" --network "$NET" -p "127.0.0.1:$PORT:80" \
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
# 1.7.8 has the order line tools (ORDER_LINES_EDITABLE=1); MCP_SMOKE_WRITES=1 also runs the
# version-dependent writes, whose effect the PrestaShop 9 tests check in the database.
MCP_BASE_URL="http://localhost:$PORT" MCP_CONNECT_TO="localhost:$PORT:$SHOP:80" MCP_KEY="$KEY" \
    ORDER_LINES_EDITABLE=1 MCP_SMOKE_WRITES=1 "$SHARED/phpunit.sh" "$NET" "$TEST_IMAGE" --filter SmokeTest
