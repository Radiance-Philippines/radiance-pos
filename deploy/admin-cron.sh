#!/bin/bash
# Every minute (Hostinger cron): what admin.radianceph.com asks of radiance-pos and shows about it (radianceph#8).
# 1. new shops the admin asked for (run/provision/requests -> tools/new-shop.php --queue -> run/provision/status)
# 2. the shops list (tools/shops.php -> run/shops.json)
# The live worker's state is run/live-status.json, written by tools/live-forward.php (its own cron).
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
mkdir -p "$RPOS_HOME/run/provision/requests" "$RPOS_HOME/run/provision/status"
chmod 700 "$RPOS_HOME/run/provision" "$RPOS_HOME/run/provision/requests"
"$PHP" "$RPOS_HOME/core/current/tools/new-shop.php" --queue >> "$RPOS_HOME/run/provision/provision.log" 2>&1
"$PHP" "$RPOS_HOME/core/current/tools/shops.php" 2>> "$RPOS_HOME/run/provision/provision.log"
