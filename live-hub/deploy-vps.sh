#!/bin/bash
# Put this checkout's live hub on the VPS (live-hub.service: user livehub, /opt/live-hub, Node in /opt/node-live).
# Radiance Store owns that machine: only the hub's own files and unit are touched, then the hub alone is restarted.
# The screens reconnect within seconds; a push that fails meanwhile is sent again by tools/live-forward.php.
#
#   live-hub/deploy-vps.sh [ssh host, default store-vps]
set -euo pipefail
HOST=${1:-store-vps}
DIR=$(cd "$(dirname "$0")" && pwd)
node --check "$DIR/server.mjs"
scp -q "$DIR/server.mjs" "$HOST:/opt/live-hub/server.mjs.new"
scp -q "$DIR/live-hub.service" "$HOST:/etc/systemd/system/live-hub.service.new"
ssh "$HOST" 'set -e
	chown root:root /opt/live-hub/server.mjs.new; chmod 0644 /opt/live-hub/server.mjs.new
	mv /opt/live-hub/server.mjs.new /opt/live-hub/server.mjs
	mv /etc/systemd/system/live-hub.service.new /etc/systemd/system/live-hub.service
	systemctl daemon-reload
	systemctl restart live-hub
	for i in $(seq 1 20); do
		curl -fsS --max-time 2 https://live.radianceph.com:8443/health && echo && exit 0
		sleep 0.5
	done
	systemctl status live-hub --no-pager | tail -20; exit 1'
