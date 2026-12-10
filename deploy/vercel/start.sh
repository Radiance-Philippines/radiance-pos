#!/bin/sh
# The testing container's start (Dockerfile.vercel): two shops, "test" and "test2", each a fresh copy of the built
# shop under /tmp with its own .env and ENCRYPTION_KEY (so a pentest can check one shop never reaches the other's data),
# every sign-in on RPOS_TEST_PASSWORD, then PHP's own server on $PORT (8080, as the Vercel project sets it) through
# deploy/vercel/router.php.
set -eu
cd "$(dirname "$0")/../.."

if [ -z "${RPOS_TEST_PASSWORD:-}" ]; then
    echo 'radiance-pos test: RPOS_TEST_PASSWORD is not set (Vercel > Settings > Environment Variables); refusing to start' >&2
    exit 1
fi
# RPOS_TEST_BASE_URL is the first shop's address (https://<host>/test/); the second is beside it
base="${RPOS_TEST_BASE_URL:-}"
if [ -z "$base" ]; then
    host="${VERCEL_BRANCH_URL:-${VERCEL_URL:-}}"
    if [ -z "$host" ]; then
        echo 'radiance-pos test: set RPOS_TEST_BASE_URL (no VERCEL_BRANCH_URL or VERCEL_URL to take the address from)' >&2
        exit 1
    fi
    base="https://$host/test/"
fi
origin="${base%/test/}"

rm -rf /tmp/rpos
mkdir -p /tmp/rpos/run
umask 077
for shop in test test2; do
    mkdir -p "/tmp/rpos/$shop"
    cp -a /srv/rpos-test/. "/tmp/rpos/$shop/"
    cat > "/tmp/rpos/$shop/.env" <<EOF
BASE_URL=$origin/$shop/
ENV=live
DB_DRIVER=sqlite
ENCRYPTION_KEY=$(php -r 'echo bin2hex(random_bytes(32));')
RPOS_STAGING=1
EOF
    php deploy/vercel/test-passwords.php "/tmp/rpos/$shop/pos.sqlite" "$shop"
    echo "radiance-pos test: $origin/$shop/"
done

exec php -S "0.0.0.0:${PORT:-8080}" deploy/vercel/router.php
