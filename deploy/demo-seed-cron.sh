#!/bin/bash
# The demo shop reset by the hour (tools/seed-demo.php --reset, #169: back to its seeded shop lived on to now, the visitors' changes wiped).
# The host's cron runs this at :07 (a cron command is at most 255 characters, so the line lives here). Demo only: the
# tool refuses any other shop, and any file it did not seed. One JSON line per run in run/demo-seed.log.
home=/home/u302998808/radiance-pos
cd "$home/core/canary" || exit 1
RPOS_HOME="$home" /usr/bin/nice -n 10 /opt/alt/php85/usr/bin/php tools/seed-demo.php --reset --shop demo --yes >> "$home/run/demo-seed.log" 2>&1
