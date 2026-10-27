#!/bin/bash
# Run ON the host after a release is unpacked into ~/radiance-pos/core/releases/<release>: point a release line at
# it, migrate and check every shop on that line, and go back to the line's previous release if one does not answer.
#   deploy/activate.sh <release> [current|canary] [--while-open]
# Two lines, as RadOSPOS (C-067): core/canary (demo) gets a release first, core/current (every paying shop) after it
# passed there. A shop's line is the core/<line> its folder's index.php requires (deploy/tenant.sh channel). Keeps
# the 3 newest releases and the ones either line points at.
set -euo pipefail
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
RELEASES=$RPOS_HOME/core/releases
release=${1:?release name}
channel=${2:-current}
case $channel in current|canary) ;; *) echo "line must be current or canary" >&2; exit 1 ;; esac
link=$RPOS_HOME/core/$channel
[ -f "$RELEASES/$release/public/boot.php" ] || { echo "no release $release" >&2; exit 1; }
previous=$(readlink "$link" 2>/dev/null || true)

# the shop folders on this line: their index.php requires core/<channel>/public/boot.php
folders=()
for index in "$HOME"/domains/*/public_html/*/index.php; do
	grep -q "RPOS_TENANT" "$index" 2>/dev/null || continue
	grep -q "/core/$channel/public/boot.php" "$index" || continue
	folders+=("$index")
