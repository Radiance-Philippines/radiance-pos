#!/bin/bash
# Every minute (its own Hostinger cron): the admin's backup and Settings tools (#98), run from the release this file is
# in. Owner, 2026-10-25, choosing "b": they run from the demo line (core/canary) while the paying shops' line stays
# where it is, so the cron line is
#   /bin/bash ~/radiance-pos/core/canary/deploy/admin-tools-cron.sh >/dev/null 2>&1
# 1. each shop's Settings and server file: the changes the admin asked for applied through Settings' own rules and
#    checks, then exported (tools/shop-config.php -> run/shop-config), an hour old at most, or at once after a request
# 2. each shop's nightly backups listed, the ones the admin keeps held in backups/kept/ (tools/backups.php ->
#    run/backups; core/Backups::hold)
# One run at a time: a run still going when the next minute comes is left to finish.
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$RPOS_HOME/run/shop-config" "$RPOS_HOME/run/backups/keep"
chmod 700 "$RPOS_HOME/run/shop-config" "$RPOS_HOME/run/backups" "$RPOS_HOME/run/backups/keep"
exec 9> "$RPOS_HOME/run/admin-tools.lock"
flock -n 9 || exit 0
"$PHP" "$ROOT/tools/shop-config.php" --all --stale 3600 2>> "$RPOS_HOME/run/provision/provision.log"
"$PHP" "$ROOT/tools/backups.php" --all --stale 3600 2>> "$RPOS_HOME/run/provision/provision.log"
