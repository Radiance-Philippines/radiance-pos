#!/bin/bash
# Staging refresh (radiance-flow#16), run as root by a systemd timer on ribs02 (04:10 Manila): every shop's newest nightly
# copy becomes that shop's staging file.
#
#   deploy/staging-refresh.sh
#
# THE BACKUPS ARE READ-ONLY HERE: nothing under $POSV3_BACKUPS is ever deleted, moved, renamed or written; each copy is only
# read, with `zstd -dc`, into a temp file inside the staging tree. Only staging copies (tenants/<slug>/pos.sqlite*, .env) are replaced.
#
# For each shop in $POSV3_SHOPS_FILE (one slug per line; every folder of $POSV3_BACKUPS when the file is absent):
#   1. the newest <backups>/<slug>/daily/*.sqlite.zst must be from TODAY, Manila (its modification time: the snapshot is pulled
#      at 03:30); an older one is a failure, loudly (the shop is "fail" in status.json, the exit code is 1), and nothing of it is used
#   2. zstd -dc into tenants/<slug>/pos.sqlite.new (the staging user's)
#   3. the staging .env: BASE_URL=<tailnet address>/<slug>/, ENV=live, ENCRYPTION_KEY (a NEW key, from the env file), RPOS_STAGING=1,
#      RADIANCE_ID=off (whatever the copied shop had)
#   4. tools/staging-sanitize.php, then core/current's tools/migrate.php, both as the staging user, both on the .new file
#   5. PRAGMA integrity_check = ok, then pos.sqlite.new replaces pos.sqlite (its -wal and -shm removed first)
# The shop's folder is made as deploy/tenant.sh makes it (tenants/<slug>/{sessions,cache,logs}, <site>/<slug>/index.php and links).
# Writes <staging root>/status.json: per shop ok/fail, the copy's date, the error; and the release core/current runs.
#
# Environment (defaults in brackets):
#   POSV3_STAGING_ROOT [/srv/data/staging/posv3]   POSV3_BACKUPS [/srv/data/backups/posv3]   POSV3_SHOPS_FILE [/etc/posv3-staging/shops]
#   POSV3_STAGING_ENV [/etc/posv3-staging/env]: shell syntax, single-quoted values, root-readable only:
#       ENCRYPTION_KEY='...'  RPOS_STAGING_PASSWORD_HASH='$2y$...'  (the bcrypt of the staging password; never the password)
#   POSV3_STAGING_USER [posv3stg]   POSV3_STAGING_URL [https://ribs02.tail188e40.ts.net:8444]   POSV3_STAGING_DOMAIN [ribs02.tail188e40.ts.net]
#   PHP [/usr/bin/php]   POSV3_TODAY [today in Asia/Manila as YYYY-MM-DD; for tests]
set -uo pipefail
ROOT=${POSV3_STAGING_ROOT:-/srv/data/staging/posv3}
BACKUPS=${POSV3_BACKUPS:-/srv/data/backups/posv3}
SHOPS_FILE=${POSV3_SHOPS_FILE:-/etc/posv3-staging/shops}
ENV_FILE=${POSV3_STAGING_ENV:-/etc/posv3-staging/env}
STG_USER=${POSV3_STAGING_USER:-posv3stg}
URL=${POSV3_STAGING_URL:-https://ribs02.tail188e40.ts.net:8444}
DOMAIN=${POSV3_STAGING_DOMAIN:-ribs02.tail188e40.ts.net}
PHP=${PHP:-/usr/bin/php}
TODAY=${POSV3_TODAY:-$(TZ=Asia/Manila date +%F)}
RPOS_HOME=$ROOT/radiance-pos
SITE=$ROOT/domains/$DOMAIN/public_html

[ -r "$ENV_FILE" ] || { echo "staging-refresh: no $ENV_FILE" >&2; exit 2; }
set -a; . "$ENV_FILE"; set +a
: "${ENCRYPTION_KEY:?ENCRYPTION_KEY missing from $ENV_FILE}" "${RPOS_STAGING_PASSWORD_HASH:?RPOS_STAGING_PASSWORD_HASH missing from $ENV_FILE}"

# as the staging user when started as root (the timer); as itself otherwise (tests)
as_stg() { if [ "$(id -u)" = 0 ]; then runuser -u "$STG_USER" -- env "HOME=$ROOT" "RPOS_HOME=$RPOS_HOME" "RPOS_STAGING_PASSWORD_HASH=$RPOS_STAGING_PASSWORD_HASH" "$@"; else env "HOME=$ROOT" "RPOS_HOME=$RPOS_HOME" "RPOS_STAGING_PASSWORD_HASH=$RPOS_STAGING_PASSWORD_HASH" "$@"; fi; }

mkdir -p "$ROOT" "$SITE"
[ "$(id -u)" = 0 ] && chown "$STG_USER" "$ROOT" "$SITE" 2>/dev/null
results=$(mktemp "$ROOT/.refresh-results.XXXXXX")
trap 'rm -f "$results"' EXIT
fails=0

if [ -f "$SHOPS_FILE" ]; then
	mapfile -t shops < <(grep -vE '^\s*(#|$)' "$SHOPS_FILE" | tr -d ' \t')
else
	mapfile -t shops < <(find "$BACKUPS" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort)
fi
current=$(basename "$(readlink "$RPOS_HOME/core/current" 2>/dev/null || echo none)")

record() { printf '%s\t%s\t%s\t%s\n' "$1" "$2" "$3" "$4" >> "$results"; } # slug ok|fail copy-date message

refresh_shop() {
	local slug=$1 src copy_date tenant=$RPOS_HOME/tenants/$1 new msg
	[[ $slug =~ ^[a-z0-9_-]+$ ]] || { record "$slug" fail "" "bad slug"; return 1; }
	[ -f "$RPOS_HOME/core/current/public/boot.php" ] || { record "$slug" fail "" "no release on core/current (deploy/staging-deploy.sh first)"; return 1; }
	src=$(ls -1 "$BACKUPS/$slug/daily/"*.sqlite.zst 2>/dev/null | sort | tail -n 1)
	[ -n "$src" ] || { record "$slug" fail "" "no copy in $BACKUPS/$slug/daily"; return 1; }
	copy_date=$(TZ=Asia/Manila date -r "$src" +%F)
	if [ "$copy_date" != "$TODAY" ]; then
		record "$slug" fail "$copy_date" "newest copy $(basename "$src") is from $copy_date (Manila), not today $TODAY: not used"
		return 1
	fi
	# the folder and the .env first (deploy/tenant.sh new needs the .env), as the staging user
	as_stg mkdir -p "$tenant" || { record "$slug" fail "$copy_date" "cannot make $tenant"; return 1; }
	new=$tenant/pos.sqlite.new
	as_stg rm -f "$new" "$new-wal" "$new-shm"
	( umask 077; as_stg tee "$tenant/.env.new" > /dev/null <<EOF
BASE_URL=$URL/$slug/
ENV=live
ENCRYPTION_KEY=$ENCRYPTION_KEY
RPOS_STAGING=1
RADIANCE_ID=off
EOF
	) && as_stg mv -f "$tenant/.env.new" "$tenant/.env" || { record "$slug" fail "$copy_date" "cannot write the staging .env"; return 1; }
	if [ ! -f "$SITE/$slug/index.php" ]; then
		msg=$(as_stg bash "$RPOS_HOME/core/current/deploy/tenant.sh" new "$SITE/$slug" 2>&1) || { record "$slug" fail "$copy_date" "tenant.sh: $msg"; return 1; }
	fi
	# the copy: read-only on the backup; into a temp file inside the staging tree, owned by the staging user
	if ! zstd -dc -- "$src" > "$new" 2> "$ROOT/.zstd-err"; then
		rm -f "$new"; record "$slug" fail "$copy_date" "zstd: $(head -c 200 "$ROOT/.zstd-err")"; return 1
	fi
	[ "$(id -u)" = 0 ] && chown "$STG_USER:$(id -gn "$STG_USER")" "$new"
	chmod 600 "$new"
	msg=$(as_stg "$PHP" "$RPOS_HOME/core/current/tools/staging-sanitize.php" "$tenant" "$new" 2>&1) || { rm -f "$new"; record "$slug" fail "$copy_date" "sanitize: $msg"; return 1; }
	echo "$msg"
	msg=$(as_stg "$PHP" "$RPOS_HOME/core/current/tools/migrate.php" "$new" 2>&1) || { rm -f "$new" "$new-wal" "$new-shm"; record "$slug" fail "$copy_date" "migrate: $msg"; return 1; }
	msg=$(as_stg "$PHP" -r '$d = new PDO("sqlite:" . $argv[1]); $r = $d->query("PRAGMA integrity_check")->fetchAll(PDO::FETCH_COLUMN); $d->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetchAll(); echo implode(",", $r); exit($r === ["ok"] ? 0 : 1);' "$new" 2>&1) \
		|| { rm -f "$new" "$new-wal" "$new-shm"; record "$slug" fail "$copy_date" "integrity_check: $msg"; return 1; }
	as_stg rm -f "$new-wal" "$new-shm" "$tenant/pos.sqlite-wal" "$tenant/pos.sqlite-shm"
	as_stg mv -f "$new" "$tenant/pos.sqlite" || { record "$slug" fail "$copy_date" "cannot move the copy into place"; return 1; }
	record "$slug" ok "$copy_date" ""
}

for slug in "${shops[@]}"; do
	refresh_shop "$slug" || { fails=$((fails + 1)); echo "staging-refresh: $slug FAILED: $(tail -n 1 "$results" | cut -f4)" >&2; }
done
rm -f "$ROOT/.zstd-err"

"$PHP" -r '
	$shops = [];
	foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
		[$slug, $state, $date, $msg] = array_pad(explode("\t", $line, 4), 4, "");
		$shops[$slug] = ["ok" => $state === "ok", "copy_date" => $date, "error" => $msg];
	}
	$bad = array_filter($shops, static fn ($s) => !$s["ok"]);
	echo json_encode(["ok" => $bad === [], "refreshed_at" => date("c"), "release" => $argv[2], "failed" => count($bad), "shops" => $shops], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
' "$results" "$current" > "$ROOT/status.json.new" && mv -f "$ROOT/status.json.new" "$ROOT/status.json"
[ "$(id -u)" = 0 ] && chown "$STG_USER" "$ROOT/status.json" 2>/dev/null
chmod 644 "$ROOT/status.json"
echo "staging-refresh: ${#shops[@]} shops, $fails failed (release $current)"
[ "$fails" = 0 ]
