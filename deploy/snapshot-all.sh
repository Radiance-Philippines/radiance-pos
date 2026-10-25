#!/bin/bash
# Nightly (Hostinger cron): a consistent snapshot of every radiance-pos shop's pos.sqlite (tools/snapshot.php: VACUUM
# INTO tenants/<slug>/backups/, integrity checked, the newest 14 kept, and those the admin keeps beyond them; the list
# admin.radianceph.com shows is written into run/backups/, #98). One log line per shop in ~/radiance-pos/snapshot.log.
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
for tenant in "$RPOS_HOME"/tenants/*/; do
	[ -f "$tenant/pos.sqlite" ] || continue
	echo "$(date -u '+%Y-%m-%d %H:%M:%S') $(basename "$tenant"): $("$PHP" "$RPOS_HOME/core/current/tools/snapshot.php" "$tenant" --keep 14 2>&1)"
	# the live updates older than 7 days (#28), the chat and the Update notices past the shop's retention (#50, #107):
	# tools/live-prune.php, after the snapshot has them
	echo "$(date -u '+%Y-%m-%d %H:%M:%S') $(basename "$tenant"): $("$PHP" "$RPOS_HOME/core/current/tools/live-prune.php" "$tenant/pos.sqlite" 2>&1)"
done >> "$RPOS_HOME/snapshot.log"
# then the report roll-ups (deploy/rollup-all.sh), from the same nightly cron: a snapshot first, so a roll-up build
# never runs without a fresh copy of the file it writes to
bash "$RPOS_HOME/core/current/deploy/rollup-all.sh"
