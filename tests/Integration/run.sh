#!/bin/bash
# Integration tests: installs the module in a throwaway PrestaShop 9 shop (Docker) and checks
# through MCP what its riskiest writes really do in the database.
#
#   tests/Integration/run.sh [module dir]          # default: this repository
#   PS_IMAGE=prestashop/prestashop:9.0.0-8.1 tests/Integration/run.sh
#
# The module directory is mounted as is, working tree included. In CI, vendor/ is the committed
# production one; after a local composer install it holds the dev dependencies and a dev autoloader,
# which hides a forgotten composer build-vendor: the script warns about it.
# The shop is the official image, installed at start with its demo data (PS_INSTALL_AUTO): a few
# minutes. Steps: the module installs, the back office boots, then PHPUnit (phpunit.sh, in a container): the
# smoke test calls every read tool, the other tests check the writes in the database. Last, the shop
# becomes a multistore and the multistore tests write through the token of a second shop (multistore.sh).
# Needs Docker and curl only.
# Containers are removed at the end; their logs are printed on failure.
# KEEP=1 keeps the shop running after a successful run, to look at it by hand. It is then a
# multistore, unless MULTISTORE=0 skips the multistore tests (to reproduce a single-shop case).
# INSTALL_TIMEOUT (seconds, default 900) bounds the wait for the shop install; the wait stops at once
# if the shop container exits (failed install).
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
MODULE=$(cd "${1:-$HERE/../..}" && pwd)
IMAGE=${PS_IMAGE:-prestashop/prestashop:9.2.0-8.1}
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
RUN=mmcp-it-$$
NET=$RUN-net; DB=$RUN-db; SHOP=$RUN-shop

cleanup() {
    status=$?
    if [ $status -eq 0 ] && [ -n "${KEEP:-}" ]; then
        echo "Shop kept: http://localhost:$PORT/ (back office /admin-dev, demo@prestashop.com / prestashop_demo)"
        [ "${MULTISTORE:-1}" = 0 ] || echo "Multistore: second shop on http://shop2.localhost:$PORT/ (MULTISTORE=0 to keep a single shop)"
        echo "Remove it with: docker rm -fv $SHOP $DB && docker network rm $NET"
        exit 0
    fi
    if [ $status -ne 0 ]; then
        echo "::group::shop logs"; docker logs "$SHOP" 2>&1 | tail -50 || true
        docker exec "$SHOP" sh -c 'grep -h -E "\.(ERROR|CRITICAL)" var/logs/*.log | tail -n 20' 2>/dev/null || true; echo "::endgroup::"
    fi
    docker rm -fv "$SHOP" "$DB" >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
    exit $status
}
trap cleanup EXIT

# git status, not git diff: the dev packages composer install adds are untracked directories.
if git -C "$MODULE" rev-parse --git-dir >/dev/null 2>&1 && [ -n "$(git -C "$MODULE" status --porcelain -- vendor ':(exclude)vendor/composer/installed.php')" ]; then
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
    -e DB_SERVER="$DB" -e DB_USER=root -e DB_PASSWD=prestashop -e DB_NAME=prestashop -e DB_PREFIX=ps_ \
    -e PS_INSTALL_AUTO=1 -e PS_DOMAIN="localhost:$PORT" -e PS_FOLDER_ADMIN=admin-dev -e PS_DEV_MODE=1 \
    -e ADMIN_MAIL=demo@prestashop.com -e ADMIN_PASSWD=prestashop_demo \
    -e PS_COUNTRY=fr \
    -v "$MODULE":/var/www/html/modules/mintymcpserver:ro "$IMAGE" \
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
PS_VERSION=$(docker exec -w /var/www/html "$SHOP" php -r 'require "vendor/autoload.php"; echo PrestaShop\PrestaShop\Core\Version::VERSION;')
docker exec "$SHOP" php -r 'echo "PHP ", PHP_VERSION, PHP_EOL;'; echo "PrestaShop $PS_VERSION"
# The only place that knows from which version the order line tools are gone: from PrestaShop 9.2 the
# core line handlers need the back-office container (OrderLineTools), so the module does not list them.
# SmokeTest counts the tools with it, OrderLinesTest checks the order lines with it.
ORDER_LINES_EDITABLE=$(docker exec "$SHOP" php -r 'echo (int) version_compare($argv[1], "9.2.0", "<");' "$PS_VERSION")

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

echo "== PHPUnit: smoke test and writes"
# The tests run in the test network, on the image of the shop (its PHP has curl and pdo_mysql):
# MCP_CONNECT_TO sends the requests to the shop container on the URL it answers to.
export MCP_BASE_URL="http://localhost:$PORT" MCP_CONNECT_TO="localhost:$PORT:$SHOP:80" MCP_KEY="$KEY" MCP_DB_HOST="$DB" ORDER_LINES_EDITABLE
"$HERE/phpunit.sh" "$NET" "$IMAGE" --exclude-group multistore

# After the other tests, which run on a single shop, as most shops are.
if [ "${MULTISTORE:-1}" = 0 ]; then
    echo "== Second shop: skipped (MULTISTORE=0)"
else
    echo "== Second shop: multistore tests"
    "$HERE/multistore.sh" "$NET" "$SHOP" "$PORT" "$IMAGE"
fi
