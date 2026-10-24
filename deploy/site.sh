#!/bin/bash
# The site root of every website that holds radiance-pos shops (posv3.radianceph.com): our own Not found page (#60).
# Run by deploy/activate.sh when a release goes live on current; by hand: deploy/site.sh [release folder].
# - public_html/not-found.html is ours and is replaced;
# - public_html/.htaccess only when there is none or it is ours (its first line names this script); a different one is
#   left alone and reported, nothing is overwritten.
set -euo pipefail
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
SRC=${1:-$RPOS_HOME/core/current}/deploy/site
[ -f "$SRC/not-found.html" ] && [ -f "$SRC/htaccess" ] || { echo "site.sh: no $SRC" >&2; exit 1; }
for index in "$HOME"/domains/*/public_html/*/index.php; do
	if grep -q "RPOS_TENANT" "$index" 2>/dev/null; then dirname "$(dirname "$index")"; fi
done | sort -u | while read -r root; do
	cp "$SRC/not-found.html" "$root/not-found.html.next" && mv -f "$root/not-found.html.next" "$root/not-found.html"
	if [ ! -e "$root/.htaccess" ] || head -1 "$root/.htaccess" | grep -q "radiance-pos deploy/site.sh"; then
		cp "$SRC/htaccess" "$root/.htaccess.next" && mv -f "$root/.htaccess.next" "$root/.htaccess"
		echo "site $root: our Not found page"
	else
		echo "site $root: its .htaccess is not ours and was left alone (it needs: ErrorDocument 404 /not-found.html)" >&2
	fi
done
