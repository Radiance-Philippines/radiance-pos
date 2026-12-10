#!/bin/sh
# The testing container's start (Dockerfile.vercel): a fresh copy of the built test shop under /tmp, its .env, every
# sign-in on RPOS_TEST_PASSWORD, then PHP's own server on $PORT (8080, as the Vercel project sets it) through deploy/vercel/router.php.
set -eu
cd "$(dirname "$0")/../.."

if [ -z "${RPOS_TEST_PASSWORD:-}" ]; then
    echo 'radiance-pos test: RPOS_TEST_PASSWORD is not set (Vercel > Settings > Environment Variables); refusing to start' >&2
    exit 1
fi
base="${RPOS_TEST_BASE_URL:-}"
if [ -z "$base" ]; then
    host="${VERCEL_BRANCH_URL:-${VERCEL_URL:-}}"
    if [ -z "$host" ]; then
        echo 'radiance-pos test: set RPOS_TEST_BASE_URL (no VERCEL_BRANCH_URL or VERCEL_URL to take the address from)' >&2
        exit 1
    fi
    base="https://$host/test/"
fi

rm -rf /tmp/rpos
mkdir -p /tmp/rpos/test /tmp/rpos/run
cp -a /srv/rpos-test/. /tmp/rpos/test/
umask 077
cat > /tmp/rpos/test/.env <<EOF
BASE_URL=$base
ENV=live
DB_DRIVER=sqlite
ENCRYPTION_KEY=$(php -r 'echo bin2hex(random_bytes(32));')
RPOS_STAGING=1
EOF
php deploy/vercel/test-passwords.php /tmp/rpos/test/pos.sqlite

echo "radiance-pos test: $base"
exec php -S "0.0.0.0:${PORT:-8080}" deploy/vercel/router.php
