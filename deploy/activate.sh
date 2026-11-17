#!/bin/bash
# Run ON the host after a release is unpacked into ~/radiance-pos/core/releases/<release>: point a release line at
# it, migrate and check every shop on that line, and go back to the line's previous release if one does not answer.
#   deploy/activate.sh <release> [current|canary] [--while-open]
# Two lines (C-067): core/canary (demo) gets a release first, core/current (every paying shop) after it
# passed there. A shop's line is the core/<line> its folder's index.php names (deploy/tenant.sh channel). Keeps
# the 3 newest releases and the ones either line points at.
set -euo pipefail
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
RELEASES=$RPOS_HOME/core/releases
release=${1:?release name}
channel=${2:-current}
case $channel in current|canary) ;; *) echo "line must be current or canary" >&2; exit 1 ;; esac
link=$RPOS_HOME/core/$channel
[ -f "$RELEASES/$release/public/boot.php" ] || { echo "no release $release" >&2; exit 1; }
# tripwire (radiance-flow#16, PM review): <home>/STAGING makes every shop of this home act as the staging copy (core/Staging:
# Radiance ID off, mail and Flow stopped). Only deploy/staging-deploy.sh on ribs02 makes it, and only it sets
# RPOS_STAGING_DEPLOY=1. Anywhere else the file is a mistake: refuse on BOTH lines before anything changes.
if [ -e "$RPOS_HOME/STAGING" ] && [ "${RPOS_STAGING_DEPLOY:-}" != 1 ]; then
	echo "REFUSED: $RPOS_HOME/STAGING exists but this is not a staging deploy. A real host must never have that file" >&2
	echo "(every shop here would act as staging). Check how it got there, remove it by hand, then run this again." >&2
	exit 1
fi
previous=$(readlink "$link" 2>/dev/null || true)

# the shop folders on this line: their index.php names core/<channel> (tools/shop-index.php's template: $rpos_line =
# '<home>/core/<channel>'; the one before it: require '<home>/core/<channel>/public/boot.php')
folders=()
for index in "$HOME"/domains/*/public_html/*/index.php; do
	grep -q "RPOS_TENANT" "$index" 2>/dev/null || continue
	grep -qE "/core/$channel(/public/boot\.php)?';$" "$index" || continue
	folders+=("$index")
done
failed=0
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
# the paying shops' line moves only while every shop on it is closed (#116; owner, 2026-10-25: "moving forward normal
# release === kapag sarado lang ang tindahan."): tools/shop-open.php reads each shop file (a sale in the last 30
# minutes, a cash count shift open, someone with the POS open, its usual hours) and nothing is migrated or switched
# while one is open. --while-open only on the owner's word for that release (an urgent fix).
# staging only (radiance-flow#16): RPOS_STAGING_DEPLOY=1 skips the guard, and only where <radiance-pos home>/STAGING exists
# (deploy/staging-deploy.sh makes it): a staging copy keeps the real shops' opening hours, nobody sells on it. Production
# has no such file, so the variable does nothing there.
staging=0
[ "${RPOS_STAGING_DEPLOY:-}" = 1 ] && [ -f "$RPOS_HOME/STAGING" ] && staging=1
if [ "$channel" = current ] && [ "${3:-}" != --while-open ] && [ "$staging" = 0 ]; then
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
# Every shop's sign-in page is asked until it answers from the new release (#330): its X-Rpos-Release header
# (modules/guard) names the release that answered. A shop whose index.php still requires core/<line>/public/boot.php
# can answer from the old one for up to about 2 minutes (the host's opcache.revalidate_path=0, realpath_cache_ttl=120);
# the index.php that reads the line's link on every request (deploy/tenant.sh, tools/shop-index.php) answers from the
# new one at once. All the line's shops together, every 3 s, up to RPOS_SWITCH_WAIT seconds (150) after the switch.
# A shop with the wrong status ends the wait at once (and the line goes back, as before); one still answering from
# another release when the wait is over is reported. RPOS_CHECK_URL=<address>: where the shops are asked instead of
# https://<domain> (tests).
jars=$(mktemp -d)
ask() { # <url> <cookie jar> -> "<status> <release, - for none>"
	local out code rel
	# follow redirects with a cookie jar: Hostinger's CDN (hcdn) sometimes answers a cookie-less request with a 307
	# back to the same page (2026-10-23 both releases rolled back on it while every shop was up); one jar per shop, so
	# its asks share one session (a cookie-less sign-in page makes a session file)
	out=$(curl -s -o /dev/null -D - -w '\n%{http_code}' -L --max-redirs 5 -c "$2" -b "$2" --max-time 20 "$1" 2>/dev/null) || true
	code=$(printf '%s\n' "$out" | tail -n 1 | tr -dc '0-9'); [ -n "$code" ] || code=000
	rel=$(printf '%s\n' "$out" | tr -d '\r' | grep -i '^x-rpos-release:' | tail -n 1 | sed -E 's/^[^:]*:[[:space:]]*//; s/[[:space:]].*$//' || true)
	echo "$code ${rel:--}"
}
declare -A url=() want=() stops=() answer=()
for index in ${folders[@]+"${folders[@]}"}; do
	folder=$(basename "$(dirname "$index")"); domain=$(echo "$index" | sed -E 's|.*/domains/([^/]+)/public_html/.*|\1|')
	url[$index]=${RPOS_CHECK_URL:-https://$domain}/$folder/login
	# a shop the admin closed (ban) answers 403 and one in maintenance 503, on purpose (modules/guard, core/ShopMode):
	# that is its right answer, not a shop down (2026-10-26 the paying shops' release rolled back on the 4 banned shops)
	tenant=$(sed -nE "s/^define\('RPOS_TENANT_DIR', '([^']+)'\);$/\1/p" "$index")
	stop=$("$PHP" -r 'require $argv[1]; echo Radiance\ShopMode::stop(Radiance\ShopMode::read($argv[2], $argv[3])) ?? "";' "$RELEASES/$release/core/ShopMode.php" "$RPOS_HOME" "$(basename "$tenant")" 2>/dev/null || true)
	stops[$index]=$stop
	case $stop in ban) want[$index]=403 ;; maintenance) want[$index]=503 ;; *) want[$index]=200 ;; esac
