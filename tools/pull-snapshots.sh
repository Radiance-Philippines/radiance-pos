#!/bin/bash
# The off-box copy of the nightly snapshots (DECISIONS.md: SQLite, backups). Runs on a machine OUTSIDE Hostinger:
# for every shop it copies the newest tenants/<slug>/backups/pos-*.sqlite written by deploy/snapshot-all.sh, checks the
# copy (same size, PRAGMA integrity_check = ok), and keeps the newest --keep copies per shop here.
#
#   tools/pull-snapshots.sh --host user@host [--ssh "ssh -p 65002 -i KEY"] [--dest ~/radiance-snapshots/radiance-pos] [--keep 30]
#
# --ssh is the ssh command without the host (rsync -e uses it too). Nothing on the server is changed. Exit 1 if any
# shop failed.
set -u
SSH="ssh"
HOST=""
DEST="$HOME/radiance-snapshots/radiance-pos"
KEEP=30
REMOTE_HOME='~/radiance-pos'
while [ $# -gt 0 ]; do
	case "$1" in
		--host) HOST="$2"; shift 2 ;;
		--ssh) SSH="$2"; shift 2 ;;
		--dest) DEST="$2"; shift 2 ;;
		--keep) KEEP="$2"; shift 2 ;;
		--remote-home) REMOTE_HOME="$2"; shift 2 ;;
		*) echo "usage: $0 --host user@host [--ssh \"ssh -p PORT -i KEY\"] [--dest DIR] [--keep 30]" >&2; exit 2 ;;
	esac
done
[ -n "$HOST" ] || { echo "pull-snapshots: --host is required" >&2; exit 2; }

# one line per shop: slug, newest snapshot path, size in bytes
LIST=$($SSH "$HOST" "for d in $REMOTE_HOME/tenants/*/backups; do f=\$(ls -1 \"\$d\"/pos-*.sqlite 2>/dev/null | tail -1); [ -n \"\$f\" ] && echo \"\$(basename \"\$(dirname \"\$d\")\") \$f \$(stat -c %s \"\$f\")\"; done") || { echo "pull-snapshots: could not list the server's snapshots" >&2; exit 1; }
[ -n "$LIST" ] || { echo "pull-snapshots: no snapshots on the server yet"; exit 0; }

failed=0
umask 077
while read -r slug path size; do
	mkdir -p "$DEST/$slug"
	name=$(basename "$path")
	if [ -f "$DEST/$slug/$name" ] && [ "$(stat -c %s "$DEST/$slug/$name")" = "$size" ]; then
		echo "$slug: $name already here"
		continue
	fi
	if ! rsync -t --partial -e "$SSH" "$HOST:$path" "$DEST/$slug/$name.part"; then
		echo "$slug: FAILED to copy $name"; failed=1; continue
	fi
	got=$(stat -c %s "$DEST/$slug/$name.part")
	check=$(php -r '$d = new PDO("sqlite:" . $argv[1], null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]); echo $d->query("PRAGMA integrity_check")->fetchColumn();' "$DEST/$slug/$name.part" 2>&1)
	if [ "$got" != "$size" ] || [ "$check" != "ok" ]; then
		echo "$slug: FAILED check of $name (size $got of $size, integrity: $check)"; rm -f "$DEST/$slug/$name.part"; failed=1; continue
	fi
	mv "$DEST/$slug/$name.part" "$DEST/$slug/$name"
	ls -1 "$DEST/$slug"/pos-*.sqlite | head -n -"$KEEP" | xargs -r rm -f
	echo "$slug: $name copied ($size bytes, integrity ok), $(ls -1 "$DEST/$slug"/pos-*.sqlite | wc -l) kept"
done <<< "$LIST"
exit $failed
