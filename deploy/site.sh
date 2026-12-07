#!/bin/bash
# The site root of every website that holds radiance-pos shops (posv3.radianceph.com): our own home page (index.html,
# index.php, owner 2026-12-07: the free plan's front door and Sinag in today's season), our own Not found page (#60), and
# Google's one redirect for every shop, public_html/oauth/google/index.php (deploy/site/oauth-google.php; "oauth" is a
# reserved shop name, tools/new-shop.php), and Android's Digital Asset Links, public_html/.well-known/assetlinks.json
# (deploy/site/assetlinks.json: the POS app's release and debug packages may use this site's passkeys, core/Passkey).
# The free sign up page, public_html/signup/index.php (deploy/site/signup; "signup" is a reserved shop name).
# Run by deploy/activate.sh when a release goes live on current; by hand: deploy/site.sh [release folder].
# - public_html/index.php, sinag-160.webp (public/images/sinag's, the still Sinag) and not-found.html are ours and are replaced, and public_html/_rpos/{css,js,images}
#   link to core/current/public's (Hostinger's default.php is left where it is: DirectoryIndex puts index.php first);
# - public_html/.htaccess only when there is none or it is ours (its first line names this script); a different one is
#   left alone and reported, nothing is overwritten.
set -euo pipefail
RPOS_HOME=${RPOS_HOME:-$HOME/radiance-pos}
SRC=${1:-$RPOS_HOME/core/current}/deploy/site
[ -f "$SRC/index.php" ] && [ -f "$SRC/../../public/images/sinag/sinag-160.webp" ] && [ -f "$SRC/not-found.html" ] && [ -f "$SRC/htaccess" ] && [ -f "$SRC/oauth-google.php" ] && [ -f "$SRC/assetlinks.json" ] && [ -f "$SRC/signup/index.php" ] || { echo "site.sh: no $SRC" >&2; exit 1; }
for index in "$HOME"/domains/*/public_html/*/index.php; do
	if grep -q "RPOS_TENANT" "$index" 2>/dev/null; then dirname "$(dirname "$index")"; fi
done | sort -u | while read -r root; do
	cp "$SRC/not-found.html" "$root/not-found.html.next" && mv -f "$root/not-found.html.next" "$root/not-found.html"
	cp "$SRC/index.php" "$root/index.php.next" && mv -f "$root/index.php.next" "$root/index.php"
	cp "$SRC/../../public/images/sinag/sinag-160.webp" "$root/sinag-160.webp.next" && mv -f "$root/sinag-160.webp.next" "$root/sinag-160.webp"
	# the home page's Sinag is drawn from the paying shops' release: its css, js and images only, as tenant.sh links a
	# shop's (never public/ itself: its PHP entry points would answer outside any shop)
	if [ -L "$root/_rpos" ]; then rm -f "$root/_rpos"; fi
	mkdir -p "$root/_rpos"
	for name in css js images; do ln -sfn "$RPOS_HOME/core/current/public/$name" "$root/_rpos/$name"; done
	# the home page before 2026-12-07 was index.html; ours only (its first line names it), never someone else's
	if [ -f "$root/index.html" ] && sed -n 3p "$root/index.html" | grep -q "posv3.radianceph.com's own home page"; then rm -f "$root/index.html"; fi
	mkdir -p "$root/oauth/google" && cp "$SRC/oauth-google.php" "$root/oauth/google/index.php.next" && mv -f "$root/oauth/google/index.php.next" "$root/oauth/google/index.php"
	mkdir -p "$root/signup" && cp "$SRC/signup/index.php" "$root/signup/index.php.next" && mv -f "$root/signup/index.php.next" "$root/signup/index.php"
	mkdir -p "$root/.well-known" && cp "$SRC/assetlinks.json" "$root/.well-known/assetlinks.json.next" && mv -f "$root/.well-known/assetlinks.json.next" "$root/.well-known/assetlinks.json"
	if [ ! -e "$root/.htaccess" ] || head -1 "$root/.htaccess" | grep -q "radiance-pos deploy/site.sh"; then
		cp "$SRC/htaccess" "$root/.htaccess.next" && mv -f "$root/.htaccess.next" "$root/.htaccess"
		echo "site $root: our home and Not found pages"
	else
		echo "site $root: its .htaccess is not ours and was left alone (it needs: ErrorDocument 404 /not-found.html)" >&2
	fi
done