done
deadline=$(( $(date +%s) + ${RPOS_SWITCH_WAIT:-150} ))
waiting=(${folders[@]+"${folders[@]}"})
while [ ${#waiting[@]} -gt 0 ]; do
	still=()
	for index in "${waiting[@]}"; do
		# RPOS_SWITCH_ANSWERS (3) answers in a row from the new release: one alone can come from a PHP worker that never
		# ran the shop before while another still has the old release (ribs02, 2026-11-12: 1 new, then 8 of 8 old)
		n=0
		while [ "$n" -lt "${RPOS_SWITCH_ANSWERS:-3}" ]; do
			answer[$index]=$(ask "${url[$index]}" "$jars/$(basename "$(dirname "$index")")-$(basename "$(dirname "$(dirname "$(dirname "$index")")")")")
			[ "${answer[$index]%% *}" = "${want[$index]}" ] && [ "${answer[$index]#* }" = "$release" ] || break
			n=$((n + 1))
		done
		if [ "${answer[$index]%% *}" != "${want[$index]}" ]; then
			failed=1
		elif [ "$n" -lt "${RPOS_SWITCH_ANSWERS:-3}" ]; then
			still+=("$index")
		fi
	done
	waiting=(${still[@]+"${still[@]}"})
	[ "$failed" = 0 ] && [ ${#waiting[@]} -gt 0 ] && [ "$(date +%s)" -lt "$deadline" ] || break
	sleep 3
done
rm -rf "$jars"
not_switched=()
for index in ${folders[@]+"${folders[@]}"}; do
	[ -n "${answer[$index]:-}" ] || continue
	code=${answer[$index]%% *}; from=${answer[$index]#* }
	echo "$code ${url[$index]} from $from${stops[$index]:+ (${stops[$index]}: ${want[$index]} expected)}"
	if [ "$code" = "${want[$index]}" ] && [ "$from" != "$release" ]; then
		not_switched+=("$(basename "$(dirname "$index")") ($from)")
	fi
done
if [ "$failed" = 1 ] && [ -n "$previous" ]; then
	ln -sfn "$previous" "$link.next" && mv -Tf "$link.next" "$link"
	echo "a shop did not answer: core/$channel is back on $previous" >&2
	exit 1
fi
if [ ${#not_switched[@]} -gt 0 ]; then
	echo "not switched after ${RPOS_SWITCH_WAIT:-150} s: ${#not_switched[@]} of ${#folders[@]} shops still answer from another release: ${not_switched[*]}" >&2
fi
# answers alone can't prove a shop with the index.php before #330 switched: its PHP workers that still have the old
# release's path answer from it while the others answer from the new one, for up to ~2 minutes (ribs02, 2026-11-12:
# three new answers in a row 4 s after the switch, then the old one again for 30 s and more)
old_index=()
for index in ${folders[@]+"${folders[@]}"}; do
	if grep -q "/core/$channel/public/boot.php';$" "$index"; then old_index+=("$(dirname "$index")"); fi
done
if [ ${#old_index[@]} -gt 0 ]; then
	echo "${#old_index[@]} shops still have the index.php before #330 (may answer from the old release for ~2 minutes): $PHP $RELEASES/$release/tools/shop-index.php --check ${old_index[*]}" >&2
fi
# what the line ran before this release, for a Rollback job (core/<line>.previous: the release name)
if [ -n "$previous" ] && [ "$(basename "$previous")" != "$release" ]; then
	printf '%s\n' "$(basename "$previous")" > "$link.previous"
fi
keep_previous=$(readlink -f "$RELEASES/$(cat "$link.previous" 2>/dev/null || echo none)" 2>/dev/null || true)
keep_current=$(readlink -f "$RPOS_HOME/core/current" 2>/dev/null || true)
keep_canary=$(readlink -f "$RPOS_HOME/core/canary" 2>/dev/null || true)
ls -1dt "$RELEASES"/*/ | tail -n +4 | while read -r old; do
	target=$(readlink -f "$old")
	[ "$target" = "$keep_current" ] || [ "$target" = "$keep_canary" ] || [ "$target" = "$keep_previous" ] || rm -rf "$old"
done
# the site roots' own pages (deploy/site.sh: the Not found page) follow the paying shops' line
if [ "$channel" = current ]; then
	bash "$RELEASES/$release/deploy/site.sh" "$RELEASES/$release" || echo "site.sh failed (the shops are fine)" >&2
fi
echo "deployed $release to $channel (${#folders[@]} shops)"
