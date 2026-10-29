#!/bin/bash
# The demo shop lived on by the hour (tools/seed-demo.php --catch-up, #164; owner's dialog 2026-10-29: "Every hour").
# The host's cron runs this at :07 (a cron command is at most 255 characters, so the line lives here). Demo only: the
# tool refuses any other shop, and any file it did not seed. One JSON line per run in run/demo-seed.log.
home=/home/u302998808/radiance-pos
cd "$home/core/canary" || exit 1
RPOS_HOME="$home" /usr/bin/nice -n 10 /opt/alt/php85/usr/bin/php tools/seed-demo.php --catch-up --shop demo --yes >> "$home/run/demo-seed.log" 2>&1