done
failed=0
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
# the paying shops' line moves only while every shop on it is closed (#116; owner, 2026-10-25: "moving forward normal
# release === kapag sarado lang ang tindahan."): tools/shop-open.php reads each shop file (a sale in the last 30
# minutes, a cash count shift open, someone with the POS open, its usual hours) and nothing is migrated or switched
# while one is open. --while-open only on the owner's word for that release (an urgent fix).
if [ "$channel" = current ] && [ "${3:-}" != --while-open ]; then
	open=()
	for index in ${folders[@]+"${folders[@]}"}; do
		tenant=$(sed -nE "s/^define\('RPOS_TENANT_DIR', '([^']+)'\);$/\1/p" "$index")
		[ -f "$tenant/pos.sqlite" ] || continue
		state=$("$PHP" "$RELEASES/$release/tools/shop-open.php" "$tenant/pos.sqlite" 2>&1) && continue
		open+=("$(basename "$tenant"): $state")
	done
	if [ ${#open[@]} -gt 0 ]; then
		printf '%s\n' "${open[@]}" >&2
		echo "not now: ${#open[@]} of ${#folders[@]} shops are open; core/$channel stays on ${previous:-nothing}" >&2
		exit 1
	fi
	echo "every shop on core/$channel is closed"
fi
# Sinag's update notice (#129; owner, 2026-10-27, dialog "Full screen, like store-loco"): every open screen of the line's
# shops reads <site root>/rpos-update/state.json (tools/update-notice.php) every 15 s. "updating" covers them with Sinag
# and holds them; the grace lets each one see it and a request in flight finish before anything is migrated or switched.
# "done" with the line's release when this script ends, however it ends (the old release after a roll-back or a failed
# migration), opens their pages again on it. RPOS_UPDATE_GRACE=<seconds> (20; 0 for none).
notice_shops=()
notice_roots=()
for index in ${folders[@]+"${folders[@]}"}; do
	notice_shops+=("$(basename "$(dirname "$index")")")
	notice_roots+=("$(dirname "$(dirname "$index")")")
done
notice() {
	[ ${#notice_shops[@]} -gt 0 ] || return 0
	printf '%s\n' "${notice_roots[@]}" | sort -u | while read -r root; do
		"$PHP" "$RELEASES/$release/tools/update-notice.php" "$root" "$1" "$2" "${notice_shops[@]}" || echo "update notice not written at $root (the release goes on)" >&2
	done
}
if [ ${#notice_shops[@]} -gt 0 ]; then
	notice updating "$release"
	trap 'notice done "$(basename "$(readlink "$link" 2>/dev/null || echo none)")"' EXIT
	sleep "${RPOS_UPDATE_GRACE:-20}"
fi
# their shop files get the release's migrations first (additive, one transaction each; tools/migrate.php)
for index in ${folders[@]+"${folders[@]}"}; do
	tenant=$(sed -nE "s/^define\('RPOS_TENANT_DIR', '([^']+)'\);$/\1/p" "$index")
	db=$tenant/pos.sqlite
	[ -f "$db" ] || continue
	out=$("$PHP" "$RELEASES/$release/tools/migrate.php" "$db" 2>&1) || failed=1
	echo "migrate $(basename "$tenant"): $out"
done
# the shops' files are migrated BEFORE the line moves (owner, 2026-10-25: a client saw stock and sales go wrong around
# the releases, "NON NEGO"): every migration is additive, so the code still running reads its migrated file as before,
# and the new code never meets a file without its tables. A migration that fails leaves the line where it was.
if [ "$failed" = 1 ]; then
	echo "a migration failed: core/$channel stays on ${previous:-nothing}" >&2
	exit 1
fi
ln -sfn "releases/$release" "$link.next" && mv -Tf "$link.next" "$link"
echo "core/$channel -> releases/$release (was ${previous:-nothing})"
for index in ${folders[@]+"${folders[@]}"}; do
	folder=$(basename "$(dirname "$index")"); domain=$(echo "$index" | sed -E 's|.*/domains/([^/]+)/public_html/.*|\1|')
	# follow redirects with a cookie jar: Hostinger's CDN (hcdn) sometimes answers a cookie-less request with a 307
	# back to the same page (2026-10-23 both releases rolled back on it while every shop was up)
	jar=$(mktemp); code=$(curl -s -o /dev/null -w '%{http_code}' -L --max-redirs 5 -c "$jar" -b "$jar" --max-time 20 "https://$domain/$folder/login" || echo 000); rm -f "$jar"
	# a shop the admin closed (ban) answers 403 and one in maintenance 503, on purpose (modules/guard, core/ShopMode):
	# that is its right answer, not a shop down (2026-10-26 the paying shops' release rolled back on the 4 banned shops)
	tenant=$(sed -nE "s/^define\('RPOS_TENANT_DIR', '([^']+)'\);$/\1/p" "$index")
	stop=$("$PHP" -r 'require $argv[1]; echo Radiance\ShopMode::stop(Radiance\ShopMode::read($argv[2], $argv[3])) ?? "";' "$RELEASES/$release/core/ShopMode.php" "$RPOS_HOME" "$(basename "$tenant")" 2>/dev/null || true)
	case $stop in ban) want=403 ;; maintenance) want=503 ;; *) want=200 ;; esac
	echo "$code https://$domain/$folder/login${stop:+ ($stop: $want expected)}"
	[ "$code" = "$want" ] || failed=1
done
if [ "$failed" = 1 ] && [ -n "$previous" ]; then
	ln -sfn "$previous" "$link.next" && mv -Tf "$link.next" "$link"
	echo "a shop did not answer: core/$channel is back on $previous" >&2
	exit 1
fi
keep_current=$(readlink -f "$RPOS_HOME/core/current" 2>/dev/null || true)
keep_canary=$(readlink -f "$RPOS_HOME/core/canary" 2>/dev/null || true)
ls -1dt "$RELEASES"/*/ | tail -n +4 | while read -r old; do
	target=$(readlink -f "$old")
	[ "$target" = "$keep_current" ] || [ "$target" = "$keep_canary" ] || rm -rf "$old"
done
# the site roots' own pages (deploy/site.sh: the Not found page) follow the paying shops' line
if [ "$channel" = current ]; then
	bash "$RELEASES/$release/deploy/site.sh" "$RELEASES/$release" || echo "site.sh failed (the shops are fine)" >&2
fi
echo "deployed $release to $channel (${#folders[@]} shops)"
