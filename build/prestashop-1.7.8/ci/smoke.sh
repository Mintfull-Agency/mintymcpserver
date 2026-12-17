#!/bin/bash
# Installs a PrestaShop 1.7.8 build of the module in a throwaway shop (Docker) and runs the
# integration tests on it.
#
#   build/prestashop-1.7.8/ci/smoke.sh <build dir>
#
# Checks: every PHP file parses on the shop's PHP, the module installs, the back office still
# boots (a broken services.yml takes it all down on Symfony 3.4), then the PHPUnit integration
# tests of tests/Integration (through its phpunit.sh): every read tool, and the writes checked in
# the database, as on PrestaShop 9. The shop is the official image, installed at start with its demo
# data (a few minutes). Needs Docker and curl only.
# Containers are removed at the end; their logs are printed on failure.
# KEEP=1 keeps the shop running after a successful run, to look at it by hand. It is then a
# multistore, unless MULTISTORE=0 skips the multistore tests (to reproduce a single-shop case).
# INSTALL_TIMEOUT (seconds, default 900) bounds the wait for the shop install; the wait stops at once
# if the shop container exits (failed install).
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
# issue-token.php, phpunit.sh and the tests are shared with the PrestaShop 8 and 9 integration tests.
SHARED=$(cd "$HERE/../../../tests/Integration" && pwd)
BUILD=$(cd "${1:?usage: smoke.sh <build dir>}" && pwd)
IMAGE=${PS_IMAGE:-prestashop/prestashop:1.7.8.11-7.4}
INSTALL_TIMEOUT=${INSTALL_TIMEOUT:-900}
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
# PHP image the tests run on: PHPUnit needs PHP 8.1+ (with curl and pdo_mysql), the shop runs 7.4.
TEST_IMAGE=${TEST_IMAGE:-prestashop/prestashop:9.2.0-8.1}
RUN=mmcp178-$$
NET=$RUN-net; DB=$RUN-db; SHOP=$RUN-shop
LINT=$(mktemp)

cleanup() {
    status=$?
    if [ $status -eq 0 ] && [ -n "${KEEP:-}" ]; then
        echo "Shop kept: http://localhost:$PORT/ (back office /admin-dev, demo@prestashop.com / prestashop_demo)"
        [ "${MULTISTORE:-1}" = 0 ] || echo "Multistore: second shop on http://shop2.localhost:$PORT/ (MULTISTORE=0 to keep a single shop)"
        echo "Remove it with: docker rm -fv $SHOP $DB && docker network rm $NET"
        rm -f "$LINT"; exit 0
    fi
    if [ $status -ne 0 ]; then
        echo "::group::shop logs"; docker logs "$SHOP" 2>&1 | tail -50 || true
        docker exec "$SHOP" sh -c 'tail -n 40 var/logs/*.log' 2>/dev/null || true; echo "::endgroup::"
    fi
    docker rm -fv "$SHOP" "$DB" >/dev/null 2>&1 || true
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
ready=
for i in $(seq 1 60); do docker exec "$DB" mariadb -uroot -pprestashop -e 'select 1' >/dev/null 2>&1 && ready=1 && break; sleep 2; done
[ -n "$ready" ] || { echo "MariaDB did not start within 120 s"; exit 1; }
docker run -d --name "$SHOP" --network "$NET" -p "127.0.0.1:$PORT:80" \
    -e DB_SERVER="$DB" -e DB_USER=root -e DB_PASSWD=prestashop -e DB_NAME=prestashop -e DB_PREFIX=ps_ \
    -e PS_INSTALL_AUTO=1 -e PS_DOMAIN="localhost:$PORT" -e PS_FOLDER_ADMIN=admin-dev -e PS_DEV_MODE=1 \
    -e ADMIN_MAIL=demo@prestashop.com -e ADMIN_PASSWD=prestashop_demo \
    -e PS_COUNTRY=fr \
    -v "$BUILD":/var/www/html/modules/mintymcpserver:ro "$IMAGE" \
    sh -c 'sed -i "s|rm -r /var/www/html/|rm -rf /var/www/html/|" /tmp/docker_run.sh && exec /tmp/docker_run.sh' >/dev/null
# The image installs PrestaShop (demo data included) before it starts Apache. Its start script
# (/tmp/docker_run.sh) then removes the install folder with rm -r, under set -e: on 9.2 the
# installer has already removed it and the container stops. The command passed to the image makes
# it rm -rf before running the script as usual. PS_COUNTRY=fr: the
# address of the demo customer the tests order for is in France, and the installer activates the
# default country only on some versions (1.7.8): elsewhere carrier 2 cannot deliver it.
# Apache answers once the installer is done. A failed install stops the container: stop waiting then
# (the cleanup prints its logs) instead of until INSTALL_TIMEOUT.
ready=
start=$SECONDS
while [ $((SECONDS - start)) -lt "$INSTALL_TIMEOUT" ]; do
    # -L: on PrestaShop 8 the home page redirects to the URL of the language.
    [ "$(curl -s -L -o /dev/null -w '%{http_code}' "http://localhost:$PORT/")" = 200 ] && ready=1 && break
    [ "$(docker inspect -f '{{.State.Running}}' "$SHOP" 2>/dev/null)" = true ] || {
        echo "The shop container stopped during the install, after $((SECONDS - start)) s"; exit 1; }
    sleep 2
done
[ -n "$ready" ] || { echo "The shop was not installed and answering 200 within INSTALL_TIMEOUT=$INSTALL_TIMEOUT s"; exit 1; }
echo "Shop installed in $((SECONDS - start)) s"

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
echo "== PHPUnit: smoke test and writes"
# 1.7.8 has the order line tools (ORDER_LINES_EDITABLE=1).
export MCP_BASE_URL="http://localhost:$PORT" MCP_CONNECT_TO="localhost:$PORT:$SHOP:80" MCP_KEY="$KEY" MCP_DB_HOST="$DB" ORDER_LINES_EDITABLE=1
"$SHARED/phpunit.sh" "$NET" "$TEST_IMAGE" --exclude-group multistore

if [ "${MULTISTORE:-1}" = 0 ]; then
    echo "== Second shop: skipped (MULTISTORE=0)"
else
    echo "== Second shop: multistore tests"
    "$SHARED/multistore.sh" "$NET" "$SHOP" "$PORT" "$TEST_IMAGE"
fi
