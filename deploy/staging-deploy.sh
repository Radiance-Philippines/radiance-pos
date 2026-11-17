#!/bin/bash
# Staging deploy (radiance-flow#16): unpack a release and run the real deploy/activate.sh on it, on the staging copy of the host.
#
#   deploy/staging-deploy.sh <release tgz> <REL>
#
# The tgz is the deploy-branch tree (public/boot.php at its top, or in one folder). It is unpacked to
# <staging home>/radiance-pos/core/releases/<REL>, then activate.sh <REL> current runs with the Hostinger layout reproduced:
#   HOME=<root> RPOS_HOME=<root>/radiance-pos PHP=/usr/bin/php RPOS_CHECK_URL=http://127.0.0.1:18400 RPOS_UPDATE_GRACE=0
#   RPOS_STAGING_DEPLOY=1   (activate.sh skips its shops-are-closed guard, only because <RPOS_HOME>/STAGING exists, made here:
#                            the staging copies keep the real shops' opening hours, and nobody sells on them)
# activate.sh writes core/current.previous (the release it switched away from) for the Rollback job.
# Pre-deploy copies: activate.sh makes none; the only shop-file copies a staging home can hold are tenants/<slug>/backups/pos-*
# (tools/snapshot.php), and at most the newest 2 per shop are kept (a staging-only cap: nothing outside the staging root is touched).
#
# Environment (defaults in brackets): POSV3_STAGING_ROOT [/srv/data/staging/posv3]  POSV3_STAGING_USER [posv3stg]
#   PHP [/usr/bin/php]  RPOS_CHECK_URL [http://127.0.0.1:18400]  POSV3_STAGING_KEEP_BACKUPS [2]
set -euo pipefail
ROOT=${POSV3_STAGING_ROOT:-/srv/data/staging/posv3}
STG_USER=${POSV3_STAGING_USER:-posv3stg}
# only on ribs02 and only into its staging tree (PM review): run anywhere else, the STAGING marker this script makes would
# turn a real home into "staging" (Radiance ID off, mail and Flow stopped for every shop there)
case "$(readlink -m "$ROOT")/" in /srv/data/staging/?*) ;; *) echo "staging-deploy: REFUSED: $ROOT is not under /srv/data/staging/" >&2; exit 2 ;; esac
[ "$(uname -n)" = ribs02 ] || { echo "staging-deploy: REFUSED: this host is $(uname -n), not ribs02" >&2; exit 2; }
tgz=${1:?usage: staging-deploy.sh <release tgz> <REL>}
REL=${2:?usage: staging-deploy.sh <release tgz> <REL>}
[[ $REL =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || { echo "staging-deploy: bad release name $REL" >&2; exit 2; }
[ -f "$tgz" ] || { echo "staging-deploy: no $tgz" >&2; exit 2; }
tgz=$(readlink -f "$tgz")
# the staging user does everything; root (the Flow job's user) hands over
if [ "$(id -u)" = 0 ] && [ "$STG_USER" != root ]; then
	chmod a+r "$tgz"
	exec runuser -u "$STG_USER" -- env "POSV3_STAGING_ROOT=$ROOT" "PHP=${PHP:-/usr/bin/php}" "RPOS_CHECK_URL=${RPOS_CHECK_URL:-http://127.0.0.1:18400}" bash "$0" "$tgz" "$REL"
fi
export HOME=$ROOT RPOS_HOME=$ROOT/radiance-pos PHP=${PHP:-/usr/bin/php} RPOS_CHECK_URL=${RPOS_CHECK_URL:-http://127.0.0.1:18400} RPOS_UPDATE_GRACE=0 RPOS_STAGING_DEPLOY=1
releases=$RPOS_HOME/core/releases
mkdir -p "$releases"
: > "$RPOS_HOME/STAGING"
if [ ! -f "$releases/$REL/public/boot.php" ]; then
	tmp=$(mktemp -d "$releases/.unpack.XXXXXX")
	trap 'rm -rf "$tmp" "$tmp.top"' EXIT
	tar -xzf "$tgz" -C "$tmp"
	if [ ! -f "$tmp/public/boot.php" ]; then
		top=$(find "$tmp" -mindepth 1 -maxdepth 1)
		if [ "$(printf '%s\n' "$top" | wc -l)" != 1 ] || [ ! -f "$top/public/boot.php" ]; then
			echo "staging-deploy: no public/boot.php in $tgz" >&2; exit 1
		fi
		mv "$top" "$tmp.top"
		rm -rf "$tmp"
		tmp=$tmp.top
	fi
	rm -rf "${releases:?}/${REL:?}"
	mv "$tmp" "$releases/$REL"
	trap - EXIT
fi
# the staging cap on shop-file copies
keep=${POSV3_STAGING_KEEP_BACKUPS:-2}
for dir in "$RPOS_HOME"/tenants/*/backups; do
	[ -d "$dir" ] || continue
	ls -1t "$dir"/pos-*.sqlite 2>/dev/null | tail -n +$((keep + 1)) | xargs -r rm -f --
done
bash "$releases/$REL/deploy/activate.sh" "$REL" current
