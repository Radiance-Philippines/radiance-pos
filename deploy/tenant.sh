#!/bin/bash
# A shop on radiance-pos: its folder on the website and its private settings folder.
#
#   deploy/tenant.sh new <site public_html>/<slug> [uploads folder]
#       needs ~/radiance-pos/tenants/<slug>/.env first (README: One code, many shops);
#       the optional uploads folder is the shop's own uploads (logo, item pictures), linked, not copied
#   deploy/tenant.sh channel <site public_html>/<slug> <current|canary>
#       which release line the shop runs (C-067: demo on canary gets a release first; deploy/activate.sh <rel> <line>)
#   deploy/tenant.sh list        every shop folder and its release line
#
# Layout on the host:
#   ~/radiance-pos/core/releases/<release>/   one deployed release (the deploy branch)
#   ~/radiance-pos/core/current -> releases/<release>
#   ~/radiance-pos/tenants/<slug>/{.env,sessions,cache,logs}
#   <public_html>/<slug>/index.php            the shop, its settings folder, its line; then the public/boot.php of the
#                                             release the line's link points at, read on every request (#330), so a
#                                             new release answers at once (tools/shop-index.php rewrites an older one)
#   <public_html>/<slug>/.htaccess            every address that is not a file goes to index.php
#   <public_html>/<slug>/{css,js,images,fonts} links into core/current/public
set -euo pipefail
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
CORE=$RPOS_HOME/core/current
die() { echo "tenant.sh: $*" >&2; exit 1; }

new_tenant() {
	local folder=${1%/} uploads=${2:-}
	local slug; slug=$(basename "$folder")
	[[ $slug =~ ^[a-z0-9_-]+$ ]] || die "bad slug: $slug"
	[ -f "$CORE/public/boot.php" ] || die "no release at $CORE (deploy/activate.sh first)"
	local tenant=$RPOS_HOME/tenants/$slug
	[ -f "$tenant/.env" ] || die "write $tenant/.env first"
	[ ! -e "$folder" ] || die "$folder already exists"
	# the web server serves css / js / images through the links below, so it must be able to pass through
	# ~/radiance-pos (711: no listing) and read the core; the shops' own folders stay private (700)
	chmod 711 "$RPOS_HOME"; chmod 755 "$RPOS_HOME/core"
	mkdir -p "$tenant/sessions" "$tenant/cache" "$tenant/logs"
	chmod 700 "$tenant" "$tenant/sessions" "$tenant/cache"; chmod 750 "$tenant/logs"; chmod 600 "$tenant/.env"
	mkdir -p "$folder"
	# the same text as tools/shop-index.php's rpos_shop_index() (tests/ShopIndexTest)
	cat > "$folder/index.php" <<PHP
<?php
// $slug, one shop on radiance-pos (deploy/tenant.sh). Its .env, sessions and logs: RPOS_TENANT_DIR. Its release:
// the one its line's link points at, read on every request, so a new release answers at once (#330).
define('RPOS_TENANT', '$slug');
define('RPOS_TENANT_DIR', '$tenant');
\$rpos_line = '$CORE';
require (function_exists('readlink') && (\$rpos_release = readlink(\$rpos_line)) ? dirname(\$rpos_line) . '/releases/' . basename(\$rpos_release) : \$rpos_line) . '/public/boot.php';
PHP
	cp "$CORE/deploy/tenant.htaccess" "$folder/.htaccess"
	for name in css js images fonts; do ln -s "$CORE/public/$name" "$folder/$name"; done
	if [ -n "$uploads" ]; then
		[ -d "$uploads" ] || die "no uploads folder $uploads"
		ln -s "$uploads" "$folder/uploads"
	else
		mkdir -p "$folder/uploads"
	fi
	echo "created $folder (tenant $slug)"
}

set_channel() {
	local folder=${1%/} channel=${2:-}
	case $channel in current|canary) ;; *) die "line must be current or canary" ;; esac
	[ -f "$folder/index.php" ] && grep -q "RPOS_TENANT" "$folder/index.php" || die "$folder is not a radiance-pos shop folder"
	[ -f "$RPOS_HOME/core/$channel/public/boot.php" ] || die "no release on core/$channel yet (deploy/activate.sh <release> $channel first)"
	# the line in either index.php: the one that reads the link ($rpos_line = '<home>/core/<line>';) or the one before it
	sed -i -E -e "s#^\\\$rpos_line = '$RPOS_HOME/core/(current|canary)';\$#\\\$rpos_line = '$RPOS_HOME/core/$channel';#" \
		-e "s#$RPOS_HOME/core/(current|canary)/public/boot.php#$RPOS_HOME/core/$channel/public/boot.php#" "$folder/index.php"
	for name in css js images fonts; do ln -sfn "$RPOS_HOME/core/$channel/public/$name" "$folder/$name"; done
	echo "$folder runs core/$channel"
}

case ${1:-} in
	new) shift; new_tenant "$@" ;;
	channel) shift; set_channel "$@" ;;
	list) for index in $(grep -l "RPOS_TENANT" "$HOME"/domains/*/public_html/*/index.php 2>/dev/null); do
			echo "${index%/index.php} $(grep -oE "core/(current|canary)(/public/boot\.php)?';$" "$index" | head -n 1 | cut -d/ -f2 | tr -d "';")"
		done ;;
	*) sed -n '2,13p' "$0"; exit 1 ;;
esac
