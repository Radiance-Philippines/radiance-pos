#!/bin/bash
# Every minute (Hostinger cron): what admin.radianceph.com asks of radiance-pos and shows about it (radianceph#8).
# 1. new shops the admin asked for (run/provision/requests -> tools/new-shop.php --queue -> run/provision/status)
# 2. the shops list (tools/shops.php -> run/shops.json)
# 3. each shop's Settings and server file (#98): the changes the admin asked for applied through Settings' own rules
#    and checks, then exported (tools/shop-config.php -> run/shop-config), an hour old at most, or at once after a
#    request or the admin's Refresh (run/shop-config/<slug>.refresh)
# 4. each shop's email samples and its people's menus and Home (tools/shop-views.php -> run/shop-views), an hour old
#    at most, or at once after the admin's Refresh (run/shop-views/refresh)
# 5. each shop's nightly backups listed between the nights (tools/backups.php -> run/backups; tools/snapshot.php writes
#    the same list each night), with the backups the admin keeps beyond the rolling window (run/backups/keep)
# The live worker's state is run/live-status.json, written by tools/live-forward.php (its own cron).
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
mkdir -p "$RPOS_HOME/run/provision/requests" "$RPOS_HOME/run/provision/status" "$RPOS_HOME/run/shop-config" "$RPOS_HOME/run/backups/keep"
chmod 700 "$RPOS_HOME/run/provision" "$RPOS_HOME/run/provision/requests" "$RPOS_HOME/run/shop-config" "$RPOS_HOME/run/backups" "$RPOS_HOME/run/backups/keep"
"$PHP" "$RPOS_HOME/core/current/tools/new-shop.php" --queue >> "$RPOS_HOME/run/provision/provision.log" 2>&1
"$PHP" "$RPOS_HOME/core/current/tools/shops.php" 2>> "$RPOS_HOME/run/provision/provision.log"
"$PHP" "$RPOS_HOME/core/current/tools/shop-config.php" --all --stale 3600 2>> "$RPOS_HOME/run/provision/provision.log"
"$PHP" "$RPOS_HOME/core/current/tools/shop-views.php" --all --stale 3600 2>> "$RPOS_HOME/run/provision/provision.log"
"$PHP" "$RPOS_HOME/core/current/tools/backups.php" --all --stale 3600 2>> "$RPOS_HOME/run/provision/provision.log"
