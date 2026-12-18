#!/bin/bash
# Waits for a shop of the official PrestaShop image to be installed, shared by tests/Integration/run.sh
# and build/prestashop-1.7.8/ci/smoke.sh.
#
#   tests/Integration/wait-shop.sh --check              # validates INSTALL_TIMEOUT, before any container starts
#   tests/Integration/wait-shop.sh <shop container> <port>
#
# The image runs the PrestaShop installer, then starts Apache: the shop is ready once its home page
# answers 200 on http://localhost:<port>/. A failed install stops the container: the wait then ends at
# once instead of at the timeout. INSTALL_TIMEOUT (seconds, default 600, within the 20 minutes of the
# CI integration job) bounds the wait; each request is bounded too, so the elapsed time is always
# checked again. Exits non-zero on container exit or timeout; the caller prints the shop logs.
set -euo pipefail
INSTALL_TIMEOUT=${INSTALL_TIMEOUT:-600}
case $INSTALL_TIMEOUT in ''|*[!0-9]*) echo 'INSTALL_TIMEOUT must be a number of seconds' >&2; exit 1;; esac
[ "${1:-}" = --check ] && exit 0

SHOP=${1:?usage: wait-shop.sh <shop container> <port>}
PORT=${2:?usage: wait-shop.sh <shop container> <port>}
start=$SECONDS
while [ $((SECONDS - start)) -lt "$INSTALL_TIMEOUT" ]; do
    # -L: on PrestaShop 8 the home page redirects to the URL of the language.
    [ "$(curl -s -L --max-time 10 --max-redirs 5 -o /dev/null -w '%{http_code}' "http://localhost:$PORT/" || true)" = 200 ] && {
        echo "Shop installed in $((SECONDS - start)) s"; exit 0; }
    [ "$(docker inspect -f '{{.State.Running}}' "$SHOP" 2>/dev/null)" = true ] || {
        echo "The shop container stopped during the install, after $((SECONDS - start)) s"; exit 1; }
    sleep 2
done
echo "The shop was not installed and answering 200 within INSTALL_TIMEOUT=$INSTALL_TIMEOUT s"
exit 1
