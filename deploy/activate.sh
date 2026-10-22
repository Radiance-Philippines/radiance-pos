#!/bin/bash
# Run ON the host after a release is unpacked into ~/radiance-pos/core/releases/<release>: point core/current at
# it, check every shop on radiance-pos still answers its sign-in page, and go back to the previous release if one
# does not. Keeps the 3 newest releases (and the one current points at).
#   deploy/activate.sh <release>
set -euo pipefail
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
RELEASES=$RPOS_HOME/core/releases
release=${1:?release name}
link=$RPOS_HOME/core/current
[ -f "$RELEASES/$release/public/boot.php" ] || { echo "no release $release" >&2; exit 1; }
previous=$(readlink "$link" 2>/dev/null || true)
ln -sfn "releases/$release" "$link.next" && mv -Tf "$link.next" "$link"
echo "core/current -> releases/$release (was ${previous:-nothing})"
failed=0
# every shop file gets the release's migrations (additive, one transaction each; tools/migrate.php)
PHP=${PHP:-/opt/alt/php85/usr/bin/php}
for db in "$RPOS_HOME"/tenants/*/pos.sqlite; do
	[ -f "$db" ] || continue
	echo "migrate $(basename "$(dirname "$db")"): $("$PHP" "$RELEASES/$release/tools/migrate.php" "$db" 2>&1)" || failed=1
done
for index in "$HOME"/domains/*/public_html/*/index.php; do
	grep -q "RPOS_TENANT" "$index" 2>/dev/null || continue
	folder=$(basename "$(dirname "$index")"); domain=$(echo "$index" | sed -E 's|.*/domains/([^/]+)/public_html/.*|\1|')
	# follow redirects with a cookie jar: Hostinger's CDN (hcdn) sometimes answers a cookie-less request with a 307
	# back to the same page (2026-10-23 both releases rolled back on it while every shop was up)
	jar=$(mktemp); code=$(curl -s -o /dev/null -w '%{http_code}' -L --max-redirs 5 -c "$jar" -b "$jar" --max-time 20 "https://$domain/$folder/login" || echo 000); rm -f "$jar"
	echo "$code https://$domain/$folder/login"
	[ "$code" = 200 ] || failed=1
done
if [ "$failed" = 1 ] && [ -n "$previous" ]; then
	ln -sfn "$previous" "$link.next" && mv -Tf "$link.next" "$link"
	echo "a shop did not answer: core/current is back on $previous" >&2
	exit 1
fi
ls -1dt "$RELEASES"/*/ | tail -n +4 | while read -r old; do
	[ "$(readlink -f "$old")" = "$(readlink -f "$link")" ] || rm -rf "$old"
done
echo "deployed $release"
