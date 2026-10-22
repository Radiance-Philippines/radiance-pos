#!/bin/bash
# Nightly, run by deploy/snapshot-all.sh right after the snapshots (Hostinger cron 18:00 UTC = 02:00 Manila): build every shop's report roll-ups
# (owner, 2026-10-22: "daily + monthly roll up", #18). rpos-report rollup builds the closed days that are dirty or
# never built, then their months, in transactions of at most 200 rows with a 20 ms pause, so a cashier is never held.
# Low priority, one shop at a time, one log line per shop in ~/radiance-pos/rollup.log. A report reads live wherever a
# roll-up is missing or dirty, so a night without this job only makes long reports slower, never different.
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
BIN=${BIN:-$RPOS_HOME/core/current/bin/rpos-report}
[ -x "$BIN" ] || { echo "$(date -u '+%Y-%m-%d %H:%M:%S') no $BIN" >> "$RPOS_HOME/rollup.log"; exit 1; }
for tenant in "$RPOS_HOME"/tenants/*/; do
	[ -f "$tenant/pos.sqlite" ] || continue
	echo "$(date -u '+%Y-%m-%d %H:%M:%S') $(basename "$tenant"): $(nice -n 19 "$BIN" rollup --db "$tenant/pos.sqlite" --pause-ms 20 2>&1 | tail -1)"
done >> "$RPOS_HOME/rollup.log"
